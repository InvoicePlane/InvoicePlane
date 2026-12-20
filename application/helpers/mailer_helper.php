<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author      InvoicePlane Developers & Contributors
 * @copyright   Copyright (c) 2012 - 2018 InvoicePlane.com
 * @license     https://invoiceplane.com/license.txt
 * @link        https://invoiceplane.com
 */

/**
 * Check if mail sending is configured in the settings.
 */
function mailer_configured(): bool
{
    $CI = &get_instance();

    return ($CI->mdl_settings->setting('email_send_method') == 'phpmail')
        || ($CI->mdl_settings->setting('email_send_method') == 'sendmail')
        || (($CI->mdl_settings->setting('email_send_method') == 'smtp') && ($CI->mdl_settings->setting('smtp_server_address')));
}

/**
 * Send an invoice via email.
 *
 * @param        $invoice_id
 * @param        $invoice_template
 * @param        $from
 * @param        $to
 * @param        $subject
 * @param string $body
 *
 * @return bool
 */
function email_invoice(
    string $invoice_id,
    $invoice_template,
    array $from,
    $to,
    $subject,
    $body,
    $cc = null,
    $bcc = null,
    $attachments = null
) {
    $CI = & get_instance();

    $CI->load->helper([
        'mailer/phpmailer',
        'template',
        'invoice',
        'pdf',
    ]);

    $db_invoice = $CI->mdl_invoices->where('ip_invoices.invoice_id', $invoice_id)->get()->row();

    if ($db_invoice->sumex_id == null) {
        $invoice = generate_invoice_pdf($invoice_id, false, $invoice_template);
    } else {
        $invoice = generate_invoice_sumex($invoice_id, false, $invoice_template, true);
    }

    // Need Specific eInvoice filename?
    if ( ! empty($_SERVER['CIIname'])) {
        // Use $options['CIIname' => '{{{tags}}}'] in your config (helpers/XMLconfigs)
        // Or set $_SERVER['CIIname'] in your generator (libraries/XMLtemplates)
        $_SERVER['CIIname'] = parse_template($db_invoice, $_SERVER['CIIname']);
    }

    // $escape_values = true: the substituted fields (client_name, custom field
    // values, etc.) are untrusted and this body is sent as HTML (phpmail_send()
    // always calls isHTML()) — escape them so they can't inject markup into the
    // admin-composed template. $body itself is untouched, only the {{{...}}}
    // substitutions are escaped.
    $message = parse_template($db_invoice, $body, true);
    $subject = parse_template($db_invoice, $subject);
    $cc      = parse_template($db_invoice, $cc);
    $bcc     = parse_template($db_invoice, $bcc);
    $from    = [parse_template($db_invoice, $from[0]), parse_template($db_invoice, $from[1])];

    if ( ! enforce_copy_addresses($cc, $bcc, mailer_copy_authority((string) ($db_invoice->user_email ?? '')))) {
        return false;
    }

    $errors = [];
    if ( ! validate_email_address($to)) {
        $errors[] = 'to_email';
    }

    if ( ! validate_email_address($from[0])) {
        $errors[] = 'from_email';
    }

    if ($cc && ! validate_email_address($cc)) {
        $errors[] = 'cc_email';
    }

    if ($bcc && ! validate_email_address($bcc)) {
        $errors[] = 'bcc_email';
    }

    if ( ! check_mail_errors($errors)) {
        return false;
    }

    $message = (empty($message) ? ' ' : $message);

    return phpmail_send($from, $to, $subject, $message, $invoice, $cc, $bcc, $attachments);
}

/**
 * Send a quote via email.
 *
 * @param        $quote_id
 * @param        $quote_template
 * @param        $from
 * @param        $to
 * @param        $subject
 * @param string $body
 *
 * @return bool
 */
function email_quote(
    string $quote_id,
    $quote_template,
    array $from,
    $to,
    $subject,
    $body,
    $cc = null,
    $bcc = null,
    $attachments = null
) {
    $CI = & get_instance();

    $CI->load->helper([
        'mailer/phpmailer',
        'template',
        'pdf',
    ]);

    $quote = generate_quote_pdf($quote_id, false, $quote_template);

    $db_quote = $CI->mdl_quotes->where('ip_quotes.quote_id', $quote_id)->get()->row();

    // See the matching comment in email_invoice() above: this body is sent as
    // HTML, so the substituted values (untrusted) are escaped; $body itself
    // (the admin-composed template) is untouched.
    $message = parse_template($db_quote, $body, true);
    $subject = parse_template($db_quote, $subject);
    $cc      = parse_template($db_quote, $cc);
    $bcc     = parse_template($db_quote, $bcc);
    $from    = [parse_template($db_quote, $from[0]), parse_template($db_quote, $from[1])];

    if ( ! enforce_copy_addresses($cc, $bcc, mailer_copy_authority((string) ($db_quote->user_email ?? '')))) {
        return false;
    }

    $errors = [];
    if ( ! validate_email_address($to)) {
        $errors[] = 'to_email';
    }

    if ( ! validate_email_address($from[0])) {
        $errors[] = 'from_email';
    }

    if ($cc && ! validate_email_address($cc)) {
        $errors[] = 'cc_email';
    }

    if ($bcc && ! validate_email_address($bcc)) {
        $errors[] = 'bcc_email';
    }

    if ( ! check_mail_errors($errors)) {
        return false;
    }

    $message = (empty($message) ? ' ' : $message);

    return phpmail_send($from, $to, $subject, $message, $quote, $cc, $bcc, $attachments);
}

/**
 * Send an email if the status of an email changed.
 *
 * @param        $quote_id
 * @param string $status   string "accepted" or "rejected"
 *
 * @return bool if the email was sent
 */
