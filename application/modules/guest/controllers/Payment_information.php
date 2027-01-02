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
class Payment_Information extends Base_Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->load->model('invoices/mdl_invoices');
    }

    /**
     * Shows the online payment form of an open invoice. A missing or unknown key redirects like any other
     * invoice that cannot be paid.
     *
     * @param string|null $invoice_url_key
     * @param string|null $payment_provider
     */
    public function form($invoice_url_key = null, $payment_provider = null)
    {
        $this->load->model('payment_methods/mdl_payment_methods');
        $disable_form = false;

        // Check if the invoice exists and is billable
        $invoice = $this->mdl_invoices->guest_visible()->where('ip_invoices.invoice_url_key', $invoice_url_key)->get()->row();

        if ( ! $invoice) {
            $this->session->set_flashdata('alert_error', lang('invoice_not_found'));
            redirect('guest'); // /invoices
        }

        // Security: the enable_online_payments master switch gates the entire public
        // payment workflow (GHSA-82h8-735g-3pfp). Hiding the payment link in a view is
        // not server-side authorization: with the master off, no payment UI or gateway
        // configuration is served — even when an individual gateway is enabled and the
        // invoice is payable. The gateway controllers enforce the same switch through
        // their _gatewayAvailable() helpers.
        if ((int) get_setting('enable_online_payments') !== 1) {
            show_404();
        }

        // Check if the invoice is payable
        if ($invoice->invoice_balance == 0) {
            if ($this->session->user_id) {
                $this->session->set_flashdata('alert_info', lang('invoice_already_paid'));
                redirect('guest'); // /invoices
            }

            $disable_form = true;
            show_404();
        }

        // Get all payment gateways
        $this->load->model('mdl_settings');
        $this->config->load('payment_gateways');
        $gateways = $this->config->item('payment_gateways');

        $available_drivers = [];
        if ( ! $disable_form) {
            foreach ($gateways as $driver => $fields) {
                $d = mb_strtolower($driver);

                if (get_setting('gateway_' . $d . '_enabled') == 1) {
                    $invoice_payment_method = $invoice->payment_method;
                    $driver_payment_method  = get_setting('gateway_' . $d . '_payment_method');

                    if ($invoice_payment_method == 0 || $driver_payment_method == 0 || $driver_payment_method == $invoice_payment_method) {
                        $available_drivers[] = $driver;
                    }
                }
            }
        }

        // If only one provider is available, serve it without showing options
        if (count($available_drivers) == 1) {
            $payment_provider = $available_drivers[0];
        }

        // Get additional invoice information
        $payment_method = $this->mdl_payment_methods->where('payment_method_id', $invoice->payment_method)->get()->row();
        if ($invoice->payment_method == 0) {
            $payment_method = null;
        }

        $is_overdue = ($invoice->invoice_balance > 0 && strtotime($invoice->invoice_date_due) < time());

        // Return the view
        $data = [
            'disable_form'     => $disable_form,
            'invoice'          => $invoice,
            'gateways'         => $available_drivers,
            'payment_method'   => $payment_method,
            'is_overdue'       => $is_overdue,
            'invoice_url_key'  => $invoice_url_key,
            'payment_provider' => $payment_provider,
        ];

        $this->load->view('guest/payment_information', $data);

        if ($payment_provider) {
            // The gateway pages link back with a lower-case name ("paypal"), the drivers are listed in config case ("PayPal").
            foreach ($available_drivers as $driver) {
                if (strcasecmp($driver, (string) $payment_provider) === 0) {
                    $payment_provider = $driver;

                    break;
                }
            }

            // Only dispatch to drivers that are in the computed allowlist.
            if ( ! in_array($payment_provider, $available_drivers, true)) {
                show_404();
            }
            $this->{$payment_provider}($invoice_url_key);
        }
    }

    /**
     * Load the stripe payments page
     * with the pertinent data.
     *
     * @return View the stripe page view
     */
    protected function stripe($invoice_url_key)
    {
        // Get the api key for which the card token must be generated
        $data = [
            'stripe_api_key'  => get_setting('gateway_stripe_apiKeyPublic'),
            'invoice_url_key' => $invoice_url_key,
        ];
        $this->load->view('guest/gateways/stripe', $data);
    }

    /**
     * Create the order on PayPal and load the
     * paypal payments page.
     *
     * @param string $invoice_url_key
     *
     * @return View the paypal page view
     */
    protected function paypal($invoice_url_key)
    {
        $data = [
            'paypal_client_id'      => get_setting('gateway_paypal_clientId'),
            'invoice_url_key'       => $invoice_url_key,
            'currency'              => $this->mdl_settings->setting('gateway_paypal_currency'),
            'advanced_credit_cards' => (int) get_setting('gateway_paypal_advancedCreditCards') === 1,
            'venmo'                 => get_setting('gateway_paypal_venmo'),
        ];
        $this->load->view('guest/gateways/paypal', $data);
    }
}
