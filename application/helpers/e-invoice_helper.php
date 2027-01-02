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
 *
 * eInvoicing based on Verony Idea - since 1.6.3
 */

/**
 * Check if an invoice has invoice-level taxes applied.
 * Invoice-level taxes are only applicable in legacy calculation mode and are not
 * supported in e-invoices (UBL/CII), causing a total divergence between PDF and XML.
 * Queries the ip_invoice_tax_rates table directly to avoid missing rows if the
 * model has been soft-deleted or the relationship is not fully loaded. Only rows
 * with a nonzero amount count (they are the ones that move the PDF total); a
 * negative amount is a real tax correction and counts too.
 *
 * @param int $invoice_id
 *
 * @return bool True if invoice-level taxes exist, false otherwise
 */
function invoice_has_invoice_level_taxes(int $invoice_id): bool
{
    $CI = &get_instance();

    $result = $CI->db->select('COUNT(*) as tax_count')
        ->from('ip_invoice_tax_rates')
        ->where('invoice_id', $invoice_id)
        ->where('invoice_tax_rate_amount !=', 0)
        ->get()
        ->row();

    return ($result && $result->tax_count > 0);
}

/**
 * Returns path of invoice xml generated file.
 *
 * @scope  helpers/pdf_helper.php (2)
 */
function generate_xml_invoice_file($invoice, $items, string $xml_lib, string $filename, $options): string
{
    // Security: Validate xml_lib to prevent path traversal in library loading
    if ( ! preg_match('/^[a-zA-Z0-9_-]+$/', $xml_lib)
        || str_contains($xml_lib, '..')
        || str_contains($xml_lib, '/')
        || str_contains($xml_lib, '\\')) {
        log_message('error', trans('log_invalid_xml_library_name') . ': ' . $xml_lib);
        throw new Exception(trans('log_invalid_xml_library_name'));
    }

    if (invoice_has_invoice_level_taxes($invoice->invoice_id)) {
        log_message('warning', 'Invoice ' . sanitize_for_logging((string) $invoice->invoice_id)
            . ' has invoice-level taxes which are not supported in e-invoices; XML will exclude these amounts.');
    }

    $CI = &get_instance();

    $CI->load->library('XMLtemplates/' . $xml_lib . 'Xml', [
        'invoice'  => $invoice,
        'items'    => $items,
        'filename' => $filename,
        'options'  => $options,
    ], 'ublciixml');
    $CI->ublciixml->xml();

    return UPLOADS_TEMP_FOLDER . $filename . '.xml';
}

function include_rdf(string $embedXml, string $urn = 'factur-x'): string
{
    return '<rdf:Description rdf:about="" xmlns:zf="urn:' . $urn . ':pdfa:CrossIndustryDocument:invoice:1p0#">' . "\n"
         . '  <zf:DocumentType>INVOICE</zf:DocumentType>' . "\n"
         . '  <zf:DocumentFileName>' . $embedXml . '</zf:DocumentFileName>' . "\n"
         . '  <zf:Version>1.0</zf:Version>' . "\n"
         . '  <zf:ConformanceLevel>COMFORT</zf:ConformanceLevel>' . "\n"
         . '</rdf:Description>' . "\n";
}

/**
 * Validates XML config ID to prevent path traversal attacks.
 *
 * @param string $xml_id The XML config ID to validate
 *
 * @return bool True if valid, false otherwise
 */
function is_valid_xml_config_id(string $xml_id): bool
{
    // Prevent path traversal attacks
    if (empty($xml_id)
        || str_contains($xml_id, '..')
        || str_contains($xml_id, '/')
        || str_contains($xml_id, '\\')
        || str_contains($xml_id, "\0")) {
        return false;
    }

    // Only allow alphanumeric characters, hyphens, and underscores
    if ( ! preg_match('/^[a-zA-Z0-9_-]+$/', $xml_id)) {
        return false;
    }

    // Verify the file exists in the correct directory
    $safe_path    = APPPATH . 'helpers/XMLconfigs/' . $xml_id . '.php';
    $real_path    = realpath(dirname($safe_path));
    $expected_dir = realpath(APPPATH . 'helpers/XMLconfigs');

    if ($real_path !== $expected_dir) {
        return false;
    }

    return file_exists($safe_path);
}

