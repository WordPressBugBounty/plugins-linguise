<?php

namespace Linguise\Vendor\Linguise\Script\Core;

defined('LINGUISE_SCRIPT_TRANSLATION') or die(); // @codeCoverageIgnore

class Cache
{
    const FILE_HEADER = '<?php die(); ?>';
    const HEADER_LENGTH = 48; // legacy v1: 15-byte PHP guard + 32-char MD5 + "\n"
    const FORMAT_VERSION = 2;
    const DEFAULT_CONTENT_TYPE = 'text/html; charset=UTF-8';
    const DEFAULT_SKIP_CONTENT_HASH_TTL = 86400;

    const CONTENT_TYPE_HTML = 1;
    const CONTENT_TYPE_XML = 2;
    const CONTENT_TYPE_RSS = 3;
    const CONTENT_TYPE_XHTML = 4;
    const CONTENT_TYPE_JSON = 5;

    /**
     * @var Cache|null
     */
    private static $_instance = null;

    /**
     * Hash of the requested URL
     *
     * @var null|string
     */
    private $_hash = null;

    /**
     * Hash of the original content retrieved from untranslated page
     *
     * @var null|string
     */
    private $_content_hash = null;

    /**
     * @var null|string
     */
    private $_content = null;

    /**
     * @var null|string
     */
    private $_language = null;

    /**
     * @var int HTTP status stored with the cached entry
     */
    private $_status = 200;

    /**
     * @var string Content-Type stored with the cached entry
     */
    private $_content_type = 'text/html; charset=UTF-8';

    /**
     * @var string The action parameter to use in request
     */
    public $_action = 'clear-cache';

    /**
     * Retrieve singleton instance
     *
     * @return Cache
     */
    public static function getInstance()
    {
        if (is_null(self::$_instance)) {
            self::$_instance = new Cache();
        }

        return self::$_instance;
    }

    public function getPath()
    {
        Helper::prepareDataDir();
        return Configuration::getInstance()->get('data_dir') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR;
    }

    /**
     * Determine whether content hash checking should be skipped for the current request.
     *
     * @return bool
     */
    public function shouldSkipContentHash()
    {
        if (!Configuration::getInstance()->get('cache_skip_content_hash')) {
            return false;
        }

        return !$this->isUrlExcludedFromContentHashSkip();
    }

    /**
     * Check whether the current request URL matches any exclusion rule for content hash skipping.
     *
     * @return bool
     */
    protected function isUrlExcludedFromContentHashSkip()
    {
        $raw = Configuration::getInstance()->get('cache_skip_content_hash_exclusions');
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }

        $entries = preg_split('/[\r\n,]+/', $raw);
        if (!is_array($entries)) {
            return false; // @codeCoverageIgnore
        }

        $request = Request::getInstance();
        $pathname = $request->getPathname();
        if ($pathname === '') {
            $pathname = '/';
        }
        $language = $request->getLanguage();
        $lang_pathname = $language !== ''
            ? '/' . $language . ($pathname === '/' ? '/' : '/' . ltrim($pathname, '/'))
            : $pathname;
        $query = $request->getQuery(true);
        $full_url = $request->getRequestedUrl();

