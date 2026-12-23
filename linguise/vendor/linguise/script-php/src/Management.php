<?php

namespace Linguise\Vendor\Linguise\Script\Core;

defined('LINGUISE_SCRIPT_TRANSLATION') or die(); // @codeCoverageIgnore

use Linguise\Vendor\Linguise\Script\Core\HttpResponse;

class Management
{
    /**
     * @var null|Management
     */
    private static $_instance = null;

    /**
     * Mapping data from the API to the local config
     *
     * @var array
     */
    public static $flag_options_map = [
        'display' => 'flag_display_type',
        'position' => 'display_position',
        'enabled_flag' => 'enable_flag',
        'enabled_lang_name' => 'enable_language_name',
        'enabled_lang_name_popup' => 'enable_language_name_popup',
        'enabled_lang_short_name' => 'enable_language_short_name',
        'lang_name_display' => 'language_name_display',
        'panel_border_radius' => 'panel_border_radius',
    ];

    private function __construct()
    {
        // Private constructor to prevent instantiation
    }

    /**
     * Get the singleton instance of the Management class
     *
     * @return Management
     */
    public static function getInstance()
    {
        if (is_null(self::$_instance)) {
            // Create a new instance if it doesn't exist
            self::$_instance = new Management();
        }
        return self::$_instance;
    }

    public function editorRun()
    {
        Helper::defineConstants(false);

        require_once LINGUISE_BASE_DIR . 'src' . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'stubs.php';
        require_once LINGUISE_BASE_DIR . 'src' . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'editor.php';
    }

