<?php

namespace Linguise\Vendor\Linguise\Script\Core;

defined('LINGUISE_SCRIPT_TRANSLATION') or die(); // @codeCoverageIgnore

class CurlRequest
{
    /**
     * Reads JSON input from the request body, and seeks back to the start after reading.
     *
     * Include fixes for https://github.com/php/php-src/issues/9441
     *
     * @return array|null|false Decoded JSON, null if no JSON, false if fail to read
     */
    protected function readJSONInput()
    {
        if (isset($_SERVER['HTTP_CONTENT_TYPE']) && strpos($_SERVER['HTTP_CONTENT_TYPE'], 'application/json') === 0) {
            $stream = $this->openJsonInputStream();
            if ($stream === false) {
                return false;
            }

            // Check if it's seeked already.
            $pos = ftell($stream);
            if ($pos === 0) {
                // read to the end
                $memory = stream_get_contents($stream);
                if ($memory === false) {
                    // fail to read
                    // @codeCoverageIgnoreStart
                    fclose($stream);
                    return false;
                    // @codeCoverageIgnoreEnd
                }

                // Seek back to the start for further processing by other scripts
                fseek($stream, 0);
            } else {
                // Seeked already, move back to start
                $success = fseek($stream, 0);
                if ($success !== 0) {
                    // fail to seek
                    return false;
                }

                $memory = stream_get_contents($stream);
                if ($memory === false) {
                    // fail to read, seek back to original $pos
                    // @codeCoverageIgnoreStart
                    fseek($stream, $pos);
                    fclose($stream);
                    return false;
                    // @codeCoverageIgnoreEnd
                }

                // Seek back to the original position
                fseek($stream, $pos);
            }

            fclose($stream);
            $decoded_json = json_decode($memory, true);
            if ($decoded_json !== null) {
                return $decoded_json;
            }

            return null;
        }
    }

    /**
     * Opens the input stream for reading JSON data.
     *
     * @codeCoverageIgnore
     *
     * @return resource|false
     */
    protected function openJsonInputStream()
    {
        return fopen('php://input', 'r');
    }

    public function makeRequest()
    {
        session_write_close(); // Make sure to close session that could prevent curl to timeout
        $ch = curl_init();
        $input_headers = array();

        $skip_content_type = false;
        if (in_array($_SERVER['REQUEST_METHOD'], array('POST', 'PUT'))) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
            } else {
                curl_setopt($ch, CURLOPT_PUT, true);
            }

            $post_fields = array();

            if (!empty($_POST)) {
                foreach ($_POST as $post_name => $post_value) {
                    $post_fields[$post_name] = $post_value;
                }
            }

            $content_type = isset($_SERVER['HTTP_CONTENT_TYPE']) ? $_SERVER['HTTP_CONTENT_TYPE'] : (isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '');
            if (isset($_SERVER['CONTENT_TYPE']) && !isset($_SERVER['HTTP_CONTENT_TYPE']) && !empty($content_type)) {
                // Set HTTP_CONTENT_TYPE
                $_SERVER['HTTP_CONTENT_TYPE'] = $content_type;
            }

