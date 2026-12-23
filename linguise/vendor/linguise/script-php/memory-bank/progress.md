# Script-PHP — Progress

## Active Tasks

_(none)_

## Completed Tasks

| Date | Task | Notes |
|------|------|-------|
| 2026-09-07 | MySQL Unix-socket DB_HOST handling | `Mysql::connect()` now supports `localhost:/run/mysqld/mysqld.sock`, casts numeric ports, and has focused regression coverage |
| 2026-06-16 | Webpack → Vite 8 migration | Upgraded to Vite 8 (Rolldown), Node 24.14.1. Multi-entry config for admin+login, CSSCodeSplit disabled, jQuery external. |
| 2026-04-06 | Initial memory bank and AGENTS.md created | Bootstrapped from codebase exploration |
| 2026-07-20 | Moodle session/`sesskey` fix (Plan Mode) | Updated CurlRequest, Response, SetCookie; added tests; all root tests pass |
| 2026-08-10 | Compressed response decoding + re-compression (Plan Mode) | CurlRequest decodes gzip/deflate/br/zstd and tracks encoding; Response::end() re-compresses (compress_response config); CurlStub request/response header separation |
| 2026-08-24 | Configurable origin timeouts | Added fail-fast 3s/10s defaults, origin diagnostics, and regression tests |
| 2026-09-02 | Searchable Dropdown configuration integration | Added `dropdown_search`, `panel_border_radius` default/clamping, Item text color labels, API sync/hydration mapping, template controls, focused tests; 32 tests and 87 assertions pass without coverage |
| 2026-09-08 | Searchable Dropdown visibility invariant | Prevented disabling both Flag and language name in admin UI and direct POST updates; Popup item setting now covers Popup/Searchable Dropdown; 34 management tests (91 assertions) and 3 template tests (14 assertions) pass without coverage |
| 2026-09-14 | `force_ipv4` config option (Plan Mode) | New `force_ipv4` bool (default `false`) in root + src `Configuration.php`; `CurlRequest::makeRequest()` sets `CURLOPT_IPRESOLVE = CURL_IPRESOLVE_V4` behind a `defined()` guard; tests added to `ConfigurationTest` + `CurlRequestTest` |
| 2026-09-15 | Set panel radius default to 10px | Updated management persistence, rendered controls, and copied design spec; explicit radius values and zero remain supported |
| 2026-09-23 | Choose dropdown type after account setup | Added distinct-language threshold recommendation, local customization marker/migration, iframe UI refresh, and API-sync exclusion; focused suites and admin build pass; unrelated full-suite failures remain |
| 2026-11-06 | Host header SSRF fix (`src/Request.php`) | `resolveHostname()` allow-lists the requested Host against CMS/server-known authorities and falls back to the site's own host; `isHostTrusted()`, `normalizeAuthority()`, `isInternalHostname()` added; 38 new `RequestTest` cases (98 total) pass |
| 2026-11-06 | `site_url` config option (Plan Mode: root + `src/Configuration.php`) | Explicit CMS-independent site URL: `Request` trusts it first when validating the Host header and when building the origin URL. Default `null` = auto-detect; recommended for custom (non WordPress/Joomla) setups. `ConfigurationTest` (default/set/toArray/loadFile) + `RequestTest` coverage |
| 2026-09-30 | Popup background colour options (Plan Mode: Management, OobeManager) | Added `popup_background_color` (`rgba(24, 14, 80, 0.42)`) and `popup_flag_tint_background_color` (`#f1eefe`) as single RGBA tokens; `Helper::parseColorToRgba()`/`sanitizeCssColor()`, OOBE defaults, API payload keys required by API-JS, `transformToLocalConfig()` passthrough, `renderColorToggleRGBA()` admin control, and iris-safe RGBA handling in `admin.js`; HelperTest 23, ManagementTest 40, OobeManagerTest 50, template tests 25 pass |
| 2026-11-20 | Self-update no longer deletes installation files (Plan Mode: `src/Updater.php`) | `update()` now restores the base-folder files that are not part of the release zip via `getPreservedPaths()` / `restorePreservedPaths()`: `ui-config.php`, `ConfigurationLocal.php`, `.databases/` (root SQLite db holding `linguise_password` + `linguise_options`), `debug.php`, `errors.php`, `certificates/etag.txt`, `certificates/time.txt`, plus `certificates/cacert.pem` when the release ships none. Restore failures keep the `_update_*` backup instead of deleting it. 2 new `UpdaterTest` cases (21 tests, 85 assertions); root suite 679 tests with the same 4 pre-existing `ResponseTest` failures |
| 2026-11-24 | Cache LRU eviction fix (`src/Cache.php`) | Fixed `Cache::clear()` sorting oldest-first (which evicted newest/touched entries); now pre-fetches `filemtime()`, sorts newest-first (`$y_mtime <=> $x_mtime`), guards `glob()` failures in `clear()`/`clearAll()`, and guards `file_get_contents()` failure in `load()`; updated `CacheTest` (`34 tests, 63 assertions, 1 skipped`) + `ProcessorTest` (`13 tests, 41 assertions`) pass |
| 2026-11-25 | URL-keyed cache with in-file content hash (`src/Cache.php`) | Keyed cache filenames by `{lang}_{md5($url)}.php` and stored 32-char origin content MD5 in the 48-byte header (`<?php die(); ?>{hash}\n`) so stale entries are overwritten in place; `load()` validates header/hash before `touch()`; `CacheTest` (`38 tests, 76 assertions, 1 skipped`) + `ProcessorTest` (`13 tests, 41 assertions`) pass |
| 2026-11-30 | `cache_skip_content_hash` + exclusions + Admin UI + browser header bypass (Plan Mode) | Added `cache_skip_content_hash` (default `false`) and `cache_skip_content_hash_exclusions` (default `''`) in root + `src/Configuration.php`; `Cache::shouldSkipContentHash()`, `serve()`/`load()`/`save()`, `computeContentHash()`, and `Cache-Control`/`Pragma` bypass in `src/Cache.php`; `Processor::run()` early cache check via `shouldSkipContentHash()`; exposed in `src/templates/tpl/advanced.php`, `assets/js/admin.js`, `Management::updateConfig()`, and `OobeManager::createOptionsWithToken()`/`mergeConfig()`; `ConfigurationTest` (33), `CacheTest` (48, 1 skipped), `ProcessorTest` (17), `OobeManagerTest` (50), `ManagementTest` (42), `ManagementTemplateTest` (6) pass |
| 2026-12-18 | Cache v2 metadata format + skip-mode safety (Plan Mode: root + `src/Configuration.php`, `OobeManager.php`, `Management.php`) | Replaced the 48-byte fixed header with compact JSON metadata `[v2, hash, status, content-type code/string, saved_at]`; skip mode refuses non-200 responses and rejects stored non-200/legacy entries, replays stored status/Content-Type (HTML/XML/RSS/XHTML/JSON or sanitized unknown type), and enforces new `cache_skip_content_hash_ttl` (default `86400`, admin UI); normal mode keeps legacy v1 read support and ignores TTL; atomic temp+rename writes; added `Response::getContentType()`; `CacheTest` (59, 1 skipped), `ConfigurationTest` (34), `ManagementTest` (42), `OobeManagerTest` (50), `ProcessorTest` (17), template tests pass; root suite 737 tests with the same 4 pre-existing failures |


## Backlog

_(none)_
