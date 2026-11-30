<?php

defined('BASEPATH') || exit('No direct script access allowed');

/**
 * CodeIgniter 3's logger only knows ERROR, DEBUG, INFO and ALL. log_message('warning', ...) therefore
 * hit an undefined array key and the entry was silently dropped - including security events such as
 * blocked SVG uploads, login / password-reset rate limits and payment-gateway anomalies.
 *
 * WARNING shares ERROR's severity, so it is written at the production threshold (1) as well.
 *
 * The log file is a PHP file (log-<date>.php) and log lines carry request data such as the User-Agent.
 * CodeIgniter only writes the "No direct script access" line when it creates the file, so a file that
 * was emptied in place (logrotate copytruncate), created by something else or restored without that
 * line would run whatever PHP a request managed to log, on a web server that serves application/.
 * This class puts the line back before a write and keeps PHP tags out of the logged text.
 */
class MY_Log extends CI_Log
{
    private const DIRECT_ACCESS_GUARD = "<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>\n\n";

    public function __construct()
    {
        $this->_levels['WARNING'] = $this->_levels['ERROR'];

        parent::__construct();
    }

    /**
     * @param string $level
     * @param string $msg
     *
     * @return bool
     */
    public function write_log($level, $msg)
    {
        if ($this->is_written($level)) {
            $this->restore_direct_access_guard();
        }

        return parent::write_log($level, $msg);
    }

    /**
     * @param string $level
     * @param string $date
     * @param string $message
     *
     * @return string
     */
    protected function _format_line($level, $date, $message)
    {
        return parent::_format_line($level, $date, str_replace(['<?', '?>'], ['&lt;?', '?&gt;'], (string) $message));
    }

    /**
     * Same decision as CI_Log::write_log(), so that entries below the threshold do not touch the file.
     */
    private function is_written($level): bool
    {
        if ($this->_enabled === false) {
            return false;
        }

        $level = mb_strtoupper((string) $level);

        if ( ! isset($this->_levels[$level])) {
            return false;
        }

        return $this->_levels[$level] <= $this->_threshold || isset($this->_threshold_array[$this->_levels[$level]]);
    }

    private function restore_direct_access_guard(): void
    {
        $filepath = $this->_log_path . $this->_log_filename;

        // A missing file gets the line from CI_Log::write_log(); other extensions are not run as PHP
        if (substr($this->_log_filename, -3) !== 'php' || ! is_file($filepath)) {
            return;
        }

        $handle = @fopen($filepath, 'c+b');
        if ($handle === false) {
            return;
        }

        flock($handle, LOCK_EX);

        // Only the first bytes are read on the usual path; the whole file only when the line is missing
        if (fread($handle, strlen(self::DIRECT_ACCESS_GUARD)) !== self::DIRECT_ACCESS_GUARD) {
            rewind($handle);
            $contents = (string) stream_get_contents($handle);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, self::DIRECT_ACCESS_GUARD . $contents);
        }

        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
