<?php

namespace Linguise\Vendor\Linguise\Script\Core;

defined('LINGUISE_SCRIPT_TRANSLATION') or die(); // @codeCoverageIgnore

class Defer
{
    /**
     * @var null|Defer
     */
    private static $_instance = null;

    private $_actions = array();

    /**
     * Set once finalize() starts, so a second shutdown pass cannot replay the queue
     *
     * @var bool
     */
    private $_running = false;

    /**
     * @var float|null
     */
    private $_started_at = null;

    /**
     * @var float|null
     */
    private $_action_started_at = null;

    /**
     * @var string
     */
    private $_action_label = '';

    /**
     * Retrieve singleton instance
     *
     * @return Defer|null
     */
    public static function getInstance() {

        if(is_null(self::$_instance)) {
            self::$_instance = new Defer();
        }

        return self::$_instance;
    }

    private function __construct()
    {
    }

    public function defer($function, $args = array())
    {
        $this->_actions[] = array('function' => $function, 'args' => $args);
    }

    /**
     * Execute every deferred action once.
     *
     * This runs during shutdown, where PHP 7.0 can fire the callback twice (for
     * example when PHP restarts the request after a crash). Running the queue a
     * second time replays finished writes on the same connection and ends with
     * "Commands out of sync" (2014) or a lost connection, so a re-entry is only
     * logged and then ignored.
     *
     * @return void
     */
    public function finalize()
    {
        if ($this->_running) {
            $now = microtime(true);
            $request_elapsed = isset($_SERVER['REQUEST_TIME_FLOAT']) ? self::formatDuration($now - (float)$_SERVER['REQUEST_TIME_FLOAT']) : 'unknown';

            Debug::saveShutdownError('reentry', new \RuntimeException(sprintf(
                'Shutdown re-entered, pid %d, %d action(s) skipped, request %s, %s after start, running "%s" for %s, finish %s, connection_status=%d',
                getmypid(),
                count($this->_actions),
                $request_elapsed,
                self::formatDuration($this->_started_at === null ? 0 : $now - $this->_started_at),
                $this->_action_label,
                self::formatDuration($this->_action_started_at === null ? 0 : $now - $this->_action_started_at),
                self::describeFinishCall(),
                connection_status()
            )));
            return;
        }

        $this->_running = true;
        $this->_started_at = microtime(true);

        while (count($this->_actions) > 0) {
            $action = array_shift($this->_actions);

            $this->_action_label = self::describeCallable($action['function']);
            $this->_action_started_at = microtime(true);

            try {
                call_user_func($action['function'], $action['args']);
            } catch (\Throwable $error) {
                // One failing action (a lost database connection, a full disk on
                // cache save) must not stop the remaining actions.
                Debug::saveShutdownError('defer', $error);
            }

            $this->_action_started_at = null;
        }

        $this->_action_label = '';
        $this->_started_at = null;
        $this->_running = false;
    }

    /**
     * Describe the response-closing call, when the SAPI provided one.
     *
     * @return string
     */
    private static function describeFinishCall()
    {
        // Response is always loaded by the time a response exists; avoid autoloading it here
        if (!class_exists(__NAMESPACE__ . '\Response', false)) {
            return 'none';
        }

        $finish_call = Response::$finish_call;
        if (!is_array($finish_call) || $finish_call['function'] === null) {
            return 'none';
        }

        return sprintf(
            '%s=%s, %s before',
            $finish_call['function'],
            $finish_call['result'] ? 'true' : 'false',
            self::formatDuration(microtime(true) - (float)$finish_call['at'])
        );
    }

    private static function describeCallable($function)
    {
        if ($function instanceof \Closure) {
            return 'closure';
        }

        if (is_string($function)) {
            return $function;
        }

        if (is_array($function) && count($function) === 2) {
            $target = is_object($function[0]) ? get_class($function[0]) : (string)$function[0];
            return $target . '::' . $function[1];
        }

        if (is_object($function)) {
            return get_class($function);
        }

        return gettype($function);
    }

    private static function formatDuration($seconds)
    {
        if ($seconds < 0.0001) {
            return number_format($seconds * 1000000, 3) . 'μs';
        }

        if ($seconds < 1) {
            return number_format($seconds * 1000, 3) . 'ms';
        }

        return number_format($seconds, 3) . 's';
    }
}