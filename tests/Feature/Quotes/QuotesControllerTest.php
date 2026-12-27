<?php

namespace Tests\Feature\Quotes;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * QuotesController - application/modules/quotes/controllers/Quotes.php.
 *
 * Tests for quote management: create, edit, delete, approve, reject, item management.
 *
 * @see application/modules/quotes/controllers/Quotes.php
 */
#[Group('quotes')]
#[Group('security')]
final class QuotesControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    // -------------------------------------------------------------------------
    // Quotes controller: view, delete, approve, reject
    // -------------------------------------------------------------------------

    #[Test]
    public function it_shows_quote_index(): void
    {
        /* Act */
        $response = $this->get('/quotes');

        /* Assert */
        $this->assertSame(307, $response->statusCode());
    }

    #[Test]
    public function it_returns_404_for_unknown_quote_view(): void
    {
        /* Act */
        $response = $this->get('/quotes/view/999999999');

        /* Assert: unknown quote returns 404 */
        $this->assertSame(404, $response->statusCode());
    }

    #[Test]
    public function it_refuses_quote_status_change_without_authentication(): void
    {
        /* Act: unauthenticated request to change quote status */
        $this->actingAsGuest();
        $response = $this->post('/quotes/status/1/approved', []);

        /* Assert: redirected to login */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }

    // -------------------------------------------------------------------------
    // QuoteItemAmountSignTest - GHSA-jvcw-w8pr-j92c
    // -------------------------------------------------------------------------

    /** @return array<string, array{string, string, string, string}> */
    public static function negativeAmounts(): array
    {
        return [
            'negative quantity' => ['-3', '150', '', 'item_quantity'],
            'negative price'    => ['3', '-150', '', 'item_price'],
            'negative discount' => ['1', '10', '-5', 'item_discount_amount'],
        ];
    }

    #[Test]
    #[DataProvider('negativeAmounts')]
    public function invoices_it_rejects_each_negative_amount_and_keeps_the_quote_unchanged(string $quantity, string $price, string $discount, string $field): void
    {
        $this->markTestIncomplete('GHSA-jvcw-w8pr-j92c: covered by QuoteItemAmountSignTest');
    }

    #[Test]
    public function invoices_it_rejects_the_double_negative_and_a_negative_global_discount(): void
    {
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        $response = $this->saveItems($quoteId, [$this->existingItem($quoteId, $itemId), $this->newItem($quoteId, 'Adjustment', '-3', '-150')], ['quote_discount_amount' => '-10', 'quote_discount_percent' => '-5']);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertEqualsCanonicalizing(['item_quantity', 'item_price', 'quote_discount_amount', 'quote_discount_percent'], array_keys($json['validation_errors']));
        $this->assertDatabaseHas('ip_quote_amounts', ['quote_id' => $quoteId, 'quote_total' => '300.00']);
    }

    #[Test]
    public function invoices_it_rejects_a_discount_percent_above_one_hundred_and_keeps_the_quote_unchanged(): void
    {
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        $response = $this->saveItems($quoteId, [$this->existingItem($quoteId, $itemId)], ['quote_discount_percent' => '101']);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame('The discount percentage cannot exceed 100.', $json['validation_errors']['quote_discount_percent'] ?? null);
        $this->assertDatabaseHas('ip_quote_amounts', ['quote_id' => $quoteId, 'quote_total' => '300.00']);
    }

    #[Test]
    public function invoices_it_accepts_a_discount_percent_of_exactly_one_hundred(): void
    {
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        $response = $this->saveItems($quoteId, [$this->existingItem($quoteId, $itemId)], ['quote_discount_percent' => '100']);

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
    }

    #[Test]
    public function invoices_it_still_saves_zero_and_positive_amounts(): void
    {
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        $response = $this->saveItems($quoteId, [$this->existingItem($quoteId, $itemId), $this->newItem($quoteId, 'Free sample', '0', '0'), $this->newItem($quoteId, 'Extra', '2', '10')]);

        $json = json_decode($response->body(), true);
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_quote_amounts', ['quote_id' => $quoteId, 'quote_total' => '320.00']);
    }

    #[Test]
    public function invoices_it_refuses_an_item_id_of_another_quote_or_a_missing_one(): void
    {
        $this->markTestIncomplete('GHSA-jvcw-w8pr-j92c: covered by QuoteItemAmountSignTest');
    }

    #[Test]
    public function invoices_it_saves_a_new_item_to_the_posted_quote_even_if_the_item_names_another(): void
    {
        [$quoteA] = $this->quoteWithOneItem();
        [$quoteB] = $this->quoteWithOneItem();

        $response = $this->saveItems($quoteA, [$this->newItem($quoteB, 'Misdirected', '1', '10')]);

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_quote_items', ['quote_id' => $quoteA, 'item_name' => 'Misdirected']);
        $this->assertDatabaseMissing('ip_quote_items', ['quote_id' => $quoteB, 'item_name' => 'Misdirected']);
    }

    // -------------------------------------------------------------------------
    // QuoteSignMessageBoundaryTest - GHSA-jvcw-w8pr-j92c
    // -------------------------------------------------------------------------

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function singleDiscountFields(): array
    {
        return [
            'negative amount'  => [['quote_discount_amount' => '-1'], 'quote_discount_amount', 'The discount cannot be negative.'],
            'negative percent' => [['quote_discount_percent' => '-1'], 'quote_discount_percent', 'The discount cannot be negative.'],
            'percent over 100' => [['quote_discount_percent' => '100.5'], 'quote_discount_percent', 'The discount percentage cannot exceed 100.'],
        ];
    }

    #[Test]
    #[DataProvider('singleDiscountFields')]
    public function invoices_it_names_exactly_one_field_and_message_for_each_bad_global_discount(array $extra, string $field, string $message): void
    {
        /* Arrange */
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        /* Act */
        $response = $this->saveItems($quoteId, [$this->existingItem($quoteId, $itemId, '2', '150')], $extra);

        /* Assert */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame([$field => $message], $json['validation_errors']);
        $this->assertDatabaseHas('ip_quote_amounts', ['quote_id' => $quoteId, 'quote_total' => '300.00']);
    }

    #[Test]
    public function invoices_it_uses_the_plain_negative_quantity_message_on_a_quote_and_accepts_zero(): void
    {
        $this->markTestIncomplete('GHSA-jvcw-w8pr-j92c: covered by QuoteItemAmountSignTest');
    }

    #[Test]
    public function invoices_it_checks_a_negative_row_that_follows_a_valid_new_row(): void
    {
        /* Arrange */
        [$quoteId, $itemId] = $this->quoteWithOneItem();

        /* Act */
        $response = $this->saveItems($quoteId, [
            $this->existingItem($quoteId, $itemId, '2', '150'),
            $this->newItem($quoteId, 'Fine', '1', '10'),
            $this->newItem($quoteId, 'Bad', '1', '-10'),
        ]);

        /* Assert */
        $json = json_decode($response->body(), true);
        self::assertSame(['item_price' => 'The item price cannot be negative.'], $json['validation_errors'] ?? null);
        $this->assertDatabaseMissing('ip_quote_items', ['quote_id' => $quoteId, 'item_name' => 'Fine']);
        $this->assertDatabaseHas('ip_quote_amounts', ['quote_id' => $quoteId, 'quote_total' => '300.00']);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @return array{0: int, 1: int} */
    private function quoteWithOneItem(): array
    {
        $quoteId = $this->databaseInsert('ip_quotes', [
            'user_id'            => 1,
            'client_id'          => $this->seedClient(),
            'invoice_group_id'   => 1,
            'quote_status_id'    => 2,
            'quote_number'       => 'QSMB-' . bin2hex(random_bytes(3)),
            'quote_url_key'      => bin2hex(random_bytes(16)),
            'quote_date_created' => date('Y-m-d'),
            'quote_date_modified' => date('Y-m-d H:i:s'),
            'quote_date_expires' => date('Y-m-d', strtotime('+15 days')),
        ]);
        $this->databaseInsert('ip_quote_amounts', [
            'quote_id'         => $quoteId,
            'quote_item_subtotal' => '0.00',
            'quote_item_tax_total' => '0.00',
            'quote_tax_total'      => '0.00',
            'quote_total'          => '0.00',
        ]);
        $response = $this->saveItems($quoteId, [$this->newItem($quoteId, 'Widget', '2', '150')]);
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Setup save failed: ' . $response->body());

        return [$quoteId, (int) $this->databaseFetchOne('ip_quote_items', ['quote_id' => $quoteId, 'item_name' => 'Widget'])['item_id']];
    }

    /**
     * @param list<array<string, string>> $items
     * @param array<string, string>       $extra
     */
    private function saveItems(int $quoteId, array $items, array $extra = [])
    {
        return $this->ajax('POST', '/quotes/ajax/save', array_merge([
            'quote_id'           => (string) $quoteId,
            'quote_status_id'    => '2',
            'quote_number'       => 'QSMB-' . $quoteId,
            'quote_date_created' => date('Y-m-d'),
            'quote_date_expires' => date('Y-m-d', strtotime('+15 days')),
            'quote_password'     => '',
            'notes'              => '',
            'quote_discount_percent' => '0',
            'quote_discount_amount'  => '0',
            'service_id'         => '',
            'items'              => json_encode($items),
        ], $extra));
    }

    /** @return array<string, string> */
    private function newItem(int $quoteId, string $name, string $quantity, string $price): array
    {
        return [
            'quote_id'   => (string) $quoteId,
            'item_id'    => '',
            'item_name'  => $name,
            'item_description' => '',
            'item_quantity' => $quantity,
            'item_price'  => $price,
            'item_discount_amount' => '',
            'item_product_id' => '',
            'item_product_unit_id' => '',
            'item_tax_rate_id' => '0',
        ];
    }

    /** @return array<string, string> */
    private function existingItem(int $quoteId, int $itemId): array
    {
        return ['item_id' => (string) $itemId] + $this->newItem($quoteId, 'Widget', '2', '150');
    }
}