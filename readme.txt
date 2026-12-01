=== KloudStack Observability for Azure ===
Contributors: kloudstack
Tags: application insights, azure, monitoring, observability, telemetry
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress request, exception and browser telemetry to Azure Application Insights. Built for WordPress running on Azure.

== Description ==

KloudStack Observability for Azure connects a WordPress site to Azure Application Insights, so
you can see request performance, errors and browser telemetry in Azure Monitor alongside the
rest of your Azure estate.

The plugin is built specifically for WordPress hosted on Azure. It reads its configuration from
App Service application settings automatically, names telemetry using the Azure site, slot and
region so one Application Insights resource can serve many sites, and produces a telemetry
schema designed to work with Azure Monitor workbooks.

= Features =

* Server-side request telemetry with normalised route names
* Uncaught exception and fatal error telemetry
* Browser telemetry via the official Application Insights JavaScript SDK
* Correlation between browser and server telemetry using W3C trace context
* Automatic Azure environment detection — App Service, Container Apps, AKS and Virtual Machines
* Cloud role naming from the Azure site and deployment slot
* Configurable sampling to control Azure ingestion cost
* Privacy controls: IP anonymisation, query-string redaction, consent gating
* Built-in diagnostics self-test and WordPress Site Health integration

= Designed for Azure =

This plugin assumes Azure hosting. It will run elsewhere if you supply a connection string, but
Azure environment enrichment will be unavailable and support is limited to Azure deployments.

= Performance =

Telemetry is buffered during the request and transmitted only after the response has been
released to the visitor, so Application Insights latency or availability never affects your
site's response time. A circuit breaker suspends transmission if the ingestion endpoint becomes
unreachable.

= Trademarks =

Azure, Microsoft Azure and Application Insights are trademarks of the Microsoft group of
companies. This is an independent plugin and is not affiliated with, endorsed by, or sponsored
by Microsoft.

== External services ==

This plugin sends data to Microsoft Azure Application Insights, a third-party service operated
by Microsoft. It does this so that telemetry collected from your site can be stored, queried and
visualised in Azure Monitor.

**What is sent, and when:** on each non-excluded page request, the plugin transmits the request
route, duration, HTTP response code, and contextual data about the WordPress installation
(WordPress version, PHP version, active theme, plugin count, memory usage, query count) to the
Application Insights ingestion endpoint configured for your Azure resource. Uncaught exceptions
and fatal errors are transmitted with their message, type and stack trace. If browser telemetry
is enabled, the Application Insights JavaScript SDK is loaded in visitors' browsers and sends
page views, AJAX calls and JavaScript errors directly to the same endpoint.

**Nothing is sent until you turn it on.** All telemetry is off by default. On a fresh install the
plugin transmits nothing at all — not server-side request data, and not browser data — until you
enable it on the settings screen. Browser telemetry is a second, separate opt-in: no JavaScript
SDK is loaded and no visitor data is collected in the browser unless you enable that as well.
Server-side telemetry additionally requires an Application Insights connection string; without
one, nothing leaves your site regardless of the settings.

**Visitor data:** client IP addresses are anonymised before transmission by default. Query
strings are redacted against an allowlist by default. Request and response headers, which may
contain cookies and authorization data, are **not** transmitted unless you explicitly enable
that option.

**Cookies are off by default.** When you enable browser telemetry it runs in cookie-less mode,
so the SDK sets no `ai_user` or `ai_session` cookies and, in most jurisdictions, no visitor
consent obligation arises from using it.

The trade-off: without those cookies Application Insights cannot group requests into sessions or
distinguish returning visitors, so reports show page and dependency timings but **not** "users"
or "sessions". If you need that aggregation, turn cookie-less mode off in Settings — but the
cookies then require visitor consent in most jurisdictions, and obtaining it becomes your
responsibility. A `kloudstack_obs_has_consent` filter is provided so a consent management
platform can gate injection.

**Endpoints contacted:** the Application Insights ingestion endpoint from your connection string
(typically `https://<region>.in.applicationinsights.azure.com` or
`https://dc.services.visualstudio.com`), and `https://js.monitor.azure.com` for the JavaScript
SDK unless the bundled local copy is selected in settings.

Microsoft terms of use: https://azure.microsoft.com/support/legal/
Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

No data is sent to KloudStack. The plugin does not phone home.

== Installation ==

1. Install and activate the plugin.
2. If your site runs on Azure App Service, add `APPLICATIONINSIGHTS_CONNECTION_STRING` to your
   application settings. The plugin will detect it automatically.
3. Otherwise, go to Tools > KloudStack Observability and paste your Application Insights
   connection string.
4. Run the built-in self-test to confirm telemetry is reaching Azure.

