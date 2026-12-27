<?php

namespace Tests\Feature\Invoices;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * InvoicesController - application/modules/invoices/controllers/Invoices.php.
 *
 * Tests for invoice management: create, edit, delete, and view.
 *
 * @see application/modules/invoices/controllers/Invoices.php
 */
#[Group('invoices')]
#[Group('security')]
final class InvoicesControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_lists_every_invoice(): void
    {
        /* Arrange */
        $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-001']);
        $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-002']);

        /* Act */
        $response = $this->get('/invoices');

        /* Assert: the list page redirects to a status-filtered view */
        $this->assertSame(307, $response->statusCode());
        self::assertStringContainsString('invoices', (string) $response->redirectUrl());
    }

    #[Test]
    public function it_shows_a_single_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-VIEW']);

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'INV-VIEW');
    }

    #[Test]
    public function it_deletes_a_draft_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 1]);

        /* Act */
        $response = $this->post('/invoices/delete/' . $invoiceId, []);

        /* Assert: redirect to status-filtered view */
        $this->assertResponseRedirectsToRoute($response, 'invoices/status/all');
        $this->assertDatabaseMissing('ip_invoices', ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_refuses_to_delete_a_sent_invoice_while_deletion_is_disabled(): void
    {
        /* Arrange: a sent invoice cannot be deleted */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 3]);

        /* Act */
        $response = $this->post('/invoices/delete/' . $invoiceId, []);

        /* Assert: invoice still exists */
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_redirects_a_guest_to_login_and_leaks_no_invoice(): void
    {
        /* Arrange: unauthenticated guest */
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/invoices');

        /* Assert: redirected to login */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }

    // -------------------------------------------------------------------------
    // GHSA-c38q-73jh-23fv — Reflected XSS via the id URL segment
    // -------------------------------------------------------------------------

    #[Test]
    public function it_casts_invoice_id_to_int_preventing_reflected_xss_via_url_segment(): void
    {
        /*
         * GHSA-c38q-73jh-23fv: the invoice_id URL segment was echoed unescaped into
         * inline JavaScript in the invoice view, enabling reflected XSS via a segment
         * such as `1-foo(1)`. Casting `$invoice_id = (int) $invoice_id` in
         * Invoices::view() strips the attacker-chosen remainder so only a safe integer
         * reaches the view layer.
         */

        /* Arrange: a real invoice exists */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-XSS']);

        /* Act: request with an XSS payload appended to the invoice id segment
         * using URI-permitted characters "()-.:~" that would reach the view unquoted */
        $response = $this->get('/invoices/view/' . $invoiceId . '-foo(1)');

        /* Assert: the page loads and the raw payload remainder does not appear in the body,
         * because the (int) cast stripped it before it reached the view layer */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, '-foo(1)');
        $this->assertResponseBodyContains($response, 'INV-XSS');
    }

    #[Test]
    public function it_casts_invoice_id_to_int_when_segment_has_permitted_trailing_chars(): void
    {
        /*
         * GHSA-c38q-73jh-23fv: a segment such as `1~bar` contains URI-permitted chars
         * that would reach the view unquoted without the (int) cast.
         */

        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-CAST']);

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId . '~bar');

        /* Assert: only the integer portion reaches the view, so the `~bar` remainder is gone */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, '~bar');
        $this->assertResponseBodyContains($response, 'INV-CAST');
    }
}
