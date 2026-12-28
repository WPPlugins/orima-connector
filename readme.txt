=== Orima Connector ===
Contributors: maximilianbrauno4
Tags: seo, ai, content, security, a/b testing
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.18.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your WordPress site to Orima, an AI website manager that improves SEO, AI answer visibility, content and security, with your approval.

== Description ==

Orima is an AI website manager for small businesses. Its agent, Ori, looks after the website you already have: it improves pages for Google search and for AI answers (ChatGPT, Claude, Perplexity, Gemini), drafts new posts in your voice, watches security and helps with customer inquiries. You decide how much Ori may do on its own, and nothing important goes live without your approval.

Orima Connector lets your Orima workspace work on this WordPress site safely. It adds permission-checked REST API routes under `orima/v1` to `orima/v6`. Orima uses them with a WordPress application password that you create for a user of your choice, so Orima can only do what that user is allowed to do.

What the connector does:

* **SEO titles and descriptions**: reads and writes them through Yoast SEO or Rank Math when installed, otherwise stores and prints its own.
* **Text edits on pages and posts**: changes one exact field or page builder section at a time (block editor, Elementor, Bricks, Divi 4), and only when the current text still matches what you reviewed. Other page builders are read-only.
* **Drafts and publishing**: creates drafts and publishes or unpublishes posts you approved in Orima.
* **Previews**: stages a change set and shows it on a private preview link before anything goes live.
* **Undo**: every write stores a receipt in its own database table, so Orima can retry safely and undo a change.
* **Security check**: compares WordPress core files with the official checksums from WordPress.org and reports installed plugin and theme versions.
* **Site overview for administrators**: theme, plugins, post types, widgets, caching plugins, the theme and plugin code (code and text files only, never files named like secrets) and the end of the PHP error log with e-mail and IP addresses removed. Orima reads these to find problems; this version of the connector never writes code or files.
* **A/B tests**: shows headline or text variants to visitors who gave statistics consent through the WP Consent API.
* **Search engine verification**: prints the Google and Bing verification tags and serves your IndexNow key.
* **Cookie banner**: optionally shows the cookie banner you configured in Orima.

You need an Orima account to use this plugin. Orima is publicly available: [create an account](https://orima.tech/app/#signup) and try it free for 60 days, without a credit card or automatic renewal. After that, plans start at 99 euros a month excluding VAT; see [pricing](https://orima.tech/pricing/).

== External services ==

This plugin connects your site to Orima, a service run by Maximilian Braun (Orima), Munich, Germany, and in one case to WordPress.org.

**Orima API (data read and written by Orima).** Orima's servers call this site's REST API with the application password you created. Depending on what you ask Orima to do, Orima reads the content, SEO fields and status of posts and pages, the site overview listed above (including theme and plugin code and the error log tail, for administrators only), and writes the changes you approved. Nothing is sent until you connect the site in Orima.

**Orima tag (orima.tech/assets/orima-tag.js).** Only when you save a site tag key in Orima, every page loads this script from orima.tech. It counts page views and A/B test visits for your Orima reports. Visitors in an A/B test are only counted with statistics consent through the WP Consent API.

**Orima cookie banner (orima.tech/assets/orima-consent.js).** Only when you switch on the cookie banner in Orima, every page loads this script from orima.tech to show the banner and store the visitor's choice in their browser.

Orima privacy policy: https://orima.tech/privacy.html
Orima legal notice: https://orima.tech/imprint.html
Orima subprocessors: https://orima.tech/subprocessors.html

**WordPress.org checksums API (api.wordpress.org).** For the security check, the site sends its WordPress version and locale to https://api.wordpress.org/core/checksums/1.0/ to download the official file checksums. File contents and hashes stay on your site. WordPress.org privacy policy: https://wordpress.org/about/privacy/

== Installation ==

1. Install and activate Orima Connector from Plugins > Add New, or use Upload Plugin to install the ZIP.
2. In Users > Profile (for the user Orima should act as), create an application password. An Editor can edit and publish content; an Administrator also lets Orima read the site overview and run the security check.
3. In Orima, connect your WordPress site with the site address, the user name and the application password.

The connector stores no Orima credentials. To disconnect, revoke the application password or deactivate the plugin.

== Frequently Asked Questions ==

= Can Orima change my site without my approval? =

Only as far as you allow in Orima, area by area. Every write checks that the current value still matches what was reviewed, and every change can be undone from its receipt.

= Which SEO plugins are supported? =

Yoast SEO and Rank Math. Without either, the connector stores and prints the SEO title and description itself.

= Which page builders can Orima edit? =

The block editor, Elementor, Bricks and Divi 4, one text section at a time. Pages built with other builders can be read but not edited.

= Does the plugin need InnoDB? =

Recoverable writes, publishing and previews need the posts, postmeta and connector tables on InnoDB, because each change runs in a database transaction. The status route tells Orima when a site can't support them.

= Does the connector delete its data when deactivated? =

No. Operation receipts and staged previews are kept so an interrupted change can be reconciled or undone after an update.

== Changelog ==

= 1.18.1 =
* Support custom plugin, must-use plugin and theme directories when browsing and searching code.
* Isolate preview links by WordPress user and check access to every post in a change session receipt.
* Escape preview and SEO titles and filter HTML returned by the A/B test shortcode.

= 1.18.0 =
* Site overview for Orima's site agent: inventory, entries of any post type, where a text appears across the site, theme and plugin code, code search and the error log tail (administrators only).
* Status and text edits in widgets, Customizer settings and the site title, with operation receipts.
* Known page caches are cleared after every applied change.

= 1.17.0 =
* Previews of Elementor sections.

= 1.16.0 =
* Change sessions: stage edits, preview them on a private link, publish or undo them in one transaction.

= 1.15.0 =
* Bing site verification tag.

= 1.14.0 =
* Cookie banner managed from Orima.

= 1.13.0 =
* Divi 4 module text editing.

= 1.12.0 =
* Image sections and media library listing.

= 1.11.0 =
* Bricks element text editing.

= 1.10.0 =
* Google site verification and IndexNow key.

= 1.9.0 =
* Block editor text editing, one block at a time.

= 1.8.0 =
* Page builder inventory.

= 1.7.0 =
* Security check against WordPress.org checksums.

= 1.6.0 =
* A/B test variants with WP Consent API support.

= 1.5.0 =
* Elementor text editing, one widget setting at a time.

= 1.4.0 =
* Draft creation and publishing.

= 1.2.0 =
* Recoverable Apply and Undo with operation receipts.
