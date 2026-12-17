<?php

namespace Linguise\Vendor\Linguise\Script\Core\Databases;

use Linguise\Vendor\Linguise\Script\Core\Debug;
use Linguise\Vendor\Linguise\Script\Core\Request;

defined('LINGUISE_SCRIPT_TRANSLATION') or die();

class Mysql
{
    /**
     * @var null|Mysql
     */
    private static $_instance = null;

    /**
     * @var string Urls table name
     */
    protected $_database_table_urls;

    /**
     * @var string Prefix for the tables
     */
    protected $_dbprefix;

    /**
     * @var \mysqli
     */
    protected $_database;

    /**
     * Database connection status
     *
     * @var boolean
     */
    protected $_ready = false;

    /**
     * Last connection config, kept so we can reconnect if the connection drops
     *
     * @var array|object|null
     */
    protected $_config = null;

    /**
     * Number of attempts for a write that failed with a connection error
     *
     * @var int
     */
    const WRITE_ATTEMPTS = 3;

    /**
     * MySQL error codes meaning "the connection is gone, reconnecting may work"
     *
     * @var array
     */
    const CONNECTION_ERRORS = array(2006, 2013);

    /**
     * MySQL error codes that may succeed when the same query is run again on the
     * same connection (deadlock found when trying to get lock)
     *
     * @var array
     */
    const RETRYABLE_ERRORS = array(1213);

    /**
     * Retrieve singleton instance
     *
     * @return Mysql
     */
    public static function getInstance() {

        if(is_null(self::$_instance)) {
            self::$_instance = new Mysql();
        }

        return self::$_instance;
    }

    private function __construct()
    {
    }

    /**
     * Check if the database is connected
     *
     * @return boolean
     */
    public function isConnected()
    {
        return $this->_ready;
    }

    /**
     * Connect to the mysql database
     *
     * @param $config Array configuration
     *
     * @return bool
     */
    public function connect($config)
    {
        if ($this->_ready) {
            return true;
        }

        $this->_config = $config;

        // WordPress DB_HOST supports both host:port and host:/path/to/socket.
        // mysqli_real_connect() requires an integer port (or null), so keep
        // socket paths out of that argument.
        $port = !empty($config->db_port) ? $config->db_port : ($config->dbport ?? 3306);
        $socket = null;
        $host = $config->host;

        $parts = explode(':', $host, 2);

        if (count($parts) === 2) {
            $host = $parts[0];
            if (ctype_digit($parts[1])) {
                $port = (int) $parts[1];
            } else {
                $socket = $parts[1];
                $port = null;
            }
        } elseif ($port !== null) {
            $port = (int) $port;
        }

        $database = mysqli_init();
        if (!$database) {
            return false;
        }

        mysqli_real_connect($database, $host, $config->user, $config->password, $config->db, $port, $socket, $config->flags);
        if ($database->connect_errno) {
            return false;
        }

        $this->_database = $database;
        $this->_dbprefix = $config->dbprefix;
        $this->_database_table_urls = $config->dbprefix.'linguise_urls';

        $this->_database->set_charset("utf8mb4");

        $existing_tables = array();
        $results = $database->query("SHOW TABLES LIKE '".mysqli_real_escape_string($database, $config->dbprefix.'linguise_%')."'");
        while($table = $results->fetch_array()) {
            $existing_tables[] = $table[0];
        }

        if (!in_array($this->_database_table_urls, $existing_tables)) {
            $install_query = $this->getInstallQuery(mysqli_real_escape_string($database, $this->_database_table_urls));
            $database->query($install_query);
        }

        $this->_ready = true;

        return true;
    }

    /**
     * Reconnect if the connection has dropped.
     *
     * @return void
     */
    private function reconnectIfNeeded()
    {
        if (PHP_VERSION_ID >= 80000) {
            return;
        }

        if (!($this->_database instanceof \mysqli)) {
            return;
        }

        if (@mysqli_ping($this->_database)) {
            return;
        }

        $this->_ready = false;
        if ($this->_config !== null) {
            $this->connect($this->_config);
        }
    }

    /**
     * Run a write query, reconnecting on lost connections and retrying deadlocks.
     *
     * Handles both mysqli_report(MYSQLI_REPORT_OFF) (query() returning false,
     * PHP 7.0-8.0 default) and MYSQLI_REPORT_STRICT (query() throwing
     * mysqli_sql_exception, PHP 8.1+ default).
     *
     * @param string $query The query to execute
     *
     * @return mixed Query result, or false on unrecovered non-exception failure
     *
     * @throws \mysqli_sql_exception When a retryable exception exhausts attempts or an error is non-retryable
     */
    protected function writeWithRetry($query)
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            $this->reconnectIfNeeded();