        foreach ($entries as $entry) {
            $pattern = trim($entry);
            if ($pattern === '') {
                continue;
            }

            if (preg_match('/^https?:\/\//i', $pattern)) {
                if (strpos($pattern, '*') !== false) {
                    $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';
                    if (preg_match($regex, $full_url)) {
                        return true;
                    }
                } elseif ($full_url === $pattern || rtrim($full_url, '/') === rtrim($pattern, '/')) {
                    return true;
                }
                continue;
            }

            $pattern = '/' . ltrim($pattern, '/');

            if (strpos($pattern, '?') !== false) {
                $path_with_query = $pathname . $query;
                $lang_path_with_query = $lang_pathname . $query;
                if (strpos($pattern, '*') !== false) {
                    $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
                    if (preg_match($regex, $path_with_query) || preg_match($regex, $lang_path_with_query)) {
                        return true;
                    }
                } elseif ($path_with_query === $pattern || $lang_path_with_query === $pattern) {
                    return true;
                }
                continue;
            }

            if ($pattern === '/') {
                if (rtrim($pathname, '/') === '') {
                    return true;
                }
                continue;
            }

            if (strpos($pattern, '*') !== false) {
                $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
                if (preg_match($regex, $pathname) || preg_match($regex, $lang_pathname)) {
                    return true;
                }
                continue;
            }

            $trimmed_pattern = rtrim($pattern, '/');
            if (rtrim($pathname, '/') === $trimmed_pattern || rtrim($lang_pathname, '/') === $trimmed_pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the skip-mode cache TTL in seconds.
     *
     * Non-positive or empty values fall back to the default so skip mode entries
     * never stay served indefinitely.
     *
     * @return int
     */
    protected function getSkipContentHashTtl()
    {
        $ttl = Configuration::getInstance()->get('cache_skip_content_hash_ttl');
        if ($ttl === null || $ttl === '') {
            return self::DEFAULT_SKIP_CONTENT_HASH_TTL;
        }

        $ttl = (int)$ttl;
        if ($ttl <= 0) {
            return self::DEFAULT_SKIP_CONTENT_HASH_TTL;
        }

        return $ttl;
    }

    /**
     * Map a stored content type code to its canonical Content-Type header.
     *
     * @param int $code
     * @return string|null
     */
    protected function contentTypeHeaderFromCode($code)
    {
        switch ($code) {
            case self::CONTENT_TYPE_HTML:
                return 'text/html; charset=UTF-8';
            case self::CONTENT_TYPE_XML:
                return 'application/xml';
            case self::CONTENT_TYPE_RSS:
                return 'application/rss+xml';
            case self::CONTENT_TYPE_XHTML:
                return 'application/xhtml+xml; charset=UTF-8';
            case self::CONTENT_TYPE_JSON:
                return 'application/json; charset=UTF-8';
            default:
                return null;
        }
    }

    /**
     * Validate and trim a raw Content-Type value.
     *
     * @param mixed $raw
     * @return string|null
     */
    protected function sanitizeRawContentType($raw)
    {
        if (!is_string($raw)) {
            return null;
        }

        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 255 || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return null;
        }

        if (!preg_match('~^[A-Za-z0-9!#$&^_.+-]+/[A-Za-z0-9!#$&^_.+-]+(?:\s*;[^\r\n]*)?$~', $raw)) {
            return null;
        }

        return $raw;
    }

    /**
     * Convert a Content-Type header into its compact metadata representation.
     *
     * Known translatable types become an integer code; unknown types are kept
     * as a sanitized string so custom hooks do not lose the original value.
     *
     * @param mixed $raw
     * @return int|string|null
     */
    protected function normalizeContentType($raw)
    {
        $sanitized = $this->sanitizeRawContentType($raw);
        if ($sanitized === null) {
            return null;
        }

        $base = strtolower(trim(explode(';', $sanitized)[0]));
        switch ($base) {
            case 'text/html':
                return self::CONTENT_TYPE_HTML;
            case 'application/xml':
            case 'text/xml':
                return self::CONTENT_TYPE_XML;
            case 'application/rss+xml':
                return self::CONTENT_TYPE_RSS;
            case 'application/xhtml+xml':
                return self::CONTENT_TYPE_XHTML;
            case 'application/json':
                return self::CONTENT_TYPE_JSON;
            default:
                return $sanitized;
        }
    }

    /**
     * Decode the content type stored in a v2 metadata array.
     *
     * @param mixed $field
     * @return string|null
     */
    protected function decodeContentTypeField($field)
    {
        if (is_int($field)) {
            return $this->contentTypeHeaderFromCode($field);
        }

        if (is_string($field)) {
            return $this->sanitizeRawContentType($field);
        }

        return null;
    }

    /**
     * Guess the Content-Type from the response body when no header is available.
     *
     * @param string $content
     * @return int|string
     */
    protected function sniffContentType($content)
    {
        if (!is_string($content) || $content === '') {
            return self::CONTENT_TYPE_HTML;
        }

        $prefix = substr($content, 0, 1024);
        if (substr($prefix, 0, 3) === "\xEF\xBB\xBF") {
            $prefix = substr($prefix, 3);
        }
        $prefix = ltrim($prefix);
        if ($prefix === '') {
            return self::CONTENT_TYPE_HTML;
        }

        $lower = strtolower($prefix);
        if (strpos($lower, '<!doctype html') === 0 || strpos($lower, '<html') === 0) {
            return self::CONTENT_TYPE_HTML;
        }

        if (strpos($lower, '<?xml') === 0) {
            return strpos($lower, '<rss') !== false ? self::CONTENT_TYPE_RSS : self::CONTENT_TYPE_XML;
        }

        if (strpos($lower, '<rss') === 0) {
            return self::CONTENT_TYPE_RSS;
        }

        if (strpos($lower, '<urlset') === 0 || strpos($lower, '<sitemapindex') === 0 || strpos($lower, '<sitemap') === 0) {
            return self::CONTENT_TYPE_XML;
        }

        $first = substr($prefix, 0, 1);
        if ($first === '{' || $first === '[') {
            return self::CONTENT_TYPE_JSON;
        }

        return self::CONTENT_TYPE_HTML;
    }

    /**
     * Resolve the content type to store for the current response.
     *
     * @param Response $response
     * @param string   $content
     * @return int|string
     */
    protected function resolveContentTypeField($response, $content)
    {
        $normalized = $this->normalizeContentType($response->getHeader('Content-Type'));
        if ($normalized !== null) {
            return $normalized;
        }

        if (method_exists($response, 'getContentType')) {
            $normalized = $this->normalizeContentType($response->getContentType());
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return $this->sniffContentType($content);
    }

    /**
     * Compute and store the MD5 hash of the current Response content.
     *
     * @return bool True if content was present and hashed, false otherwise
     */
    public function computeContentHash()
    {
        $content = Response::getInstance()->getContent();
        if (!$content) {
            return false;
        }

        $this->_content_hash = md5(extension_loaded('mbstring') ? mb_convert_encoding($content, 'UTF-8', 'UTF-8') : $content);
        return true;
    }

    /**
     * Check whether browser request headers ask to bypass cached responses.
     *
     * @return bool
     */
    protected function shouldBypassFromHeaders()
    {
        if (!empty($_SERVER['HTTP_CACHE_CONTROL']) && is_string($_SERVER['HTTP_CACHE_CONTROL'])) {
            $directives = array_map('trim', explode(',', strtolower($_SERVER['HTTP_CACHE_CONTROL'])));
            foreach ($directives as $directive) {
                if ($directive === 'no-cache' || $directive === 'no-store' || preg_match('/^max-age\s*=\s*0+$/', $directive)) {
                    return true;
                }
            }
        }

        if (!empty($_SERVER['HTTP_PRAGMA']) && is_string($_SERVER['HTTP_PRAGMA'])) {
            $directives = array_map('trim', explode(',', strtolower($_SERVER['HTTP_PRAGMA'])));
            if (in_array('no-cache', $directives, true)) {
                return true;
            }
        }

        return false;
    }

    public function serve()
    {
        $config = Configuration::getInstance();
        $skip_content_hash = $this->shouldSkipContentHash();
        $response = Response::getInstance();

        $content = $response->getContent();

        if (!$content && !$skip_content_hash) {
            return false;
        }

        $request = Request::getInstance();
        if ($config->get('cache_ignore_parameters')) {
            $always_raw = $config->get('cache_params_always_included') ?? '';
            $always_included = array_values(array_filter(array_map('trim', explode(',', $always_raw))));
            $url = $request->getRequestedUrlFilteredQuery($always_included);
        } else {
            $url = $request->getRequestedUrl();
        }

        $this->_hash = md5($url);
        if ($content) {
            $this->_content_hash = md5(extension_loaded('mbstring') ? mb_convert_encoding($content, 'UTF-8', 'UTF-8') : $content);
        } else {
            $this->_content_hash = null;
        }

        $language = $request->getLanguage();

        if (!preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/', $language)) {
            // Some characters are not allowed skip
            return false;
        }

        $this->_language = $language;

        if ($this->shouldBypassFromHeaders()) {
            Debug::log('Bypassing cache due to browser request headers');
            return false;
        }

        if (!$this->load()) {
            return false; // @codeCoverageIgnore
        }

        $response->setContent($this->_content);
        if ($skip_content_hash) {
            $response->setResponseCode($this->_status, false);
        } else {
            $response->setResponseCode(200, false);
        }
        if (!$response->hasHeader('Content-Type')) {
            $response->addHeader(
                'Content-Type',
                $skip_content_hash ? $this->_content_type : self::DEFAULT_CONTENT_TYPE
            );
        }

        $response->end();
        return true;
    }

    protected function load()
    {
        $skip_content_hash = $this->shouldSkipContentHash();

        if (!$this->_hash || !$this->_language || (!$skip_content_hash && !$this->_content_hash)) {
            return false;
        }

        $cache_file = Configuration::getInstance()->get('data_dir') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . $this->_language . '_' . $this->_hash . '.php';

        if (!file_exists($cache_file)) {
            return false;
        }

        Debug::log('Loading cache with hash: ' . $this->_hash . ' and language: ' . $this->_language);
        $raw = file_get_contents($cache_file);
        if ($raw === false) {
            return false;
        }

        $guard_length = strlen(self::FILE_HEADER);
        if (strlen($raw) < $guard_length + 2 || substr($raw, 0, $guard_length) !== self::FILE_HEADER) {
            return false;
        }

        $content = '';
        $status = 200;
        $content_type = self::DEFAULT_CONTENT_TYPE;
        $saved_at = null;
        $stored_hash = '';

        if ($raw[$guard_length] === '[') {
            $newline = strpos($raw, "\n", $guard_length);
            if ($newline === false) {
                return false;
            }

            $meta_raw = substr($raw, $guard_length, $newline - $guard_length);
            $meta = json_decode($meta_raw, true);
            if (!is_array($meta) || array_keys($meta) !== range(0, 4)) {
                return false;
            }

            if (!is_int($meta[0]) || $meta[0] !== self::FORMAT_VERSION) {
                return false;
            }

            if (!is_string($meta[1]) || strlen($meta[1]) > 64) {
                return false;
            }
            $stored_hash = $meta[1];
            if ($stored_hash !== '' && !preg_match('/^[0-9a-f]{32}$/', $stored_hash)) {
                return false;
            }

            if (!$skip_content_hash) {
                if ($stored_hash === '' || !hash_equals($this->_content_hash, $stored_hash)) {
                    return false;
                }
            }

            if (!is_int($meta[2]) || $meta[2] < 100 || $meta[2] > 599) {
                return false;
            }
            $status = $meta[2];
            if ($skip_content_hash && $status !== 200) {
                return false;
            }

            $decoded_content_type = $this->decodeContentTypeField($meta[3]);
            if ($decoded_content_type === null) {
                return false;
            }
            $content_type = $decoded_content_type;

            if (!is_int($meta[4]) || $meta[4] <= 0) {
                return false;
            }
            $saved_at = $meta[4];
            if ($skip_content_hash && (time() - $saved_at) > $this->getSkipContentHashTtl()) {
                return false;
            }

            $content = substr($raw, $newline + 1);
        } else {
            // Legacy v1 fixed header is accepted in normal mode only.
            // Skip mode rejects it because it carries no status, content type or timestamp.
            if ($skip_content_hash) {
                return false;
            }

            if (strlen($raw) < self::HEADER_LENGTH || $raw[self::HEADER_LENGTH - 1] !== "\n") {
                return false;
            }

            $stored_hash = substr($raw, $guard_length, 32);
            if (!preg_match('/^[0-9a-f]{32}$/', $stored_hash)) {
                return false;
            }

            if (!hash_equals($this->_content_hash, $stored_hash)) {
                return false;
            }

            $content = substr($raw, self::HEADER_LENGTH);
        }

        if ($content === '') {
            return false;
        }

        // Update cache file modified time only on a valid cache hit
        touch($cache_file);

        $this->_content = $content;
        $this->_status = $status;
        $this->_content_type = $content_type;
        $this->_saved_at = $saved_at;

        return true;
    }

    public function save()
    {
        $skip_content_hash = $this->shouldSkipContentHash();
        if (!$this->_hash || !$this->_language || (!$skip_content_hash && !$this->_content_hash)) {
            return false;
        }

        Debug::log('Saving cache with hash: ' . $this->_hash . ' and language: ' . $this->_language);
        $response = Response::getInstance();

        $content = $response->getContent();

        if (!$content) {
            return false;
        }

        $response_code = $response->getResponseCode();
        $status = $response_code === null ? 200 : (int)$response_code;
        if ($skip_content_hash && $status !== 200) {
            Debug::log('Not saving skip-mode cache for response code: ' . $status);
            return false;
        }

        $content_type_field = $this->resolveContentTypeField($response, $content);
        if ($content_type_field === null) {
            $content_type_field = self::CONTENT_TYPE_HTML;
        }

        $stored_hash = $skip_content_hash ? '' : $this->_content_hash;
        $metadata = json_encode([
            self::FORMAT_VERSION,
            $stored_hash,
            $status,
            $content_type_field,
            time(),
        ], JSON_UNESCAPED_SLASHES);
        if ($metadata === false) {
            return false; // @codeCoverageIgnore
        }
        $metadata = str_replace(["\r", "\n"], '', $metadata);

        $cache_path = $this->getPath();
        $cache_file = $cache_path . $this->_language . '_' . $this->_hash . '.php';

        if (!file_exists($cache_path)) {
            mkdir($cache_path, 0766, true);
        }

        // Run clear first
        $this->clear(true, 30); // aggresive 30s cache time check

        $payload = self::FILE_HEADER . $metadata . "\n" . $content;
        $temporary_file = $cache_file . '.tmp' . (int)getmypid();
        if (@file_put_contents($temporary_file, $payload) !== false) {
            if (@rename($temporary_file, $cache_file)) {
                return true;
            }
            @unlink($temporary_file);
        }

        return file_put_contents($cache_file, $payload) !== false;
    }

    /**
     * Internal method to check if the cache should be cleared based on the last cleared time and the cache time check defined in configuration
     *
     * @param int $cache_time_check The time in seconds to check if the cache should be cleared or not
     *
     * @return boolean
     */
    private function internalShouldBeExecuted($cache_time_check)
    {
        $cache_info_file = $this->getPath() . 'clear.txt';

        if (file_exists($cache_info_file)) {
            $last_cleared = file_get_contents($cache_info_file);
            if ($last_cleared === false) {
                // If we cannot read the file, consider it as not cleared
                return true; // @codeCoverageIgnore
            }

            // Strip then cast to int
            $last_cleared = (int)trim($last_cleared);
            if (time() - $last_cleared < $cache_time_check) {
                // Cache was cleared recently, skip
                return false;
            }
        }

        // too old, we can clear it again
        return true;
    }

    /**
     * Check if the request to launch this task should be executed or not
     *
     * @return bool
     */
    public function shouldBeExecuted()
    {
        if (!Configuration::getInstance()->get('cache_enabled')) {
            return false;
        }

        $cache_time_check = Configuration::getInstance()->get('cache_time_check') ?? 600;
        // cast to int
        $cache_time_check = (int)$cache_time_check;
        return $this->internalShouldBeExecuted($cache_time_check);
    }

    /**
     * Clear cache files until the total size is under the limit defined in configuration
     *
     * @param boolean $no_output Whether to output the response or not, set to true when this method is not called from web request
     * @param boolean $real_timing The real timing to check if the cache should be cleared or not, used for testing purposes
     */
    public function clear($no_output = false, $real_timing = null)
    {
        if ($real_timing !== null && !$this->internalShouldBeExecuted($real_timing)) {
            return;
        } elseif ($real_timing === null && !$this->shouldBeExecuted()) {
            return;
        }

        $cache_path = $this->getPath();

        $files = glob($cache_path . '*.php');
        if (!is_array($files)) {
            $files = []; // @codeCoverageIgnore
        }

        $mtimes = [];
        foreach ($files as $file) {
            $mtimes[$file] = @filemtime($file); // Silent error if the file does not exist or is not readable
        }

        // Sort newest first (descending mtime) so LRU entries at the tail are evicted
        usort($files, function ($x, $y) use ($mtimes) {
            $x_mtime = $mtimes[$x];
            $y_mtime = $mtimes[$y];
            if ($x_mtime === false && $y_mtime === false) {
                return 0; // @codeCoverageIgnore
            }
            if ($x_mtime === false) {
                return 1; // @codeCoverageIgnore
            }
            if ($y_mtime === false) {
                return -1; // @codeCoverageIgnore
            }
            return $y_mtime <=> $x_mtime;
        });

        $max_size = Configuration::getInstance()->get('cache_max_size') * 1024 * 1024;
        $total_size = 0;
        $total_cleared = 0;
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $size = @filesize($file); // Silent the error if the file does not exist or is not readable
            if ($size === false) {
                // If we cannot get the size, skip this file
                continue; // @codeCoverageIgnore
            }
            $total_size += $size;
            if ($total_size > $max_size) {
                $total_cleared += $size;
                @unlink($file); // silent the error if the file cannot be deleted
                continue;
            }
        }

        file_put_contents($cache_path . 'clear.txt', time());

        if ($no_output) {
            return;
        }

        $response = Response::getInstance();
        $response->setResponseCode(200, false);
        $response->setContent('Cleared cache: ' . (int)($total_cleared / 1000) . 'kb');
        $response->end();
    }

    public function clearAll()
    {
        $total_cleared = 0;
        $cache_path = $this->getPath();
        $files = glob($cache_path . '*.php');
        if (!is_array($files)) {
            $files = []; // @codeCoverageIgnore
        }

        foreach ($files as $file) {
            if (!in_array($file, ['.', '..']) && is_file($file)) {
                $size = @filesize($file); // Silent the error if the file does not exist or is not readable
                if ($size === false) {
                    // If we cannot get the size, skip this file
                    continue; // @codeCoverageIgnore
                }
                $total_cleared += $size;
                @unlink($file); // Silent the error if the file cannot be deleted
            }
        }

        $response = Response::getInstance();
        if ($total_cleared > 0) {
            $response->setContent('Cleared cache: ' . (int)($total_cleared / 1000) . 'kb');
        } else {
            $response->setContent('Cache Empty!');
        }
        $response->setResponseCode(200, false);
        $response->end();
    }
}
