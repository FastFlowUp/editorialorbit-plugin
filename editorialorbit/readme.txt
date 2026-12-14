=== EditorialOrbit ===
Contributors: rhythmshahriar
Tags: editorial calendar, workflow, approval, content planning, editorial
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Plan, write, approve and publish your editorial work in one calm place inside WordPress.

== Description ==

EditorialOrbit brings your editorial team's work into WordPress: plan, brief, write, review, approve, schedule and publish, with a full history of who did what.

* **Plan**: every task on a calendar, a board or a list, with owners, due dates, labels and saved views.
* **Approval before publishing**: nothing goes live until it is approved; an administrator can skip approval with a recorded reason.
* **Approvals your way**: any number of steps, several reviewers per step, rules, due dates and reminders.
* **Briefs, comments and notifications**: the brief beside the draft, talk on the task, alerts in WordPress and by email.
* **Campaigns and templates**: campaigns and sub-campaigns with a brief, health and a timeline; start new work from templates.
* **Custom fields** on tasks and campaigns.
* **History**: every change, approval and publish in the Activity log; Site Health flags posts published without approval.
* **Publish to your other sites**: connect other WordPress sites running EditorialOrbit and send posts to them, with "Changed on the site" when someone edits them there.
* **Feeds**: a JSON Feed at `/feed/json` plus custom RSS, Atom and JSON feeds for newsletters, partners and apps.

Everything above runs on your site and is free. Optional paid plans from editorialorbit.com add services that run on our servers (managed AI, notification delivery, monitoring, reports, backups, sign-in without your own app). Nothing contacts editorialorbit.com unless an administrator connects the site, and every feature keeps working without it.

