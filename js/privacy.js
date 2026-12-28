/* =========================================================
   LLAMA SCOUT
   GLOBAL PRIVACY + ANALYTICS CONSENT
   ========================================================= */

const LLAMA_PRIVACY_COOKIE =
  "llamaScoutPrivacy";

const LLAMA_PRIVACY_DAYS =
  180;

// Public GA4 measurement ID for the Llama Scout web stream.
const LLAMA_GA_ID = "G-WLNCML3NT6";


/* =========================================================
   COOKIE HELPERS
   ========================================================= */

function getLlamaPrivacyChoice() {

  const cookies =
    document.cookie.split(";");

  for (const cookie of cookies) {

    const [name, ...rest] =
      cookie.trim().split("=");

    if (name === LLAMA_PRIVACY_COOKIE) {

      return decodeURIComponent(
        rest.join("=")
      );

    }

  }

  return null;

}


function setLlamaPrivacyChoice(value) {

  const maxAge =
    LLAMA_PRIVACY_DAYS *
    24 *
    60 *
    60;

  document.cookie =
    `${LLAMA_PRIVACY_COOKIE}=${encodeURIComponent(value)};` +
    `path=/;` +
    `max-age=${maxAge};` +
    `SameSite=Lax;` +
    `Secure`;

}


/* =========================================================
   GOOGLE ANALYTICS
   BASIC CONSENT MODE
   ========================================================= */

let llamaAnalyticsLoaded = false;

// Intentionally keep URLs, queries, search text, Scout Codes, usernames,
// and titles of Places out of measurement. Only aggregate page categories
// on the main public website, never account/admin or payment flows.
function llamaAnalyticsPage() {
  const location = window.location;
  const hostname = location.hostname.toLowerCase();
  if (hostname !== "llamascout.com" && hostname !== "www.llamascout.com") return null;

  const paths = {
    "/": "Map", "/index.php": "Map", "/map.php": "Map",
    "/place.php": "Place", "/resource.php": "Resource",
    "/membership": "Membership", "/membership.php": "Membership",
    "/field-guides": "Field guides", "/field-guides.php": "Field guides",
    "/field-guide.php": "Field guide", "/shop.php": "Shop",
    "/product.php": "Product", "/about.php": "About",
    "/help.php": "Help", "/help-topic.php": "Help topic",
    "/help-article.php": "Help article", "/privacy.php": "Privacy",
    "/privacy-choices.php": "Privacy choices", "/terms.php": "Terms",
    "/accessibility.php": "Accessibility", "/disclaimer.php": "Disclaimer",
    "/returns.php": "Returns"
  };
  let path = location.pathname;
  if (path.startsWith("/field-guides/")) path = "/field-guide.php";
  if (!Object.prototype.hasOwnProperty.call(paths, path)) return null;

  let referrer = "";
  try {
    const url = new URL(document.referrer);
    if (url.protocol === "https:" || url.protocol === "http:") referrer = url.origin + "/";
  } catch (_) {
    // Direct visits have no referrer.
  }

  return {
    page_location: "https://llamascout.com" + path,
    page_title: "Llama Scout | " + paths[path],
    page_referrer: referrer
  };
}

function loadLlamaAnalytics() {
  if (llamaAnalyticsLoaded || getLlamaPrivacyChoice() !== "analytics-allowed" ||
      !LLAMA_GA_ID || LLAMA_GA_ID === "G-XXXXXXXXXX") return;
  const page = llamaAnalyticsPage();
  if (!page) return;

  llamaAnalyticsLoaded = true;
  window["ga-disable-" + LLAMA_GA_ID] = false;
  window.dataLayer = window.dataLayer || [];
  window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };

  // Basic consent mode: the tag itself is not even fetched before opt-in.
  const denied = {
    analytics_storage: "denied",
    ad_storage: "denied",
    ad_user_data: "denied",
    ad_personalization: "denied"
  };
  window.gtag("consent", "default", denied);
  window.gtag("consent", "update", { ...denied, analytics_storage: "granted" });
  window.gtag("set", "ads_data_redaction", true);
  window.gtag("set", "url_passthrough", false);
  window.gtag("set", page);
  window.gtag("js", new Date());
  window.gtag("config", LLAMA_GA_ID, {
    ...page,
    send_page_view: false,
    allow_google_signals: false,
    allow_ad_personalization_signals: false
  });
  window.gtag("event", "page_view", { ...page, send_to: LLAMA_GA_ID });

  const script = document.createElement("script");
  script.async = true;
  script.referrerPolicy = "no-referrer";
  script.src = "https://www.googletagmanager.com/gtag/js?id=" + encodeURIComponent(LLAMA_GA_ID);
  document.head.appendChild(script);
}

