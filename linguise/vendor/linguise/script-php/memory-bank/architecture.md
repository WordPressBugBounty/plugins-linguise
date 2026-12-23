# Script-PHP — Architecture

## Request Pipeline

```
Browser → /?linguise_language=fr-fr
    │
    ▼
linguise.php  (public entry point)
    ├── define('LINGUISE_SCRIPT_TRANSLATION', ...)   ← access guard
    ├── require src/Configuration.php singleton
    ├── load Configuration.php (user config) + ConfigurationLocal.php (optional)
    ├── CmsDetect::detect()    ← auto-detect WordPress / Joomla / PrestaShop / etc.
    ├── load / create ui-config.php  ← holds OOBE state + login secret + DB defines
    │
    ├─ [management: ?linguise_language=zz-zz]
    │       ├── OOBE not done → OobeManager::oobeRun()   renders setup wizard
    │       └── OOBE done     → OobeManager::run()       renders admin panel
    │               └── POST actions dispatched via switch:
    │                   clear-cache | update-config | remote-update | logout | …
    │
    └─ [translation: ?linguise_language=XX-XX]
            └── Processor::run()
                    ├── Hook::trigger('beforeRun')
                    ├── ob_start()
                    ├── CurlRequest::makeRequest()      ← proxies origin server
                    │       └── Response   ← accumulates status, headers, body, cookies
                    │                        (decodes Content-Encoding if compressed)

                    ├── Cache::serve()                  ← short-circuit if hit
                    ├── Translation::translate()        ← POST to translate.linguise.com
                    │       ├── Boundary   ← builds multipart/form-data payload
                    │       └── Response   ← overwritten with translated HTML
                    ├── Defer::add(fn → Cache::save())  ← write cache after response sent
                    └── Response::end()                 ← re-compress (if tracked) + flush to client
```

## WP / Joomla Plugin Entry Point

The WordPress and Joomla plugins call `Processor::run()` directly, bypassing `linguise.php`. They bootstrap the `Configuration` singleton themselves. This means:

- `Processor`, `CurlRequest`, and `Translation` are **shared public API**
- Any change to their public method signatures requires coordination with both plugins
- See `memory-bank/planModeFiles.md` for edit restrictions

## Component Breakdown

### linguise.php

Single public HTTP entry point. Defines the `LINGUISE_SCRIPT_TRANSLATION` access guard constant, bootstraps autoloading, loads configuration layers, detects the CMS, reads/generates `ui-config.php`, and dispatches the request to either the management UI or `Processor::run()`.

### src/Processor.php

Orchestrator for all translation requests. Sequences: open output buffer → optionally short-circuit via `Cache::serve()` before origin proxy when `Cache::shouldSkipContentHash()` is true (GET, non-editor, non-AI, and URL not in `cache_skip_content_hash_exclusions`) → `CurlRequest::makeRequest()` → check 304 → optionally serve cache (or compute origin content hash via `Cache::computeContentHash()` after a fast-cache miss) → call `Translation::translate()` → queue cache write via `Defer` → `Response::end()`. Also handles `update()`, `editor()`, and `clearCache()` sub-actions. **This is the entry point called by the WP and Joomla plugins.**

### src/CurlRequest.php

