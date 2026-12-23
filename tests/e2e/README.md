# Browser tests and WordPress.org screenshots

This private Playwright package exercises real WordPress login, plugin forms,
admin notices, profile/admin-bar images, and front-end `get_avatar()` output.
The plugin's upload screen is a profile submenu, not an upload field embedded
in the core profile form. All tests run serially with one Chromium worker.

`/tests` is excluded by the root `.distignore`. Never include this directory,
its dependencies, fixture credentials, traces or reports in the plugin ZIP.

## Prepared local fixture

Use only a disposable local single-site install that has an empty
`.zmai-test-instance` file in its root and `WP_ENVIRONMENT_TYPE` set to `local`.
Activate a block theme whose single-post template shows comment avatars, such as
Twenty Twenty-Five, and point the site's active plugin at the candidate.

`fixture-setup.php` builds the rest on a fresh site. It creates the synthetic
users `mayachen` (subscriber), `morganreed` (administrator) and `rileyfront`
(subscriber), the posts the specs open, and a must-use helper, then writes
`fixture.json` and `front-fixture.json` to the artifact directory. The public
fixture password is `Local-avatar-demo-2026!`. `E2E_PASSWORD` can override it for
a separately prepared fixture. Never use this password on another service.

The helper provides the `[aoui_e2e_author]` shortcode and blocks mail and
outbound HTTP. Its `.aoui-e2e-author-card img` is actual WordPress `get_avatar()`
output, not injected browser markup. The shortcode and guards are test
infrastructure, not plugin code. The three PNG inputs in `fixtures/` are
synthetic illustrations.

```sh
cd tests/e2e
export E2E_WP_PATH=/absolute/disposable/wordpress
export E2E_ARTIFACT_DIR=/absolute/scratch/e2e-artifacts
export PLAYWRIGHT_BROWSERS_PATH="$HOME/Library/Caches/ms-playwright"
mkdir -p "$E2E_ARTIFACT_DIR"
wp --path="$E2E_WP_PATH" eval-file "$PWD/fixture-setup.php" "$E2E_ARTIFACT_DIR"
npm ci --ignore-scripts --no-audit --no-fund
npx playwright install chromium
npm run test:local
export E2E_SCREENSHOT_DIR="$E2E_ARTIFACT_DIR/gallery"
npm run screenshots:local
```

`npm run test:local` skips the importer specs, because their fixture must be
prepared after the server address is known. The combined run below covers them.

The local runner checks the disposable marker and local environment, selects a
free loopback port, sets only the fixture home/site URLs, starts Herd PHP,
then terminates the server and restores the URLs in `finally` and signal
handlers. The built-in PHP document-root router serves real WordPress pages.
The existing HTTP API test router would impersonate users and return JSON,
so it cannot serve a browser login test. PHP upload/post limits are explicitly
12/16 MiB so the oversized upload reaches the plugin's 8 MiB validation.
There is a small bind race between free-port selection and PHP startup;
startup fails explicitly if the chosen port becomes unavailable.

JSON results, failure PNGs and traces go outside the repository under
`E2E_ARTIFACT_DIR`. Traces contain disposable fixture login data. Run captures
one at a time; screenshot execution overwrites `results.json`, so archive the
functional run's report first. Set `E2E_SCREENSHOT_DIR` to an absolute directory under the shared scratch root.
The screenshot test writes seven PNGs there. Inspect them before copying final
`screenshot-1.png` through `screenshot-7.png` to `.wordpress-org/`.

## Existing server or fixed candidate

To use an already-running disposable server:

```sh
E2E_BASE_URL=http://127.0.0.1:18973 npm test
```

Point that server's active plugin at the candidate and prepare the same fixture
before claiming candidate validation. The local runner does not change the
plugin symlink or PHP source. Record the exact active plugin source/version
with each run.

Tests deliberately fail on missing notices, broken avatar image loads, rejected
valid uploads, accepted unauthorized operations and broken fallback behavior.
They do not mock plugin handlers, bypass authentication, or retry failures.
A blocked-upload assertion reuses the subscriber's own pre-block session nonce
to distinguish capability enforcement from an expired/mismatched nonce.

## Scope

Chromium desktop, single-site WordPress 7.2, SQLite, Herd PHP. No multisite,
MySQL, mobile, accessibility audit, concurrency, network deletion or release
packaging assertion is covered here. External Gravatar delivery is blocked by
the local fixture; default-removal asserts its URL, not remote image loading.
Screenshot capture uses the real admin/theme UI without CSS replacement.

The successful baseline used Playwright 1.64.1 and cached Chromium revision
1248. The login helper waits for core's delayed autofocus before filling inputs;
avatar assertions scroll lazy images into view and require decoded pixels.
Browser requests to Gravatar are aborted so default-fallback checks stay local.

Screenshots retain Maya's and Morgan's demo images and the site default avatar.
The gallery shows the pending block bulk action without submitting it. The
subscriber remains unblocked. Fixture presentation cleanup drafted the older
local test posts and removed older `zmai-*` runtime avatar images via the plugin
API; accounts and unrelated media remain. The local MU helper removes only the
unrelated SQLite diagnostic toolbar badge. No plugin UI CSS is replaced.

A forced task/process kill can bypass JavaScript cleanup. `runner-recovery.json`
records the public prior home/site URLs before mutation; restore those with
WP-CLI if needed. Normal success/failure and handled signals stop PHP and
restore both URLs independently. Browser workers may require separate shutdown
after abrupt cancellation; verify the runner's loopback port is closed.

The combined run uses an already-running server, so the importer fixture can
record that server's address. Set the site's `home` and `siteurl` to the
loopback address, start PHP there, then set `E2E_BASE_URL` to it and
`E2E_IMPORT_FIXTURE_JSON` to the JSON produced by
`tests/import-e2e-fixture.php prepare <absolute-phase3-scratch-path>`. Export
`ZMAI_TEST_SCRATCH_ROOT` as the directory that contains that path. Prepare
after assigning the loopback home/site URLs so its front URL uses that server.
Run all specs with one worker, then use the matching `cleanup` fixture action
before restoring URLs. The importer specs leave a running job behind, so run
`cleanup` and `prepare` again before the screenshot spec, which expects the
importer's start button. An importer spec skipped for missing fixture data does
not satisfy the combined gate. The front-end native-form cases disable JS; the
editor and importer progressive-enhancement cases enable it.
