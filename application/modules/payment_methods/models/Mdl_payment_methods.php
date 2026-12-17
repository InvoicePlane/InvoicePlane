<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author		InvoicePlane Developers & Contributors
 * @copyright	Copyright (c) 2012 - 2018 InvoicePlane.com
 * @license		https://invoiceplane.com/license.txt
 * @link		https://invoiceplane.com
 */

#[AllowDynamicProperties]
class Mdl_Payment_Methods extends Response_Model
{
    public $table = 'ip_payment_methods';

    public $primary_key = 'ip_payment_methods.payment_method_id';

    public function default_select()
    {
        $this->db->select('SQL_CALC_FOUND_ROWS *', false);
    }

    public function order_by()
    {
        $this->db->order_by('ip_payment_methods.payment_method_name');
    }

    /**
     * UNTDID 4461 payment means codes (BT-81) selectable for e-invoicing
     * (Factur-X / ZUGFeRD SpecifiedTradeSettlementPaymentMeans/TypeCode).
     * NULL/empty falls back to 30 (bank transfer).
     *
     * @return array<int, string> code => translated label
     */
    public function payment_means_typecodes(): array
    {
        return [
            10 => trans('payment_means_code_10'),
            20 => trans('payment_means_code_20'),
            30 => trans('payment_means_code_30'),
            42 => trans('payment_means_code_42'),
            48 => trans('payment_means_code_48'),
            49 => trans('payment_means_code_49'),
            57 => trans('payment_means_code_57'),
            58 => trans('payment_means_code_58'),
            59 => trans('payment_means_code_59'),
            97 => trans('payment_means_code_97'),
        ];
    }

    /**
     * @return array
     */
    public function validation_rules()
    {
        return [
            'payment_method_name' => [
                'field' => 'payment_method_name',
                'label' => trans('payment_method'),
                'rules' => 'required',
            ],
            'payment_method_typecode' => [
                'field' => 'payment_method_typecode',
                'label' => trans('payment_method_typecode'),
                // Empty is allowed (CI skips non-required rules on empty input)
                // and means: fall back to TypeCode 30 in the XML generators.
                'rules' => 'trim|integer|in_list[10,20,30,42,48,49,57,58,59,97]',
            ],
        ];
    }

    /**
     * The empty select option is posted as '' — store NULL instead so the
     * INT column is not fed an empty string on MySQL strict mode.
     *
     * @return array
     */
    public function db_array()
    {
        $db_array = parent::db_array();

        if (array_key_exists('payment_method_typecode', $db_array)
            && trim((string) $db_array['payment_method_typecode']) === '') {
            $db_array['payment_method_typecode'] = null;
        }

        return $db_array;
    }
}
