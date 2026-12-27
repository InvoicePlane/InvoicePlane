<?php

namespace Tests\Feature\Payments;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_payment_information(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act: POST payment form data for a new payment */
        $response = $this->post('/payments/form', [
            'invoice_id' => $invoiceId,
            'payment_date' => date('Y-m-d'),
            'payment_amount' => '50.00',
            'payment_method_id' => '1',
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
            'invoice_id' => $invoiceId,
            'payment_date' => date('Y-m-d'),
            'payment_amount' => '50.00',
            'payment_method_id' => '1',
            'btn_submit' => '1',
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
            'invoice_id' => $invoiceId,
            'payment_date' => date('Y-m-d'),
            'payment_amount' => 'invalid',
            'payment_method_id' => '1',
            'btn_submit' => '1',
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
    #[Test]
    /* Regression for GHSA-4gpg-v8r4-53x5: peer admin cannot pay another client's invoice */
    public function it_refuses_peer_admin_payment_for_another_clients_invoice(): void
    {
        /* Arrange: a peer admin tries to pay another client's invoice */
        $clientA = $this->seedClient(['client_name' => 'Client A']);
        $clientB = $this->seedClient(['client_name' => 'Client B']);
        $invoiceId = $this->seedInvoice($clientB, ['invoice_number' => 'INV-B-001']);
        /* Peer administrator (user_type=1 but not user_id=1) */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: peer admin tries to submit payment for another client's invoice */
        $response = $this->post('/payments/form', [
            'invoice_id' => $invoiceId,
            'payment_date' => date('Y-m-d'),
            'payment_amount' => '50.00',
            'payment_method_id' => '1',
            'btn_submit' => '1',
        ]);

        /* Assert: request is refused */
        $this->assertSame(403, $response->statusCode(), 'Peer admin cannot pay another client\'s invoice');
    }

}
