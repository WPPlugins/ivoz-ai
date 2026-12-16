=== iVoz AI ===
Contributors: ivozai
Tags: voice, ai, assistant, widget, webrtc
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A browser voice-AI widget for your site, powered by an iVoz agent. No phone calls, no API keys in page source.

== Description ==

Adds a "Talk to AI" widget to selected pages. A visitor clicks it, grants microphone
access, and speaks with your iVoz voice agent directly in the browser. The agent answers
from its knowledge base, can qualify the visitor, capture contact details and book
appointments — the same as an iVoz phone agent, without any telephony.

How it works:

* The plugin authenticates to iVoz **server-side** (your account email/password -> a
  short-lived access token, refreshed automatically). This never reaches the browser.
* On each session the plugin's own endpoint (`/wp-json/ivoz/v1/session`) asks iVoz for a
  **2-minute, origin-locked token** and hands only that to the browser.
* The browser streams microphone audio to the iVoz realtime gateway over a WebSocket and
  plays the agent's replies back.

== External services ==

This plugin is the WordPress front end for **iVoz** (https://ivoz.ai), a third-party
SaaS voice-AI service. The plugin's features do not work without an iVoz account, and
using it means the following data is sent to iVoz:

* **Account credentials.** The iVoz email/password you enter on the Connect tab are sent
  server-side (from your web server to the iVoz API) when you click "Connect / Refresh" or
  "Create account", and stored in your WordPress database so the plugin can keep its access
  token refreshed. Credentials are never sent to a visitor's browser.
* **Knowledge base content.** When you run the Create Agent wizard, the content you choose
  to include — text of the WordPress pages you select, FAQs you type, and an uploaded PDF —
  is sent to iVoz to build the agent's knowledge base.
* **Visitor conversations.** When a site visitor starts a voice or chat session, their
  browser opens a direct, secure WebSocket connection to iVoz's realtime gateway. Microphone
  audio (voice mode) or typed messages (chat mode) stream to iVoz, and the agent's spoken or
  text reply streams back — directly between the visitor's browser and iVoz, not through this
  WordPress site.
* **Site domain.** This site's domain is registered with your iVoz agent (an "allowed
  origins" list) so iVoz can confirm a session request comes from an authorized site.

iVoz Privacy Policy: https://ivoz.ai/privacy-policy/

If you use the Billing tab to purchase a paid plan, payment is processed by **Razorpay**
(https://razorpay.com) through a Checkout modal on this site. Card details are entered
directly into Razorpay's own interface and are never seen by this plugin or by iVoz.

Razorpay Terms of Service: https://razorpay.com/terms/
Razorpay Privacy Policy: https://razorpay.com/privacy/

== Installation ==

1. Copy the `ivoz-ai` folder to `wp-content/plugins/` (or upload the zip).
2. Activate it.
3. Go to **Settings -> iVoz AI -> Connect**: enter your **iVoz API URL** and account
   **email / password**, click **Connect / Refresh**.
4. Either use the **Create Agent** tab to build a new agent, or go to **Widget** and pick an
   existing one from the list.
5. On the **Widget** tab set the button text, position and which pages show the widget, then
   **Save** — this also registers this site's domain with the agent so the browser token can
   be issued.

You can also create an agent without leaving WordPress. **Settings -> iVoz AI**
has three tabs — **Connect**, **Create Agent**, **Widget**. The Create Agent tab runs a
wizard (template, business details, knowledge from your pages + FAQs + optional PDF,
objectives, voice) that builds and publishes the agent in your iVoz account, then lets you
preview it in the browser.

Optional: the wizard writes the knowledge base as a PDF using a small built-in writer. For
nicer output, download FPDF (fpdf.org) and place its single `fpdf.php` at
`wp-content/plugins/ivoz-ai/includes/lib/fpdf.php` — the plugin uses it
automatically when present.

== Frequently Asked Questions ==

= Do I need an iVoz account? =

Yes, but you don't need to leave WordPress to get one. After installing and activating the
plugin, go to iVoz AI → Connect in your WordPress admin and sign up or sign in right there.
Your site is connected automatically once you're signed in.

= Is there a free plan? =

Yes, iVoz offers a Free plan alongside paid tiers; see the Billing tab after connecting an
account for current limits and pricing.

= Where is my account password stored? =

In your WordPress database, because iVoz authentication is email/password only. Use a
dedicated iVoz account for each site where possible. The password is only ever sent
server-side to iVoz — it is never exposed to the browser or to site visitors.

= What happens if the microphone is blocked or the voice service is unreachable? =

The widget falls back to your configured fallback call-to-action and does not affect the
rest of the page.

= Where do I get support? =

Email connect@ivoz.ai, or use the Support forum on this plugin's WordPress.org listing.

== Changelog ==

Full, detailed release notes are in changelog.txt, included with the plugin.

= 1.0.6 =
* Security: request input is sanitized field by field as it is read; payment ids are validated.
* The widget's per-visitor rate limit now counts hits atomically.

= 1.0.5 =
* Billing tab: plans are clearly labelled as card autopay subscriptions.

= 1.0.4 =
* Billing tab: card autopay. Upgrades start right away with a credit for unused time;
  downgrades and cancel take effect when the current period ends.

= 1.0.3 =
* Create Agent tab: remove the agent saved for this site's widget, and pick any agent
  from "Your agents" with "Use for widget".

= 1.0.2 =
* Plans bought from this plugin now cover this site only, and agents created here belong
  to this site: the agent lists only show agents created from this site (not ones made in
  the iVoz dashboard or the Shopify app).

= 1.0.0 =
* Initial release.
* Settings page with Connect, Create Agent, Widget and Billing tabs.
* Create Agent wizard: builds a full voice/chat AI agent from a template, your business
  details, and a knowledge base assembled from your WordPress pages, FAQs and an uploaded
  PDF — with language, accent, tone and voice selection (live preview) and "Qualify",
  "Book appointment" and "Transfer to a live agent" objectives.
* "Talk to AI" front-end widget: voice (microphone) and/or text chat, an agent picker,
  configurable position/button text/fallback, and a recording/consent notice shown before
  every session.
* Multi-site support: one agent can be used by several WordPress sites, each registering its
  own domain; a "Remove website" action detaches a site from every agent in one step.
* Billing tab with Free/Starter/Growth/Pro plans, usage tracking (voice minutes and text-chat
  conversations), and one-time Razorpay checkout per billing period.
* Security: origin-locked short-lived session tokens, nonce-protected admin actions,
  and caching scoped per connected account.