/**
 * Returns all available xml-template items.
 *
 * @scope  modules/clients/controllers/Clients.php
 */
function get_xml_template_files(): array
{
    $xml_template_items = [];
    $path               = APPPATH . 'helpers/XMLconfigs/';
    $xml_config_files   = is_dir($path) ? array_diff(scandir($path), ['.', '..']) : [];

    foreach ($xml_config_files as $key => $xml_config_file) {
        $xml_config_files[$key] = str_replace('.php', '', $xml_config_file);

        // Security: Validate XML config ID before including
        if ( ! is_valid_xml_config_id($xml_config_files[$key])) {
            log_message('error', trans('log_invalid_xml_config_id') . ': ' . $xml_config_files[$key]);
            continue;
        }

        if (file_exists($path . $xml_config_files[$key] . '.php') && include $path . $xml_config_files[$key] . '.php') {
            // By default config filename
            $generator = $xml_config_files[$key];
            // Use other template? (Optional)
            if ( ! empty($xml_setting['generator'])) {
                $generator = $xml_setting['generator'];
            }

            // The template to generate the e-invoice file exist?
            if (file_exists(APPPATH . 'libraries/XMLtemplates/' . $generator . 'Xml.php')) {
                // Add the name in list + translated country
                $xml_template_items[$xml_config_files[$key]] = $xml_setting['full-name']
                . ' - ' . get_country_name(trans('cldr'), $xml_setting['countrycode']);
            }
        }
    }

    return $xml_template_items;
}

/**
 * Set the calculation mode for Quote/Invoice view & many more (tricks)
 * Returns the XML template (UBL/CII) fullname of a given client_e-invoice_version value.
 *
 * @param $xml_id
 *
 * @used in get_einvoice_usage
 *
 * @scope modules/clients/views/(form|view).php
 *
 * @return mixed
 */
function get_xml_full_name(string $xml_id)
{
    // Security: Validate XML config ID to prevent path traversal
    if ( ! is_valid_xml_config_id($xml_id)) {
        log_message('error', trans('log_invalid_xml_config_id_get_full_name') . ': ' . $xml_id);

        return;
    }

    if (file_exists(APPPATH . 'helpers/XMLconfigs/' . $xml_id . '.php')) {
        include APPPATH . 'helpers/XMLconfigs/' . $xml_id . '.php';
        $CI = & get_instance();
        // Shift calculation mode (false by default). Need true? See Dev Note on ipconfig example
        $CI->config->set_item('legacy_calculation', ! empty($xml_setting['legacy_calculation']));

        return $xml_setting['full-name'] . ' - ' . get_country_name(trans('cldr'), $xml_setting['countrycode']);
    }
}

/**
 * @param int $user_id : get result only with it (or all if null)
 *
 * @return array $user(s)
 */
function get_admin_active_users($user_id = ''): array
{
    $CI = &get_instance();

    $where = ['user_type' => '1', 'user_active' => '1']; // Administrators Active Only
    if ($user_id) {
        $where['user_id'] = $user_id;
    }

    return $CI->db->from('ip_users')->where($where)->get()->result();
}

/**
 * @scope clients, quotes & invoices controllers
 *
 * @param object $client
 * @param int    $user_id : get result only with it (or all if null)
 *
 * @return object $req_fields
 */