    // This is from Website -> API (and also local)
    public function updateConfig()
    {
        // Start session
        $sess = Session::getInstance()->start();

        // XXX: Errors data
        $api_web_errors = [];

        // Verify session
        if (!$sess->hasSession()) {
            $message = '<div class="linguise-notification-popup"><span class="material-icons fail">check</span>Not authorized</div>';
            $oobe = OobeManager::getInstance();
            $oobe->run($message, $api_web_errors);
            return;
        }
        if (!isset($_POST['_token'])) {
            HttpResponse::errorJSON('Missing CSRF token', 400);
            $message = '<div class="linguise-notification-popup"><span class="material-icons fail">check</span>Missing CSRF token</div>';
            $oobe = OobeManager::getInstance();
            $oobe->run($message, $api_web_errors);
            return;
        }
        if (!$sess->verifyCsrfToken('linguise_config', $_POST['_token'])) {
            $message = '<div class="linguise-notification-popup"><span class="material-icons fail">check</span>Invalid CSRF token</div>';
            $oobe = OobeManager::getInstance();
            $oobe->run($message, $api_web_errors);
            return;
        }

        $db = Database::getInstance()->ensureConnection();

        $notification_popup_msg = null;
        if (isset($_POST['linguise_options'])) {
            $linguise_options = $_POST['linguise_options'];

            $old_options = $db->retrieveOtherParam('linguise_options');
            if (!is_array($old_options)) {
                $old_options = [];
            }
            $expert_mode_conf = isset($old_options['expert_mode']) ? $old_options['expert_mode'] : [];

            $submitted_flag_display_type = isset($linguise_options['flag_display_type'])
                ? $linguise_options['flag_display_type']
                : (isset($old_options['flag_display_type']) ? $old_options['flag_display_type'] : 'popup');
            $old_flag_display_type = isset($old_options['flag_display_type']) ? $old_options['flag_display_type'] : 'popup';
            $flag_display_type_customized = Helper::isFlagDisplayTypeCustomized($old_options);
            if (isset($linguise_options['flag_display_type_customized']) && in_array($linguise_options['flag_display_type_customized'], [true, 1, '1'], true)) {
                $flag_display_type_customized = true;
            }
            // A changed radio value is a manual choice even when the admin JS did not set the marker.
            if ($submitted_flag_display_type !== $old_flag_display_type) {
                $flag_display_type_customized = true;
            }

            $token = $linguise_options['token'];
            $dynamic_translations = [
                'enabled' => isset($linguise_options['dynamic_translations']) && $linguise_options['dynamic_translations'] === '1' ? 1 : 0,
                'public_key' => '',
            ];

            $default_language = Helper::sanitizeKey($linguise_options['default_language']);
            $translate_languages = [];
            $sorted_languages = [];

            $queried_api = false;
            $token_changed = false;
            $old_token = isset($old_options['token']) ? $old_options['token'] : '';
            if ($old_token !== $token && $token !== '') {
                $api_result = $this->getRemoteData($token);
                $queried_api = true;
                if ($api_result !== false && isset($api_result['data'])) {
                    $default_language = Helper::sanitizeKey($api_result['data']['language']);
                    $dynamic_translations['public_key'] = $api_result['data']['public_key'];

                    $translation_languages = $api_result['data']['languages'];
                    if (!empty($translation_languages)) {
                        foreach ($translation_languages as $translation_language) {
                            $translate_languages[] = Helper::sanitizeKey($translation_language['code']);
                        }
                    }

                    $sorted_languages = $translate_languages;

                    $dynamic_translations['public_key'] = $api_result['data']['public_key'];
                    $linguise_options = Helper::transformToLocalConfig($linguise_options, $api_result['data']);
                    $dynamic_translations['enabled'] = Helper::boolInt($api_result['data']['dynamic_translations']['enabled']);
                    $token_changed = true;
                } else if ($api_result !== false && isset($api_result['status_code'])) {
                    $api_web_errors[] = [
                        'type' => 'error',
                        'message' => 'The API key provided has been rejected, make sure you use the right key with the associated domain ' . Request::getInstance(true)->getBaseUrl(),
                    ];
                } else {
                    // @codeCoverageIgnoreStart
                    $api_web_errors[] = [
                        'type' => 'error',
                        'message' => 'Unable to load configuration from Linguise, please try again later or contact our support team if the problem persist.',
                    ];
                    // @codeCoverageIgnoreEnd
                }

                // Has error and we don't have any languages? We just use the old ones
                if (!empty($api_web_errors) && !empty($old_options['enabled_languages'])) {
                    $translate_languages = $old_options['enabled_languages'];
                }
            } else {
                if (!empty($_POST['enabled_languages_sortable'])) {
                    $exploded_lists = explode(',', $_POST['enabled_languages_sortable']);
                    $sorted_languages = array_map('trim', $exploded_lists);
                    $lang_lists = $sorted_languages;
                } else {
                    $lang_lists = !empty($linguise_options['enabled_languages']) ? $linguise_options['enabled_languages'] : array();
                    $sorted_languages = $lang_lists;
                }

                if (!empty($lang_lists)) {
                    foreach ($lang_lists as $lang) {
                        $lang = Helper::sanitizeKey($lang);
                        if (!empty($lang)) {
                            $translate_languages[] = $lang;
                        }
                    }
                }
            }

            if (empty($dynamic_translations['public_key']) && !empty($old_options['dynamic_translations']['public_key'])) {
                $dynamic_translations['public_key'] = $old_options['dynamic_translations']['public_key']; // @codeCoverageIgnore
            }

            if (empty($dynamic_translations['public_key']) && $dynamic_translations['enabled'] === 1 && $token !== '') {
                $api_result = $this->getRemoteData($token);

                if ($api_result !== false && isset($api_result['data'])) {
                    $dynamic_translations['public_key'] = $api_result['data']['public_key'];

                    if ($token_changed) {
                        // If token changed, we update enabled state
                        // @codeCoverageIgnoreStart
                        $dynamic_translations['enabled'] = Helper::boolInt($api_result['data']['dynamic_translations']['enabled']);
                        // @codeCoverageIgnoreEnd
                    }
                } else if ($api_result !== false && isset($api_result['status_code'])) {
                    $api_web_errors[] = [
                        'type' => 'error',
                        'message' => 'The API key provided has been rejected, make sure you use the right key with the associated domain ' . Request::getInstance(true)->getBaseUrl(),
                    ];
                } else {
                    $api_web_errors[] = [
                        'type' => 'error',
                        'message' => 'Unable to load configuration from Linguise, please try again later or contact our support team if the problem persist.',
                    ];
                }
            }

            if ($flag_display_type_customized) {
                // Local user preference wins over API hydration of language settings.
                $linguise_options['flag_display_type'] = $submitted_flag_display_type;
            } elseif ($token_changed) {
                $linguise_options['flag_display_type'] = Helper::getRecommendedFlagDisplayType($default_language, $translate_languages);
            }

            $pre_text = preg_replace('#<script(.*?)>(.*?)</script>#is', '', stripslashes($linguise_options['pre_text']));
            $post_text = preg_replace('#<script(.*?)>(.*?)</script>#is', '', stripslashes($linguise_options['post_text']));
            $enable_flag = isset($linguise_options['enable_flag']) && $linguise_options['enable_flag'] === '1' ? 1 : 0;
            $enable_language_name = isset($linguise_options['enable_language_name']) && $linguise_options['enable_language_name'] === '1' ? 1 : 0;
            if ($enable_flag === 0 && $enable_language_name === 0) {
                // Keep one visible switcher element enabled, including for direct POST requests.
                if (!empty($old_options['enable_flag']) || empty($old_options['enable_language_name'])) {
                    $enable_flag = 1;
                } else {
                    $enable_language_name = 1;
                }
            }
            $enable_language_name_popup = isset($_POST['linguise_options']['enable_language_name_popup']) && $_POST['linguise_options']['enable_language_name_popup'] === '1' ? 1 : 0;
            $short_name_input = $linguise_options['enable_language_short_name'];
            $enable_language_short_name = ($short_name_input === '1' || $short_name_input === 'short') ? 1 : 0;
            // $browser_redirect = isset($linguise_options['browser_redirect']) && $linguise_options['browser_redirect'] === '1' ? 1 : 0;
            $cache_enabled = isset($linguise_options['cache_enabled']) && $linguise_options['cache_enabled'] === '1' ? 1 : 0;
            $cache_max_size = isset($linguise_options['cache_max_size']) ? (int)$linguise_options['cache_max_size'] : 200;
            $cache_ignore_parameters = isset($linguise_options['cache_ignore_parameters']) && $linguise_options['cache_ignore_parameters'] === '1' ? 1 : 0;
            $cache_params_always_included = isset($linguise_options['cache_params_always_included']) ? trim($linguise_options['cache_params_always_included']) : '';
            $cache_skip_content_hash = isset($linguise_options['cache_skip_content_hash']) && $linguise_options['cache_skip_content_hash'] === '1' ? 1 : 0;
            $cache_skip_content_hash_exclusions = isset($linguise_options['cache_skip_content_hash_exclusions']) ? trim($linguise_options['cache_skip_content_hash_exclusions']) : '';
            $cache_skip_content_hash_ttl = isset($linguise_options['cache_skip_content_hash_ttl']) ? (int)$linguise_options['cache_skip_content_hash_ttl'] : 86400;
            if ($cache_skip_content_hash_ttl <= 0) {
                $cache_skip_content_hash_ttl = 86400;
            }
            $search_translation = isset($linguise_options['search_translation']) && $linguise_options['search_translation'] === '1' ? 1 : 0;
            $debug = isset($linguise_options['debug']) && $linguise_options['debug'] === '1' ? 1 : 0;
            $panel_border_radius = isset($linguise_options['panel_border_radius'])
                ? max(0, (int)$linguise_options['panel_border_radius'])
                : (isset($old_options['panel_border_radius']) ? max(0, (int)$old_options['panel_border_radius']) : 10);

            $linguise_options = [
                'token' => $token,
                'cache_enabled' => $cache_enabled,
                'cache_max_size' => $cache_max_size,
                'cache_ignore_parameters' => $cache_ignore_parameters,
                'cache_params_always_included' => $cache_params_always_included,
                'cache_skip_content_hash' => $cache_skip_content_hash,
                'cache_skip_content_hash_exclusions' => $cache_skip_content_hash_exclusions,
                'cache_skip_content_hash_ttl' => $cache_skip_content_hash_ttl,
                'search_translations' => $search_translation,
                'debug' => $debug,
                'dynamic_translations' => $dynamic_translations,

                // Languages selected
                'default_language' => $default_language,
                'enabled_languages' => $translate_languages,

                // Flag related
                'display_position' => isset($linguise_options['display_position']) ? $linguise_options['display_position'] : 'no',
                'flag_display_type' => isset($linguise_options['flag_display_type']) ? $linguise_options['flag_display_type'] : 'popup',
                'flag_display_type_customized' => $flag_display_type_customized ? 1 : 0,
                'enable_flag' => Helper::boolInt($enable_flag),
                'enable_language_name' => Helper::boolInt($enable_language_name),
                'enable_language_name_popup' => Helper::boolInt($enable_language_name_popup),
                'enable_language_short_name' => Helper::boolInt($enable_language_short_name),
                'language_name_display' => isset($linguise_options['language_name_display']) ? $linguise_options['language_name_display'] : 'en',
                'flag_shape' => isset($linguise_options['flag_shape']) ? $linguise_options['flag_shape'] : 'rounded',
                'flag_en_type' => isset($linguise_options['flag_en_type']) ? $linguise_options['flag_en_type'] : 'en-us',
                'flag_de_type' => isset($linguise_options['flag_de_type']) ? $linguise_options['flag_de_type'] : 'de',
                'flag_es_type' => isset($linguise_options['flag_es_type']) ? $linguise_options['flag_es_type'] : 'es',
                'flag_pt_type' => isset($linguise_options['flag_pt_type']) ? $linguise_options['flag_pt_type'] : 'pt',
                'flag_tw_type' => isset($linguise_options['flag_tw_type']) ? $linguise_options['flag_tw_type'] : 'zh-tw',
                'flag_border_radius' => isset($linguise_options['flag_border_radius']) ? (int)$linguise_options['flag_border_radius'] : 0,
                'panel_border_radius' => $panel_border_radius,
                'flag_width' => isset($linguise_options['flag_width']) ? (int)$linguise_options['flag_width'] : 24,
                'pre_text' => $pre_text,
                'post_text' => $post_text,
                'custom_css' => isset($linguise_options['custom_css']) ? $linguise_options['custom_css'] : '',
                'language_name_color' => isset($linguise_options['language_name_color']) ? $linguise_options['language_name_color'] : '#222',
                'language_name_hover_color' => isset($linguise_options['language_name_hover_color']) ? $linguise_options['language_name_hover_color'] : '#222',
                'popup_language_name_color' => isset($linguise_options['popup_language_name_color']) ? $linguise_options['popup_language_name_color'] : '#222',
                'popup_language_name_hover_color' => isset($linguise_options['popup_language_name_hover_color']) ? $linguise_options['popup_language_name_hover_color'] : '#222',
                'popup_background_color' => isset($linguise_options['popup_background_color']) ? Helper::sanitizeCssColor($linguise_options['popup_background_color'], 'rgba(24, 14, 80, 0.42)') : 'rgba(24, 14, 80, 0.42)',
                'popup_flag_tint_background_color' => isset($linguise_options['popup_flag_tint_background_color']) ? Helper::sanitizeCssColor($linguise_options['popup_flag_tint_background_color'], '#f1eefe') : '#f1eefe',
                'flag_shadow_h' => isset($linguise_options['flag_shadow_h']) ? (int)$linguise_options['flag_shadow_h'] : 2,
                'flag_shadow_v' => isset($linguise_options['flag_shadow_v']) ? (int)$linguise_options['flag_shadow_v'] : 2,
                'flag_shadow_blur' => isset($linguise_options['flag_shadow_blur']) ? (int)$linguise_options['flag_shadow_blur'] : 12,
                'flag_shadow_spread' => isset($linguise_options['flag_shadow_spread']) ? (int)$linguise_options['flag_shadow_spread'] : 0,
                'flag_shadow_color' => isset($linguise_options['flag_shadow_color']) ? $linguise_options['flag_shadow_color'] : '#eee',
                'flag_shadow_color_alpha' => isset($linguise_options['flag_shadow_color_alpha']) ? (float)$linguise_options['flag_shadow_color_alpha'] : 1.0,
                'flag_hover_shadow_h' => isset($linguise_options['flag_hover_shadow_h']) ? (int)$linguise_options['flag_hover_shadow_h'] : 3,
                'flag_hover_shadow_v' => isset($linguise_options['flag_hover_shadow_v']) ? (int)$linguise_options['flag_hover_shadow_v'] : 3,
                'flag_hover_shadow_blur' => isset($linguise_options['flag_hover_shadow_blur']) ? (int)$linguise_options['flag_hover_shadow_blur'] : 6,
                'flag_hover_shadow_spread' => isset($linguise_options['flag_hover_shadow_spread']) ? (int)$linguise_options['flag_hover_shadow_spread'] : 0,
                'flag_hover_shadow_color' => isset($linguise_options['flag_hover_shadow_color']) ? $linguise_options['flag_hover_shadow_color'] : '#bfbfbf',
                'flag_hover_shadow_color_alpha' => isset($linguise_options['flag_hover_shadow_color_alpha']) ? (float)$linguise_options['flag_hover_shadow_color_alpha'] : 1.0,
                'language_flag_order' => $sorted_languages,

                'expert_mode' => $expert_mode_conf,
            ];

            $db->saveOtherParam('linguise_options', $linguise_options);

            if (!$queried_api && !empty($linguise_options['token'])) {
                // Update to the API
                $payload = [
                    'language' => $default_language,
                    'allowed_languages' => $translate_languages,
                    'dynamic_translations' => Helper::intBool($dynamic_translations['enabled']),
                    'language_settings' => [
                        // Flag related
                        'display' => $linguise_options['flag_display_type'],
                        'position' => $linguise_options['display_position'],
                        'enabled_flag' => Helper::intBool($enable_flag),
                        'enabled_lang_name' => Helper::intBool($enable_language_name),
                        'enabled_lang_name_popup' => Helper::intBool($enable_language_name_popup),
                        'enabled_lang_short_name' => Helper::intBool($enable_language_short_name),
                        'lang_name_display' => $linguise_options['language_name_display'],
                        'flag_shape' => $linguise_options['flag_shape'],
                        'flag_en_type' => $linguise_options['flag_en_type'],
                        'flag_de_type' => $linguise_options['flag_de_type'],
                        'flag_es_type' => $linguise_options['flag_es_type'],
                        'flag_pt_type' => $linguise_options['flag_pt_type'],
                        'flag_tw_type' => $linguise_options['flag_tw_type'],
                        'flag_border_radius' => $linguise_options['flag_border_radius'],
                        'panel_border_radius' => $linguise_options['panel_border_radius'],
                        'flag_width' => $linguise_options['flag_width'],
                        'pre_text' => $pre_text,
                        'post_text' => $post_text,
                        'custom_css' => $linguise_options['custom_css'],
                        'language_name_color' => $linguise_options['language_name_color'],
                        'language_name_hover_color' => $linguise_options['language_name_hover_color'],
                        'popup_language_name_color' => $linguise_options['popup_language_name_color'],
                        'popup_language_name_hover_color' => $linguise_options['popup_language_name_hover_color'],
                        'popup_background_color' => $linguise_options['popup_background_color'],
                        'popup_flag_tint_background_color' => $linguise_options['popup_flag_tint_background_color'],
                        'flag_shadow_h' => $linguise_options['flag_shadow_h'],
                        'flag_shadow_v' => $linguise_options['flag_shadow_v'],
                        'flag_shadow_blur' => $linguise_options['flag_shadow_blur'],
                        'flag_shadow_spread' => $linguise_options['flag_shadow_spread'],
                        'flag_shadow_color' => $linguise_options['flag_shadow_color'],
                        'flag_shadow_color_alpha' => $linguise_options['flag_shadow_color_alpha'],
                        'flag_hover_shadow_h' => $linguise_options['flag_hover_shadow_h'],
                        'flag_hover_shadow_v' => $linguise_options['flag_hover_shadow_v'],
                        'flag_hover_shadow_blur' => $linguise_options['flag_hover_shadow_blur'],
                        'flag_hover_shadow_spread' => $linguise_options['flag_hover_shadow_spread'],
                        'flag_hover_shadow_color' => $linguise_options['flag_hover_shadow_color'],
                        'flag_hover_shadow_color_alpha' => $linguise_options['flag_hover_shadow_color_alpha'],
                        'language_flag_order' => $sorted_languages,
                    ],
                ];

                $this->pushRemoteSync($payload, $token);
            }

            $notification_popup_msg = '<div class="linguise-notification-popup"><span class="material-icons">done</span> Linguise settings saved!</div>';
        }

        // expert config
        if (isset($_POST['expert_linguise'])) {
            $expert_config = $_POST['expert_linguise'];
            $original_config = Configuration::getInstance()->toArray();

            $patched_options = $db->retrieveOtherParam('linguise_options');

            foreach ($expert_config as $key => $value) {
                // check if $key exists in original config
                if (!isset($original_config[$key])) {
                    // apply directly if not exists
                    $patched_options['expert_mode'][$key] = $value;
                    continue;
                }

                $original = $original_config[$key];

                if (is_bool($original['value'])) {
                    $value = $value === '1' ? true : false;
                }
                if (is_numeric($original['value'])) {
                    $value = (int)$value;
                }

                if ($original['value'] === $value) {
                    // Skip if value is the same as original
                    continue; // @codeCoverageIgnore
                }

                if ($original['value'] === null && empty($value)) {
                    // If original is null and value is empty, we don't need to save it
                    continue; // @codeCoverageIgnore
                }

                $patched_options['expert_mode'][$key] = $value;
            }

            $db->saveOtherParam('linguise_options', $patched_options);
            $notification_popup_msg = '<div class="linguise-notification-popup"><span class="material-icons">done</span> Linguise settings saved!</div>';
        }

        // Re-render
        $oobe = OobeManager::getInstance();
        $oobe->run($notification_popup_msg, $api_web_errors);
    }

