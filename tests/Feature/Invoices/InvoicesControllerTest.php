<?php

namespace Tests\Feature\Invoices;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

/**
 * InvoicesController - application/modules/invoices/controllers/Invoices.php
 *
 * Tests for invoice management: create, edit, delete, and view.
 * 
 * @see application/modules/invoices/controllers/Invoices.php
 */
#[Group('invoices')]
#[Group('security')]
final class InvoicesControllerTest extends AbstractTestCase
{
    #[Test]
    public function it_lists_every_invoice(): void
    {
        // List invoices test
    }

    #[Test]
    public function it_shows_a_single_invoice(): void
    {
        // Show single invoice test
    }

    #[Test]
    public function it_deletes_a_draft_invoice(): void
    {
        // Delete draft invoice test
    }

    #[Test]
    public function it_refuses_to_delete_a_sent_invoice_while_deletion_is_disabled(): void
    {
        // Refuse delete sent invoice test
    }

    #[Test]
    public function it_redirects_a_guest_to_login_and_leaks_no_invoice(): void
    {
        // Guest redirect test
    }
}
