<?php

namespace Tests\Concerns;

/**
 * Trait for seeding payment-related entities in tests.
 *
 * Methods are designed to be called via $this->seedPayment() from test classes.
 * Override array can be used to customize the seeded payment.
 */
trait SeedsPayments
{
    /**
     * Seed a payment into the database.
     *
     * @param array $overrides Additional/override values for the payment
     *
     * @return mixed The payment result
     */
    protected function seedPayment(array $overrides = []): mixed
    {
        $defaults = [
            'invoice_id'        => 1,
            'payment_method'    => 'cash',
            'payment_amount'    => 100.00,
            'payment_date'      => date('Y-m-d'),
            'payment_status_id' => 1,
            'payment_reference' => 'REF-' . time(),
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_payments', $merged);
    }

    /**
     * Seed a PayPal payment.
     *
     * @param array $overrides Additional/override values
     *
     * @return mixed The payment result
     */
    protected function seedPaypalPayment(array $overrides = []): mixed
    {
        $defaults = [
            'invoice_id'           => 1,
            'payment_method'       => 'paypal',
            'payment_amount'       => 100.00,
            'payment_date'         => date('Y-m-d'),
            'payment_status_id'    => 1,
            'payment_reference'    => 'PAYPAL-' . time(),
            'payment_gateway_data' => '{}',
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_payments', $merged);
    }
}