    public function updateConfigIframe()
    {
        // Verify session
        $sess = Session::getInstance()->start();
        if (!$sess->hasSession()) {
            HttpResponse::errorJSON('Unauthorized', 401);
            return;
        }
        if (!isset($_POST['nonce'])) {
            HttpResponse::errorJSON('Missing nonce token', 400);
            return;
        }
        if (!$sess->verifyCsrfToken('linguise_config_iframe', $_POST['nonce'])) {
            HttpResponse::errorJSON('Invalid nonce token', 403);
            return;
        }

        $data = $_POST['config'];
        $db = Database::getInstance()->ensureConnection();
        $options = $db->retrieveOtherParam('linguise_options');
        if (!is_array($options)) {
            $options = [];
        }

        // Check if all required fields are present
        $required_fields = [
            'token',
            'language',
            'allowed_languages',
        ];

        foreach ($required_fields as $field) {
            if (!isset($data[$field])) {
                // response with error
                HttpResponse::errorJSON('Missing required field: ' . $field, 400);
                return;
            }
        }

        $previous_flag_display_type = isset($options['flag_display_type']) ? $options['flag_display_type'] : 'popup';
        $submitted_flag_display_type = isset($data['flag_display_type'])
            ? $data['flag_display_type']
            : $previous_flag_display_type;
        $flag_display_type_customized = Helper::isFlagDisplayTypeCustomized($options);
        if (isset($data['flag_display_type_customized']) && in_array($data['flag_display_type_customized'], [true, 1, '1'], true)) {
            $flag_display_type_customized = true;
        }
        // Also recognize a direct/manual radio value if the browser did not update the hidden marker.
        if ($submitted_flag_display_type !== $previous_flag_display_type) {
            $flag_display_type_customized = true;
        }

        $options['token'] = $data['token'];
        $options['default_language'] = $data['language'];
        $options['enabled_languages'] = $data['allowed_languages'];
        $options['flag_display_type'] = $flag_display_type_customized
            ? $submitted_flag_display_type
            : Helper::getRecommendedFlagDisplayType($data['language'], $data['allowed_languages']);
        $options['flag_display_type_customized'] = $flag_display_type_customized ? 1 : 0;

        $dynamic_translations = $options['dynamic_translations'];
        if (isset($data['dynamic_translations'])) {
            $dynamic_translations['enabled'] = $data['dynamic_translations'] === true ? 1 : 0;
        }
        if (isset($data['public_key'])) {
            $dynamic_translations['public_key'] = $data['public_key'];
        }
        $options['dynamic_translations'] = $dynamic_translations;
        $expert_mode = isset($options['expert_mode']) ? $options['expert_mode'] : [];
        if (isset($data['api_host'])) {
            $expert_mode['api_host'] = $data['api_host'];
            // Extract the port from the host if it is set
            if (strpos($data['api_host'], ':') !== false) {
                $parts = explode(':', $data['api_host']);
                $expert_mode['api_host'] = $parts[0];
                if (isset($parts[1])) {
                    $expert_mode['api_port'] = (int)$parts[1];
                }
            } else {
                $expert_mode['api_port'] = 443; // Default port
            }

            $options['expert_mode'] = $expert_mode;
        }

        $db->saveOtherParam('linguise_options', $options);
        HttpResponse::successJSON([
            'flag_display_type' => $options['flag_display_type'],
            'flag_display_type_customized' => $options['flag_display_type_customized'],
        ], 'Configuration updated successfully', 200);
    }

