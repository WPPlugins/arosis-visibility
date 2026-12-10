=== Arosis Visibility ===
Contributors: arosis
Tags: ai search, local business, schema, llms.txt, structured data
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

arosis — AI visibility software for local businesses

== Description ==

Arosis Visibility is the official companion plugin for [arosis](https://arosis.ai), AI visibility software for local businesses. It syncs your business's structured data (JSON-LD), FAQ and business details (name, address, phone, hours, services) from your arosis account to your WordPress site. It is not a generic llms.txt generator: everything it publishes comes from the business record you manage in arosis, and it does nothing without a connected arosis account.

Setup guide: https://arosis.ai/setup-guide/wordpress

arosis checks whether six AI engines name your business: ChatGPT, Google AI Overviews, Google AI Mode, Perplexity, Claude and Grok. The plugin itself is free, but it requires an arosis account on a paid plan. Every plan starts with a 7-day trial, card required. The AI visibility audit at arosis.ai stays free.

arosis (arosis.ai) is not affiliated with Ariso (ariso.ai) or with food or fintech companies named Arosis.

Once connected, it keeps the business details on your site accurate and machine-readable, and stays in sync with your arosis account automatically.

Features:

* One-click "Connect to arosis" — no key to copy
* Adds your business details as structured data (JSON-LD), which helps search engines understand them
* Serves a plain summary of your business at /llms.txt that some AI tools can read
* Allows AI crawlers in your robots.txt, including ones that may use your site for AI training (GPTBot, Google-Extended). Deactivating the plugin removes these rules
* Optional FAQ and quick-facts blocks via shortcodes
* Automatic daily sync, plus an on-demand "Sync Now"
* Keeps working from your last synced details if arosis is briefly unreachable
* Stops publishing your business details if your arosis plan ends, and tells you why
* Works with Yoast SEO, Rank Math and All in One SEO: your business details are added to their structured data, so the page has one set

== External services ==

This plugin connects to the arosis service (https://arosis.ai). It is required for the plugin to work: the business details the plugin publishes come from your arosis account.

Activating the plugin sends nothing and schedules nothing. Nothing is sent until a site administrator clicks "Connect to arosis", clicks "Start syncing with arosis" (copies downloaded from the arosis dashboard), or saves an arosis API key. The daily sync is scheduled only at that point. After that:

* When you connect: your site's home URL is sent to arosis so the connection can be tied to this site only.
* Once a day, when you click "Sync Now", and when arosis asks the site to refresh: the plugin requests your published business details, any approved content drafts and any pending Google site-verification tag from arosis, and reports back whether each sync succeeded (a status and, on failure, the error message). Requests carry this site's connection token.
* arosis may call this site's REST endpoint /wp-json/arosis/v1/sync to trigger that same refresh. The request is refused unless it carries this site's credential.

No visitor data, analytics or personal data about your site's visitors is sent.

arosis terms of service: https://arosis.ai/terms
arosis privacy policy: https://arosis.ai/privacy

== Installation ==

1. In WordPress, go to Plugins → Add New, search for "Arosis Visibility", then Install and Activate.
2. Go to Settings → Arosis Visibility and click "Connect to arosis".
3. Sign in to arosis (or create an account) and confirm the connection. You'll come straight back to WordPress, connected.

That's it — the first sync starts immediately. Optionally add the [arosis_faq] block to any page where you'd like your FAQs shown.

Prefer not to do it yourself? From your arosis dashboard you can email setup instructions to your web developer.

== Frequently Asked Questions ==

= Do I need an arosis account? =

Yes, on a paid plan. The plugin publishes the business details you manage in arosis. Every plan starts with a 7-day trial, card required. The AI visibility audit at https://arosis.ai is free and needs no plan.

= What happens if my arosis account ends? =

The plugin stops publishing your business details (structured data, the business section of llms.txt and FAQ blocks) and shows a notice in your WordPress admin. Pages it already created stay on your site. Accounts that end are kept for 90 days, then deleted.

= How do I disconnect? =

Click "Disconnect" in Settings → Arosis Visibility. To also stop arosis accepting this site, disconnect it on the Website page of your arosis dashboard. Deleting the plugin removes all of its stored settings.

= What happens if arosis is briefly unavailable? =

The plugin keeps serving the last details it successfully synced.

= I already use another SEO plugin. Will this conflict? =

No. With Yoast SEO, Rank Math or All in One SEO active, your business details, services and FAQ are added to that plugin's own structured data, so each page has one set of business details and at most one FAQ. With Schema Pro, which has no shared graph to add to, the plugin pauses its schema and says so in Settings → Arosis Visibility and in your arosis dashboard. You can also turn schema output off yourself in Settings → Arosis Visibility.

== Screenshots ==

1. The settings page, connected.
2. The "Connect to arosis" confirmation.

== Changelog ==

= 1.1.10 =
* Security: a Google site-verification tag from arosis is added to your site only after a site administrator approves it in wp-admin. A tag already on your site stays as it is.
* Security: the plugin never follows a redirect when it talks to arosis, so your site's arosis key is only ever sent to arosis.ai.
* Security: answers from arosis larger than 1 MB are refused, and only the business-detail fields the plugin uses are stored.
* At most 20 approved drafts are saved as WordPress draft pages per sync; any others follow on the next sync.

= 1.1.9 =
* New: with Yoast SEO, Rank Math or All in One SEO active, your Knowledge Base business details, services and FAQ are merged into that plugin's structured data instead of being left out. One graph per page, one business entry (the SEO plugin's, filled in from your Knowledge Base), and no second FAQ where the SEO plugin already prints one.
* New: pages created from approved arosis drafts join the same graph.
* Schema Pro: structured data stays paused (Schema Pro has no shared graph to add to), and the settings page says so.
* The plugin tells arosis which mode it is in, so your dashboard shows exactly what is on your site.
* No SEO plugin: output is unchanged.

= 1.1.8 =
* Security: business details are printed as plain text in the structured data block, and the block is encoded so no value can end the script tag. Older cached copies are cleaned on output too.
* Security: the site-verification tag is only ever a Google site-verification tag with a Google-shaped token.
* Security: the "reactivate" link in the no-plan notice only ever points to arosis.ai.
* Security: a non-https API address baked into the plugin is ignored in favour of the default.
* New: if arosis pauses updates, the plugin keeps your current output and changes nothing until updates resume.
* New: a dismissible notice for administrators when the site's PHP version may be affected by the PHP2Shell security issue.
* /llms.txt is served with X-Content-Type-Options: nosniff.

= 1.1.7 =
* Fix: the status header now tells "no active plan" apart from "plan active, Knowledge Base not published yet" ("Connected — publish your Knowledge Base in arosis to go live"). A no-plan notice left over from before a plan started no longer sticks.

= 1.1.6 =
* New: pages created from approved arosis drafts carry their own structured data — FAQPage for the questions shown on the page and Service for the services it covers. It never repeats your business details; it points to the business block the plugin already prints. Output only on published pages, and dropped when the page also shows the arosis FAQ block (one FAQPage per page).
* New: those pages get their meta description, unless another SEO plugin manages it.

= 1.1.5 =
* Fixed: pages created from approved arosis drafts now show formatted headings, lists and bold text instead of raw "##" and "**" markdown. The HTML comes from arosis and is sanitized with wp_kses_post().
* Changed: the plugin now tells arosis whether each page is still a draft or published. arosis shows "Draft on your site" until you publish the page in WordPress, and only asks search engines to index it after it is live.

= 1.1.4 =
* Improved: the business address in your structured data is now split into street, city, region, postal code and country (schema.org PostalAddress) when your arosis Knowledge Base has them.

= 1.1.3 =
* Changed: activating the plugin no longer contacts arosis or schedules a sync. Syncing starts only after you click "Connect to arosis" (or "Start syncing with arosis" on a copy downloaded from your dashboard); the daily sync is scheduled then. Sites that were already connected keep syncing after the update (WordPress.org review).
* New: a clear admin notice instead of an error when PHP or WordPress is older than the plugin supports.

= 1.1.2 =
* Changed: all plugin classes, AJAX actions, nonces and admin script/style handles now use the unique AROSVI_/arosvi_ prefix (WordPress.org review). Saved settings are unaffected.
* Changed: Plugin URI is now https://arosis.ai/setup-guide/wordpress.

= 1.1.1 =
* Changed: when your arosis account has no active plan, the plugin removes its structured data, llms.txt business section, FAQ blocks and Google verification tag instead of serving an old copy, and shows a notice in WordPress admin.
* Fixed: a business without an address is described as an Organization rather than a LocalBusiness.
* Fixed: service prices are only included when they are a single amount with a currency (for example $150); text such as "from $99" is left out instead of producing invalid structured data.

= 1.1.0 =
* New: "Connect to arosis" — link your site by signing in, no API key to copy. Connections are per-site and can be revoked from the arosis dashboard.
* New: Disconnect button.
* Removed: the "API URL (advanced)" setting. Developers can still define AROSIS_API_BASE_URL in wp-config.php.
* Deleting the plugin now removes all of its stored settings.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.1.10 =
Security hardening: new Search Console verification tags need an administrator's approval, and the plugin no longer follows redirects. Recommended for all sites.

= 1.1.9 =
Your business details now reach your site's structured data when Yoast SEO, Rank Math or All in One SEO is active.

= 1.1.8 =
Security hardening. Recommended for all sites.

= 1.1.7 =
Clearer connection status when your Knowledge Base isn't published yet.

= 1.1.6 =
New pages from arosis get FAQ and service structured data and a meta description.

= 1.1.5 =
Draft pages are formatted correctly.

= 1.1.4 =
More complete address in your structured data.

= 1.1.3 =
Nothing is sent to arosis until you connect. Already-connected sites keep working.

= 1.1.2 =
Internal renaming for WordPress.org guidelines. No settings change.

= 1.1.1 =
Cleaner structured data (Organization when there is no address, valid prices only). Stops publishing when your arosis plan ends.

= 1.1.0 =
Adds one-click "Connect to arosis". Existing connections keep working unchanged.
