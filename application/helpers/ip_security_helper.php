<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author      InvoicePlane Developers & Contributors
 * @copyright   Copyright (c) 2012 - 2025 InvoicePlane.com
 * @license     https://invoiceplane.com/license.txt
 * @link        https://invoiceplane.com
 */

/**
 * InvoicePlane Security Helper.
 *
 * Provides cryptographically secure functions for token generation, password reset tokens,
 * and other security-critical operations. This helper uses PHP's random_bytes() for CSPRNG.
 *
 * Note: This helper is named 'ip_security' to avoid conflicts with CodeIgniter's core
 * 'security' helper which provides different functionality (XSS filtering, CSRF, etc).
 */

/**
 * Sanitize exception message for logging to prevent log injection.
 *
 * @param string $message The exception message to sanitize
 *
 * @return string The sanitized message
 */
function sanitize_exception_for_logging(string $message): string
{
    // Try to use file_security_helper if loaded
    if (function_exists('sanitize_for_logging')) {
        return sanitize_for_logging($message);
    }

    // Fallback: Remove control characters to prevent log injection
    return str_replace(["\r", "\n"], '', $message);
}

/**
 * Generate a cryptographically secure random token.
 *
 * Uses PHP's random_bytes() with fallback to paragonie/random_compat for older PHP versions.
 * Provides 128+ bits of entropy for security-critical operations like password resets.
 *
 * @param int $length The length of the raw token in bytes (default: 32 bytes = 256 bits)
 *                    Must be greater than 0. The returned hex string will be twice this length.
 *
 * @return string The token as a hexadecimal string (twice the byte length)
 *
 * @throws InvalidArgumentException If $length is less than or equal to 0
 * @throws RuntimeException         If random_bytes() fails (should never happen with PHP 7.0+)
 */
function generate_secure_token(int $length = 32): string
{
    // Validate input: length must be positive
    if ($length <= 0) {
        throw new InvalidArgumentException('Token length must be greater than 0, got: ' . $length);
    }

    try {
        // Generate cryptographically secure random bytes
        $randomBytes = random_bytes($length);

        // Convert to hexadecimal for safe storage and transmission
        return bin2hex($randomBytes);
    } catch (Exception|Error $e) {
        // This should never happen with PHP 7.0+ or random_compat library
        // Catch both Exception and Error for comprehensive coverage
        $safeMessage = sanitize_exception_for_logging($e->getMessage());
        log_message('error', 'Failed to generate secure random token: ' . $safeMessage);
        throw new RuntimeException('Unable to generate secure random token');
    }
}

/**
 * Generate a cryptographically secure password reset token.
 *
 * Creates a token with 256 bits of entropy (32 bytes), suitable for password reset operations.
 * This replaces the previous insecure implementation that used md5(time() + email + mt_rand()).
 *
 * Note: The old implementation generated 32-character tokens (md5 output).
 *       This new implementation generates 64-character hexadecimal tokens for increased security.
 *
 * @return string A 64-character hexadecimal token (32 bytes of randomness = 256 bits entropy)
 */
function generate_password_reset_token(): string
{
    // Generate 32 bytes (256 bits) of entropy
    // This provides sufficient security against brute force attacks
    return generate_secure_token(32);
}

/**
 * Store only a digest of a password reset token: the emailed link carries the token itself, so
 * reading the users table (backup, SQL injection elsewhere) does not yield a usable reset link.
 */
