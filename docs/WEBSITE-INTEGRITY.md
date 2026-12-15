# Website integrity monitoring

Website integrity monitoring checks the public development pages of an enrolled site the way a visitor's browser sees them, and compares what the page shows with its schema.org structured data (JSON-LD) and, where configured, with the Housebuilder Pack plots feed. It is a Console capability in its own right: findings, history and coverage are kept per monitored source, separate from the plot-feed issues, and appear in the daily digest only after an operator moves a site from observation to reporting.

The feature is **disabled by default**. While `WEBSITE_INTEGRITY_ENABLED` is not `true`, nothing is scheduled, no browser is started, the Website menu entry and dashboard card are hidden and the daily digest is unchanged.

## What it checks

For each configured development page:

| Check | Compares | Default severity |
|-------|----------|------------------|
| Structured data syntax | Every JSON-LD block on the rendered page parses | Warning |
| Development entity | One structured data entity matches the configured development (by `@id`, URL or name and an accepted type) | Warning |
| Starting price in structured data | The entity's own `offers` against the price shown on the page; if the page shows no readable price, against the starting price calculated from the plots feed | Error for a confirmed mismatch or a currency difference, warning otherwise |
| Starting price on the page | The price shown on the page against the calculated starting price | Error for a confirmed mismatch |
| Postcode in structured data | The entity's own address against the postcode shown on the page or configured | Warning (different address roles, such as a sales office, are possible) unless `postcode.roles_equivalent` is true |
| Postcode on the page | The postcode shown on the page against the configured postcode | Warning |

How it reads the page:

- Both the **original server HTML** and the **rendered DOM** are captured. Each rendered JSON-LD block is classified as present in the server HTML, changed by a script or added by a script, and server blocks removed by a script are counted. A discrepancy that exists only after JavaScript runs (for example structured data injected by a tag manager) is detected.
- Lists, `@graph`, nested nodes and `@id` references are resolved. Only the configured development's own `offers` and `address` are read: an organisation address, an unrelated product, or a plot-level offer nested under the development is never taken as the development's starting price or postcode. Several offers on one entity use the lowest price, or the single `AggregateOffer` when there is one.
- Visible values come from configured CSS selectors on the rendered page. Hidden elements are ignored. Several different amounts in one element make the value ambiguous unless the selector says to take the `first` or `lowest`.
- The calculated starting price is the lowest price among plots whose status is eligible (default `available`); reserved, sold and coming-soon plots are excluded. Developments are matched to plots by configured feed labels or plot URL prefixes (a path, or an absolute URL whose host must also match).

What it does not do: it does not check Google's index or search appearance, it does not submit forms or follow conversion flows, and it never treats WordPress-side data as independently verified.

### When it does not conclude

A check is **inconclusive** (no finding is raised or resolved) when the evidence is not good enough, for example: the page failed or redirected off the allowed hosts; it never settled; a required script (such as the tag manager) did not load; structured data evidence was truncated; the visible value is ambiguous or missing a selector; or the plots feed is unavailable, stale, after a failed ingest, possibly truncated by pagination, has duplicate plot IDs with different values, unrecognised statuses, missing prices for the development, or no plot mapped to the development. Recent plot changes within `publishing_grace_minutes` are reported as a publishing delay rather than a mismatch. A website-only discrepancy (page against structured data) does not need the plots feed at all.

Coverage problems are reported as such and are never shown as all clear.

## Findings lifecycle

Each finding has a stable identity (development, check, field) per monitored source, so repeated runs update one finding rather than creating duplicates. Every evaluation is recorded as an observation with the expected and observed values, their origins, the page URL and a link to the capture.

- **Verification before escalation.** A new failure is *awaiting verification*. It is confirmed only after a second consecutive failure, normally from an in-run recheck after `recheck_delay_seconds` (default 120). A result that depends on the plots feed also needs failures against `feed_snapshots_required` distinct plot snapshots (default 2), so it is normally confirmed by the next day's run. A failure that does not repeat is recorded as *not confirmed*.
- **Recovery.** A confirmed finding becomes *recovering* on its first pass and *resolved* on the second. A failure after resolution is a *recurrence* and is confirmed in the same way.
- **Failures never resolve findings.** A failed or inconclusive page, a failed batch or a failed run changes no finding's state.
- **Review decisions survive.** Operators can acknowledge or suppress a finding with a note. The decision stays while the finding is unchanged; a material change (different values, kind or severity) or a recurrence reopens it and keeps the previous note.
- **Exceptions** are configured with a reason, optionally pinned to the observed value and optionally until a date. An excepted finding is still recorded but not reported.
- **Baseline, per check.** The first conclusive evaluation (a pass or a failure from complete evidence) of each development's check establishes that check's baseline, whichever inspection produced it. A finding detected on that first evaluation is shown as present when the check was first evaluated; a finding detected after a recorded pass or earlier evaluation is new. Inconclusive results establish nothing, so a check that could not be evaluated at commissioning, a development added later, or a check that only becomes possible once plot data is available gets its baseline when it is first evaluated conclusively. A targeted inspection establishes baselines only for the pages it inspected. A check that is removed from the configuration starts again with a fresh baseline if it is added back.
- **Retirement.** Findings for pages or checks that are no longer configured are retired, not resolved.