    /**
     * This is from API -> Website (here)
     *
     * @codeCoverageIgnore
     */
    public function remoteUpdate()
    {
        // Get X-Linguise-Hash header
        $jwt_token = isset($_SERVER['HTTP_X_LINGUISE_HASH']) ? $_SERVER['HTTP_X_LINGUISE_HASH'] : null;
        if (empty($jwt_token)) {
            HttpResponse::errorJSON('Missing Hash header', 400);
            return;
        }

        // Read JSON input
        $input_data = file_get_contents('php://input');
        if (empty($input_data)) {
            HttpResponse::errorJSON('Invalid request', 400);
            return;
        }

        $input_data = json_decode($input_data, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            HttpResponse::errorJSON('Invalid JSON data', 400);
            return;
        }

        // XXX: In WP/Joomla, change with how the get the options
        $db = Database::getInstance()->ensureConnection();
        $options = $db->retrieveOtherParam('linguise_options');

        if ($input_data['token'] !== $options['token']) {
            HttpResponse::errorJSON('Invalid token', 401);
            return;
        }

        // Verify hash data
        $this->verifyRemoteToken($jwt_token);

        // Hash verified? We replace stuff
        if ($input_data['forced']) {
            $options['token'] = $input_data['token'];
        }

        $options['dynamic_translations']['enabled'] = $input_data['dynamic_translations'] === true ? 1 : 0;
        $options['dynamic_translations']['public_key'] = $input_data['public_key'];
        $options['default_language'] = $input_data['language'];
        $options['enabled_languages'] = $input_data['allowed_languages'];

        if (!empty($input_data['language_settings'])) {
            foreach ($input_data['language_settings'] as $flag_key => $flag_value) {
                if ($flag_key === 'flag_display_type_customized') {
                    // This marker is local-only and must never be controlled by API sync.
                    continue;
                }
                $flag_real_key = $flag_key;
                if (isset(self::$flag_options_map[$flag_key])) {
                    $flag_real_key = self::$flag_options_map[$flag_key];
                }
                $options[$flag_real_key] = $flag_real_key === 'panel_border_radius'
                    ? max(0, (int)$flag_value)
                    : Helper::boolInt($flag_value);
            }
        }

        // Save
        $db->saveOtherParam('linguise_options', $options);
        HttpResponse::successJSON(true, 'Configuration updated successfully', 200);
    }