function get_req_fields_einvoice($client = null, $user_id = ''): object
{
    $cid = empty($client->client_id) ? 0 : $client->client_id; // Client is New (form) or exist
    $c   = new stdClass();
    // check if required (einvoicing) fields are filled in?
    $c->address_1 = $cid && $client->client_address_1 == '' ? 1 : 0;
    $c->zip       = $cid && $client->client_zip == '' ? 1 : 0;
    $c->city      = $cid && $client->client_city == '' ? 1 : 0;
    $c->country   = $cid && $client->client_country == '' ? 1 : 0;
    $c->company   = $cid && $client->client_company == '' ? 1 : 0;
    $c->tax_code  = $cid && $client->client_tax_code == '' ? 1 : 0;
    $c->vat_id    = $cid && $client->client_vat_id == '' ? 1 : 0;
    // Tweak to run with or without VAT
    if ($c->company + $c->vat_id == 2) {
        $c->company = 0;
        $c->vat_id  = 0;
    }

    $total_empty_fields_client = 0;
    foreach ($c as $val) {
        $total_empty_fields_client += $val;
    }

    $c->einvoicing_empty_fields = $total_empty_fields_client;
    $c->show_table              = (int) ( ! $c->einvoicing_empty_fields);

    // Begin to save results
    $req_fields                = new stdClass();
    $req_fields->clients[$cid] = $c;

    if (empty($user_id)) {
        // Init user in session (tricks to make it 1st)
        $req_fields->users[$_SESSION['user_id']] = null;
    }

    // $show_table = $c->einvoicing_empty_fields;
    $show_table = 0; // Only user

    // Get user(s) fields for eInvoicing
    $users = get_admin_active_users($user_id);
    foreach ($users as $o) {
        $u = new stdClass();
        // check if required (eInvoicing) fields are filled in? todo: user_iban user_bic?
        $u->address_1 = $o->user_address_1 != '' ? 0 : 1;
        $u->zip       = $o->user_zip != '' ? 0 : 1;
        $u->city      = $o->user_city != '' ? 0 : 1;
        $u->country   = $o->user_country != '' ? 0 : 1;
        $u->company   = $o->user_company != '' ? 0 : 1;
        $u->tax_code  = $o->user_tax_code != '' ? 0 : 1;
        $u->vat_id    = $o->user_vat_id != '' ? 0 : 1;
        // Tweak to run with or without VAT
        if ($u->company + $u->vat_id == 2) {
            $u->company = 0;
            $u->vat_id  = 0;
        }

        $total_empty_fields_user = 0;
        foreach ($u as $val) {
            $total_empty_fields_user += $val;
        }

        // Check mandatory fields (no company, client, email address, ...)
        $u->einvoicing_empty_fields = $total_empty_fields_user;

        // User records filled? (in relation with client)
        $u->tr_show_address_1 = $u->address_1 + $c->address_1 > 0 ? 1 : 0;
        $u->tr_show_zip       = $u->zip + $c->zip > 0 ? 1 : 0;
        $u->tr_show_city      = $u->city + $c->city > 0 ? 1 : 0;
        $u->tr_show_country   = $u->country + $c->country > 0 ? 1 : 0;
        $u->tr_show_company   = $u->company + $c->company > 0 ? 1 : 0;
        $u->tr_show_tax_code  = $u->tax_code + $c->tax_code > 0 ? 1 : 0;
        $u->tr_show_vat_id    = $u->vat_id + $c->vat_id > 0 ? 1 : 0;
        // Show user table when sum of tr_show > 0
        $u->show_table = $u->tr_show_address_1 + $u->tr_show_zip + $u->tr_show_city + $u->tr_show_country + $u->tr_show_company + $u->tr_show_tax_code + $u->tr_show_vat_id > 0 ? 1 : 0;

        // No nessessary to check but for handly loop in view
        $u->user_name = $o->user_name;

        // Save user
        $req_fields->users[$o->user_id] = $u;
        $show_table += $u->show_table;
    }

    $req_fields->show_table = $show_table;

    return $req_fields;
}

/**
 * @scope pdf helper, quotes & invoices controllers
 *
 * @param object $invoice | $quote
 * @param object $items
 */
