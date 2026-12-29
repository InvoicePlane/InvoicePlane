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

#[AllowDynamicProperties]
class Mailer extends Admin_Controller
{
    private bool $mailer_configured;

    /**
     * Mailer constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->helper('mailer');

        $this->mailer_configured = mailer_configured();

        if ( ! $this->mailer_configured) {
            $this->layout->buffer('content', 'mailer/not_configured');
            $this->layout->render();
        }
    }

    /**
     * @param $invoice_id
     */
    public function invoice($invoice_id)
    {
        if ( ! $this->mailer_configured) {
            return;
        }

        $this->load->model(
            [
                'email_templates/mdl_email_templates',
                'custom_fields/mdl_custom_fields',
                'invoices/mdl_templates',
                'invoices/mdl_invoices',
                'upload/mdl_uploads',
            ]
        );

        $this->load->helper(['template', 'dropzone']);

        $invoice           = $this->mdl_invoices->get_by_id($invoice_id);
        $email_template_id = select_email_invoice_template($invoice);
        $email_template    = '{}';

        if ($email_template_id) {
            $email_template = json_encode($this->mdl_email_templates->get_by_id($email_template_id), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }

        // Get all custom fields
        $custom_fields = [];
        foreach (array_keys($this->mdl_custom_fields->custom_tables()) as $table) {
            $custom_fields[$table] = $this->mdl_custom_fields->by_table($table)->get()->result();
        }

        // Determine default sender email: use smtp_mail_from setting if configured, otherwise fall back to user email
        $default_from_email = get_setting('smtp_mail_from');
        if (empty($default_from_email)) {
            $default_from_email = $invoice->user_email;
        }

        $this->layout->set(
            [
                'selected_email_template' => $email_template_id,
                'selected_pdf_template'   => select_pdf_invoice_template($invoice),
                'email_templates'         => $this->mdl_email_templates->where('email_template_type', 'invoice')->get()->result(),
                'email_template'          => $email_template,
                'custom_fields'           => $custom_fields,
                'pdf_templates'           => $this->mdl_templates->get_invoice_templates(),
                'invoice'                 => $invoice,
                'to_email'                => invoice_recipient_email($invoice),
                'default_from_email'      => $default_from_email,
            ]
        );
        $this->layout->buffer('content', 'mailer/invoice');
        $this->layout->render();
    }

    /**
     * @param $quote_id
     */
    public function quote($quote_id)
    {
        if ( ! $this->mailer_configured) {
            return;
        }

        $this->load->model(
            [
                'email_templates/mdl_email_templates',
                'custom_fields/mdl_custom_fields',
                'invoices/mdl_templates',
                'quotes/mdl_quotes',
                'upload/mdl_uploads',
            ]
        );

        $this->load->helper('dropzone');

        $email_template_id = get_setting('email_quote_template');
        $email_template    = '{}';

        if ($email_template_id) {
            $email_template = json_encode($this->mdl_email_templates->get_by_id($email_template_id), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }

        // Get all custom fields
        $custom_fields = [];
        foreach (array_keys($this->mdl_custom_fields->custom_tables()) as $table) {
            $custom_fields[$table] = $this->mdl_custom_fields->by_table($table)->get()->result();
        }

        $quote = $this->mdl_quotes->get_by_id($quote_id);

        // Determine default sender email: use smtp_mail_from setting if configured, otherwise fall back to user email
        $default_from_email = get_setting('smtp_mail_from');
        if (empty($default_from_email)) {
            $default_from_email = $quote->user_email;
        }

        $this->layout->set(
            [
                'selected_email_template' => $email_template_id,
                'selected_pdf_template'   => get_setting('pdf_quote_template'),
                'email_templates'         => $this->mdl_email_templates->where('email_template_type', 'quote')->get()->result(),
                'email_template'          => $email_template,
                'custom_fields'           => $custom_fields,
                'pdf_templates'           => $this->mdl_templates->get_quote_templates(),
                'quote'                   => $quote,
                'default_from_email'      => $default_from_email,
            ]
        );
        $this->layout->buffer('content', 'mailer/quote');
        $this->layout->render();
    }

    /**
     * @param $invoice_id
     */
    public function send_invoice(string $invoice_id)
    {
        if ($this->input->post('btn_cancel')) {
            redirect('invoices/view/' . $invoice_id);
        }

        if ( ! $this->mailer_configured) {
            return;
        }

        $this->load->model('invoices/mdl_invoices');
        $invoice = $this->mdl_invoices->get_by_id($invoice_id);
        if (! $invoice) {
            show_404();
        }

        $pdf_template = $this->input->post('pdf_template', true);
        $subject      = $this->input->post('subject');
        $body         = $this->input->post('body');

        $to = invoice_recipient_email($invoice);

        $from_email = get_setting('smtp_mail_from');
        if (empty($from_email)) {
            $from_email = $invoice->user_email;
        }
        $from_name = get_setting('smtp_mail_from_name');
        if (empty($from_name)) {
            $from_name = $invoice->user_name;
        }
        $from = [$from_email, $from_name];

        $this->load->helper('html_sanitizer');

        if (is_plain_text($body)) {
            $body = nl2br($body);
        }

        $cc  = $this->input->post('cc');
        $bcc = $this->input->post('bcc');

        $this->load->model('upload/mdl_uploads');
        $attachment_files = $this->mdl_uploads->get_invoice_uploads($invoice_id);

        $this->mdl_invoices->generate_invoice_number_if_applicable($invoice_id);

        if (email_invoice($invoice_id, $pdf_template, $from, $to, $subject, $body, $cc, $bcc, $attachment_files)) {
            $this->mdl_invoices->mark_sent($invoice_id);
            $this->session->set_flashdata('alert_success', trans('email_successfully_sent'));
            redirect('invoices/view/' . $invoice_id);
        }

        redirect('mailer/invoice/' . $invoice_id);
    }

    /**
     * @param $quote_id
     */
    public function send_quote(string $quote_id)
    {
        if ($this->input->post('btn_cancel')) {
            redirect('quotes/view/' . $quote_id);
        }

        if ( ! $this->mailer_configured) {
            return;
        }

        $this->load->model('quotes/mdl_quotes');
        $quote = $this->mdl_quotes->get_by_id($quote_id);
        if (! $quote) {
            show_404();
        }

        $pdf_template = $this->input->post('pdf_template');
        $subject      = $this->input->post('subject');
        $body         = $this->input->post('body');

        $to = $quote->client_email;

        $from_email = get_setting('smtp_mail_from');
        if (empty($from_email)) {
            $from_email = $quote->user_email;
        }
        $from_name = get_setting('smtp_mail_from_name');
        if (empty($from_name)) {
            $from_name = $quote->user_name;
        }
        $from = [$from_email, $from_name];

        $this->load->helper('html_sanitizer');

        if (is_plain_text($body)) {
            $body = nl2br($body);
        }

        $cc  = $this->input->post('cc');
        $bcc = $this->input->post('bcc');

        $this->load->model('upload/mdl_uploads');
        $attachment_files = $this->mdl_uploads->get_quote_uploads($quote_id);

        $this->mdl_quotes->generate_quote_number_if_applicable($quote_id);

        if (email_quote($quote_id, $pdf_template, $from, $to, $subject, $body, $cc, $bcc, $attachment_files)) {
            $this->mdl_quotes->mark_sent($quote_id);
            $this->session->set_flashdata('alert_success', trans('email_successfully_sent'));

            redirect('quotes/view/' . $quote_id);
        }

        redirect('mailer/quote/' . $quote_id);
    }
}