EditorialOrbit is made by Rhythm Shahriar · me@rhy.io · [rhy.io](https://rhy.io).

== Installation ==

1. In wp-admin, go to Plugins › Add New, search for "EditorialOrbit" and click Install, then Activate. Or upload the `editorialorbit` folder to `/wp-content/plugins/` and activate it.
2. Open EditorialOrbit › Home. A short setup guides you through the first steps.

== Frequently Asked Questions ==

= Does EditorialOrbit send my data anywhere? =

Not unless you choose to. EditorialOrbit keeps everything in your WordPress database and makes no requests to editorialorbit.com until an administrator connects the site to EditorialOrbit Cloud (Settings › EditorialOrbit Cloud), which is optional. It also talks to places you choose: an image you add "From a link" is downloaded from the address you typed, and sites you connect to each other exchange posts directly. See "External services" below.

= I used EditorialOrbit Pro or EditorialOrbit Connector. What now? =

EditorialOrbit now includes everything they did. When you update, EditorialOrbit turns them off and keeps all your data; you can then delete them. A site that ran only the Connector becomes a connected site.

= What happens to my posts if I delete the plugin? =

By default nothing is removed: your posts, tasks and settings stay in the database in case you install EditorialOrbit again. If you turn on "Delete all EditorialOrbit data when the plugin is deleted" in EditorialOrbit › Settings › General (or set `EORB_DELETE_DATA_ON_UNINSTALL` to `true` in `wp-config.php`), deleting the plugin removes its tables, settings, capabilities, the Approver role and its background jobs. Your posts always stay, with their content: posts in an EditorialOrbit status (such as In review) become drafts. On a multisite network each site follows its own setting.

= What do the feeds share? =

Only published posts that have no password: title, link, content or excerpt, featured image with its alt text, dates, author name, categories and tags, plus the labels and custom fields you mark "Include in feeds". Briefs, comments, approvals and drafts are never in a feed. Feeds make no outgoing requests: readers fetch them from your site. A private feed needs its key, which you can replace at any time on Settings › Sites & feeds.

= Can I stop every outgoing request from EditorialOrbit? =

Yes. Add `define( 'EORB_DISABLE_EXTERNAL_REQUESTS', true );` to `wp-config.php`, for example on a staging site.

== External services ==

EditorialOrbit loads no scripts, styles or fonts from other servers. Each item below happens only when someone uses that feature or an administrator sets it up; it connects to nothing else:

* **Images "From a link"**: your site downloads the one image from the address you entered. Nothing else is sent.
* **Your connected sites**: once an administrator connects another WordPress site (Settings › Sites & feeds, or Main site on the other site), the two sites exchange signed requests directly, at the addresses you entered: the connection code exchange; posts (title, content, excerpt, featured image address, categories, tags, author, SEO fields, schedule); preview copies; health checks (WordPress, PHP and EditorialOrbit versions, time zone, language), categories, tags and author names (author emails only if the connected site allows it); and notices of edits made on the connected site. Disconnecting stops it. Both sites are yours, so their own privacy policies apply.
* **AI agents you connect** (Agent access, off by default): assistants such as Claude or ChatGPT call your site; EditorialOrbit never calls them. When an agent signing in with OAuth names itself with an https address (a client ID metadata document), your site reads that small JSON file (app name, return addresses) at most once an hour; nothing about your site is sent.
* **Avatars**: shown with WordPress's own get_avatar(), which may use Gravatar per Settings › Discussion.
* **AI with your own key** (api.anthropic.com, api.openai.com): only after an administrator turns on the AI module and saves an Anthropic or OpenAI key in Settings › AI (or sets `EORB_ANTHROPIC_KEY` / `EORB_OPENAI_KEY`); with WordPress's own AI (WordPress 7.0 and later) chosen instead, the same text goes through WordPress to the provider WordPress is set up with. When a person uses an AI feature, your site sends that provider only what the feature needs (the selected text, or the post's title, headings and text; an image only for image descriptions; 512-pixel copies of matching Library images for featured image ideas only when "Send image thumbnails" is on), the brand voice profile, your key and, in the user agent, your site's address. Settings › AI reads the provider's model list and runs a one-line test when you click Test. Nothing is sent from the browser, and no prompt or answer is stored. Anthropic terms: https://www.anthropic.com/legal/commercial-terms · Privacy: https://www.anthropic.com/legal/privacy. OpenAI terms: https://openai.com/policies/terms-of-use · Privacy: https://openai.com/policies/privacy-policy
* **Analytics with your own Google account** (accounts.google.com, oauth2.googleapis.com, analyticsadmin.googleapis.com, analyticsdata.googleapis.com, www.googleapis.com/webmasters): only after an administrator turns on Analytics and connects your own Google Cloud OAuth client in Settings › Analytics connection. The access is stored encrypted; once a day your site asks your Google Analytics 4 property and Search Console site for per-page totals (views, users, engagement time, key events, search clicks, impressions, click-through rate, position), sending only the property, site and date range. Disconnecting revokes the access. Terms: https://policies.google.com/terms · Privacy: https://policies.google.com/privacy
* **Storage & CDN with your own storage** (Amazon S3, Cloudflare R2, Wasabi, Backblaze B2, DigitalOcean Spaces or another S3-compatible service you name): only after an administrator saves the service and its keys in Settings › Storage & CDN. Test checks the connection (a small test file, and your CDN address if you set one). Once "Move new uploads to storage" is on, every new upload (all its sizes and image versions) is sent there, and the media you move in bulk; a file deleted or replaced here is deleted there, and files are downloaded back for Copy back and image edits. When the Analytics JSON archive is on, its files go to the same bucket. The files are then served from there or your CDN address. Requests are signed with your keys and use the user agent EditorialOrbit. Their own terms and privacy policies apply.
* **Rolling back an update** (downloads.wordpress.org): only when an administrator uses Roll back (EditorialOrbit Cloud's managed updates). Your site downloads the previous EditorialOrbit version from wordpress.org, as WordPress does for any update; nothing about your site is sent.
* **Continue with Google** (accounts.google.com, oauth2.googleapis.com, www.googleapis.com): only after an administrator switches it on in Settings › Sign-in with your own Google Cloud OAuth client. The person's browser goes to Google; your site reads Google's public sign-in settings and keys, and sends the one-time code with your client ID and secret to get their Google account ID, name and email. Check set-up reads the public settings only. Terms: https://policies.google.com/terms · Privacy: https://policies.google.com/privacy
* **Continue with Microsoft** (login.microsoftonline.com): only after an administrator switches it on; the same steps as Google, with your own Microsoft Entra app registration, returning the Microsoft account ID, organisation ID, name and email. Terms: https://www.microsoft.com/servicesagreement · Privacy: https://privacy.microsoft.com/privacystatement

**EditorialOrbit Cloud (api.editorialorbit.com)** is an optional paid service by the plugin's author. Nothing is sent until an administrator pastes a cloud code on Settings › EditorialOrbit Cloud and clicks Connect this site; Disconnect stops everything. Every request is signed with this site's own key over HTTPS. Plugin updates still come from wordpress.org; the cloud never sends code. Terms: https://editorialorbit.com/legal/terms · Privacy: https://editorialorbit.com/legal/privacy. Endpoints, what is sent, and when:

* `GET /v1/health`: nothing (reads the cloud's public key). On Connect this site.
* `POST /v1/sites/connect`: the cloud code, your site's address and name, a random site ID, its environment (production, staging, development or local), WordPress and EditorialOrbit versions, language and public key (plus a signature by the current key when reconnecting). On Connect this site; the cloud then calls `/wp-json/editorialorbit/v1/cloud/challenge` once and your site answers with its site ID and key ID, signed.
* `GET /v1/site`, `PUT /v1/site/services`: the request and your on/off choices. When Settings › EditorialOrbit Cloud opens (at most once a minute) and when you switch a service.
* `POST /v1/site/verify-url`: the request; the cloud then calls the challenge address as above. Only until your address is confirmed, at most hourly.
* `POST /v1/sites/disconnect`: the request. On Disconnect.
* `GET /v1/announcements`: your plugin version. Twice a day while connected.
* `POST` and `GET /v1/relay/publications`: the post published to a connected site (title, content, excerpt, categories, tags, author name and email if shared, image addresses, SEO fields), signed for that site, and which site. Only while Publishing relay is on; kept at most 7 days. A connected site in collect mode calls `GET /v1/relay/inbox` and `POST /v1/relay/inbox/ack` every minute with only the request and its answer.
* `POST /v1/notifications`: each notification email's recipient, subject and text, the site's name, reply-to address, task link, one-click unsubscribe link and a random recipient reference; a short version for your Slack or Teams channels. The cloud sends the email through Amazon SES (Amazon Web Services; privacy: https://aws.amazon.com/privacy/). Only while Notifications is on; otherwise WordPress sends the email.
* `GET /v1/notifications/vapid-key`, `POST` and `DELETE /v1/notifications/push-subscriptions`: the browser's push address and keys and a random user reference (never name or email). When a user turns browser notifications on or off.
* `POST /v1/monitoring/report`, plus the cloud's checks of your home page and `/wp-json/editorialorbit/v1/cloud/health`: whether wp-admin, the REST API and cron work, fatal errors in the last 10 minutes, and the EditorialOrbit version. Every 5 minutes and after an update, on production sites while Monitoring is on.
* `GET /v1/ai/credits`, `POST /v1/ai/run`: the text an AI feature works on and the action's name. Only when using Managed AI; the cloud keeps only credit counts, never the text, and has it processed by OpenAI through its API with storage turned off; OpenAI doesn't train on API data. OpenAI terms: https://openai.com/policies/terms-of-use · Privacy: https://openai.com/policies/privacy-policy
* `GET /v1/reports/rows`: the day, which report (Google Analytics or Search Console and its breakdown) and your host names. Only when Analytics gets reports from the cloud instead of your own Google connection, once a day; the answer is per-page totals, never individual visitors.
* `GET`, `PUT`, `DELETE /v1/reports/google`, `POST /v1/reports/google/connect`: the Google Analytics property and Search Console site you choose and your Settings address to return to. Only when an administrator connects Google for Reports through the cloud; the browser goes to EditorialOrbit Cloud and Google's consent page (Google terms: https://policies.google.com/terms · Privacy: https://policies.google.com/privacy). The cloud keeps the Google access, encrypted, until you disconnect.
* `POST` and `GET /v1/backups`, `GET /v1/backups/download`, `POST /v1/backups/failed`, `POST /v1/backups/restores`: nightly while Backups is on (and on Back up now or Restore), your editorial data (tasks, briefs, versions, comments, campaigns, workflows, templates, labels, custom fields; not posts or media), encrypted on your site with a key that never leaves it, plus row counts; kept 30 days. A restore downloads a backup and reports the rows restored.
* Intake API (off by default; an administrator turns on Tasks from other systems in Settings › EditorialOrbit Cloud): the cloud calls `/wp-json/editorialorbit/v1/cloud/intake`, signed with its key, with a task another system of yours sent to your account (title, content, excerpt, slug, categories, tags, custom field values, featured image address, author email, planned date, your ID for it); your site answers with the task and post IDs, signed. A site in collect mode calls `GET /v1/intake/inbox` and `POST /v1/intake/inbox/ack` every minute instead. The featured image is downloaded by your site from the address given, under the same rules as "From a link". The cloud keeps the task 7 days and the request log 30 days.
* `POST /v1/sign-in/sessions`: the provider, your sign-in page's address and one-time values. Only when someone clicks Continue with Google or Microsoft on a site using the cloud's sign-in instead of its own app; the browser goes to EditorialOrbit Cloud and the provider (Microsoft privacy: https://privacy.microsoft.com/privacystatement). The cloud returns name, email and account ID and keeps only a sign-in count.

== Privacy ==

EditorialOrbit does not track visitors: no front-end scripts, cookies, pixels or analytics. Editorial data about your team (tasks, briefs, comments, decisions, history, notifications) stays in your WordPress database, linked to user accounts.

* **Analytics**: daily per-page totals from your own Google Analytics 4 and Search Console are stored per post on your site (and in your own bucket if the JSON archive is on); never data about individual visitors.
* **AI**: only the content a user picks for an AI feature goes to the provider you set up (Anthropic, OpenAI or WordPress core AI). No prompts or answers are stored; a usage log keeps token counts and cost.
* **Storage & CDN**: media you move is stored in your bucket and served from your CDN.
* **EditorialOrbit Cloud**: stores your site's address, name, environment, versions and public key, and only what each service you switch on needs (see External services). It keeps notification delivery records, relayed posts and intake tasks 7 days, the intake log 30 days, health reports 90 days and encrypted backups 30 days, and never stores AI prompts. Disconnecting deletes the site's key at once.
* **Connected sites**: posts and author names (emails only if allowed) go directly between your sites.
* **Sign-in**: sign-ins and failures (time, method, IP address, browser) go to the Activity log; failed-attempt counters are salted hashes. Google, Microsoft and single sign-on links store the provider's account ID, email (and for SSO name and groups). Two-step keys are encrypted and backup codes hashed.
* **Personal data tools**: WordPress's export and erase tools include a person's comments, notifications, watched and recently viewed tasks, versions they wrote and AI usage. Erasing keeps the history but shows "Deleted user".

== Security ==

Report security problems through https://editorialorbit.com/security/disclosure or security@editorialorbit.com. Please don't post them in the support forum. Every release has an automated security report and a list of components (SBOM) at https://editorialorbit.com/security.

== Credits ==

EditorialOrbit bundles these libraries, each under a license compatible with the GPL version 3:

* yoastseo (GPL-3.0), version 3.7.0: in-editor SEO and readability analysis, run in the browser (in a Web Worker, `build/seo-analysis/`); it sends nothing anywhere. https://github.com/Yoast/wordpress-seo/tree/trunk/packages/yoastseo
* events (MIT) and buffer (MIT): browser versions of two Node.js modules the yoastseo analysis needs. https://github.com/browserify/events https://github.com/feross/buffer
* Action Scheduler (GPL-3.0-or-later): background jobs. https://actionscheduler.org
* Ariakit (MIT): accessible interface primitives. https://ariakit.org
* Lucide (ISC): icons. https://lucide.dev
* dnd kit (MIT): drag and drop. https://dndkit.com
* TanStack Table and TanStack Virtual (MIT): tables and long lists. https://tanstack.com
* d3-scale and d3-shape (ISC): charts. https://d3js.org
* Tiptap and ProseMirror (MIT): the EditorialOrbit editor. https://tiptap.dev https://prosemirror.net
* pdf.js (Apache-2.0): showing PDF campaign briefs. https://mozilla.github.io/pdf.js/
* PHPWord (LGPL-3.0): reading Word campaign briefs, prefixed under EditorialOrbit\Vendor\. https://github.com/PHPOffice/PHPWord
* Opis JSON Schema (Apache-2.0): checking data the plugin receives, prefixed under EditorialOrbit\Vendor\. https://opis.io/json-schema
* svg-sanitize by Daryll Doyle (GPL-2.0-or-later): making uploaded SVG files safe, prefixed under EditorialOrbit\Vendor\. https://github.com/darylldoyle/svg-sanitizer
* PHPOffice Math (MIT): formulas in Word campaign briefs, prefixed under EditorialOrbit\Vendor\. https://github.com/PHPOffice/Math
* OneLogin php-saml (MIT) and xmlseclibs (BSD-3-Clause): single sign-on with SAML, prefixed under EditorialOrbit\Vendor\. https://github.com/SAML-Toolkits/php-saml https://github.com/robrichards/xmlseclibs
* phpseclib (MIT) and constant_time_encoding by Paragon Initiative (MIT): cryptography for sign-in and connected sites, prefixed under EditorialOrbit\Vendor\. https://phpseclib.com https://github.com/paragonie/constant_time_encoding
* EditorialOrbit connector-core (GPL-3.0-or-later): the signed connection between your sites, bundled under EditorialOrbit\Vendor\.

== Source code ==

The JavaScript and CSS in `build/` are compiled. Their human-readable source, with the Orbit UI design system and build instructions, is published for every release at https://github.com/fastflowup/editorialorbit-plugin (tag `v{version}`). Build with `npm ci && npm run build`, then `composer install --no-dev` in the plugin folder.

Optimizely is a trademark of its owner. EditorialOrbit is not affiliated with or endorsed by Optimizely; the name is used only to say which platform the importer reads from.

== Screenshots ==

1. Home: what needs you today, in the WordPress admin's light colours.
2. Plan: every task on a calendar, a board or a list, with filters and saved views.
3. The task page: write with the brief beside the draft, then send it for approval.
4. Approval steps and "Where to publish": who approves, then this site, your other sites and your feeds.

== Changelog ==

= 1.0.0 =
* First public release on wordpress.org.
* Custom field values of tasks are now WordPress custom fields on their posts. Existing values move in the background after the update, site by site (on a network, for every site); Settings › Fields & labels and Site Health show the progress.
* New: redirects when a published address changes, with CSV import and export (large files import in the background), related posts and a "Updated" date for meaningful updates, bulk edit and posts import and export, theme shortcodes, galleries, pull quotes, videos and other blocks in the Write tab.
* Editing a styled paragraph or heading in the Write tab keeps its alignment, colours, font size, classes and anchor.
* Back up your site before you update. This version moves custom field values to post meta; if you go back to an older version, tasks show those custom fields as empty until you update again (the values are kept on the posts). Restore your backup to roll back fully.

== Upgrade Notice ==

= 1.0.0 =
Back up your site first. Custom field values move to post meta; going back to an older version shows them as empty until you update again.
