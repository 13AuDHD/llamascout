"""Read-only IMAP transport for Llama Scout Support. Credentials arrive only on stdin."""
import base64
import datetime
import email
import email.policy
import email.utils
import imaplib
import json
import re
import ssl
import sys
from email.parser import BytesParser
from html.parser import HTMLParser

LIMIT = 24 * 1024 * 1024
ATTACHMENT_LIMIT = 10 * 1024 * 1024
HOST = "imap.purelymail.com"
ACCOUNT = "support@llamascout.com"


def clean(value):
    return str(value or "").encode("utf-8", "replace").decode("utf-8")


class BodyText(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.parts = []
        self.hidden = 0

    def handle_starttag(self, tag, attrs):
        if tag in ("script", "style"):
            self.hidden += 1
        elif not self.hidden and tag in ("br", "p", "div", "li", "tr"):
            self.parts.append("\n")

    def handle_endtag(self, tag):
        if tag in ("script", "style") and self.hidden:
            self.hidden -= 1
        elif not self.hidden and tag in ("p", "div", "li", "tr"):
            self.parts.append("\n")

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)


def parse_message(raw, oversized=False):
    message = BytesParser(policy=email.policy.default).parsebytes(raw, headersonly=oversized)
    def header(name):
        return clean(message.get(name))
    addresses = email.utils.getaddresses([header("From")])
    sender = addresses[0][1].lower() if len(addresses) == 1 else ""
    refs = list(dict.fromkeys(re.findall(r"<[^<>\r\n]{4,248}>", header("References") + " " + header("In-Reply-To"))))
    auto = header("Auto-Submitted").strip().lower()
    is_auto = (bool(auto) and auto != "no") or header("Precedence").strip().lower() in ("bulk", "list", "junk") or sender in (ACCOUNT, "no-reply@llamascout.com")
    received_at = None
    if not oversized:
        try:
            date = email.utils.parsedate_to_datetime(header("Date"))
            if date is not None:
                received_at = date.astimezone(datetime.timezone.utc).strftime("%Y-%m-%d %H:%M:%S") if date.tzinfo else date.strftime("%Y-%m-%d %H:%M:%S")
        except (ValueError, OverflowError, TypeError):
            pass
    result = {
        "oversized": oversized,
        "sender": clean(sender),
        "subject": header("Subject")[:500],
        "message_id": header("Message-ID").strip()[:255],
        "references": [] if oversized else refs[-100:],
        "body": "[Email exceeds the 24 MB safe import limit. Open it in Purelymail.]" if oversized else "(No readable text in incoming email.)",
        "files": [],
        "received_at": received_at,
        "auto": False if oversized else is_auto,
    }
    if oversized:
        return result
    candidates = []
    def visit(part, depth=0):
        if depth > 6:
            return
        filename = clean(part.get_filename())
        disposition = part.get_content_disposition()
        content_type = part.get_content_type()
        # Never traverse forwarded/nested messages.
        if content_type.startswith("message/"):
            return
        if part.is_multipart():
            for child in part.iter_parts():
                visit(child, depth + 1)
            return
        is_attachment = bool(filename) or disposition == "attachment"
        if is_attachment:
            if len(result["files"]) >= 8:
                return
            data = part.get_payload(decode=True)
            result["files"].append({"name": (filename or "attachment")[:500], "base64": base64.b64encode(data).decode("ascii") if isinstance(data, bytes) and len(data) <= ATTACHMENT_LIMIT else None})
            return
        if content_type not in ("text/plain", "text/html"):
            return
        data = part.get_payload(decode=True)
        if not isinstance(data, bytes):
            return
        try:
            body = data.decode(part.get_content_charset() or "utf-8", errors="replace")
        except (LookupError, ValueError):
            body = data.decode("utf-8", errors="replace")
        if content_type == "text/html":
            parser = BodyText()
            parser.feed(body)
            body = "".join(parser.parts)
        candidates.append((0 if content_type == "text/plain" else 1, body.strip()))
    visit(message)
    candidates.sort(key=lambda c: c[0])
    if candidates and candidates[0][1]:
        result["body"] = clean(candidates[0][1])[:10000]
    return result


def ok(response):
    code, data = response
    if code != "OK":
        raise ValueError("IMAP request failed")
    return data


def fetch_literal(client, uid, query):
    data = ok(client.uid("FETCH", str(uid), query))
    values = [x[1] for x in data if isinstance(x, tuple) and len(x) == 2 and isinstance(x[1], bytes)]
    if len(values) != 1:
        raise ValueError("Missing IMAP message")
    return values[0]


def read_message(client, uid):
    data = ok(client.uid("FETCH", str(uid), "(RFC822.SIZE)"))
    meta = b" ".join(x for x in data if isinstance(x, bytes))
    match = re.search(rb"RFC822\.SIZE\s+(\d+)", meta, re.IGNORECASE)
    if match is None:
        raise ValueError("Missing IMAP size")
    size = int(match.group(1))
    if size > LIMIT:
        raw = fetch_literal(client, uid, "(BODY.PEEK[HEADER]<0.65536>)")
        return parse_message(raw[:65536], oversized=True)
    raw = fetch_literal(client, uid, f"(BODY.PEEK[]<0.{LIMIT + 1}>)")
    if len(raw) > LIMIT or len(raw) != size:
        raise ValueError("Unexpected IMAP message size")
    return parse_message(raw)


def respond(value):
    print(json.dumps(value, ensure_ascii=True, separators=(",", ":")), flush=True)


def run():
    client = None
    validity = None
    try:
        for line in sys.stdin:
            try:
                request = json.loads(line)
                action = request.get("action")
                if action == "connect" and client is None:
                    if request.get("username") != ACCOUNT or not request.get("password"):
                        raise ValueError("Not configured")
                    client = imaplib.IMAP4_SSL(HOST, 993, ssl_context=ssl.create_default_context(), timeout=12)
                    ok(client.login(ACCOUNT, request.pop("password")))
                    ok(client.select("INBOX", readonly=True))
                    _, raw = client.response("UIDVALIDITY")
                    validity = int(raw[0])
                    if validity <= 0:
                        raise ValueError("Invalid mailbox UID validity")
                    respond({"ok": True, "validity": validity})
                elif action == "search" and client is not None:
                    after = max(0, int(request.get("after", 0)))
                    limit = max(1, min(15, int(request.get("limit", 5))))
                    if after >= 4294967295:
                        respond({"ok": True, "uids": []})
                        continue
                    data = ok(client.uid("SEARCH", None, "UID", f"{after + 1}:*"))
                    uids = sorted(set(int(x) for x in (data[0] or b"").split() if x.isdigit() and int(x) > after))
                    respond({"ok": True, "uids": uids[:limit]})
                elif action == "read" and client is not None:
                    uid = int(request["uid"])
                    if not 1 <= uid <= 4294967295:
                        raise ValueError("Invalid UID")
                    respond({"ok": True, "mail": read_message(client, uid)})
                else:
                    raise ValueError("Unsupported action")
            except Exception:
                # Never echo credentials, mailbox content or arbitrary protocol error strings.
                respond({"ok": False, "error": "Read-only support inbox request failed. Check the configured app password and mailbox availability."})
                break
    finally:
        if client is not None:
            try:
                client.logout()
            except Exception:
                pass


if __name__ == "__main__":
    run()
