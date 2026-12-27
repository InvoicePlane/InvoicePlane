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
class Base_Controller extends MX_Controller
{
    /** @var bool */
    public $ajax_controller = false;

    /**
     * Base_Controller constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->config->load('invoice_plane');
        $this->setSecurityHeaders();

        // Don't allow non-ajax requests to ajax controllers
        if ($this->ajax_controller && ! $this->input->is_ajax_request()) {
            show_error('Access denied', 403);
        }

        $this->load->helper('url');

        // Globally disallow GET requests to delete methods
        if (mb_strstr(current_url(), 'delete') && $this->input->method() !== 'post') {
            show_404();
        }

        // Load basic stuff
        $this->load->library('session');
        $this->load->helper('redirect');

        // Check if database has been configured
        if ( ! env_bool('SETUP_COMPLETED')) {
            redirect('/welcome');
        } else {
            $this->load->library(['encryption', 'form_validation', 'session', 'ClientTitleEnum']);
            $this->load->database();

            $this->load->helper(['trans', 'number', 'pager', 'invoice', 'date', 'form', 'echo', 'user', 'client', 'country', 'security']);

            // Load setting model and load settings
            $this->load->model('settings/mdl_settings');
            if ($this->mdl_settings != null) {
                $this->mdl_settings->load_settings();
            }

            $this->load->helper('settings');

            // Load the language based on user config, fall back to system if needed
            $user_lang = $this->session->userdata('user_language');
            if (empty($user_lang) || $user_lang == 'system') {
                set_language(get_setting('default_language'));
            } else {
                set_language($user_lang);
            }

            $this->load->helper('language');

            // Load the layout module to start building the app
            $this->load->module('layout');
        }
    }

    protected function setSecurityHeaders(): void
    {
        $this->load->helper('ip_security');

        foreach (security_frame_headers() as $header) {
            $this->output->set_header($header);
        }

        $this->output->set_header('Referrer-Policy: strict-origin-when-cross-origin');

        if (env_bool('ENABLE_X_CONTENT_TYPE_OPTIONS', 'true')) {
            $this->output->set_header('X-Content-Type-Options: nosniff');
        }
    }

    /**
     * Central JSON answer of the Ajax controllers (since 1.7.2).
     *
     * With CSRF regeneration the token the client holds is spent by this request, so a keyed answer also carries
     * the next one. A list (products, tasks, an empty result) is sent as it is: adding a key would turn the JSON
     * array into an object with the token as one of its items.
     */
    protected function json_encode_ajax(array|object $response): void
    {
        $is_list = is_array($response) && array_is_list($response);

        if ( ! $is_list && $this->config->item('csrf_protection') && $this->config->item('csrf_regenerate')) {
            $response = (array) $response;

            $response[$this->security->get_csrf_token_name()] = $this->security->get_csrf_hash();
        }

        echo json_encode($response);
    }
}
