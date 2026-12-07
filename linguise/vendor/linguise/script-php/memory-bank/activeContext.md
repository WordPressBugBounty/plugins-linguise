# Script-PHP — Active Context

## Last Updated
2026-11-30

## What Was Done
- **2026-11-30**: Added `cache_skip_content_hash` and `cache_skip_content_hash_exclusions` config options (Plan Mode: root `Configuration.php`, `src/Configuration.php`, `src/Processor.php`, `src/OobeManager.php`, `src/Management.php`; defaults `false` and `''`). When `cache_skip_content_hash` is enabled on non-editor, non-AI GET requests and the URL does not match `cache_skip_content_hash_exclusions` (supports `/` for homepage, exact paths, `*` wildcards, query patterns, and full URLs via `Cache::shouldSkipContentHash()`), `Processor::run()` calls `Cache::serve()` before `CurlRequest::makeRequest()`, and `Cache::serve()`/`load()` match on URL hash + language without requiring origin content or matching the 32-char MD5 header (`Cache::computeContentHash()` still records the origin hash on misses before `Translation::translate()`). Excluded URLs fall back to fetching origin via `CurlRequest` and checking content hash. Also exposed in the admin panel (`src/templates/tpl/advanced.php`, `assets/js/admin.js`, `Management::updateConfig()`, `OobeManager::createOptionsWithToken()`/`mergeConfig()`). `Cache::serve()` also bypasses serving (while still letting `Cache::save()` refresh the entry) when browser `Cache-Control` (`no-cache`, `no-store`, `max-age=0`) or `Pragma: no-cache` headers are present. Added tests in `ConfigurationTest` (33), `CacheTest` (48), `ProcessorTest` (17), `OobeManagerTest` (50), `ManagementTest` (42), and `ManagementTemplateTest` (6).
- Fixed MySQL connection handling for WordPress `DB_HOST` Unix-socket values such as `localhost:/run/mysqld/mysqld.sock`; numeric ports are normalized to integers and legacy `dbport` config is supported
- **2026-06-16**: Migrated build system from Webpack 5 to Vite 8 (Rolldown). Upgraded Node from 18 to 24.14.1. Single multi-entry config (`vite.config.mjs`) for admin + login bundles. jQuery kept as external. CSSCodeSplit disabled for proper CSS extraction. Output stays in `assets/` (same as source).
- **2026-04-06**: Created `memory-bank/` directory and `AGENTS.md` from codebase exploration.
- Added `force_ipv4` config option (Plan Mode approved): root `Configuration.php` + `src/Configuration.php` default `false`; `CurlRequest::makeRequest()` sets `CURLOPT_IPRESOLVE = CURL_IPRESOLVE_V4` only when enabled and the constants exist (PHP 5.5+/curl 7.10.8+)
- Added `ConfigurationTest` cases (default disabled, set/get, `toArray`, loaded from config file) and `CurlRequestTest` cases (option applied when enabled, absent by default)
- Fixed Moodle session/`sesskey` failures in the translation proxy (Plan Mode approved)
- Added `SameSite` cookie preservation in `src/SetCookie.php` and `src/Response.php`
- Guarded `session_write_close()` in `src/CurlRequest.php` to only close the Linguise admin session (`LINGSESSION`)
- Updated `src/CurlRequest.php` to forward raw `application/x-www-form-urlencoded` bodies from `php://input`
- Added/updated tests in `SetCookieTest`, `ResponseTest`, and `CurlRequestTest`
- Added Content-Encoding handling: `CurlRequest` decodes compressed origin bodies (gzip/deflate/br/zstd) before translation and records the encoding; `Response::end()` re-compresses before sending (Plan Mode — CurlRequest/Configuration)
- Added `compress_response` config option (root `Configuration.php` + `src/Configuration.php` default `true`)
- Fixed `CurlHandleStub` to separate request headers from response headers and emit a simulated HTTP status line
- Fixed **Host header SSRF** (2026-11-05 report) in `src/Request.php`: the constructor no longer uses `$_SERVER['HTTP_HOST']` as-is. `resolveHostname()` keeps the requested host only when it matches a known authority of the installation (`LINGUISE_SITE_URL` constant / `site_url` config, WP `home_url()`/`site_url()`, Joomla `JConfig::$live_site` or `Joomla\CMS\Factory::getConfig()`/`JFactory::getConfig()` (never `Uri::root()`/`JUri::root()`, both are built from `HTTP_HOST`), PrestaShop `PS_SHOP_DOMAIN_SSL`/`PS_SHOP_DOMAIN`, OpenCart/Zen Cart `HTTP_SERVER`/`HTTPS_SERVER`, Laravel `app.url`, then `SERVER_NAME`/`SERVER_ADDR`); otherwise the site's own host is used and `isHostTrusted()` returns `false`. `normalizeAuthority()` rejects paths/userinfo/whitespace/control chars and normalises default ports; `isInternalHostname()` identifies loopback/private/link-local/CGNAT targets. New `site_url` option (root `Configuration.php` + `src/Configuration.php`, default `null` = auto-detect) lets non-WordPress/Joomla installs pin the site host explicitly. 38 new tests in `RequestTest` (98 total) plus `ConfigurationTest` cases.
- **2026-11-20**: Fixed self-update data loss (Plan Mode — `src/Updater.php`). `update()` used to keep only `Configuration.php` and the token data folder, silently deleting `ui-config.php`, `.databases/` (which holds `linguise_password` and `linguise_options`), `ConfigurationLocal.php`, `debug.php`, `errors.php` and `certificates/*` — forcing a fresh OOBE and, when the root SQLite db was gone, throwing `Exception: Unable to open database file` on the next translated page. Now `restorePreservedPaths()` moves those back from the `_update_*` backup (`getPreservedPaths()` map; `certificates/cacert.pem` only when the release ships none), and the backup folder is kept on disk if any restore fails. `UpdaterTest` gained 2 cases (21 total).