function hash_password_reset_token(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Generate a cryptographically secure salt for password hashing.
 *
 * Creates a 22-character base64-encoded salt suitable for bcrypt password hashing.
 * This replaces the previous insecure implementation that used sha1(mt_rand()).
 *
 * @return string A 22-character base64-encoded salt
 */
function generate_secure_salt(): string
{
    try {
        // Generate 16 bytes (128 bits) of random data
        $randomBytes = random_bytes(16);

        // Encode to base64, normalize to bcrypt's allowed alphabet, and take first 22 characters
        // bcrypt expects the "crypt" base64 alphabet: ./0-9A-Za-z and no '=' padding
        $base64 = base64_encode($randomBytes);
        // Translate '+' to '.' for crypt-style base64 and remove '=' padding
        $base64 = rtrim(strtr($base64, '+', '.'), '=');

        return mb_substr($base64, 0, 22);
    } catch (Exception|Error $e) {
        // Catch both Exception and Error for comprehensive coverage
        $safeMessage = sanitize_exception_for_logging($e->getMessage());
        log_message('error', 'Failed to generate secure salt: ' . $safeMessage);
        throw new RuntimeException('Unable to generate secure salt');
    }
}

/**
 * Fingerprint of the password an authenticated session was created with.
 *
 * Stored in the session at login and compared on every request (User_Controller), so changing or
 * resetting a password ends every other session of that user on its next request, whatever the
 * session driver. HMAC with the encryption key so the session never carries anything derived from
 * the bare password hash.
 */
function session_credential_fingerprint(string $password_hash): string
{
    return hash_hmac('sha256', $password_hash, (string) config_item('encryption_key'));
}

/**
 * Re-read the acting user's role, active flag and password fingerprint from the
 * database and revoke the session when it no longer matches.
 *
 * Guest-facing controllers that extend Base_Controller directly (e.g. View) do not
 * pass through User_Controller/Guest_Controller, so they never revalidate the session
 * against the authoritative ip_users record. A password change or reset would otherwise
 * leave the old session authorised. This helper is the shared check used by
 * User_Controller and by any controller that needs the same guarantee.
 *
 * @param string $required_type The user_type the session must hold (e.g. '2' for guest)
 */
function revalidate_user_session(string $required_type): void
{
    $CI = & get_instance();

    $user_id = $CI->session->userdata('user_id');

    $current = null;
    if ($user_id) {
        $current = $CI->db
            ->select('user_type, user_active, user_password')
            ->where('user_id', $user_id)
            ->get('ip_users')
            ->row();
    }

    if ( ! $current
        || (int) $current->user_active !== 1
        || (string) $current->user_type !== $required_type
    ) {
        session_destroy();
        redirect('sessions/login');

        return;
    }

    // A password change or reset ends every session created with the old password.
    $CI->load->helper('ip_security');
    $fingerprint         = session_credential_fingerprint((string) $current->user_password);
    $session_fingerprint = (string) $CI->session->userdata('user_credential');

    if ($session_fingerprint === '') {
        // Session created before fingerprints existed: bind it to the current password once.
        $CI->session->set_userdata('user_credential', $fingerprint);
    } elseif ( ! hash_equals($fingerprint, $session_fingerprint)) {
        session_destroy();
        redirect('sessions/login');

        return;
    }

    // Keep the session role in sync with the authoritative database value.
    if ((string) $CI->session->userdata('user_type') !== (string) $current->user_type) {
        $CI->session->set_userdata('user_type', $current->user_type);
    }
}

if ( ! function_exists('security_frame_headers')) {
    /**
     * The clickjacking headers, derived from X_FRAME_OPTIONS.
     *
     * Only SAMEORIGIN and DENY are valid values; anything else (ALLOWALL, ALLOW-FROM ..., a typo)
     * falls back to SAMEORIGIN so a bad setting can never produce an invalid X-Frame-Options that
     * browsers ignore. The CSP frame-ancestors follows the same choice, so DENY blocks framing in
     * browsers that read the CSP instead of X-Frame-Options.
     *
     * @return string[] complete header lines
     */
    function security_frame_headers(): array
    {
        $ancestors = ['SAMEORIGIN' => "'self'", 'DENY' => "'none'"];
        $option    = mb_strtoupper(trim((string) env('X_FRAME_OPTIONS', 'SAMEORIGIN')));

        if ( ! isset($ancestors[$option])) {
            $option = 'SAMEORIGIN';
        }

        return [
            'X-Frame-Options: ' . $option,
            "Content-Security-Policy: frame-ancestors {$ancestors[$option]}; object-src 'none'; base-uri 'self'",
        ];
    }
}