            $error_code = 0;
            $error_message = '';
            $caught = null;

            try {
                $result = $this->_database->query($query);
                if ($result !== false) {
                    return $result;
                }

                $error_code = (int)$this->_database->errno;
                $error_message = (string)$this->_database->error;
            } catch (\mysqli_sql_exception $error) {
                $caught = $error;
                $error_code = (int)$error->getCode();
                $error_message = $error->getMessage();
            }

            $needs_reconnect = in_array($error_code, self::CONNECTION_ERRORS, true);
            $is_retryable = $needs_reconnect || in_array($error_code, self::RETRYABLE_ERRORS, true);

            if (!$is_retryable || $attempt >= self::WRITE_ATTEMPTS) {
                if ($caught !== null) {
                    throw $caught;
                }

                Debug::saveShutdownError(
                    'mysql-write',
                    new \RuntimeException(sprintf('Write failed with %d "%s", attempt %d/%d', $error_code, $error_message, $attempt, self::WRITE_ATTEMPTS), $error_code)
                );

                return false;
            }

            if (!$needs_reconnect) {
                // Deadlock: give the competing transaction a brief window to release locks
                usleep(50000 * $attempt);
                continue;
            }

            // Drop the dead handle and open a fresh connection before retrying
            $this->_ready = false;
            $this->_database = null;