function email_quote_status(string $quote_id, $status)
{
    if ( ! mailer_configured()) {
        return false;
    }

    $CI = & get_instance();
    $CI->load->helper('mailer/phpmailer');

    $quote    = $CI->mdl_quotes->where('ip_quotes.quote_id', $quote_id)->get()->row();
    $index    = env('REMOVE_INDEXPHP', true) ? '' : 'index.php';
    $base_url = base_url('/' . $index . '/quotes/view/' . $quote_id);

    // This email is sent as HTML (phpmailer_helper.php sets isHTML()); the client name is
    // user-controlled (set by an admin, but reflected via a guest-triggered action here), so
    // it must be escaped before landing in the subject/body just like the link.
    $client_name = htmlspecialchars((string) $quote->client_name, ENT_QUOTES, 'UTF-8');
    $safe_url    = htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8');

    $user_email = $quote->user_email;
    $subject    = sprintf(
        trans('quote_status_email_subject'),
        $client_name,
        mb_strtolower(lang($status)),
        $quote->quote_number
    );
    $body = sprintf(
        nl2br(trans('quote_status_email_body')),
        $client_name,
        mb_strtolower(lang($status)),
        $quote->quote_number,
        '<a href="' . $safe_url . '">' . $safe_url . '</a>'
    );

    return phpmail_send($user_email, $user_email, $subject, $body);
}

/**
 * Whether $email is one e-mail address or a list of them, separated by commas or by semicolons.
 *
 * Spaces around an address are allowed, as they are when a client is saved (form validation rule
 * valid_emails): "a@example.com, b@example.com" is the usual way to type a list, and a list the client
 * form accepts must not be refused when the invoice is sent. A missing address (null, as the column can
 * hold) is not an address.
 *
 * @param string|null $email
 */
function validate_email_address($email): bool
{
    $email  = (string) $email;
    $emails = (str_contains($email, ',')) ? explode(',', $email) : explode(';', $email);

    foreach ($emails as $emailItem) {
        if ( ! filter_var(trim($emailItem), FILTER_VALIDATE_EMAIL)) {
            return false;
        }
    }

    return true;
}

/**
 * The domain CC and BCC addresses must belong to: the mailer_internal_domain setting, else the domain
 * of the sender address (smtp_mail_from, or the document owner's address when that is empty).
 */
function mailer_internal_domain(string $sender): string
{
    $domain = strtolower(ltrim(trim((string) get_setting('mailer_internal_domain')), '@'));

    if ($domain !== '') {
        return $domain;
    }

    $at = strrpos($sender, '@');

    return $at === false ? '' : strtolower(trim(substr($sender, $at + 1)));
}

/**
 * Splits a CC/BCC field and returns its addresses as a comma separated list, or false when any of them
 * is malformed (display names, header injection) or outside the organisation's domain. An unknown
 * domain refuses every address instead of switching the check off.
 *
 * @return false|string
 */
function authorize_copy_addresses($list, string $sender)
{
    $list = (string) $list;

    if (trim($list) === '') {
        return '';
    }

    $domain    = mailer_internal_domain($sender);
    $addresses = [];

    foreach (preg_split('/[,;]/', $list) as $address) {
        $address = trim($address);

        if ($address === '') {
            continue;
        }

        $at = strrpos($address, '@');

        if ($domain === ''
            || ! filter_var($address, FILTER_VALIDATE_EMAIL)
            || $at === false
            || strtolower(substr($address, $at + 1)) !== $domain) {
            return false;
        }

        $addresses[] = $address;
    }

    return implode(',', $addresses);
}

/**
 * The address whose domain authorises CC/BCC addresses: the configured sender (smtp_mail_from), else the document
 * owner. It is deliberately not the From address of the message, which an e-mail template may set to any domain.
 */
function mailer_copy_authority(string $owner_email): string
{
    $configured = trim((string) get_setting('smtp_mail_from'));

    return $configured !== '' ? $configured : $owner_email;
}

/**
 * Replaces $cc and $bcc by their normalised lists. Returns false, with the refusal flashed, when one of them is
 * not allowed; the caller decides what to do (the interactive controllers redirect, cron skips the e-mail).
 */
function enforce_copy_addresses(&$cc, &$bcc, string $sender): bool
{
    $allowed_cc  = authorize_copy_addresses($cc, $sender);
    $allowed_bcc = authorize_copy_addresses($bcc, $sender);

    if ($allowed_cc === false || $allowed_bcc === false) {
        $CI = & get_instance();
        $CI->session->set_flashdata('alert_error', trans('cc_bcc_own_domain_only'));

        return false;
    }

    $cc  = $allowed_cc;
    $bcc = $allowed_bcc;

    return true;
}

/**
 * Flashes the validation errors of an e-mail. Returns false when there are any, so the caller can stop; it does not
 * redirect, because email_invoice()/email_quote() are also called by the recurring-invoice cron, where redirect() exits
 * and aborts the run for every later invoice. The interactive controllers redirect themselves.
 *
 * @param array<int, string> $errors
 */
function check_mail_errors(array $errors = []): bool
{
    if ($errors === []) {
        return true;
    }

    $CI     = & get_instance();
    $fields = $errors;
    foreach ($errors as $i => $e) {
        $errors[$i] = strtr(trans('form_validation_valid_email'), ['{field}' => trans($e)]);
    }

    // The cron has nobody to show the flash message to: without this line an unsent invoice leaves no trace
    // of the reason. Only the names of the fields are logged, not their values.
    log_message('error', '[Mailer] E-mail not sent, invalid address in: ' . implode(', ', $fields));

    $CI->session->set_flashdata('alert_error', implode('<br>', $errors));

    return false;
}
