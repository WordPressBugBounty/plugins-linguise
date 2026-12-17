<?php
namespace Linguise\Vendor\Linguise\Script\Core;

defined('LINGUISE_SCRIPT_TRANSLATION') or die(); // @codeCoverageIgnore

class Processor {

    public static $version = LINGUISE_SCRIPT_TRANSLATION_VERSION;

    public function __construct($version = null)
    {
        if ($version !== 'null') {
            Processor::$version = $version;
        }

        if (!empty(Configuration::getInstance()->get('debug')) && Configuration::getInstance()->get('debug')) {
            if (is_int(Configuration::getInstance()->get('debug'))) {
                $verbosity = Configuration::getInstance()->get('debug');
            } else {
                $verbosity = 0;
            }
            Debug::enable($verbosity, Configuration::getInstance()->get('debug_ip'));
        }

        // Generate data folder name and create it if it doesn't exit
        Helper::prepareDataDir();

        // Finalize defer actions on shutdown
        // @codeCoverageIgnoreStart
        register_shutdown_function(function() {
            Defer::getInstance()->finalize();

            // A dropped connection must not surface as a fatal error after the
            // response has already been sent to the visitor.
            try {
                Database::getInstance()->close();
            } catch (\Throwable $error) {
                Debug::saveShutdownError('db-close', $error);
            }
        });
        // @codeCoverageIgnoreEnd
    }

    /**
     * Load the page and translate it
     */
    public function run()
    {
        if (!isset($_GET['linguise_language'])) {
            if (defined('LINGUISE_SCRIPT_TESTING') && LINGUISE_SCRIPT_TESTING) {
                // during testing, do not write to file
                return;
            }
            die(); // @codeCoverageIgnore
        }

        // AI Translation Stuff
        $is_ai_translation = false;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['live_editor_ai_translation']) ) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $is_ai_translation = true;
            Translation::getInstance()->enableAiTranslation($_POST['live_editor_ai_translation']);
        }

        Database::getInstance()->ensureConnection();
        Debug::log('$_SERVER: ' . print_r(array_merge($_SERVER, ['PHP_AUTH_PW' => '', 'HTTP_AUTHORIZATION' =>  '', 'HTTP_COOKIE' => '']), true), 4);

        $editor_enabled = !empty($_COOKIE['linguiseEditorToken']) && !empty($_COOKIE['linguiseEditorStatus']);
        $cache_enabled = Configuration::getInstance()->get('cache_enabled');
        $cache = Cache::getInstance();
        $skip_content_hash = method_exists($cache, 'shouldSkipContentHash')
            ? $cache->shouldSkipContentHash()
            : (bool)Configuration::getInstance()->get('cache_skip_content_hash');
        $is_get_request = !isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) === 'GET';
        $can_use_cache = !$editor_enabled && $cache_enabled && (!$skip_content_hash || ($is_get_request && !$is_ai_translation));

        ob_start();

        if ($can_use_cache && $skip_content_hash) {
            if (Cache::getInstance()->serve()) {
                return;
            }
        }

        Hook::trigger('onBeforeMakeRequest');

        $request = new CurlRequest();
        $request->makeRequest();

        Hook::trigger('onAfterMakeRequest');

        if (Response::getInstance()->getResponseCode() === 304) {
            Debug::log('304 Not modified');
            return Response::getInstance()->end();
        }

        // We want to translate the page
        if ($editor_enabled) {
            Translation::getInstance()->enableEditor($_COOKIE['linguiseEditorToken']);
            Response::getInstance()->addHeader('Cache-Control', 'no-store');
        } else if ($can_use_cache) {
            if ($skip_content_hash) {
                if (method_exists(Cache::getInstance(), 'computeContentHash')) {
                    Cache::getInstance()->computeContentHash();
                }
            } else {
                // Serve cache if it exists
                if (Cache::getInstance()->serve()) {
                    return;
                }
            }
        }

        Translation::getInstance()->translate();

        if ($can_use_cache) {
            Defer::getInstance()->defer(function () {
                Cache::getInstance()->save();
            });
        }

        Response::getInstance()->end();
    }

    /**
     * Update the Linguise Script PHP to the latest version
     *
     * @codeCoverageIgnore
     *
     * @return void
     */
    public function update()
    {
        Updater::getInstance()->update();
    }

    public function editor()
    {
        if (!empty($_POST['token']) && !empty($_POST['expires']) && !empty($_POST['timestamp']) && !empty($_POST['signature'])) {
            // Validate the signature from Linguise
            if ($_POST['timestamp'] < time()-120) {
                // Make sure the timestamp is not more than a few minutes old (120 seconds)
                echo '<p>It seems you were trying the Live Editor with the wrong domain configuration. </p> 
                      <p>Please double-check on your configuration in your Linguise dashboard or reach out to our support team</p>';

                if (defined('LINGUISE_SCRIPT_TESTING') && LINGUISE_SCRIPT_TESTING) {
                    // stop execution for testing purposes
                    return;
                }
                die(); // @codeCoverageIgnore
            }

            $POST = $_POST;
            ksort($POST);

            $params = [];
            foreach($POST as $key => $value) {
                if ($key === 'signature') {
                    continue;
                }

                $params[] = $key . '=' . $value;
            }

            $signature = hash_hmac('sha256', implode('', $params), Configuration::getInstance()->get('token'));

            if ($signature !== $_POST['signature']) {
                echo '<p>It seems you were trying the Live Editor with the wrong domain configuration. </p> 
                      <p>Please double-check on your configuration in your Linguise dashboard or reach out to our support team</p>';

                if (defined('LINGUISE_SCRIPT_TESTING') && LINGUISE_SCRIPT_TESTING) {
                    // stop execution for testing purposes
                    return;
                }
                die(); // @codeCoverageIgnore
            }

            Response::getInstance()->addCookie('linguiseEditorToken', $_POST['token'], strtotime($_POST['expires']));
            Response::getInstance()->addCookie('linguiseEditorStatus', 1);
            // Set wordpress_logged_in_ cookie, editor not showing if wordpress hosted in cloudways
            Response::getInstance()->addCookie('wordpress_logged_in_'. md5('linguise'), 'linguise');
        }

        $content = file_get_contents(__DIR__ .  DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'editor.html');

        $options = '';
        foreach (json_decode($_POST['languages']) as $language) {
            $options .= '<option value="'.htmlspecialchars($language->code).'">'.htmlspecialchars($language->name).'</option>';
        }

        $content = str_replace('{{options}}', $options, $content);

        Response::getInstance()->setContent($content);
        Response::getInstance()->setResponseCode(200, false);
        Response::getInstance()->end();
    }

    public function clearCache()
    {
        Cache::getInstance()->clear();
    }

    public function updateCertificates()
    {
        Certificates::getInstance()->downloadCertificates();
    }
}
