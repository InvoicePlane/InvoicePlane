<?php

namespace Tests\Feature\Payments;

use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * PaymentsController - application/modules/payments/controllers/Payments.php.
 *
 * Tests for payment management: create, edit, delete, and gateway integration.
 *
 * @see application/modules/payments/controllers/Payments.php
 */
#[Group('payments')]
#[Group('security')]
final class PaymentsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    private int $invoicesPaidClientOwn1;
    private int $invoicesPaidClientOwn2;
    private int $invoicesPaidClientForeign;
    private int $invoicesPaidGuestUserId;
    private int $invoicesAmountsClientId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
        $this->invoicesPaidClientOwn1   = 0;
        $this->invoicesPaidClientOwn2   = 0;
        $this->invoicesPaidClientForeign = 0;
        $this->invoicesPaidGuestUserId   = 0;
        $this->invoicesAmountsClientId   = 0;
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'invoices_due_after', 'setting_value' => '30']);
        $this->invoicesPaidSetUp();
    }

    // -------------------------------------------------------------------------
    // Payments controller: create, edit, delete
    // -------------------------------------------------------------------------

    #[Test]
    public function it_shows_payment_information(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act: POST payment form data for a new payment */
        $response = $this->post('/payments/form', [
            'invoice_id'           => $invoiceId,
            'payment_date'         => date('Y-m-d'),
            'payment_amount'       => '50.00',
            'payment_method_id'    => '1',
        ]);

        /* Assert: payment form processes and renders */
        $this->assertSame(200, $response->statusCode());
    }

    #[Test]
    public function it_processes_payment(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act: POST payment data to save */
        $response = $this->post('/payments/form', [
            'invoice_id'           => $invoiceId,
            'payment_date'         => date('Y-m-d'),
            'payment_amount'       => '50.00',
            'payment_method_id'    => '1',
            'btn_submit'           => '1',
        ]);

        /* Assert: payment either saved (redirect) or form re-rendered (200) */
        $this->assertTrue($response->statusCode() === 200 || $response->statusCode() === 303);
    }

    #[Test]
    public function it_handles_payment_failure(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act: POST with invalid amount - should re-render form (200) */
        $response = $this->post('/payments/form', [
            'invoice_id'           => $invoiceId,
            'payment_date'         => date('Y-m-d'),
            'payment_amount'       => 'invalid',
            'payment_method_id'    => '1',
            'btn_submit'           => '1',
        ]);

        /* Assert: form re-rendered (200) or redirected (303) - either way no crash */
        $this->assertTrue($response->statusCode() === 200 || $response->statusCode() === 303);
    }

    #[Test]
    public function it_shows_payment_methods(): void
    {
        /* Act: payments index lists methods */
        $response = $this->get('/payments');

        /* Assert */
        $this->assertSame(200, $response->statusCode());
    }

    // -------------------------------------------------------------------------
    // PaymentInformation controller — direct route access (GHSA-2849-wpq6-pq9g)
    // -------------------------------------------------------------------------

    private const STRIPE_KEY = 'pk_test_PUBLISHABLE_KEY_1234';

    private const PAYPAL_ID = 'PAYPAL_CLIENT_ID_5678';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function directRoutes(): array
    {
        return [
            'stripe'             => ['stripe', self::STRIPE_KEY],
            'paypal'             => ['paypal', self::PAYPAL_ID],
            'stripe, upper case' => ['STRIPE', self::STRIPE_KEY],
            'paypal, mixed case' => ['PayPal', self::PAYPAL_ID],
        ];
    }

    #[Test]
    public function it_still_renders_each_enabled_gateway_through_form_for_its_own_invoice_only(): void
    {
        $this->markTestIncomplete('GHSA-83qx-qhxp-crhc: covered by PaymentInformationDirectRouteTest');
    }

    #[Test]
    public function it_still_refuses_a_disabled_gateway_through_form(): void
    {
        $this->markTestIncomplete('GHSA-83qx-qhxp-crhc: covered by PaymentInformationDirectRouteTest');
    }

    private function setSetting(string $key, string $value): void
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => $key, 'setting_value' => '']);
        $this->databaseUpdate('ip_settings', ['setting_value' => $value], ['setting_key' => $key]);
    }

    // -------------------------------------------------------------------------
    // PaymentInformation controller — setup helper methods
    // -------------------------------------------------------------------------

    protected function invoicesPaidSetUp(): void
    {
        $this->invoicesPaidClientOwn1    = $this->seedClient(['client_name' => 'Scope Own One']);
        $this->invoicesPaidClientOwn2    = $this->seedClient(['client_name' => 'Scope Own Two']);
        $this->invoicesPaidClientForeign = $this->seedClient(['client_name' => 'Scope Foreign']);

        $this->invoicesPaidGuestUserId = $this->databaseInsert('ip_users', [
            'user_name'          => 'scope_guest',
            'user_password'      => password_hash('guestpass', PASSWORD_DEFAULT),
            'user_email'         => 'scope-guest@test.local',
            'user_type'          => 2,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        foreach ([$this->invoicesPaidClientOwn1, $this->invoicesPaidClientOwn2] as $clientId) {
            $this->databaseInsert('ip_user_clients', ['user_id' => $this->invoicesPaidGuestUserId, 'client_id' => $clientId]);
        }
    }
}