## Digest and dashboard

Only monitors that are enabled **and** in `report` mode appear in the daily digest, each as its own section named after the source with "website" appended, so website coverage is reported independently of plot-feed health. Findings are grouped by check, severity and kind with a count and up to three examples; confirmed commercial mismatches are errors and address differences are review warnings. Pages that could not be inspected and checks that could not conclude are coverage warnings. Findings awaiting verification, acknowledged findings, recoveries and publishing delays are information only. A failed or missing inspection is reported as failing or missing, and a failure earlier in the period that a later run recovered is shown as recovered.

Status and coverage come from the latest **full** inspection (one that planned every configured page: the scheduled run, or a manual run without `--page`). A **targeted** inspection (`--page`) updates the findings of the pages it inspects, so it can confirm a finding or verify its recovery, but it never stands in for a full inspection: a targeted run that succeeds after a failed, overdue or incomplete full inspection leaves the section failing, missing or incomplete, and the section notes that the targeted run happened. The dashboard card and the Website page likewise show the latest full inspection, with any later targeted inspection listed beside it.

Signed-in users see the Website page (`/website-integrity`) with monitors, their latest full inspections, a grouped summary and the findings list; each finding links to its history and evidence; each run lists its pages and transitions; each capture shows the stored structured data blocks, redirects and blocked request counts. Access follows the existing internal login model; nothing is exposed to clients.

## Runtime requirements

The renderer is a small Node.js script (`resources/website-integrity/inspector.mjs`) that drives a headless Chromium through `playwright-core`. Everything else runs in PHP.

- Node.js 20 or later on the server.
- `playwright-core`, installed with `npm install --omit=dev` in the application directory. It is the only runtime npm dependency, pinned to an exact version in `package.json` and without dependencies of its own; the frontend build dependencies are development dependencies and are skipped. The repository does not track an npm lock file.
- A Chromium headless shell matching that Playwright version: `npx playwright-core install chromium-headless-shell`, and the operating system libraries it needs (`npx playwright-core install-deps chromium-headless-shell` as root, or the distribution packages it lists). Run the install as the user that runs the scheduler so the browser lands in that user's cache, or set `WEBSITE_INTEGRITY_BROWSERS_PATH` to a shared directory. `WEBSITE_INTEGRITY_BROWSER_PATH` can point at a specific Chromium executable instead.
- The browser **runs with the Chromium sandbox on** and as the normal, non-root application user. Never add `--no-sandbox` or run it as root. On distributions that restrict unprivileged user namespaces (for example Ubuntu 23.10 and later with AppArmor), the sandbox cannot start until an AppArmor profile allows user namespaces for the headless shell binary, in the same way the distribution's Chrome package does; launching then fails rather than running unsandboxed. `contextual-console:website-integrity:doctor` reports this.
- Where such a profile is needed, attach it to a browser copy the application user cannot change: install the headless shell, copy its directory as root into a root-owned location (for example `/opt/<app>/ms-playwright/`, not writable by the application user), point `WEBSITE_INTEGRITY_BROWSERS_PATH` at it, and give that exact binary path a profile such as:

  ```
  abi <abi/4.0>,
  include <tunables/global>
  profile console-chrome-headless-shell /opt/<app>/ms-playwright/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell flags=(unconfined) {
    userns,
  }
  ```

  Load it with `apparmor_parser -r`. The system-wide restriction stays on; only that binary may create the namespaces its sandbox needs. A profile on a path in the application user's own cache would let that user grant the permission to any program.
- `WEBSITE_INTEGRITY_NODE_BINARY` takes an absolute path, so Node.js can be installed for the application user only (for example an official release archive, checked against its published SHA-256 sums) and the scheduler's `PATH` does not matter.
- Resources: budget about 400 MB of memory for one browser batch. Measured as proportional set size on a single-CPU server, the browser peaked near 220 MB, Node.js near 120 MB and PHP near 55 MB; sampled together their combined peak was near 300 MB, because the peaks do not coincide. Pages are inspected one at a time. A server with less free memory than that relies on swap during the run. On a small, single-CPU server, pages can take longer than the default 10 seconds to stop loading; such pages are recorded as incomplete and no check is concluded, so raise `WEBSITE_INTEGRITY_SETTLE_TIMEOUT` (for example to 25) if the doctor passes but captures show the render was incomplete.