Performs the blocking proxy curl to the origin server, forwarding all incoming headers, cookies, POST fields (including JSON multipart bodies and file uploads). Correctly re-streams `php://input` for JSON POST bodies (PHP bug #9441 workaround). Response headers and body are written into the `Response` singleton. Origin connection and total timeouts are configured through `origin_connect_timeout` and `origin_timeout`, defaulting to 5 and 15 seconds. Non-positive values fall back to those defaults. Debug level 2 records resolved origin IP and curl connection, start-transfer, and total timings.

If the origin response is compressed (`Content-Encoding: gzip/deflate/br/zstd`), the body is decoded before content-type detection/translation, and the encoding is recorded on the `Response` singleton so it can be re-applied before sending.

Response headers and body are written into the `Response` singleton.

### src/Translation.php

Sends the buffered HTML to `translate.linguise.com` using a `Boundary` (multipart/form-data) POST that includes the token, URL, requested language, client IP, user-agent, and optional editor/AI tokens. On success, decodes the JSON response, persists translated URL mappings (via `Defer`), and updates `Response`. On failure, issues a 307 redirect back to the non-translated page. Translation calls use `translation_connect_timeout` and `translation_timeout` (defaults 20 and 300 seconds; non-positive values fall back to those defaults) in both `_translate()` and `translateJson()`.

### src/Configuration.php (singleton)

Internal runtime configuration singleton. All private properties with strict defaults. Values are injected via `set()` after the user-editable `Configuration.php` files are loaded. Properties include: `token`, `cms`, `cache_max_size`, `cache_time_check`, `debug`, DB credentials, server host/port, language lists, etc.

### Configuration.php (root — user-editable)

The file the site owner edits. A class `\Linguise\Script\Configuration` with `public static` properties. Methods prefixed `on` are registered as Hook callbacks. `ConfigurationLocal.php` is an optional override for local/dev environments (same structure).

### src/Request.php

Singleton that parses the inbound request: protocol, hostname, path, query string, trailing slashes, language code from `$_GET['linguise_language']`. Implements CMS-specific base-directory detection for WordPress, Joomla, Laravel, Magento, and others.

### src/Response.php

Singleton that accumulates page content, HTTP status code, headers, redirect URL, content type, and cookies from the origin or translation server. `end()` flushes everything to the client. On PHP 7.3+, emitted cookies preserve the `SameSite` attribute parsed from origin `Set-Cookie` headers. When a content encoding was tracked from the origin, `end()` re-compresses the (translated) content with that encoding and emits the `Content-Encoding` header (unless `compress_response` is `false`).

### src/Cache.php

File-based translation cache. Files are stored as `{data_dir}/cache/{lang}_{md5($url)}.php`. Format v2 starts with the `<?php die(); ?>` guard, then one compact JSON metadata line and a newline, then the raw body: `[version, origin_content_md5_or_empty, status, content_type_code_or_string, saved_at]` where content type codes are `1` HTML (`text/html; charset=UTF-8`), `2` XML (`application/xml`, also from `text/xml`), `3` RSS (`application/rss+xml`), `4` XHTML (`application/xhtml+xml; charset=UTF-8`), `5` JSON (`application/json; charset=UTF-8`); unknown types are stored as a sanitized string. `save()` resolves status and Content-Type from `Response` (with body sniffing / translation result fallback), refuses non-200 responses in skip mode, writes atomically via a temporary file + rename, and calls `clear(true, 30)` first. `serve()` short-circuits the full pipeline on a cache hit (unless browser `Cache-Control: no-cache`/`no-store`/`max-age=0` or `Pragma: no-cache` headers are present, in which case it returns `false` after populating `_hash`/`_language`/`_content_hash` so `save()` still refreshes the cache); in skip mode it replays the stored status/Content-Type when `Response` has none. `load()` validates metadata strictly, verifies `hash_equals()` in normal mode, rejects non-200 entries and legacy v1 entries in skip mode, enforces `cache_skip_content_hash_ttl` (default 86400s; non-positive falls back to default) only in skip mode, accepts legacy 48-byte v1 entries only when skip mode is disabled, and updates `mtime` via `touch()` only on a valid hit. When `shouldSkipContentHash()` is true — i.e., `cache_skip_content_hash` is enabled and the URL does not match `cache_skip_content_hash_exclusions` — `serve()`/`load()` skip the `hash_equals()` check and require no origin response content so `Processor::run()` can skip `CurlRequest::makeRequest()` on URL-hash hits, while `computeContentHash()` populates `_content_hash` after a miss. `save()` is queued via `Defer` to run after the response is sent. `clear()` sorts files newest-first by `mtime` for LRU eviction, deleting the oldest entries once total size exceeds `cache_max_size` MB.

### src/Database.php

Facade singleton that selects the concrete driver (`Mysql` or `Sqlite`) at construction time based on the detected CMS and configuration. Reads CMS-native DB credentials from WordPress `wp-config.php` or Joomla `JConfig`. Exposes `saveUrls()`, `removeUrls()`, `getTranslatedUrl()`, `retrieveOtherParam()`, etc.

### src/OobeManager.php

Controls the first-run Out-of-Box Experience: collects password, optional token, and DB credentials; validates the DB connection; writes `ui-config.php`. Post-OOBE, `run()` renders the admin panel. Provides `clearCache()`, `clearDebug()`, `logout()`.

### src/Management.php

Handles admin dashboard POST actions: `updateConfig()`, `remoteUpdate()` (fetches config from API), `editorRun()`. Enforces CSRF verification and session authentication.

### src/Updater.php

Self-update logic: fetches `php_script_update.json` from the Linguise CDN, compares versions, downloads and extracts the zip, runs `AfterUpdate::afterUpdateRun()`.

Because the release zip only contains repository files, `update()` moves the base folder to a `_update_*` backup, unpacks the release in place, then moves back `Configuration.php`, the token-scoped data folder and the installation-only files listed in `getPreservedPaths()` (`ui-config.php`, `ConfigurationLocal.php`, `.databases/`, `debug.php`, `errors.php`, `certificates/etag.txt`, `certificates/time.txt`, and `certificates/cacert.pem` when the release does not ship one). If a preserved path cannot be restored the backup folder is kept on disk for manual recovery — it is only deleted on a fully clean update.

### src/Helper.php

Static utility class: IP detection, data-dir creation, URL building, language metadata, CSRF token helpers, constant definitions.

### src/Hook.php

Lightweight event system. `add($name, $class)` registers a single handler per event; `trigger($name)` invokes it; `wait($name)` is a blocking variant. Used for `onBeforeMakeRequest`, `onBeforeTranslationRequest`, etc.

### src/Boundary.php

Builds `multipart/form-data` request bodies for curl calls to the translation server.

### src/Certificates.php

Downloads and caches the CA certificate bundle (`cacert.pem`) for SSL verification. Refreshes daily/weekly.

### src/CmsDetect.php

Probes filesystem markers to auto-detect the installed CMS. Falls back to the `cms` config value if `auto` is not set.

### src/JsonWalker.php

Traverses JSON API responses (e.g., PrestaShop AJAX endpoints), wraps translatable values in `<linguise-fragment>` tags for the translation server, and re-extracts resulting translated values. Used by the PrestaShop platform adapter.

### src/Defer.php

Queues PHP callables to run in a `register_shutdown_function`, enabling cache writes and URL mapping persistence to happen after the HTTP response has been sent.

### src/Debug.php

Conditional file-based logger. Writes to `debug.php`. Supports verbosity levels 0–5 and IP-restricted logging.

### src/Session.php

PHP session wrapper for admin authentication. Provides `start()`, `hasSession()`, `generateCsrfToken()`, `verifyCsrfToken()`, `oobeComplete()`.

### src/SetCookie.php

Parses `Set-Cookie` header strings into structured objects (MIT-licensed, ported from Guzzle).

### src/Url.php

Translates redirect URLs by looking up translated path equivalents from the database.

### src/AfterUpdate.php

Hook called after a self-update completes. Currently a no-op placeholder for post-update logic.

## Namespace Structure

All source classes are under `Linguise\Script\Core` (PSR-4, mapped to `src/`). Template helpers are under `Linguise\Script\Core\Templates` (mapped to `src/templates/`). The user-facing `Configuration.php` uses `Linguise\Script`.

## Sharding / Storage

There is no sharded database architecture. Storage is either SQLite (default, file-based) or MySQL (WordPress, Joomla, or explicit config). Two logical tables:

- `urls` — translated URL mapping (source path → translated path per language)
- `other_params` — JSON option blobs (configuration snapshots)

Data files live in `{data_dir}/` which is token-scoped to prevent cross-domain leakage.