function get_einvoice_usage($invoice, array $items, $full = true): object
{
    $einvoice       = new stdclass();
    $einvoice->name = false;
    $einvoice->user = false;
    if ( ! get_setting('einvoicing')) {
        return $einvoice;
    }

    // eInvoice activated for client
    // Check if database has been migrated to 1.6.3+ (where einvoicing fields were added)
    $client_einvoicing_active  = 0;
    $client_einvoicing_version = '';

    if (property_exists($invoice, 'client_einvoicing_active') && property_exists($invoice, 'client_einvoicing_version')) {
        // Fields exist - database is migrated to 1.6.3 or higher
        $client_einvoicing_active  = $invoice->client_einvoicing_active;
        $client_einvoicing_version = $invoice->client_einvoicing_version;

        // Sanitize values before logging to prevent log injection via control characters
        $sanitized_client_einvoicing_active  = preg_replace('/[\r\n]+/', '', (string) $client_einvoicing_active);
        $sanitized_client_einvoicing_version = preg_replace('/[\r\n]+/', '', (string) $client_einvoicing_version);

        log_message(
            'debug',
            '[eInvoicing] Fields found: client_einvoicing_active=' . $sanitized_client_einvoicing_active
            . ', client_einvoicing_version=' . $sanitized_client_einvoicing_version
        );
    } else {
        // Fields don't exist - database hasn't been migrated to 1.6.3+
        $CI = &get_instance();
        $CI->load->model('settings/mdl_versions');
        $current_version = $CI->mdl_versions->get_current_version();
        $current_version = $current_version ?: 'unknown';

        log_message('warning', '[eInvoicing] Database version mismatch detected: Running source code 1.6.3+ with database version ' . $current_version);
        log_message('warning', '[eInvoicing] Missing fields: client_einvoicing_active and client_einvoicing_version not found in invoice object');
        log_message('warning', '[eInvoicing] Using default values: client_einvoicing_active=0, client_einvoicing_version=""');
        log_message('warning', '[eInvoicing] Please run database migration 039_1.6.3.sql to add these fields');
    }

    $on = ($client_einvoicing_active > 0 && $client_einvoicing_version != '');
    if ($on) {
        // Set eInvoice name
        $einvoice->name = $client_einvoicing_version;
        if ($full) {
            $einvoice->name = get_xml_full_name($einvoice->name);
            // Good item tax usage? Legacy calculation false: Alert if not standard taxes
            $on = ! items_tax_usages_bad($items); // false or array ids[0] no taxes, ids[1] taxes + alert notification
        }

        // Check user (invoicer able to make an eInvoice file)
        if ($on) {
            // National Identification Number
            $on = (bool) $invoice->user_tax_code;
            // Item & tax?
            if ($on && $items && $items[0]->item_tax_rate_percent) {
                // Company + vat id filled (for Subject to VAT)
                $on = $invoice->user_company && $invoice->user_vat_id;
            }
        }

        $einvoice->user = $on;
    }

    return $einvoice;
}

/**
 * @param $items
 */
function get_items_tax_usages($items): array
{
    $checks = [[], []];

    foreach ($items as $item) {
        if ($item->item_tax_rate_percent) {
            $checks[1][] = $item->item_id;
        } else {
            $checks[0][] = $item->item_id;
        }
    }

    return $checks;
}

/**
 * Return if a is standardized taxes with legacy_calculation false in ipconfig
 * For obtain a Valid xml data. See in temp/einvoice-test.xml (debug true).
 *
 * @Scopes Invoices controllers
 *
 * @param $items
 */
function items_tax_usages_bad($items): mixed
{
    // Only Legacy calculation have global taxes - since v1.6.3
    if (config_item('legacy_calculation')) {
        return false;
    }

    // Check if taxe are in all or not alert
    $checks = get_items_tax_usages($items);

    // Bad: One with 0 Ok (false), No 0 NoOk (true)
    if (count($checks[0]) != 0 && count($checks[1]) != 0) {
        $CI = & get_instance();
        $CI->session->set_flashdata(
            'alert_warning',
            '<h3 class="pull-right"><a class="btn btn-default" href="javascript:check_items_tax_usages(true);"><i class="fa fa-cogs"></i> ' . trans('view') . '</a></h3>'
            . trans('items_tax_usages_bad_set')
        );

        return $checks;
    }

    return false;
}