Check the runtime with:

```bash
php artisan contextual-console:website-integrity:doctor
```

It checks the Node version, the inspector script, the installed `playwright-core` version and that a sandboxed browser launches (no page is visited).

## Isolation and network safety

Inspected pages and their scripts are treated as untrusted.

- The Node process starts with a scrubbed environment: only operating system basics (such as `PATH`, `HOME`, temporary directory and locale) are passed through. Application keys, database and mail credentials, feed tokens and any other Console variable are not; `NODE_OPTIONS` and proxy variables are removed. The browser never receives the plots feed credentials and makes no request to the Console.
- Each page gets a fresh browser context: no cookies, storage, permissions, downloads or service workers carry over, and HTTPS errors are not ignored.
- Requests are allowed only to the configured site hosts, and scripts only from the configured script hosts. Images, media, fonts, beacons, websockets, event streams and other non-essential resource types are refused. Only GET and HEAD requests are allowed, so forms cannot be submitted. Analytics, advertising and conversion endpoints are blocked by URL pattern (global list in `config/website_integrity.php` plus per-site `blocked_url_patterns`). Host names outside the allowlist do not resolve inside the browser.
- Requests to loopback, private, link-local and other non-public addresses are refused (checked on every request and every redirect hop). `WEBSITE_INTEGRITY_ALLOW_PRIVATE_NETWORK` exists only for local fixtures and must never be enabled on a server.
- Redirects are followed one hop at a time and only within the allowed hosts; a redirect elsewhere fails the page.
- Recommended defence in depth on the server: an outbound firewall rule that prevents the application user from reaching private ranges and the cloud metadata address. Allowed host names are resolved again when the request is made, so a host whose DNS changes to a private address between the check and the request is the residual risk this rule covers.

Visits are paced (`WEBSITE_INTEGRITY_PAGE_DELAY_MS`, default 1.5 seconds between pages), each development page is loaded once per run plus at most one recheck of pages whose result would advance a finding, and the user agent identifies the monitor (`ContextualConsoleIntegrityMonitor`) so the site owner can exclude it from analytics.

## Configuration

Global settings are environment variables (see `.env.example`):

| Variable | Default | Purpose |
|----------|---------|---------|
| `WEBSITE_INTEGRITY_ENABLED` | `false` | Master switch for scheduling, inspection, the Website page and digest sections |
| `WEBSITE_INTEGRITY_SCHEDULE_AT` | `06:10` | Daily run time in `APP_SCHEDULE_TIMEZONE` (after the 06:00 ingest, before the 06:30 digest) |
| `WEBSITE_INTEGRITY_NODE_BINARY` | `node` | Node.js binary |
| `WEBSITE_INTEGRITY_BROWSER_PATH` | empty | Optional Chromium executable |
| `WEBSITE_INTEGRITY_BROWSERS_PATH` | empty | Optional Playwright browsers directory |
| `WEBSITE_INTEGRITY_NAVIGATION_TIMEOUT` | `30` | Seconds per navigation |
| `WEBSITE_INTEGRITY_SETTLE_TIMEOUT` | `10` | Seconds to wait for the page to stop changing |
| `WEBSITE_INTEGRITY_PAGE_DELAY_MS` | `1500` | Pause between pages |
| `WEBSITE_INTEGRITY_MAX_BATCH_SECONDS` | `900` | Hard ceiling for one browser batch |
| `WEBSITE_INTEGRITY_MAX_PAGES` | `60` | Pages allowed per site |
| `WEBSITE_INTEGRITY_RETENTION_DAYS` | `90` | Evidence retention (minimum 7) |
| `WEBSITE_INTEGRITY_ALLOW_PRIVATE_NETWORK` | `false` | Local fixtures only |

Per-site configuration (hosts, pages, development associations, selectors, expected postcodes, price rules and exceptions) is private operator data. Keep it outside the repository and load it into the database with the configure command. [`docs/examples/website-integrity.example.json`](examples/website-integrity.example.json) shows every option with synthetic values; the test suite keeps it valid.

```bash
# Validate only
php artisan contextual-console:website-integrity:configure {source_key} --file=/secure/path/site.json --validate-only

# Store (a new monitor is stored disabled and in observation mode)
php artisan contextual-console:website-integrity:configure {source_key} --file=/secure/path/site.json

# Enable for scheduled runs, then later move to reporting
php artisan contextual-console:website-integrity:configure {source_key} --enable
php artisan contextual-console:website-integrity:configure {source_key} --mode=report

# Back to observation, or off, for one site
php artisan contextual-console:website-integrity:configure {source_key} --mode=observe
php artisan contextual-console:website-integrity:configure {source_key} --disable
```

