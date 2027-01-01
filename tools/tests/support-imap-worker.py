#!/usr/bin/env python3
"""Offline regressions for the read-only support inbox worker."""
import base64
import importlib.util
import pathlib
from email.message import EmailMessage

root = pathlib.Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("worker", root / "app" / "support-imap-worker.py")
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)

message = EmailMessage()
message["From"] = "Test Sender <person@example.com>"
message["Subject"] = "Re: Ticket #270101-120000"
message["Message-ID"] = "<test@example.com>"
message["In-Reply-To"] = "<previous@example.com>"
message["Date"] = "Fri, 1 Jan 2027 09:00:00 -0700"
message.set_content("A plain reply")
message.add_alternative("<p>HTML is secondary</p>", subtype="html")
message.add_attachment(b"fixture bytes", maintype="application", subtype="octet-stream", filename="fixture.txt")
raw = message.as_bytes()
parsed = worker.parse_message(raw)
assert parsed["sender"] == "person@example.com"
assert parsed["message_id"] == "<test@example.com>"
assert parsed["references"] == ["<previous@example.com>"]
assert parsed["body"] == "A plain reply"
assert parsed["received_at"] == "2027-01-01 16:00:00"
assert base64.b64decode(parsed["files"][0]["base64"]) == b"fixture bytes"
assert parsed["files"][0]["name"] == "fixture.txt"
assert not parsed["auto"]
large = worker.parse_message(raw, oversized=True)
assert large["oversized"] and not large["files"] and not large["references"] and "24 MB" in large["body"]
html_message = EmailMessage()
html_message["From"] = "sender@example.com"
html_message["Auto-Submitted"] = "auto-replied"
html_message.set_content("<p>First<br>Second</p><script>hide</script>", subtype="html")
parsed_html = worker.parse_message(html_message.as_bytes())
assert parsed_html["auto"] and "First\nSecond" in parsed_html["body"] and "hide" not in parsed_html["body"]
multi = EmailMessage()
multi["From"] = "one@example.com, two@example.com"
multi.set_content("Invalid sender")
assert worker.parse_message(multi.as_bytes())["sender"] == ""

class FakeMailbox:
    def __init__(self, size, data):
        self.size = size
        self.data = data
        self.commands = []
    def uid(self, command, uid, query):
        self.commands.append((command, uid, query))
        if query == "(RFC822.SIZE)":
            return "OK", [f"1 (UID 7 RFC822.SIZE {self.size})".encode()]
        return "OK", [(b"1 (UID 7 BODY[])", self.data), b")"]

box = FakeMailbox(len(raw), raw)
assert worker.read_message(box, 7)["body"] == "A plain reply"
assert len(box.commands) == 2 and all(x[0] == "FETCH" for x in box.commands)
assert "BODY.PEEK[]" in box.commands[1][2]
large_box = FakeMailbox(worker.LIMIT + 1, raw)
assert worker.read_message(large_box, 7)["oversized"]
assert "BODY.PEEK[HEADER]" in large_box.commands[1][2]
print("Support IMAP worker fixtures passed")
