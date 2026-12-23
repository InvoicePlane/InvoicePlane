<?php

namespace Tests\Concerns;

/**
 * Trait for seeding invoice-related entities in tests.
 *
 * Methods are designed to be called via $this->seedInvoice() from test classes.
 * Override array can be used to customize the seeded invoice.
 */
trait SeedsInvoices
{
    /**
     * Seed an invoice into the database.
     *
     * @param array $overrides Additional/override values for the invoice
     *
     * @return int The invoice ID
     */
    protected function seedInvoice(array $overrides = []): int
    {
        $defaults = [
            'user_id'              => 1,
            'client_id'            => 1,
            'invoice_group_id'     => 1,
            'invoice_status_id'    => 1,
            'invoice_date_created' => date('Y-m-d'),
            'invoice_date_due'     => date('Y-m-d', strtotime('+30 days')),
            'invoice_number'       => 'INV-' . time() . '-' . random_int(100, 999),
            'invoice_date_expires' => date('Y-m-d', strtotime('+60 days')),
            'invoice_total'        => '0.00',
            'invoice_paid'         => '0.00',
            'invoice_balance'      => '0.00',
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_invoices', $merged);
    }

    /**
     * Seed a payable invoice.
     *
     * @param array $overrides Additional/override values
     *
     * @return int The invoice ID
     */
    protected function seedPayableInvoice(array $overrides = []): int
    {
        $defaults = [
            'user_id'              => 1,
            'client_id'            => 1,
            'invoice_status_id'    => 2,  // unpaid
            'invoice_date_created' => date('Y-m-d'),
            'invoice_date_due'     => date('Y-m-d', strtotime('+30 days')),
            'invoice_number'       => 'PAY-' . time() . '-' . random_int(100, 999),
            'invoice_total'        => '100.00',
            'invoice_paid'         => '0.00',
            'invoice_balance'      => '100.00',
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_invoices', $merged);
    }
}