== Frequently Asked Questions ==

= Do I need an Azure subscription? =

Yes. The plugin sends telemetry to an Application Insights resource in your own Azure
subscription. Azure charges for telemetry ingestion and retention apply under your Azure
agreement.

= Does this slow down my site? =

No. Telemetry is transmitted after the response has been released to the visitor, so Azure
latency does not affect page load time.

= Why do my browser page views outnumber my server requests? =

If you use full-page caching, cached responses are served without running PHP, so no server-side
request telemetry is produced — while the browser SDK still fires. This is expected.

= Can I use one Application Insights resource for several sites? =

Yes. Each site reports a distinct cloud role name, derived from the Azure site name or set
manually in settings.

== Screenshots ==

1. Settings — connection, telemetry, privacy and advanced controls in one screen. On Azure the connection string is read from the hosting environment and shown read-only.
2. The built-in diagnostics self-test — checks configuration, the Azure environment, outbound connectivity and a live round-trip to Azure through the real transport path, with a copy-paste report for support.

== Changelog ==

= 2.0.11 =
* On Elementor sites, page views are no longer reported under the name of a request Elementor
  makes while building the page (GET /elementor/v1/globals/colors/...). Each page view is named
  after the page itself.
* REST API requests are named by their route rather than the exact address, so
  /wp/v2/posts/9145 is reported as GET /wp/v2/posts/{id} instead of one name per post.
* Pages and archives now name each part of their address by what it holds:
  GET /{year}/{monthnum}/{day}/{name} rather than GET /{x}/{x}/{x}/{x}, and GET /{pagename}
  rather than GET /{x}. Paged archives no longer show as GET /page/?{x}.
* Every not-found page is reported as GET (not found). Bots probing for files such as /.env
  were being counted as normal page views, making a site's pages look slower than they are.
* The object cache hit field (wp_cache_hit) now reports W3 Total Cache's object cache, which
  previously always read "unknown".
* Request names change with this release, so history from before it lists the same pages under
  their old names.

= 2.0.10 =
* Telemetry can no longer stay suspended indefinitely. When sends to Azure are slow or failing,
  the plugin pauses them for five minutes so they cannot tie up your PHP workers. Ending that pause
  relied on WordPress expiring a stored value, and on one site the value outlived its expiry record
  -- so WordPress kept it for good, and telemetry stayed off for two days while the self-test kept
  promising it would resume "within five minutes". The pause now carries its own end time, and
  a pause already stuck this way clears itself when you install this update.
* The self-test now says what time transmission resumes, rather than "within five minutes".
* A Reset transmission button appears under Diagnostics while transmission is paused, so you can
  resume it straight away.
* Uninstalling now removes every temporary value the plugin stores. Four were being left behind.

= 2.0.9 =
* The self-test no longer says everything is fine when Azure is throwing your telemetry away. If
  the connection string names an Application Insights resource that no longer exists, the endpoint
  answers and refuses each item -- and that refusal was being recorded as a successful send, so
  "Transmission" reported no recent failures while nothing whatsoever arrived. Refused items are
  now counted and reported with the HTTP status Azure returned.
* A refused item is no longer described as an unreachable endpoint. The test telemetry failure
  said "Rejected or unreachable" and told you to check outbound HTTPS access, which cannot be the
  cause when Azure answered. It now says which it was, and a refusal points you at the connection
  string instead of your firewall.

= 2.0.8 =
* Settings no longer appear to reset when the plugin updates. Version 2.0.1 made all telemetry
  opt-in, as WordPress.org requires. Settings are stored one option at a time, so a site that had
  never pressed Save had nothing stored and was running on the defaults in the code -- and that
  change turned telemetry off on every such site without saying so. Defaults are now written to
  the database, so a future change of default cannot reach backwards, and where an update finds
  telemetry off that nobody chose to turn off, a dismissible notice says so. Telemetry is never
  switched back on for you.
* Settings that default to on can be switched off again. An unchecked box saves as an empty
  value, which was being read back as the default -- so "Cookie-less browser telemetry",
  "Anonymise visitor IP addresses" and "Track admin requests" quietly refused to turn off and
  redrew themselves ticked. Cookie-less was the costly one: turning it off is how you get session
  and returning-visitor figures in Application Insights, and that was unreachable.
* Browser telemetry no longer reports every visitor as one operation. The server's trace id was
  written into the page, so any page cache stored it and served it to everyone -- one request's
  id on thousands of unrelated page views. On a cached page PHP never runs, so there is no server
  request to correlate with; the id is now sent only where PHP genuinely handled the request, and
  the browser SDK generates its own everywhere else. This also restores correct sampling, which
  Application Insights decides per operation id.