            if ($this->_config === null || !$this->connect($this->_config)) {
                if ($caught !== null) {
                    throw $caught;
                }

                Debug::saveShutdownError(
                    'mysql-write',
                    new \RuntimeException(sprintf('Reconnect failed after %d "%s", attempt %d/%d', $error_code, $error_message, $attempt, self::WRITE_ATTEMPTS), $error_code)
                );

                return false;
            }
        }
    }

    public function getInstallQuery($table_name)
    {
        // todo: number of url usage
        return 'CREATE TABLE IF NOT EXISTS '. $table_name .' (
                  `id` BIGINT NOT NULL AUTO_INCREMENT,
                  `language` varchar(5) NOT NULL,
                  `source` varchar(2000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                  `translation` varchar(2000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                  `hash_source` varchar(32) NOT NULL,
                  `hash_translation` varchar(32) NOT NULL,
                  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  PRIMARY KEY (id),
                  UNIQUE INDEX (hash_source, language),
                  UNIQUE INDEX (hash_translation, language)
                );';
    }

    public function getSourceUrl($url) {
        $result = $this->_database->query("SELECT * from ".mysqli_real_escape_string($this->_database, $this->_database_table_urls)." WHERE hash_translation='".md5($url)."' AND language='".mysqli_real_escape_string($this->_database, Request::getInstance()->getLanguage())."' LIMIT 0, 1");

        if (!$result->num_rows) {
            return false;
        }

        $url = $result->fetch_object();

        return $url->source;
    }

    public function getTranslatedUrl($url) {
        $result = $this->_database->query("SELECT * from ".mysqli_real_escape_string($this->_database, $this->_database_table_urls)." WHERE hash_source='".md5($url)."' AND language='".mysqli_real_escape_string($this->_database, Request::getInstance()->getLanguage())."' LIMIT 0, 1");
        if (!$result->num_rows) {
            return false;
        }

        $url = $result->fetch_object();

        return $url->translation;
    }

    public function saveUrls($urls)
    {
        $this->reconnectIfNeeded();
        if (empty($urls)) {
            return;
        }

        $language = mysqli_real_escape_string($this->_database, Request::getInstance()->getLanguage());
        $conflicts = array();
        $query = 'INSERT INTO '.mysqli_real_escape_string($this->_database, $this->_database_table_urls).' (language, source, translation, hash_source, hash_translation) VALUES ';
        $elements = array();
        foreach ($urls as $translation => $source) {
            $source_hash = md5($source);
            $translation_hash = md5($translation);
            $conflicts[] = '(hash_translation="'.$translation_hash.'" AND hash_source<>"'.$source_hash.'")';
            $elements[] = '("'.$language.'", "'.mysqli_real_escape_string($this->_database, $source).'", "'.mysqli_real_escape_string($this->_database, $translation).'", "'.$source_hash.'", "'.$translation_hash.'")';
        }

        $delete_query = 'DELETE FROM '.mysqli_real_escape_string($this->_database, $this->_database_table_urls).' WHERE language="'.$language.'" AND ('.implode(' OR ', $conflicts).')';
        $this->writeWithRetry($delete_query);

        $query .= implode(',', $elements);
        $query .= ' ON DUPLICATE KEY UPDATE source=VALUES(source), translation=VALUES(translation), hash_source=VALUES(hash_source), hash_translation=VALUES(hash_translation)';
        $this->writeWithRetry($query);
    }

    public function removeUrls($urls)
    {
        $this->reconnectIfNeeded();
        $query = 'DELETE FROM '.mysqli_real_escape_string($this->_database, $this->_database_table_urls).' WHERE (hash_source) IN ';
        $elements = array();
        foreach ($urls as $source) {
            $elements[] = '"'.mysqli_real_escape_string($this->_database, md5($source)).'"';
        }
        $query .= '(' . implode(',', $elements) . ') AND language="'.mysqli_real_escape_string($this->_database, Request::getInstance()->getLanguage()).'"';
        $this->writeWithRetry($query);
    }

    public function retrieveWordpressOption($option_name) {
        $result = $this->_database->query('SELECT option_value from '.mysqli_real_escape_string($this->_database, $this->_dbprefix . 'options').' WHERE option_name="linguise_options" LIMIT 0, 1');

        if (!$result->num_rows) {
            return false;
        }

        $options = $result->fetch_object();
        $options = unserialize($options->option_value);

        if (empty($options[$option_name])) {
            return false;
        }

        return $options[$option_name];
    }

    public function retrieveWordpressMultisiteOption($option_name, $host) {
        $result = $this->_database->query('SELECT blog_id from '.mysqli_real_escape_string($this->_database, $this->_dbprefix . 'blogs').' WHERE domain="' . mysqli_real_escape_string($this->_database, $host) . '" LIMIT 0, 1');

        if (!$result->num_rows) {
            return false;
        }

        $site = $result->fetch_object();

        if (empty($site)) {
            return false;
        }

        $result = $this->_database->query('SELECT option_value from '.mysqli_real_escape_string($this->_database, $this->_dbprefix . (int)$site->blog_id . '_options').' WHERE option_name="linguise_options" LIMIT 0, 1');

        if (!$result->num_rows) {
            return false;
        }

        $options = $result->fetch_object();
        $options = unserialize($options->option_value);

        if (empty($options[$option_name])) {
            return false;
        }

        return $options[$option_name];
    }

    public function retrieveJoomlaParam($param_name) {
        $result = $this->_database->query('SELECT params from '.mysqli_real_escape_string($this->_database, $this->_dbprefix . 'extensions').' WHERE type="plugin" AND name="linguise" AND folder="system" LIMIT 0, 1');

        if (!$result->num_rows) {
            return false;
        }

        $params = $result->fetch_object();
        $params = json_decode($params->params);

        if (empty($params->$param_name)) {
            return false;
        }

        return $params->$param_name;
    }

    public function installOptions() {
        $table_name = mysqli_real_escape_string($this->_database, $this->_dbprefix . 'linguise_meta');
        $queries = 'CREATE TABLE IF NOT EXISTS ' . $table_name . ' (
                  `id` BIGINT NOT NULL AUTO_INCREMENT,
                  `name` varchar(100) NOT NULL,
                  `value` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                  PRIMARY KEY (id),
                  UNIQUE INDEX (name)
                );';
        $this->writeWithRetry($queries);
    }

    public function retrieveOtherParam($param_name) {
        $result = $this->_database->query('SELECT value from '.mysqli_real_escape_string($this->_database, $this->_dbprefix . 'linguise_meta').' WHERE name="' . mysqli_real_escape_string($this->_database, $param_name) . '" LIMIT 0, 1');

        if (!$result->num_rows) {
            return false;
        }

        $params = $result->fetch_object();

        if (empty($params)) {
            return false;
        }

        // Parse into array if possible
        $params = @unserialize($params->value);
        if (empty($params)) {
            return null;
        }
        return $params;
    }

    public function saveOtherParam($param_name, $param_value) {
        $serialized = mysqli_real_escape_string($this->_database, serialize($param_value));
        $query = 'INSERT INTO '.mysqli_real_escape_string($this->_database, $this->_dbprefix . 'linguise_meta') . ' (name, value) VALUES ("'.mysqli_real_escape_string($this->_database, $param_name).'", "' . $serialized . '") ON DUPLICATE KEY UPDATE value=VALUES(value)';
        $this->writeWithRetry($query);
    }

    public function close() {
        if ($this->_database instanceof \mysqli) {
            mysqli_close($this->_database);
            $this->_database = null;
        }
        $this->_ready = false;
    }
}