            if (count($post_fields) && !empty($content_type)) {
                if (strpos($content_type, 'application/json') === 0) {
                    Hook::trigger('onBeforePostFields', $post_fields);

                    $post_fields = json_encode($post_fields);
                } elseif (strpos($content_type, 'application/x-www-form-urlencoded') === 0) {
                    Hook::trigger('onBeforePostFields', $post_fields);

                    $post_fields = http_build_query($post_fields);
                } elseif (strpos($content_type, 'multipart/form-data') === 0) {
                    $boundary = new Boundary();
                    foreach ($post_fields as $post_field_name => $post_field_value) {
                        $boundary->addPostFields($post_field_name, $post_field_value);
                    }

                    // Add file here
                    if (!empty($_FILES)) {
                        $this->addFilesToBoundary($boundary, $_FILES);
                    }

                    Hook::trigger('onBeforePostFields', $boundary);

                    $post_fields = $boundary->getContent();
                    $input_headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary->getBoundary();
                    $skip_content_type = true;
                }
                curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
            } else if (count($post_fields)) {
                // fallback for empty HTTP_CONTENT_TYPE variable
                $post_fields = http_build_query($post_fields);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
            } else if (!count($post_fields) && strpos($content_type, 'application/json') === 0) {
                // handling for JSON content type, check if the $post_fields is empty and if the content type is application/json(; charset=UTF-8)
                $json_data = $this->readJSONInput();
                if (!empty($json_data)) {
                    // Valid JSON
                    $post_fields = json_encode($json_data);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
                }
            }
            //fixme: handle x-www-form-urlencoded  form-data and raw https://www.w3.org/TR/html401/interact/forms.html#h-17.13.4.1
        }

        $url = Request::getInstance()->getNonTranslatedUrl();

        Debug::log('Requesting website url ' . $url);

        foreach ($_SERVER as $header_name => $header_value) {
            if (substr($header_name, 0, 5) !== 'HTTP_') {
                continue;
            }

            if ($skip_content_type && $header_name === 'HTTP_CONTENT_TYPE') {
                continue;
            }

            if (in_array($header_name, array('HTTP_HOST', 'HTTP_ACCEPT_ENCODING', 'HTTP_CONTENT_LENGTH', 'HTTP_VIA'))) {
                continue;
            }

            if ($header_name === 'HTTP_ACCEPT') {
                // Markdown can't be translated; strip text/markdown media ranges
                // while preserving other acceptable types and quality weights.
                if (!preg_match('@[\w.+*-]+/[\w.+*-]+@', $header_value)) {
                    Debug::log('Dropping unsupported Accept header: ' . $header_value, 1);
                    continue;
                }

                $filtered_ranges = array_values(array_filter(
                    array_map('trim', preg_grep('#^\s*text/markdown\b#i', explode(',', $header_value), PREG_GREP_INVERT)),
                    function ($range) {
                        return $range !== '';
                    }
                ));
                $filtered_accept = !empty($filtered_ranges) ? implode(', ', $filtered_ranges) : 'text/html';

                if (trim($header_value) !== $filtered_accept) {
                    Debug::log('Adjusted Accept header "' . $header_value . '" to "' . $filtered_accept . '"', 1);
                }

                $input_headers[] = 'Accept: ' . $filtered_accept;
                continue;
            }

            $input_headers[] = str_replace(' ', '-', ucwords(str_replace('_', ' ', strtolower(substr($header_name, 5))))) . ': ' . $header_value;
        }

        $additional_headers = [];
        Hook::trigger('onBeforeRequestHeaders', $additional_headers);
        if (is_array($additional_headers) && count($additional_headers)) {
            foreach ($additional_headers as $header_name => $header_value) {
                if (is_string($header_value) || is_numeric($header_value) || is_float($header_value) || is_int($header_value)) {
                    $input_headers[] = $header_name . ': ' . $header_value;
                }
            }
        }

        Hook::trigger('onAfterRequestHeaders', $input_headers); // allow user to modify headers

        $input_headers[] = 'Linguise-Original-Language: ' . preg_replace('/[^a-zA-Z-]/', '', Request::getInstance()->getLanguage());

        // Add real user IP
        $input_headers[] = 'X-Forwarded-For: ' . Helper::getIpAddress();

        $reparsed_url = parse_url($url);
        if (!empty($reparsed_url)) {
            $url = Helper::buildUrl($reparsed_url, true);
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        if (Configuration::getInstance()->get('server_ip') !== null) {
            curl_setopt($ch, CURLOPT_CONNECT_TO, [Request::getInstance()->getHostname() . ':' . Configuration::getInstance()->get('server_port') . ':' . Configuration::getInstance()->get('server_ip') . ':' . Configuration::getInstance()->get('server_port')]); // fixme: only available from php 7.0
        }
        $origin_connect_timeout = (int)Configuration::getInstance()->get('origin_connect_timeout');
        if ($origin_connect_timeout <= 0) {
            $origin_connect_timeout = 5;
        }
        $origin_timeout = (int)Configuration::getInstance()->get('origin_timeout');
        if ($origin_timeout <= 0) {
            $origin_timeout = 15;
        }
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $origin_connect_timeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $origin_timeout);
        curl_setopt($ch, CURLOPT_NOSIGNAL, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $input_headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        if (Configuration::getInstance()->get('dl_certificates') === true) {
            curl_setopt($ch, CURLOPT_CAINFO, Certificates::getInstance()->getPath());
        }
        if (Configuration::getInstance()->get('force_ipv4') === true
            && defined('CURLOPT_IPRESOLVE')
            && defined('CURL_IPRESOLVE_V4')) {
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }

        $curl_multi = CurlMulti::getInstance();
        $curl_multi->addRequest(Cache::getInstance());
        $curl_multi->addRequest(Certificates::getInstance());
        $curl_multi->executeRequests();

        $time_start = microtime(true);
        $curl_response = curl_exec($ch);
        Debug::timing('Curl website request took %s', $time_start);
        $curl_info = curl_getinfo($ch);
        Debug::log(
            'Origin request details: primary IP ' . ($curl_info['primary_ip'] ?? 'unknown')
            . ', connect time ' . ($curl_info['connect_time'] ?? 'unknown')
            . ', start transfer time ' . ($curl_info['starttransfer_time'] ?? 'unknown')
            . ', total time ' . ($curl_info['total_time'] ?? 'unknown'),
            2
        );
        $header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = substr($curl_response, 0, $header_size);
        $body = substr($curl_response, $header_size);
        $redirected_url = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $response = Response::getInstance();

        if ($response_code === 0) {
            $response->setRedirect($url);
            Debug::log('Failed to retrieve website data, redirect to ' . $url . '. Error was :' . curl_error($ch));
            Debug::saveError('Failed to retrieve website data, redirect to ' . $url . '. Error was :' . curl_error($ch));
            $response->end();
        }

        // Add actual request headers
        foreach (explode("\r\n", $headers) as $index => $header) {
            if ($index === 0) {
                continue;
            }
            if ($header === '') {
                continue;
            }

            $header_parts = explode(':', $header, 2);

            if (count($header_parts) !== 2) {
                continue;
            }

            $response->addHeader($header_parts[0], ltrim($header_parts[1]));
        }

        // Decode the response body if the origin sent it compressed (gzip, br, ...).
        // This must happen before content-type detection so a compressed HTML, XML
        // or JSON payload can still be recognised and translated. The encoding is
        // remembered so the response can be re-compressed before being sent.
        $content_encoding = $response->getHeader('Content-Encoding');
        if (!empty($content_encoding)) {
            $decoded_body = $this->decodeContentEncoding($body, $content_encoding);
            if ($decoded_body !== null) {
                $body = $decoded_body;
                $response->setContentEncoding($content_encoding);
            }
        }
        Debug::log('Content encoding: ' . $content_encoding);

        $content_type = $response->getHeader('Content-Type');
        if (empty($content_type)) {
            // Determine if we need to translate the response
            if (empty($body)) {
                // Failed to retrieve content, we cannot determine the content type
                $response->setResponseCode($response_code);
                $response->setContent($body);
                Debug::log('Failed to retrieve content, cannot determine content type. Response code: ' . $response_code);
                Debug::saveError('Failed to retrieve content, cannot determine content type. Response code: ' . $response_code);
                return $response->end();
            }

            // Try to guess content type from body
            if (strpos($body, '<!DOCTYPE html>') === 0 || strpos($body, '<html') === 0) {
                $content_type = 'text/html; charset=UTF-8';
            } elseif (strpos($body, '<?xml') === 0 || strpos($body, '<rss') === 0) {
                $content_type = 'application/xml; charset=UTF-8';
            } elseif (strpos($body, '{') === 0 && strpos($body, '}') !== false) {
                $content_type = 'application/json; charset=UTF-8';
            }

            if (empty($content_type)) {
                // Still no content type, we cannot determine the content type
                $response->setResponseCode($response_code);
                $response->setContent($body);
                Debug::log('Failed to retrieve content, cannot determine content type. Response code: ' . $response_code);
                Debug::saveError('Failed to retrieve content, cannot determine content type. Response code: ' . $response_code);
                return $response->end();
            }
        }

        $content_type = explode(';', $content_type)[0];

        // Check if JSON response (include utf-8 charset)
        $json_translate = Hook::wait('onJsonShouldTranslate');
        if ($response_code === 200 && strpos($content_type, 'application/json') === 0 && $json_translate !== true) {
            $response->setResponseCode($response_code);
            $response->setContent($body);
            // So in Configuration[Local] we can modify JSON response if we want.
            Hook::trigger('onJsonResponse');
            return $response->end();
        }

        if ($response_code !== 304 && (!in_array($content_type, ['text/html', 'application/xhtml+xml', 'application/xml', 'text/xml', 'application/rss+xml']) && $json_translate !== true)) {
            $response->setRedirect($url);
            Debug::log('Content type not translatable ' . $content_type);
            Debug::saveError('Content type not translatable ' . $content_type);
            return $response->end();
        }

        $response->setResponseCode($response_code);
        $response->setContent($body);
        Debug::log('Response code: ' . $response_code);
        Debug::log('Original content retrieved: ' . PHP_EOL . '######################' . PHP_EOL . $body . PHP_EOL . '######################', 5);

        $curl_multi->waitRequests();

        if ($redirected_url) {
            Debug::log('Website redirect to ' . $redirected_url);

            if (!$response->hasHeader('Linguise-Translated-Redirect')) {
                // The url given is not a multilingual url, we need to translate it first
                $redirected_url = Url::translateUrl($redirected_url);
            }

            $response->setRedirect($redirected_url);
            Hook::trigger('onBeforeRedirect');
            $response->end();
        }
    }

    /**
     * Decode a response body based on the value of the Content-Encoding header.
     *
     * Content-Encoding may list several encodings (e.g. "gzip, br"), applied in
     * order, so they are decoded in reverse. The body is left untouched when the
     * encoding is unknown, unsupported by PHP, or the payload cannot be
     * decompressed.
     *
     * @param string $body     Raw (possibly compressed) response body
     * @param string $encoding Content-Encoding header value
     * @return string|null Decoded body, or null if nothing could be decoded
     */
    protected function decodeContentEncoding($body, $encoding)
    {
        $encodings = array_reverse(array_map('trim', explode(',', $encoding)));

        foreach ($encodings as $current_encoding) {
            $current_encoding = strtolower($current_encoding);

            if ($current_encoding === 'identity') {
                continue;
            }

            $decoded = $this->decodeSingleContentEncoding($body, $current_encoding);
            if ($decoded === null) {
                return null;
            }

            $body = $decoded;
        }

        return $body;
    }

    /**
     * Decode a body encoded with a single Content-Encoding token.
     *
     * @param string $body     Encoded response body
     * @param string $encoding Single lowercase encoding token
     * @return string|null Decoded body, or null when decoding is not possible
     */
    protected function decodeSingleContentEncoding($body, $encoding)
    {
        switch ($encoding) {
            case 'gzip':
            case 'x-gzip':
                if (function_exists('gzdecode')) {
                    $decoded = @gzdecode($body);
                    if ($decoded !== false) {
                        return $decoded;
                    }
                }

                return null;

            case 'deflate':
                // RFC 2616 defines "deflate" as a zlib-wrapped stream, but some
                // servers send a raw deflate stream; try both.
                $decoded = @gzuncompress($body);
                if ($decoded === false) {
                    $decoded = @gzinflate($body);
                }

                return $decoded === false ? null : $decoded;

            case 'br':
                if (function_exists('brotli_uncompress')) {
                    // call_user_func avoids a static-analysis "undefined function"
                    // warning when the optional brotli extension is not installed.
                    $decoded = @call_user_func('brotli_uncompress', $body);
                    if ($decoded !== false) {
                        return $decoded;
                    }
                }

                return null;

            case 'zstd':
                if (function_exists('zstd_uncompress')) {
                    // call_user_func avoids a static-analysis "undefined function"
                    // warning when the optional zstd extension is not installed.
                    $decoded = @call_user_func('zstd_uncompress', $body);
                    if ($decoded !== false) {
                        return $decoded;
                    }
                }

                return null;

            default:
                return null;
        }
    }

    /**
     * Add uploaded files to the multipart boundary.
     *
     * @param Boundary $boundary
     * @param array    $files    Usually $_FILES
     * @return void
     */
    public function addFilesToBoundary(Boundary $boundary, array $files)
    {
        foreach ($files as $field_name => $file_value) {
            if (!isset($file_value['tmp_name'])) {
                continue;
            }

            $this->addBoundaryFiles(
                $boundary,
                $field_name,
                isset($file_value['name']) ? $file_value['name'] : null,
                $file_value['tmp_name'],
                isset($file_value['type']) ? $file_value['type'] : null
            );
        }
    }

    /**
     * Recursively add a (possibly nested) file field to the boundary.
     *
     * @param Boundary $boundary
     * @param string   $field_name Current bracketed field name
     * @param mixed    $name       Original filename(s), mirrors $tmp_name shape
     * @param mixed    $tmp_name   Temp path string, or nested array of them
     * @param mixed    $type       Mime type(s), mirrors $tmp_name shape
     * @return void
     */
    private function addBoundaryFiles(Boundary $boundary, $field_name, $name, $tmp_name, $type)
    {
        if (is_array($tmp_name)) {
            foreach ($tmp_name as $key => $sub_tmp_name) {
                $sub_name = (is_array($name) && array_key_exists($key, $name)) ? $name[$key] : null;
                $sub_type = (is_array($type) && array_key_exists($key, $type)) ? $type[$key] : null;
                $this->addBoundaryFiles($boundary, $field_name . '[' . $key . ']', $sub_name, $sub_tmp_name, $sub_type);
            }
            return;
        }

        if (!is_string($tmp_name) || $tmp_name === '') {
            return;
        }

        $prefer_name = (is_string($name) && $name !== '') ? $name : null;
        $prefer_type = (is_string($type) && $type !== '') ? $type : null;
        $boundary->addPostFile($field_name, $tmp_name, $prefer_name, $prefer_type);
    }
}
