# GDS Monitoring

A must-use plugin that writes one line to the PHP error log for each thing a
person should look at, as `gds-monitoring: report <source> blog <id>: <message>`
(the heartbeat is the one exception). Every check writes through `Reports`,
the same path other plugins use (see below). Monitoring that reads the
log (foreman's Kinsta watcher) turns each kind of line into a card. Lines hold
ids, counts and the plugins' own messages, cut at 100 characters. A message
can echo what a visitor typed, so email addresses, double-quoted values and
numbers of 7 or more digits are masked; anything else in it isn't.

```sh
composer require generoi/gds-monitoring
```

## Checks

Each is a class in `src/Checks/`.

| Check | When | Line |
|---|---|---|
| `SpamEntries` | A Gravity Forms entry is marked as spam, except for reasons only bots give (a filled honeypot, no `version_hash`, the speed checks, identical repeat submissions, reCAPTCHA's low score, ALTCHA's rate limit). A missing `version_hash` or `gform_submission_speeds` is logged after all when [our own script](#which-script-ran) ran: a person whose page didn't run Gravity Forms' script. CleanTalk's verdict stands in for its missing reason | `report gform blog 2: spam form 4 entry 120 (Honeypot Spam Filter): The form failed state validation…` |
| `EntryErrorNotes` | An error note on an entry: a failed feed of any add-on, a notification that couldn't be sent, a failed save. Skipped when Mailchimp refused the visitor's own address (fake-looking, already a member, deleted, in a compliance state), which its response's detail names | `report gform blog 2: gravityformsmailchimp error form 4 entry 121: Mailchimp Feed 1: Unable to add/update subscriber: Invalid Resource` |
| `FormHttpFailures` | An outbound HTTP transport failure (`WP_Error`, e.g. cURL timeout) or 5xx response made synchronously during `gform_after_submission` (catching integrations that hook submission directly without writing entry notes, such as Liana with GrowthStack). Skips non-blocking / sub-second fire-and-forget calls, loopback/same-host requests, and 4xx responses. Once per form and host in 12 h | `report gform blog 2: http error form 4 entry 121 (rest.lianamailer.com): cURL error 28: Operation timed out…` / `report gform blog 2: http 502 form 4 entry 121 (rest.lianamailer.com)` |
| `FormRefusals` | A visitor refused by Gravity Forms, which leaves no entry: fields failing the state check (a page cached before the form was edited, or past the state token's life); a multi-file upload refused for an expired nonce ("Your session has expired"); one the server failed (too large for `post_max_size`, no temp folder, a file that couldn't be written); a form rendered/validated with an unregistered field type (the plugin owning it is deactivated or unhooked itself, once per form in 12 h); or 3 distinct real-browser visitors failing a captcha field (`altcha`, `captcha`, `turnstile`, `hcaptcha`) within an hour (once per form and field type in 12 h). Refusals of the visitor's own file (type, size), malformed requests, and state/captcha failures from a bot posting the page's HTML ([no script ran](#which-script-ran)) are skipped | `report gform blog 2: state invalid form 4 fields 3,5` / `report gform blog 2: upload nonce expired form 4 field 6` / `report gform blog 2: upload failed form 4 field 6 (500): Failed to upload file.` / `report gform blog 2: unregistered field form 4: lianamailer` / `report gform blog 2: captcha refused form 4 (altcha): 3 visitors in 60 min` |
| `MailFailures` | `wp_mail_failed`, from any plugin; and Postmark's `postmark_error`, since its plugin replaces `wp_mail()` and never fires `wp_mail_failed` | `report wp_mail blog 2: failed: SMTP Error: The following recipients failed: <email> …` / `report wp_mail blog 2: failed: Postmark API 422: …` |
| `RedirectLoops` | A frontend `GET`/`HEAD` redirect (`x_redirect_by`) to the exact same URL or an `https://` → `http://` downgrade on the same host (which loops in any browser with HSTS); and hourly on sites serving HTTPS, a plain `http://` `home`/`siteurl` option or `http://` URLs cached in Polylang's `pll_languages_list` transient. Each kind once per 12 h | `report redirect blog 2: 301 https downgrade (Polylang Pro): /sv/ -> http://snellmanpetfood.com/sv/` / `report redirect blog 2: http home, siteurl option on https site: http://snellmanpetfood.com` |
| `FeedsNotRun` | Hourly: an active feed with no run recorded for entries 1–24 h old that meet its condition | `report gform blog 2: feed not run form 4 feed 1 (gravityformsmailchimp): 4 of 9 entries in the last 24 h` |
| `FormSilence` | Hourly: an active form placed on the site, with 10+ entries in 90 days, quiet for 1.5× its longest gap in them, and at least a day | `report gform blog 2: silent form 4: no entry for 40 h, longest gap in 90 days 15 h` |
| `JsErrors` | An error thrown in visitors' browsers by one of the site's own script files, a script or stylesheet of its own missing from the server, or a request to another origin (or `blob:`/`data:` resource) its CSP blocked, sent from 3 distinct client IPs within a day (see [below](#errors-in-visitors-browsers)). The first per error in 12 h | `report js blog 1: TypeError: Cannot read properties of null (reading 'click') at themes/gds/public/app.js:12` / `report csp blog 1: img-src blocked https://px.vendor.example` |
| `CspOutput` | A page the site rendered holds a script its own CSP blocks: a plugin echoing a `<script>` without the policy's nonce, or an `onclick` where the policy allows none (see [below](#scripts-the-sites-own-policy-blocks)). Each script once in 12 h | `report csp blog 1: own script blocked on POST post 12 form 4, before the doctype: window.parent, GF_Google_Analytics.send_unique_to_gtm()` |
| `Reports` | Another plugin reports a problem only it can see (see below). The first per source in 12 h | `report plm blog 1: Failed to sync recipe: cURL error 28: …` |
| `Jobs` | Hourly: a job another plugin said it completed (see below) has gone longer than the max age it gave. Watched only once it has completed on the site | `report job blog 1: overdue plm recipes: last completed 30 h ago` |
| `Heartbeat` | Once a day, so a site that stopped logging can be told from a quiet one | `heartbeat` |

A line written during cron or WP-CLI is queued (the latest 200, network-wide)
and written at the start (`init`) of the next ordinary request: `wp-cron.php`
ends the web request before WordPress loads, so the web server no longer takes
its error log, and a crontab's WP-CLI usually discards stderr. Not at the
request's end, when a client that left or a response finished early would take
the lines with it. Monitoring sees such a line when it's written, not when the
check ran.

The hourly checks run from the main site's cron and visit every site of a
network where Gravity Forms is active, counting only feeds whose add-on is
active there. Gravity Forms has to be active on the main site too, for its
code to be loaded. A condition that lasts logs at most twice a day.

`FeedsNotRun` leaves out entries from before it first saw a feed active
(Gravity Forms keeps no date for a feed, so a new or re-enabled feed starts
with its next entry). An entry marked not spam is counted: Gravity Forms runs
its feeds then.

Not covered: a feed that waits on purpose (until a payment completes) counts
as not run; a finished campaign form left active and still on a published page
is reported silent until it has fewer than 10 entries in 90 days.

Which forms count as placed:

1. A form in published content is placed: a published post's content embeds
   it (block or shortcode), a published post uses a synced pattern holding
   it, or a block widget holds it.
2. A form only in content that isn't published (a draft, private, scheduled,
   pending or trashed post, an unused synced pattern) is not placed, however
   recently it was viewed.
3. A form in no content at all is placed when it was viewed in the last 30
   days. This catches a form placed in theme code, unless every page showing
   it is served from cache.

## Which script ran

Gravity Forms' script adds `version_hash` to a form as it is sent, so a
submission without it didn't run that script. That's a bot posting the page's
HTML, or a person whose page failed to load or run it. To tell them apart, a
small inline script of our own, printed with the first form on the page and
apart from Gravity Forms' files, adds `gds_monitoring_js` to every form as it
is sent:

| `version_hash` | `gds_monitoring_js` | Who | |
|---|---|---|---|
| sent | any | a person, Gravity Forms' script worked | logged as usual |
| missing | sent | a person whose Gravity Forms script didn't run | logged |
| missing | missing | a bot posting the HTML, or a person with scripts off | skipped |

Like Gravity Forms, our script adds nothing in a browser driven by automation
(Selenium, PhantomJS and the like), so those count as bots too.

Some bots copy `version_hash` from the page's `gf_global`, where its value
is, and post it with the HTML's mangled values. So the form's state token,
which Gravity Forms signs, also records that the page printed our script, and
from such a page `FormRefusals` logs a state failure only with
`gds_monitoring_js`. `version_hash` still counts for a page from before this,
and for a token Gravity Forms refuses whole (signed before an update changed
how, as from a tab left open across the update), which can't be read.

## Errors in visitors' browsers

An inline script, first in every front-end page's head, collects a page
view's distinct errors (at most 5) and sends them in one `navigator.sendBeacon`
to `/?gds-monitoring-js-error` when the page is hidden or left. The plugin
answers it as it loads, before other plugins and the theme, so a broken script
on a busy site costs one light request per page view with errors, not a full
WordPress boot per error. No cookie is set, nothing about the visitor is kept,
and the message is masked like the rest, so it runs without consent, on every
page view.

The counts live in APCu when it's on, else in a persistent object cache
(Redis), else in transients. The server only counts an error in a script file
that is there, counts at most 100 errors first seen per hour, and writes at
most 10 lines per 12 h, then one saying the rest weren't reported, so made-up
beacons can't fill the store or the log.

Only an error whose script is a same-origin `.js` file is sent. Not sent:
browsers older than the site's build target (without `Object.groupBy`, i.e.
before Safari 17.4, Chrome 117 and Firefox 119), browser extensions, scripts from
other domains (a third-party tag's error reads only "Script error." and isn't
ours to fix), inline scripts (GTM's custom HTML tags among them, and extensions
that inject theirs: the browser names the page as the file for both), and
fetches rejected by the visitor's dropped connection (`Failed to fetch`,
`NetworkError`, `Load failed`, `AbortError`).

A same-origin script or stylesheet that fails to load is sent too, and
reported as `missing file at themes/gds/public/app.1a2b3c.js` only when the
file isn't on the server (under the content folder or WordPress's own): a
cached page naming a bundle the last deploy removed. One that is there failed
on the visitor's connection.

A request the site's Content Security Policy blocked is sent too, as
`report csp blog 1: connect-src blocked https://px.vendor.example` (or
`media-src blocked blob:` for `blob:`/`data:` blocks on media, worker, frame,
image, font, connect, object or manifest directives): a vendor added in GTM
whose pixel or endpoint the policy doesn't list, or a player switching to
`blob:` media, which otherwise fails silently. Only by directive and origin
(or scheme). A report-only policy's violation is reported as
`report csp-report-only …`: nothing was blocked yet, but it will be once the
policy enforces. Not sent: inline code (the site's own is
[found on the server](#scripts-the-sites-own-policy-blocks)), eval, `blob:`/`data:` scripts or
styles (an extension's look the same), and what an extension's own script
asked for.

The site keeps a count per error (message, file, line) or block (directive,
origin) for a day. Once one is reported, page views sending it only read for
12 h. A script file's name usually carries its build's hash, so an error that
lasts past a deploy is reported again under the new name.

## Scripts the site's own policy blocks

A browser reports a blocked inline script without saying whose it is, and an
extension's looks the same, so those aren't sent. `CspOutput` finds the site's
own on the server instead: it keeps a copy of a page rendered with a policy and,
at the end of the request, compares its scripts with the policy in the
response's headers. Every form submission (any `POST`) is checked, other page
views once a minute per site. One page is enough to report, a form's
confirmation included, which only the visitor who sent it gets.

With a nonce, a hash or `'strict-dynamic'` in the policy, browsers ignore its
`'unsafe-inline'`, so every inline script needs a matching nonce or hash.
Inline event handlers (`onclick`) can't have a nonce, so such a policy blocks
them all unless `script-src-attr` allows them. A script file is checked only
under `'strict-dynamic'`; otherwise the policy's hosts decide, and the
browser's report names another origin's (not one of the site's own, blocked by
a policy without `'self'`). A report-only policy's are reported as
`report csp-report-only …`.

An inline script can hold what the visitor typed, so a line names it by its
`id`, or else the first function it calls or name in it, never its strings,
and a file by its host and path. Where strings can't be told from code for sure,
or the name is in what the visitor sent, it may be `unnamed`. The page is given by its post's id, not its path. At most 20
scripts are reported per 12 h, site and kind of policy, then a line says the
rest aren't.

What a plugin prints on the `wp` hook is copied in a buffer closed right after
it, and the page itself from WordPress's own template buffer, which holds a
checked page back until it's rendered. WordPress has that from 6.9; on an older
one only what's printed on `wp` is checked. A theme that adds nonces in an output
buffer over the whole page has to open that on `wp`. One opened earlier changes
the page after this check, which then reports scripts the browser runs; with one
opened later (on `template_redirect`), only what's printed on `wp` is checked.

Not covered: a page served from cache (checked when it was rendered), the
admin and login pages, pages rendered for someone who can edit posts, HTML
returned by REST or `admin-ajax.php`, code a script such as GTM adds in the
browser, `javascript:` links, a policy in a `<meta>` tag, a FacetWP refresh, and
what's past 2 MB of a page.

## Reporting from other plugins

A plugin reports to monitoring through two actions, which do nothing when this
plugin isn't installed, so it needs no dependency on it:

```php
// A problem only the plugin can see. Message cleaned and masked like the rest.
do_action('gds/monitoring/report', 'plm', $message);

// A recurring job completed; report it if it doesn't again within the max age.
do_action('gds/monitoring/completed', 'plm recipes', 26 * HOUR_IN_SECONDS);
```

A third argument to `report` names another throttle key, or `false` logs every
one. A fourth, `true`, marks the report critical: a visitor's request may not
have reached its recipient. It is sent right away at level `critical`, and
Genero Tools posts it to Chat on sites that opt in; every other report is a
warning, seen in the daily digest. The built-in critical reports are failed
mail sends, Gravity Forms entry error notes and feeds that didn't run.

```php
do_action('gds/monitoring/report', 'frends', $message, 'frends entry '.$id, true);
```

A site changes what counts as critical for it with the
`gds/monitoring/report/critical` filter, which gets the flag, the source and
the message:

```php
add_filter('gds/monitoring/report/critical', function (bool $critical, string $source, string $message) {
    return $critical && ! str_contains($message, 'Mailchimp');
}, 10, 3);
```

wp-plm (the beCPG importer) uses both. gravityforms-altcha reports each
rejection that turned a real visitor away (an expired proof, or one signed with
a changed key), unthrottled.

## Test submissions

To check on the live site that a form works, without the client hearing of
it, submit it with the test address in its email field:

```php
// config/application.php, or the gds/monitoring/test_email filter
Config::define('GDS_MONITORING_TEST_EMAIL', env('GDS_MONITORING_TEST_EMAIL'));
```

The address itself or with a `+tag` (`forms-test+contact@example.com`)
counts, whatever its case. The submission goes the whole real way (the page,
its scripts, the spam checks, saving, mail), but:

- every notification goes to the address typed, its subject marked `[test]`,
  instead of its recipients (the site's staff, the visitor, CC and BCC);
- no add-on feed runs (Mailchimp, a CRM, a webhook, a payment);
- once handled, the entry gets a note and goes to the trash, so exports and
  the site's lists never show it and `FormSilence` doesn't count it. One
  caught as spam stays spam, so the test shows what the spam checks made of
  it.

A form needs an email field for this, and the address a real domain:
Gravity Forms refuses `@example.com` and `@domain.com` (2.9.15 on). What another plugin does on
`gform_after_submission` itself, outside Gravity Forms' feeds, still runs.

## Transports & PHP errors

Every check emits an `Event` (`src/Event.php`) through `Plugin::emit()`, which
fans out to the active `Transport` adapters (`src/Transports/`, filterable via
`gds/monitoring/transports`):

- **`ErrorLogTransport`** (default on): writes `gds-monitoring:` lines to PHP's
  error log via `Log`, skipping events PHP or Acorn already logged themselves.
  Set `GDS_MONITORING_WRITE_LOG="false"` once HTTP push replaces log scraping.
- **`HttpTransport`** (active when `GDS_MONITORING_ENDPOINT` and
  `GDS_MONITORING_TOKEN` are set via Bedrock `.env`, constants, or filters):
  appends events to a local NDJSON buffer (works when MySQL/Redis are down,
  capped at 256 KB so storms never stall workers) and atomically `rename()`s
  and deduplicates it every 5 minutes via WP-Cron (capped at 100 buckets /
  24 h), with an APCu-gated rate-limited fast-flush (once per 60 s, 2 s
  timeout, after `fastcgi_finish_request()`) for brand-new fatals.

```env
GDS_MONITORING_ENDPOINT="https://tools.example/api/monitoring/ingest"
GDS_MONITORING_TOKEN="per-site-write-only-token"
# Set to false once push replaces error_log scraping (defaults to true)
GDS_MONITORING_WRITE_LOG="true"
```

- **`PhpErrors`** registers at mu-plugin boot with a 32 KB reserved buffer for
  OOMs and emits only relative `file:line`, masked messages (`Log::clean()`),
  and up to 8 argument-free trace frames.
- **`AcornErrors`** hooks `after_setup_theme` (priority 5) on Sage/Acorn sites
  to forward exceptions logged through Laravel at `error` or above into the
  same transport pipeline. A plain `Log::error()` without an exception isn't
  forwarded.

## Development

```sh
composer install
pnpm install
pnpm run env:start
pnpm run test:php     # integration tests in wp-env, with the real Gravity Forms
pnpm run test:e2e     # a visitor submitting real forms on wp-env's site, in the installed Google Chrome
composer lint
composer stan
```

Gravity Forms is a dev dependency from Genero's private packagist; CI installs
it with the organisation's Composer bot.
