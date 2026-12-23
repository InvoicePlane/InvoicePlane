<?php

namespace Tests\Concerns;

/**
 * Trait for seeding quote-related entities in tests.
 *
 * Methods are designed to be called via $this->seedQuote() from test classes.
 * Override array can be used to customize the seeded quote.
 */
trait SeedsQuotes
{
    /**
     * Seed a quote into the database.
     *
     * @param array $overrides Additional/override values for the quote
     * @return int The quote ID
     */
    protected function seedQuote(array $overrides = []): int
    {
        $defaults = [
            'user_id'             => 1,
            'client_id'           => 1,
            'invoice_group_id'    => 1,
            'quote_status_id'     => 2,
            'quote_date_created'  => date('Y-m-d'),
            'quote_date_expires'  => date('Y-m-d', strtotime('+30 days')),
            'quote_number'        => 'QUO-' . time() . '-' . random_int(100, 999),
            'quote_url_key'       => bin2hex(random_bytes(16)),
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_quotes', $merged);
    }
}
