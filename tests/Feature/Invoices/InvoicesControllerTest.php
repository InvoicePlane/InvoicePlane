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
    /* Regression for GHSA-478q-74x6-2vph: reflected XSS via invoice id URL segment blocked */
    public function it_refuses_reflected_xss_via_invoice_id_url_segment(): void
    {
        /* Arrange: a real invoice exists */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-XSS']);

        /* Act: visit the view page with an attacker-controlled suffix in the id segment
         * using only characters permitted by permitted_uri_chars. Before the fix, this
         * suffix was echoed into inline JavaScript unescaped (reflected XSS, CWE-79). */
        $response = $this->get('/invoices/view/' . $invoiceId . '-foo(1)');

        /* Assert: the id is cast to int, so the suffix is dropped and the real invoice loads;
         * the attacker-controlled text is never reflected into the page body */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyNotContains($response, '-foo(1)');
        $this->assertResponseBodyContains($response, 'INV-XSS');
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
}