## Current State
Root suite: 679 tests, 4 pre-existing failures/errors unrelated to this change (3 `ResponseTest` cases, 1 `SqliteTest` file-lock error) and 1 skipped (mbstring). All platform tests pass (41). No public API signatures changed. Compressed origin responses are decoded for translation and re-compressed with the same `Content-Encoding` before being sent to the browser (configurable via `compress_response`, currently `false` by default). Curl requests can optionally be pinned to IPv4 via `force_ipv4` (default `false` = current behaviour). Origin timeouts default to 5s connect / 15s total; translation-server timeouts default to 20s connect / 300s total and are configurable.

## Key Things to Know
- The WordPress and Joomla plugins call `Processor::run()` directly — it is a shared public API
- The origin host comes from `Request::getHostname()`, never from `$_SERVER['HTTP_HOST']` directly — the Host header is client-controlled and was an SSRF vector; use `Request::isHostTrusted()` to detect a mismatching host
- `ui-config.php` is generated — never edit manually
- `Updater::update()` replaces the whole base folder with the release zip, so anything the zip does not contain must be listed in `getPreservedPaths()` or it is lost on update; a failed restore keeps the `_update_*` backup on disk instead of deleting it
- There is no database migration system — schema DDL is embedded in `src/Databases/*.php`
- Any change to public method signatures in `Processor`, `CurlRequest`, or `Translation` requires Plan Mode
- Origin request timeouts use `origin_connect_timeout` and `origin_timeout`; non-positive values fall back to 5s and 15s
- Translation server timeouts use `translation_connect_timeout` and `translation_timeout`; non-positive values fall back to 20s and 300s
- OOBE has two modes: with-token (migration of existing customers) and without-token (new installs)
- The PrestaShop adapter is the most complex — it uses `JsonWalker` for translating JSON AJAX responses
- `CurlRequest::makeRequest()` now preserves the origin CMS session; only `LINGSESSION` is explicitly closed
- `Response::end()` emits `SameSite` cookie attributes on PHP 7.3+
- `Mysql::connect()` separates `host:port` from `host:/socket/path` and passes socket paths via mysqli socket argument
- `CurlRequest::makeRequest()` prefers raw `php://input` for url-encoded POSTs
- `CurlRequest` decodes `Content-Encoding` (gzip/deflate/br/zstd) so translated content is plain text; `Response::end()` re-compresses with the tracked encoding unless `compress_response` is `false`
- `popup_background_color` / `popup_flag_tint_background_color` are single-value RGBA tokens — the opacity input in `renderColorToggleRGBA()` is a scratch control and must never be named `linguise_options[...]`
- iris normalises a colour input to HEX on `_init()` and after every change, so any single-value RGBA input must be re-applied after `$elem.iris()` and again via `setTimeout(..., 0)` inside the `change` callback; `data-colorama-rgba="1"` is the marker the JS keys off

## Next Steps
- Coordinate new timeout keys into vendored WordPress/Joomla releases and customer expert-mode configuration
- Evaluate a WordPress architecture change that removes the same-site origin loopback instead of only bounding it