* The Application Insights SDK no longer registers an unload handler that Chrome and Edge refuse
  to run, which logged a console warning on every page view. Nothing is lost -- the SDK already
  uses pagehide and beforeunload -- and pages become eligible for the browser's back/forward
  cache.

= 2.0.7 =
* The Debug log setting now explains what it actually takes to get output. Turning it on does
  nothing by itself: WP_DEBUG and WP_DEBUG_LOG both have to be enabled in wp-config.php, and
  WP_DEBUG_DISPLAY should be turned off so errors are written to the log rather than printed on
  the page where visitors would see them. The description now names those three lines, says
  entries are prefixed [kloudstack-obs] and land in wp-content/debug.log, and notes that the log
  is never rotated — so it should be turned off again once troubleshooting is finished.

= 2.0.6 =
* The Debug log setting now says plainly that it does nothing on its own, and names the
  define( 'WP_DEBUG', true ); line that has to be added to wp-config.php for it to take effect.

= 2.0.5 =
* The plugin no longer writes a log file of its own. Debug output is handed to WordPress via
  error_log(), so WP_DEBUG_LOG decides where it lands. The setting itself is unchanged.

= 2.0.4 =
* The debug log filename now carries a per-site random suffix. The .htaccess written beside it
  denies direct access on Apache, but nginx ignores .htaccess entirely, so on those servers a
  fixed, identical-everywhere filename was guessable and the log fetchable. Both guards are kept.

= 2.0.3 =
* Hosting platform management API calls are excluded from request telemetry, alongside the health
  probe. These are the host calling the site rather than the site's own traffic, and being slow by
  nature they dominated the slowest-routes report.

= 2.0.2 =
* Health probe exclusion now also matches sites using plain permalinks, where the same route is
  reached as /?rest_route=/custom/v1/healthcheck rather than /wp-json/custom/v1/healthcheck.

= 2.0.1 =
* Telemetry is now OFF by default and must be enabled by the site owner. Nothing is transmitted
  until you turn it on, in line with WordPress.org guidelines 7 and 9.
* The settings screen now states plainly when telemetry is off and nothing is being sent.
* The debug log is written to a protected `kloudstack-azure-observability` folder inside the
  uploads directory, resolved with wp_upload_dir(), instead of the uploads root.
* The browser SDK snippet is registered through wp_add_inline_script() rather than emitted as a
  raw script tag.
* Hosting platform health probes are excluded from request telemetry. On a low-traffic site these
  could account for over 99% of recorded requests, hiding the site's real traffic and adding
  needless ingestion cost.

= 2.0.0 =
* Initial public release.

== Upgrade Notice ==

= 2.0.11 =
Clearer request names. Pages and archives are now named by what each part of the address holds,
such as GET /{year}/{monthnum}/{day}/{name}, and every not-found page is GET (not found). Because
the names change, request history from before this update lists the same pages under their old
names.

= 2.0.10 =
Recommended for everyone. Fixes telemetry that could stay suspended indefinitely after a short
spell of slow sends to Azure. If your self-test shows "Transmission: Suspended" and no data has
arrived for longer than a few minutes, this update clears it.

= 2.0.9 =
Worth taking if you rely on the self-test. When Azure refuses your telemetry -- most often because
the connection string names an Application Insights resource that no longer exists -- the plugin
used to report "No recent failures" and suggest checking your outbound network access, while every
item was being discarded. It now tells you the telemetry is being rejected, and what to check.

= 2.0.8 =
Two changes you will see. If this site has never had its telemetry settings saved, a notice will
say telemetry is off -- it has been since 2.0.1, when WordPress.org required it to be opt-in, and
this release tells you rather than leaving it silent. And "Cookie-less browser telemetry" can now
actually be switched off, which is what enables Users and Sessions in Application Insights.

= 2.0.7 =
Wording only — the Debug log setting now names the wp-config.php lines needed for it to produce
output, and where the entries land.

= 2.0.6 =
Wording only — the Debug log setting now explains that WP_DEBUG must be enabled separately.

= 2.0.5 =
Debug output now goes to the WordPress debug log instead of a file in uploads. Any log left by an
earlier version can be deleted.

= 2.0.4 =
Hardens the debug log against direct access on servers that ignore .htaccess, such as nginx.

= 2.0.3 =
Excludes hosting platform management API calls from telemetry.

= 2.0.2 =
Fixes health probe exclusion on sites using plain permalinks.

= 2.0.1 =
Telemetry is now off by default. After updating, enable it on the settings screen if you want data
sent to Azure. Existing sites that already had it enabled keep their setting.

= 2.0.0 =
Initial public release.