/* =========================================================
   BANNER
   ========================================================= */

function showLlamaPrivacyBanner() {

  if (
    document.getElementById(
      "llama-privacy-banner"
    )
  ) {
    return;
  }


  const banner =
    document.createElement(
      "section"
    );

  banner.id =
    "llama-privacy-banner";

  banner.className =
    "privacy-banner";

  banner.setAttribute(
    "aria-label",
    "Privacy choices"
  );


  banner.innerHTML = `

    <div class="privacy-banner-inner">

      <div class="privacy-banner-copy">

        <h2>
          Your privacy matters
        </h2>

        <p>
          Llama Scout uses essential storage to remember
          your privacy choices. With your permission,
          we also use Google Analytics to understand how
          people use the site so we can improve usability,
          functionality, performance, and security.
        </p>

        <a href="/privacy.php">
          Privacy Policy
        </a>

      </div>


      <div class="privacy-banner-actions">

        <button
          type="button"
          class="primary-btn"
          data-privacy-allow
        >
          Allow Analytics
        </button>

        <button
          type="button"
          class="privacy-secondary-btn"
          data-privacy-reject
        >
          Reject Analytics
        </button>

        <a
          href="/privacy-choices.php"
          class="privacy-manage-link"
        >
          Manage Choices
        </a>

      </div>

    </div>

  `;


  document.body.appendChild(
    banner
  );


  banner
    .querySelector(
      "[data-privacy-allow]"
    )
    ?.addEventListener(
      "click",
      () => {

        allowLlamaAnalytics();

      }
    );


  banner
    .querySelector(
      "[data-privacy-reject]"
    )
    ?.addEventListener(
      "click",
      () => {

        rejectLlamaAnalytics();

      }
    );

}


function hideLlamaPrivacyBanner() {

  document
    .getElementById(
      "llama-privacy-banner"
    )
    ?.remove();

}


/* =========================================================
   USER CHOICES
   ========================================================= */

function allowLlamaAnalytics() {

  setLlamaPrivacyChoice(
    "analytics-allowed"
  );

  hideLlamaPrivacyBanner();

  loadLlamaAnalytics();

  window.dispatchEvent(
    new CustomEvent(
      "llamaPrivacyChanged",
      {
        detail: {
          analytics: true
        }
      }
    )
  );

}


function rejectLlamaAnalytics() {

  const wasLoaded = llamaAnalyticsLoaded;
  window["ga-disable-" + LLAMA_GA_ID] = true;
  setLlamaPrivacyChoice(
    "analytics-rejected"
  );

  hideLlamaPrivacyBanner();

  window.dispatchEvent(
    new CustomEvent(
      "llamaPrivacyChanged",
      {
        detail: {
          analytics: false
        }
      }
    )
  );

  // Remove any running Analytics code on withdrawal; the saved rejection
  // prevents the tag from loading after the reload.
  if (wasLoaded) window.location.reload();

}


/* =========================================================
   STARTUP
   ========================================================= */

function initLlamaPrivacy() {

  const choice =
    getLlamaPrivacyChoice();


  if (
    choice ===
    "analytics-allowed"
  ) {

    loadLlamaAnalytics();

    return;

  }


  if (
    choice ===
    "analytics-rejected"
  ) {

    return;

  }


  /*
   * No saved choice yet.
   * Wait until the body exists,
   * then show the banner.
   */
  if (document.body) {

    showLlamaPrivacyBanner();

  } else {

    document.addEventListener(
      "DOMContentLoaded",
      showLlamaPrivacyBanner,
      {
        once: true
      }
    );

  }

}


initLlamaPrivacy();
