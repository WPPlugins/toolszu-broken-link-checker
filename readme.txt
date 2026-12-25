=== Toolszu Broken Link Checker ===
Contributors: toolszu
Tags: broken links, link checker, 404, redirect, seo
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links and missing images, log 404 errors and fix them with one-click redirects. Runs on your own site: no account, no cloud.

== Description ==

Broken links frustrate visitors and waste the work you put into SEO. Toolszu Broken Link Checker finds every link and image in your posts, pages and comments, checks them in the background, and helps you fix the broken ones in one click. It also logs the missing pages people actually visit, so you can send them to the right place.

Everything runs on your own site. There is no account to create, no cloud service and no limit on the number of links. It is completely free: every feature is included, with no paid version.

= Find broken links =
* **Checks links and images** in posts, pages, any public post type and approved comments.
* **Links to your own site** are checked straight away. **Links to other websites** are an opt-in setting, off by default.
* **Background checks**: a few links every 5 minutes, so your site never slows down. While the dashboard is open, the first scan runs faster and works even when WP-Cron is switched off.
* **No false alarms**: a link is marked broken only after it fails twice, at least 30 minutes apart.
* **Clear results**: Broken (404, 410, server errors, unknown domains, redirect loops), Warnings (sites that block automated checks, need a login, time out or have a certificate problem), Redirects and Working.
* **Spots removed pages**: a link to an old article that now redirects to a website's home page is flagged.
* **New and edited posts are checked** as soon as you publish. Trashed and unpublished posts leave the list.

= Fix them in one click =
* **Edit the address** everywhere it is used, in every post and comment at once.
* **Remove the link** and keep the text.
* **Use the final address** for redirected links, one at a time or in bulk.
* **Redirect** a broken link to your own site to a working page.
* **Not broken**: dismiss a false alarm.
* Every change goes through WordPress and keeps a **revision**, so you can undo it.
* Filter by status, links or images, your site or other websites, and search by address or link text. Bulk actions and CSV export included.

= 404 monitor =
* Logs every address on your site that gives a **404 error**, with how often it was visited, the page that linked to it and when.
* **People and bots counted separately**, so scanner noise doesn't hide real problems.
* **Suggests the right page** for each missing address, and fixes it with **one click**.
* "Never log again" for addresses you don't care about.
* **No IP addresses are stored.** Referrers are saved without their query string.

= Redirects =
* **301, 302, 307 and 410 (gone)** redirects, to a page on your site or another website.
* **Wildcards**: `/old-blog/*` → `/blog/*` moves a whole section and keeps the rest of the address.
* Hit counter and last used date for each redirect, turn redirects on or off, notes.
* **Import and export** redirects as CSV.
* Fast: active redirects are stored in one cached list, with no database query per page view.

= More =
* **Weekly or daily email report** with new broken links and the most-visited missing pages. Nothing is sent when there is no news.
* Optional: show broken links to visitors **with "nofollow"**, **struck through**, or **as plain text** until you fix them. Your posts are not changed.
* **Dashboard widget** and a count of broken links in the admin menu.
* Skip addresses you don't want checked, with wildcards.
* Works on single sites and on each site of a multisite network.

== External services ==

By default the plugin only checks links to your own site, so it makes no requests to other websites. If a link to your own site redirects to another website, the check stops there and the other website is not contacted.

Checking links to other websites is optional and off by default. You can turn it on in **Link Checker > Settings > Check > Links to other websites**. When it is on, your server sends a request (HEAD, or GET if needed) to the address of each link to another website found in your published content, and repeats it at the interval you choose. Each of those websites receives your server's IP address, the linked address and a user agent of "ToolszuLinkChecker" with a link to this plugin's page. Nothing else about your site or its visitors is sent. You can turn it off again at any time in the same place. Each website's own terms and privacy policy apply to these requests.

The plugin does not connect to Toolszu or to any other service, and Toolszu receives no data.

== Installation ==

1. In WordPress go to **Plugins > Add New**, search for "Toolszu Broken Link Checker", then click **Install Now** and **Activate**.
2. The first scan starts by itself. Open **Link Checker** in the admin menu to follow it.
3. Fix broken links from the **Links** tab, and missing pages from the **404 Monitor** tab.
4. Optional: in **Link Checker > Settings**, turn on checking of links to other websites (off by default, see External services) and the email report.

== Frequently Asked Questions ==

= Will it slow down my site? =
No. Links are checked in the background, a few at a time every 5 minutes, and never while a visitor loads a page. The 404 monitor writes one small row only when a page is missing, and redirects are matched from a cached list.

= Why are links to other websites not checked? =
Checking them means your server contacts each of those websites, so it is off until you choose it. Turn on **Links to other websites** in **Link Checker > Settings**, and your content is scanned again with those links included. See External services for what is sent.

= How long does the first scan take? =
Most sites are done in a few minutes. Large sites with thousands of posts can take a few hours, because links are checked politely, a few per website at a time. The progress is shown on the Links page.

= Why is a link a "Warning" and not "Broken"? =
Some websites (for example LinkedIn, Amazon and many shops) block automated checks or ask for a login. The link usually works in a browser. Open it to be sure, then click "Not broken", or add the website to **Skip these links** in the settings.

= Does "Remove link" delete my text? =
No. Only the link is removed; the words stay. The post is saved with a revision, so you can undo it.

= Why didn't "Edit address" change a link? =
Links added by a block's settings, a shortcode, a widget or your theme are not written in the post content, so they can't be edited from here. Open the post or the widget to change them.

= Does it check links in menus and widgets? =
Not yet. Posts, pages, other public post types and approved comments are checked.

= Does WP-Cron need to work? =
WP-Cron runs the background checks. If it is switched off on your site, keep the Links page open during the first scan (it then checks by itself), or click **Check now**.

= Is the 404 log GDPR friendly? =
IP addresses are never stored. The log keeps the missing address, the page that linked to it without its query string, the time, and whether it was a person or a bot. It is deleted automatically after the time you choose. Suggested text for your privacy policy is added to **Settings > Privacy**.

= What happens when I delete the plugin? =
Deactivating keeps your results, 404 log and redirects (redirects stop working while the plugin is inactive). Deleting the plugin removes its tables and settings.

== Screenshots ==

1. Links: broken links with one-click fixes, live scan progress and summary.
2. Edit a link's address everywhere it is used.
3. 404 Monitor: missing pages with suggested fixes.
4. Redirects with wildcards, 410 and CSV import and export.
5. Settings: what to check, display of broken links, 404 monitor and email report.
6. Weekly email report and dashboard widget.

== Changelog ==

= 1.0.0 =
* First release.
