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
 * This class puts the line back before a write, writes nothing to a log file it could not give the
 * line, and keeps PHP tags out of the logged text.
 */
class MY_Log extends CI_Log
{
    private const DIRECT_ACCESS_GUARD = "<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>\n\n";

    /** True while the log file is locked for the repair; anything logged in that time would wait on that lock forever. */
    private bool $repairing = false;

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
        if ($this->repairing) {
            return false;
        }

        if ($this->is_written($level)) {
            $this->repairing = true;

            try {
                $guarded = $this->restore_direct_access_guard();
            } finally {
                $this->repairing = false;
            }

            // Nothing is added to a log file that could not be given its line: it stays a PHP file
            // that runs from its first byte. The failure cannot be logged either, for the same reason.
            if ( ! $guarded) {
                return false;
            }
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

    /**
     * @return bool false when the log file exists as a PHP file and could not be given its line
     */
    private function restore_direct_access_guard(): bool
    {
        $filepath = $this->_log_path . $this->_log_filename;

        // A missing file gets the line from CI_Log::write_log(); other extensions are not run as PHP
        if (substr($this->_log_filename, -3) !== 'php' || ! is_file($filepath)) {
            return true;
        }

        $handle = @fopen($filepath, 'c+b');
        if ($handle === false) {
            return false;
        }

        flock($handle, LOCK_EX);

        // Only the first bytes are read on the usual path
        $guarded = fread($handle, strlen(self::DIRECT_ACCESS_GUARD)) === self::DIRECT_ACCESS_GUARD
            || $this->prepend_direct_access_guard($handle);

        flock($handle, LOCK_UN);
        fclose($handle);

        return $guarded;
    }

    /**
     * The file keeps its inode, because other requests hold it open for appending and wait on its lock.
     * The new contents are first built in a second file, in chunks, so that a large log needs no memory
     * and the log is only emptied once that copy is complete. If writing it back fails, the copy stays
     * in the log folder so that nothing is lost; it is a .php file that starts with the line, so it is
     * no more readable from outside than the log itself.
     *
     * Failures are read from the return values. The calls are silenced because a PHP notice here would
     * be handed to this logger while it holds the lock.
     *
     * @param resource $handle the log file, opened for reading and writing and locked
     *
     * @return bool whether the log file now starts with the line
     */
    protected function prepend_direct_access_guard($handle): bool
    {
        $size = (int) (fstat($handle)['size'] ?? 0);

        // An emptied log, the usual case after rotation, needs no copy
        if ($size === 0) {
            return @fwrite($handle, self::DIRECT_ACCESS_GUARD) === strlen(self::DIRECT_ACCESS_GUARD);
        }

        // tempnam() creates the file with mode 0600 whatever the umask or a default ACL on the folder
        // says: the copy holds the whole log and may outlive this request. It falls back to the system
        // temp folder when it cannot write here, which is not where a kept copy belongs.
        $created = @tempnam($this->_log_path, 'log-repair-');
        if ($created === false) {
            return false;
        }

        $copy_path = $created . '.php';

        if (realpath(dirname($created)) !== realpath($this->_log_path) || ! @rename($created, $copy_path)) {
            @unlink($created);

            return false;
        }

        $copy = @fopen($copy_path, 'r+b');
        if ($copy === false) {
            @unlink($copy_path);

            return false;
        }

        rewind($handle);

        $complete = @fwrite($copy, self::DIRECT_ACCESS_GUARD) === strlen(self::DIRECT_ACCESS_GUARD)
            && @stream_copy_to_stream($handle, $copy) === $size;

        if ( ! $complete) {
            fclose($copy);
            @unlink($copy_path);

            return false;
        }

        rewind($copy);
        rewind($handle);
        $restored = @ftruncate($handle, 0)
            && @stream_copy_to_stream($copy, $handle) === $size + strlen(self::DIRECT_ACCESS_GUARD);
        fclose($copy);

        if ($restored) {
            @unlink($copy_path);
        }

        return $restored;
    }
}