The command prints a summary only, never the configuration itself.

## Running

- **Scheduled:** when enabled, `contextual-console:website-integrity:inspect --scheduled` runs daily at `WEBSITE_INTEGRITY_SCHEDULE_AT` through the existing scheduler, with overlap protection, then prunes old evidence. The plot ingest (06:00), daily digest (06:30) and backup (06:45) are unchanged.
- **Manual:** `php artisan contextual-console:website-integrity:inspect {source_key}` (or `--all`). `--page=meadow-view` limits a run to those pages (a targeted inspection, see above), `--no-recheck` skips the in-run recheck, and `--force` inspects a single monitor that is disabled for scheduled runs. `--force` overrides only the monitor's own switch: every inspection, manual or scheduled, refuses to start while `WEBSITE_INTEGRITY_ENABLED` is not `true`.
- Only one inspection runs at a time across the application (a cache lock); a second request exits with an error. A run left running for more than an hour is marked as abandoned. A failure on one page or one site does not stop the others, and a website failure never affects plot ingest or the plot-feed sections of the digest.

## Resource use

Measured locally (Windows 11, Node 22, Chromium headless shell 160, synthetic fixture site served locally) with the default pacing:

| Scenario | Wall time | Peak browser memory | Peak Node | Peak PHP |
|----------|-----------|---------------------|-----------|----------|
| 4 pages, in-run recheck of 3 pages (recheck delay shortened to 2 seconds for the measurement) | 23 s | about 200 MB (4 processes) | about 110 MB | about 55 MB |
| 20 pages, no recheck | 72 s | about 200 MB (4 processes) | about 110 MB | about 55 MB |

Time is dominated by the page delay and the settle window (about 3.5 seconds per page on a fast local site); real sites add their own load time. One browser and one page are open at a time, so memory does not grow with the page count. With the default 120-second recheck delay, a run that needs a recheck takes about two minutes longer. Stored evidence is about 2 KB per page capture (structured data blocks are clipped to 64 KB each and 30 per page); captures and unchanged observations older than the retention period are pruned, keeping the latest capture of every finding. Repeat the measurement on the production host before enabling, because real pages, CPU and network differ.

## Safe enablement and rollback

1. Deploy the release (migrations add new tables only). Leave `WEBSITE_INTEGRITY_ENABLED` unset. Nothing changes.
2. Install the runtime as described above and run the doctor until it passes with the sandbox on. The doctor works with the feature switched off.
3. Load the site configuration with `--validate-only`, then store it. A new monitor is stored disabled and in observation mode.
4. Set `WEBSITE_INTEGRITY_ENABLED=true` (production must not run `config:cache`; see `docs/OPERATIONS.md`). The global switch is required for any inspection, including a forced one. With the monitor still disabled nothing is inspected on schedule (the scheduled run reports no enabled monitors) and the digest is unchanged, because only enabled monitors in report mode appear in it. The Website page and dashboard card become visible to signed-in users.
5. Commission with a targeted inspection: `inspect {source_key} --force --page={one development}`. Review the run and capture in Console: confirm the rendered structured data and visible values are read as expected and that the required scripts loaded. The run is targeted, so it does not count as coverage and establishes baselines only for that development. Repeat for other developments or run `inspect {source_key} --force` (all pages) as needed. If anything looks wrong, set `WEBSITE_INTEGRITY_ENABLED=false` again; nothing else has changed.
6. `--enable` the monitor. It now has a full inspection daily in observation mode: findings are recorded and visible in Console but not in the digest.
7. After an observation period with no unexplained findings or coverage gaps, add exceptions for intended differences and switch the site to `--mode=report`.

Rollback, from least to most disruptive: `--mode=observe` (removes the site from the digest, keeps inspecting); `--disable` (stops inspecting the site); `WEBSITE_INTEGRITY_ENABLED=false` (stops everything, hides the Website page and digest sections). Plot monitoring is unaffected in every case. Stored data stays until the tables are dropped by rolling back the migration.

## Extending

The capability is split so new checks do not change the core:

- `app/Core/Services/WebsiteIntegrity` holds the renderer, structured data parsing, the finding state machine and lifecycle, the inspection service and retention. A check suite implements `WebsiteCheckSuite` and returns `CheckResult` objects; the core stores, verifies and reports them without knowing what they check.
- `app/Domains/Housebuilder/WebsiteIntegrity` holds the housebuilder development profile: configuration, plots-feed evidence and the development checks. Further checks (for example plot prices and availability, contact details, opening hours, canonical and indexing directives) would be added there as new rules, or as a new profile registered in `CheckSuiteRegistry`.
- A dedicated development dataset in the Housebuilder Pack (identity, publication, address and lifecycle) would replace the configured lifecycle, feed labels and expected postcodes with published values.
