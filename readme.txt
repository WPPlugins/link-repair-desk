=== Link Repair Desk ===
Contributors: quiethousestudio
Tags: broken links, link checker, link repair, maintenance, wayback
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Broken links, handled as repair work: per-post tickets, guided fixes with Wayback candidates, verified closes, and a before/after repair report for your client.

== Description ==

Most link checkers hand you a long list and leave the work to you. Link Repair Desk treats every broken link as a job to finish:

* **Repair tickets, one per post.** Broken links are grouped into a ticket for the post that contains them, with the anchor text and the HTTP status that was found.
* **Guided fixes.** For dead external pages, the plugin looks up the closest Wayback Machine snapshot and offers it as a one-click replacement candidate. You can also paste any replacement URL yourself.
* **Nothing changes without your confirmation.** A replacement is applied only when you press the button, and the original URL is kept in the repair record.
* **Verified closes.** After a replacement is applied, the new target is re-checked immediately. A ticket reaches "Fixed & verified" only when every repair in it has passed the re-check — never just because a button was pressed.
* **A repair-proof report.** Export a CSV or printable report with before/after URLs, dates, and verification results — the document a maintenance freelancer can hand to a client to show what was broken and what was fixed.

Scanning runs in small background batches via WP-Cron, so admin pages never block on link checks.

**Privacy:** Link Repair Desk has no tracking and no account. The only outbound requests are the link checks themselves (HEAD/GET requests to the URLs in your own content) and, for broken external links, a lookup to the Internet Archive's public availability API (archive.org) to find a snapshot candidate. See the External services section below for full details.

== External services ==

This plugin connects to the Internet Archive's Wayback Machine availability API to check whether an archived snapshot exists for a broken external link, so that the snapshot can be offered as a replacement candidate on the repair ticket.

What is sent, and when: when a link check runs (in a background scan batch or a manual batch) and an external link is found broken — an HTTP status of 400 or higher, or a connection error — the plugin sends that link's URL to the availability API at archive.org (https://archive.org/wayback/available). The request's User-Agent header identifies the plugin and includes this site's home URL, in the form "Link Repair Desk/<version>; <home URL>". Nothing else is sent: no user data, no post content, no visitor information — only the URL of the link being checked. Links that check out fine trigger no lookup, and internal links (links to this site itself) are never sent to the API.

This service is provided by the Internet Archive (archive.org). Its terms of use are at https://archive.org/about/terms.php and its privacy policy is published as part of that same document ("Internet Archive's Terms of Use, Privacy Policy, and Copyright Policy").

In addition, the plugin's core function — checking a link — sends an ordinary HTTP HEAD request (falling back to a small ranged GET request when a server refuses HEAD) from your server to the server that hosts each linked URL, so the link's status can be recorded. That request carries the same User-Agent described above. It is a normal web request for the linked URL itself; nothing about your site's visitors or your content beyond the linked URL is included.

== Installation ==

1. Upload the `link-repair-desk` folder to `/wp-content/plugins/`, or install the zip via Plugins > Add New > Upload.
2. Activate the plugin.
3. Go to **Link Repair > Repair Tickets** and press **Start full scan**.

== Frequently Asked Questions ==

= Does it fix links automatically? =

No. It proposes candidates (including Wayback Machine snapshots) and applies a replacement only after you confirm it. Every applied fix is re-checked, and the before/after record is kept for the report.

= Does it send my data anywhere? =

No tracking, no analytics, no account, and no "phoning home". The only outbound requests are the link checks themselves (requests to the URLs in your own content) and, for broken external links, a lookup to the Internet Archive's public availability API (archive.org) to find a snapshot candidate. The External services section above documents exactly what is sent, when, and links to the Internet Archive's terms of use and privacy policy.

= What counts as broken? =

An HTTP status of 400 or higher, or a connection error (for example a domain that no longer resolves). The exact status code or error class is recorded on the ticket.

= Does it work on internal links? =

Yes. Links to your own site are checked the same way, so moved or deleted pages show up as tickets too.

= Will it slow my site down? =

Checks run in small WP-Cron batches (configurable in Settings). Nothing is checked while a visitor loads a page.

== Screenshots ==

1. Repair tickets: every post with broken links becomes a job with a state — here an open ticket next to one already fixed & verified, with before/after URLs on the repaired rows.
2. A ticket in detail: each broken link shows how it was found (404, connection error), a Wayback Machine snapshot candidate where one exists, and a replacement field. Nothing is applied until you press "Replace & verify".
3. The repair-proof report: every broken link and every repair, with before/after URLs, fix and verification timestamps, and CSV / printable export for your client.

== Changelog ==

= 1.0.1 =
* Renamed the plugin's internal prefix to linkrede throughout (constants, classes, options, database tables, cron hooks and action names) to meet the plugin directory's prefix guideline.
* Added an External services section documenting the Internet Archive Wayback Machine availability API.

= 1.0.0 =
* Initial release: background link scanning, per-post repair tickets, Wayback Machine replacement candidates, replace & verify flow, CSV and printable repair-proof report.