    /**
     * Verify the hash token from the server
     *
     * This will ensure the request comes from the Linguise server and is valid.
     *
     * @param string $token The token to verify
     * @param string $jwt_token The JWT token to verify
     *
     * @return boolean True if the token is valid, false otherwise
     */
    public function verifyRemoteToken($jwt_token, $api_url = null)
    {
        if (empty($api_url)) {
            // Sync verify is api.linguise.com/api/sync/verify
            $api_url = $this->getApiRoot() . '/api/sync/verify';
        }

        $ch = curl_init($api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // We're sending back $jwt_token as JSON content
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'token' => $jwt_token,
        ]));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        if (strpos($api_url, 'https://') === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (Configuration::getInstance()->get('dl_certificates') === true) {
                curl_setopt($ch, CURLOPT_CAINFO, Certificates::getInstance()->getPath()); // @codeCoverageIgnore
            }
        }

        curl_exec($ch);
        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            // @codeCoverageIgnoreStart
            curl_close($ch); // Since, PHP 8+ this thing actually does not do anything (deprecated in PHP 8.5)
            // @codeCoverageIgnoreEnd
        }

        if ($response_code !== 200) {
            HttpResponse::errorJSON('Invalid JWT verification token: ' . print_r($response_code, true), 403);
            return;
        }

        // Nothing goes wrong, we can just return
        return true;
    }

    public function getRemoteData($token)
    {
        // Config get is api.linguise.com/api/config
        $api_url = $this->getApiRoot() . '/api/config';

        $headers = [
            'Referer: ' . Request::getInstance(true)->getBaseUrl(),
            'Authorization: ' . $token,
        ];

        $ch = curl_init($api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if (strpos($api_url, 'https://') === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (Configuration::getInstance()->get('dl_certificates') === true) {
                curl_setopt($ch, CURLOPT_CAINFO, Certificates::getInstance()->getPath()); // @codeCoverageIgnore
            }
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

        // request
        $response = curl_exec($ch);
        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            // @codeCoverageIgnoreStart
            curl_close($ch); // Since, PHP 8+ this thing actually does not do anything (deprecated in PHP 8.5)
            // @codeCoverageIgnoreEnd
        }

        if ($response_code !== 200) {
            return false;
        }
        if (empty($response)) {
            return false;
        }

        $response = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        return $response;
    }

    /**
     * Push the data to the Linguise server for storing and syncing
     *
     * @param array  $data  The data to push
     * @param string $token The token to use for authentication
     * @param string|null $api_url The URL to push the data to
     *
     * @return array|false The response from the server, or false on failure
     */
    public function pushRemoteSync($data, $token, $api_url = null)
    {
        if (empty($api_url)) {
            // Push remote sync is api.linguise.com/api/sync/domain
            $api_url = $this->getApiRoot() . '/api/sync/domain';
        }

        $headers = [
            'Authorization: ' . $token,
            'Referer: ' . Request::getInstance(true)->getBaseUrl(),
            'Content-Type: application/json',
        ];

        $ch = curl_init($api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        if (strpos($api_url, 'https://') === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (Configuration::getInstance()->get('dl_certificates') === true) {
                curl_setopt($ch, CURLOPT_CAINFO, Certificates::getInstance()->getPath()); // @codeCoverageIgnore
            }
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

        // request
        $response = curl_exec($ch);
        $response_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            // @codeCoverageIgnoreStart
            curl_close($ch); // Since, PHP 8+ this thing actually does not do anything (deprecated in PHP 8.5)
            // @codeCoverageIgnoreEnd
        }

        if ($response_code !== 200) {
            return false;
        }
        if (empty($response)) {
            return false;
        }

        $response = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        return $response;
    }

    private function getApiRoot()
    {
        $db = Database::getInstance()->ensureConnection();
        $options = $db->retrieveOtherParam('linguise_options');
        $api_port_base = [443, 80];
        if (isset($options['expert_mode'])) {
            $api_host = isset($options['expert_mode']['api_host']) ? $options['expert_mode']['api_host'] : null;
            $api_port = isset($options['expert_mode']['api_port']) ? (int)$options['expert_mode']['api_port'] : 443;
            $protocol = $api_port === 443 ? 'https' : 'http';

            if (!empty($api_host)) {
                return $protocol . '://' . $api_host . (in_array($api_port, $api_port_base) ? '' : ':' . $api_port) . ''; // @codeCoverageIgnore
            }
        }

        $api_host = Configuration::getInstance()->get('api_host') ?? 'api.linguise.com';
        $api_port = (int)Configuration::getInstance()->get('api_port') ?? 443;
        $protocol = $api_port === 443 ? 'https' : 'http';
        return $protocol . '://' . $api_host . (in_array($api_port, $api_port_base) ? '' : ':' . $api_port) . '';
    }
}
