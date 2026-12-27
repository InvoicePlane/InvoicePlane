<?php

namespace Tests\Feature\Invoices;

use Mdl_Invoice_Amounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionFunction;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;
use View;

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
        $this->invoicesPaidClientOwn1   = 0;
        $this->invoicesPaidClientOwn2   = 0;
        $this->invoicesPaidClientForeign = 0;
        $this->invoicesPaidGuestUserId   = 0;
        $this->invoicesAmountsClientId   = 0;
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'invoices_due_after', 'setting_value' => '30']);
        $this->invoicesPaidSetUp();
    }

    // -------------------------------------------------------------------------
    // Invoice management: create, edit, delete, and view
    // -------------------------------------------------------------------------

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

    // -------------------------------------------------------------------------
    // GHSA-qq8q-gf24-576m — Archived PDF filenames
    // -------------------------------------------------------------------------

    #[Test]
    public function invoices_it_archives_each_generated_invoice_pdf_under_a_fresh_32_hex_token_followed_by_its_name(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $clientId = $this->seedClient();
        $invoice  = $this->seedInvoice($clientId, ['invoice_number' => 'ZZSECRET7731', 'invoice_status_id' => 2], ['invoice_total' => '100.00', 'invoice_balance' => '100.00']);
        $before   = $this->invoicesArchiveFiles();

        /* Act */
        $first  = $this->get('/invoices/generate_pdf/' . $invoice);
        $second = $this->get('/invoices/generate_pdf/' . $invoice);

        /* Assert */
        $this->assertResponseStatusCode($first, 200);
        $this->assertResponseStatusCode($second, 200);
        $new           = array_values(array_diff($this->invoicesArchiveFiles(), $before));
        $this->createdArchiveFiles = array_map(static fn (string $f): string => ROOT_PATH . '/uploads/archive/' . $f, $new);

        self::assertCount(2, $new, 'Two generations must produce two distinct archive files (a deterministic name would collide).');
        $tokens = [];
        foreach ($new as $name) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}_.*ZZSECRET7731\.pdf$/', $name, 'Token first, then the document name, so the copy stays findable.');
            $tokens[] = substr($name, 0, 32);
        }
        self::assertCount(2, array_unique($tokens), 'The token must differ per generation; a name derived from the invoice would repeat.');
    }

    #[Test]
    public function invoices_it_lists_an_archived_invoice_when_the_archive_is_filtered_by_its_number(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $invoice = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'ZZFIND4417', 'invoice_status_id' => 2], ['invoice_total' => '100.00', 'invoice_balance' => '100.00']);
        $before  = $this->invoicesArchiveFiles();
        $this->get('/invoices/generate_pdf/' . $invoice);
        $new           = array_values(array_diff($this->invoicesArchiveFiles(), $before));
        $this->createdArchiveFiles = array_map(static fn (string $f): string => ROOT_PATH . '/uploads/archive/' . $f, $new);

        /* Act */
        $hit  = $this->ajax('POST', '/filter/ajax/filter_archives', ['filter_query' => 'ZZFIND4417']);
        $miss = $this->ajax('POST', '/filter/ajax/filter_archives', ['filter_query' => 'ZZFIND9999']);

        /* Assert: the filter reaches the copy by number although the name starts with a random token */
        self::assertCount(1, $new);
        self::assertStringContainsString($new[0], $hit->body());
        self::assertStringNotContainsString($new[0], $miss->body());
    }

    #[Test]
    public function invoices_it_lists_the_archive_newest_first_even_though_names_start_with_a_random_token(): void
    {
        $this->markTestIncomplete('Feature exists in upstream develop but not in ivpl/xprmt');
        /* Arrange: the newest file has the lexically smallest name, so a name sort would put it last */
        $this->actingAsAdmin();
        $folder = ROOT_PATH . '/uploads/archive/';
        $newest = $folder . '00000000000000000000000000000000_ZZORDER-NEW.pdf';
        $oldest = $folder . 'ffffffffffffffffffffffffffffffff_ZZORDER-OLD.pdf';
        file_put_contents($oldest, '%PDF-1.4');
        file_put_contents($newest, '%PDF-1.4');
        touch($oldest, 1_700_000_000);
        touch($newest, 1_700_009_000);
        $this->createdArchiveFiles = [$newest, $oldest];

        /* Act */
        $body = $this->get('/invoices/archive')->body();

        /* Assert */
        $newPos = strpos($body, 'ZZORDER-NEW');
        $oldPos = strpos($body, 'ZZORDER-OLD');
        self::assertNotFalse($newPos);
        self::assertNotFalse($oldPos);
        self::assertLessThan($oldPos, $newPos);
    }

    #[Test]
    public function invoices_it_draws_the_archive_name_from_the_cryptographic_random_source(): void
    {
        /* Arrange: a predictable 32-hex name (md5 of the time, mt_rand, ...) passes the format and
         * uniqueness checks above, so the call site itself is pinned */
        require_once ROOT_PATH . '/application/helpers/mpdf_helper.php';
        $function = new ReflectionFunction('pdf_create');

        /* Act */
        $lines  = array_slice(file((string) $function->getFileName()), $function->getStartLine() - 1, $function->getEndLine() - $function->getStartLine() + 1);
        $source = implode('', $lines);

        /* Assert */
        self::assertStringContainsString('$random_token  = bin2hex(random_bytes(16));', $source);
    }

    /** @var list<string> */
    private array $createdArchiveFiles = [];

    /** @return list<string> */
    private function invoicesArchiveFiles(): array
    {
        return array_map('basename', glob(ROOT_PATH . '/uploads/archive/*.pdf') ?: []);
    }

    // -------------------------------------------------------------------------
    // Guest invoice view scope (GHSA-hg6g-m4fp-7cj3 area: guest must only see own clients)
    // -------------------------------------------------------------------------

    #[Test]
    public function invoices_it_serves_a_guest_the_invoice_of_an_assigned_client(): void
    {
        /* Arrange */
        $own     = $this->seedClient(['client_name' => 'Own Client']);
        $foreign = $this->seedClient(['client_name' => 'Foreign Client Ltd']);

        $guestId = $this->databaseInsert('ip_users', [
            'user_name'          => 'guest_view_user',
            'user_password'      => password_hash('guestpass', PASSWORD_DEFAULT),
            'user_email'         => 'guest-view@test.local',
            'user_type'          => 2,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $guestId, 'client_id' => $own]);

        $ownInvoice     = $this->seedInvoice($own, ['invoice_number' => 'INV-OWN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);
        $foreignInvoice = $this->seedInvoice($foreign, ['invoice_number' => 'INV-FOREIGN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);

        $this->actingAs([
            'user_id'       => $guestId,
            'user_type'     => 2,
            'user_email'    => 'guest-view@test.local',
            'user_name'     => 'guest_view_user',
            'user_company'  => '',
            'user_language' => 'system',
        ]);

        /* Act */
        $response = $this->get('/guest/invoices/view/' . $ownInvoice);

        /* Assert: positive control, the page is the right invoice */
        self::assertSame(200, $response->statusCode());
        $this->assertResponseBodyContains($response, 'INV-OWN-VIEW');
    }

    #[Test]
    public function invoices_it_answers_404_for_an_invoice_of_another_client_and_leaks_nothing(): void
    {
        /* Arrange */
        $own     = $this->seedClient(['client_name' => 'Own Client']);
        $foreign = $this->seedClient(['client_name' => 'Foreign Client Ltd']);

        $guestId = $this->databaseInsert('ip_users', [
            'user_name'          => 'guest_view_user',
            'user_password'      => password_hash('guestpass', PASSWORD_DEFAULT),
            'user_email'         => 'guest-view@test.local',
            'user_type'          => 2,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $guestId, 'client_id' => $own]);

        $ownInvoice     = $this->seedInvoice($own, ['invoice_number' => 'INV-OWN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);
        $foreignInvoice = $this->seedInvoice($foreign, ['invoice_number' => 'INV-FOREIGN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);

        $this->actingAs([
            'user_id'       => $guestId,
            'user_type'     => 2,
            'user_email'    => 'guest-view@test.local',
            'user_name'     => 'guest_view_user',
            'user_company'  => '',
            'user_language' => 'system',
        ]);

        /* Act */
        $response = $this->get('/guest/invoices/view/' . $foreignInvoice);

        /* Assert */
        self::assertSame(404, $response->statusCode());
        $this->assertResponseBodyNotContains($response, 'INV-FOREIGN-VIEW');
        $this->assertResponseBodyNotContains($response, 'Foreign Client Ltd');
    }

    #[Test]
    public function invoices_it_does_not_mark_the_foreign_invoice_as_viewed(): void
    {
        /* Arrange */
        $own     = $this->seedClient(['client_name' => 'Own Client']);
        $foreign = $this->seedClient(['client_name' => 'Foreign Client Ltd']);

        $guestId = $this->databaseInsert('ip_users', [
            'user_name'          => 'guest_view_user',
            'user_password'      => password_hash('guestpass', PASSWORD_DEFAULT),
            'user_email'         => 'guest-view@test.local',
            'user_type'          => 2,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $guestId, 'client_id' => $own]);

        $ownInvoice     = $this->seedInvoice($own, ['invoice_number' => 'INV-OWN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);
        $foreignInvoice = $this->seedInvoice($foreign, ['invoice_number' => 'INV-FOREIGN-VIEW', 'invoice_status_id' => 2], ['invoice_balance' => '10.00']);

        $this->actingAs([
            'user_id'       => $guestId,
            'user_type'     => 2,
            'user_email'    => 'guest-view@test.local',
            'user_name'     => 'guest_view_user',
            'user_company'  => '',
            'user_language' => 'system',
        ]);

        $before = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $foreignInvoice]);

        /* Act */
        $this->get('/guest/invoices/view/' . $foreignInvoice);

        /* Assert */
        $after = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $foreignInvoice]);
        self::assertSame($before['invoice_status_id'], $after['invoice_status_id']);
    }

    // -------------------------------------------------------------------------
    // Guest invoice listing visibility (GHSA-w5r4-8w63-c5h2 — grouped OR precedence)
    // -------------------------------------------------------------------------

    private int $invoicesGuestClientA;
    private int $invoicesGuestClientB;
    private int $invoicesGuestAccountId;

    protected function invoicesGuestSetUp(): void
    {
        // Create two clients
        $this->invoicesGuestClientA = $this->seedClient(['client_name' => 'Guest Client A']);
        $this->invoicesGuestClientB = $this->seedClient(['client_name' => 'Victim Client B']);

        // Create a guest account bound to Client A only
        $this->invoicesGuestAccountId = $this->databaseInsert('ip_users', [
            'user_name'          => 'guest_test_user',
            'user_password'      => password_hash('guestpass', PASSWORD_DEFAULT),
            'user_email'         => 'guest-test@test.local',
            'user_type'          => 2, // guest
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);

        // Bind guest account to Client A only
        $this->databaseInsert('ip_user_clients', [
            'user_id'   => $this->invoicesGuestAccountId,
            'client_id' => $this->invoicesGuestClientA,
        ]);
    }

    private function invoicesGuestLoginAsGuestAccount(): void
    {
        $this->actingAs([
            'user_id'       => $this->invoicesGuestAccountId,
            'user_type'     => 2,
            'user_email'    => 'guest-test@test.local',
            'user_name'     => 'guest_test_user',
            'user_company'  => '',
            'user_language' => 'system',
        ]);
    }

    #[Test]
    public function invoices_it_does_not_leak_other_clients_paid_invoices_in_listing(): void
    {
        /* Arrange */
        $this->invoicesGuestSetUp();
        // Guest's own invoice: paid (status 4)
        $this->seedInvoice($this->invoicesGuestClientA, [
            'invoice_number'    => 'INV-GUEST-A',
            'invoice_status_id' => 4,
        ], ['invoice_balance' => '0.00']);

        // Victim's invoice: paid (status 4) with zero balance
        // This matches BOTH is_paid() conditions: status_id=4 OR balance=0.00
        $this->seedInvoice($this->invoicesGuestClientB, [
            'invoice_number'    => 'INV-VICTIM-B',
            'invoice_status_id' => 4,
        ], ['invoice_balance' => '0.00']);

        $this->invoicesGuestLoginAsGuestAccount();

        /* Act */
        $response = $this->get('/guest/invoices/status/paid');

        /* Assert */
        $this->assertResponseBodyContains($response, 'INV-GUEST-A', 'Guest should see their own client\'s paid invoices.');
        $this->assertResponseBodyNotContains(
            $response,
            'INV-VICTIM-B',
            'Guest must not see other clients\' invoices, even if they have zero balance (CWE-639 / CWE-862).'
        );
    }

    #[Test]
    public function invoices_it_shows_zero_balance_invoices_only_for_the_guests_own_client(): void
    {
        /* Arrange */
        $this->invoicesGuestSetUp();
        // Guest's own invoice: not paid (status 2, sent) but zero balance
        // This matches is_paid()'s OR arm: status_id=4 OR balance=0.00
        $this->seedInvoice($this->invoicesGuestClientA, [
            'invoice_number'    => 'INV-GUEST-ZERO-BAL',
            'invoice_status_id' => 2,
        ], ['invoice_balance' => '0.00']);

        // Victim's invoice: zero balance but not paid
        // This should NOT appear because it's not the guest's client
        $this->seedInvoice($this->invoicesGuestClientB, [
            'invoice_number'    => 'INV-VICTIM-ZERO-BAL',
            'invoice_status_id' => 2,
        ], ['invoice_balance' => '0.00']);

        $this->invoicesGuestLoginAsGuestAccount();

        /* Act */
        $response = $this->get('/guest/invoices/status/paid');

        /* Assert */
        $this->assertResponseBodyContains($response, 'INV-GUEST-ZERO-BAL', 'Zero-balance sent invoices should appear in paid list for guest\'s own client.');
        $this->assertResponseBodyNotContains(
            $response,
            'INV-VICTIM-ZERO-BAL',
            'Zero-balance invoices from other clients must not leak to guest (CWE-639 / CWE-862).'
        );
    }

    #[Test]
    public function invoices_it_does_not_leak_other_clients_overdue_invoices_in_listing(): void
    {
        /* Arrange */
        $this->invoicesGuestSetUp();
        // Create invoices with overdue due dates (is_overdue has similar ungrouped OR)
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        // Guest's own invoice: overdue
        $this->seedInvoice($this->invoicesGuestClientA, [
            'invoice_number'    => 'INV-GUEST-OVERDUE',
            'invoice_status_id' => 2,
            'invoice_date_due'  => $yesterday,
        ]);

        // Victim's invoice: overdue
        $this->seedInvoice($this->invoicesGuestClientB, [
            'invoice_number'    => 'INV-VICTIM-OVERDUE',
            'invoice_status_id' => 2,
            'invoice_date_due'  => $yesterday,
        ]);

        $this->invoicesGuestLoginAsGuestAccount();

        /* Act */
        $response = $this->get('/guest/invoices/status/overdue');

        /* Assert */
        $this->assertResponseBodyContains($response, 'INV-GUEST-OVERDUE', 'Guest should see their own client\'s overdue invoices.');
        $this->assertResponseBodyNotContains(
            $response,
            'INV-VICTIM-OVERDUE',
            'Guest must not see other clients\' invoices, even if overdue (CWE-639 / CWE-862).'
        );
    }

    // -------------------------------------------------------------------------
    // Guest paid listing scope (GHSA-w5r4-8w63-c5h2 — both OR arms)
    // -------------------------------------------------------------------------

    private int $invoicesPaidClientOwn1;
    private int $invoicesPaidClientOwn2;
    private int $invoicesPaidClientForeign;
    private int $invoicesPaidGuestUserId;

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

    private function invoicesPaidLoginAsGuest(): void
    {
        $this->actingAs([
            'user_id'       => $this->invoicesPaidGuestUserId,
            'user_type'     => 2,
            'user_email'    => 'scope-guest@test.local',
            'user_name'     => 'scope_guest',
            'user_company'  => '',
            'user_language' => 'system',
        ]);
    }

    #[Test]
    public function invoices_it_lists_exactly_the_paid_or_zero_balance_invoices_of_the_guests_own_clients(): void
    {
        /* Arrange */
        $this->invoicesPaidSeedMatrix();
        $this->invoicesPaidLoginAsGuest();

        /* Act */
        $response = $this->get('/guest/invoices/status/paid');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $listed = $this->invoicesPaidListedNumbers($response);
        self::assertSame(
            ['TQ-O1-PAID', 'TQ-O1-PAIDBAL', 'TQ-O1-ZERO', 'TQ-O2-PAID'],
            $listed,
            'Both OR arms must match inside the guest\'s clients and nowhere else; an open invoice must not match.'
        );
    }

    #[Test]
    public function invoices_it_does_not_list_foreign_invoices_matching_either_or_arm_even_for_a_single_client_guest(): void
    {
        /* Arrange: narrow the guest to client one only */
        $this->invoicesPaidSeedMatrix();
        $this->databaseDelete('ip_user_clients', ['user_id' => $this->invoicesPaidGuestUserId, 'client_id' => $this->invoicesPaidClientOwn2]);
        $this->invoicesPaidLoginAsGuest();

        /* Act */
        $response = $this->get('/guest/invoices/status/paid');

        /* Assert */
        self::assertSame(['TQ-O1-PAID', 'TQ-O1-PAIDBAL', 'TQ-O1-ZERO'], $this->invoicesPaidListedNumbers($response));
    }

    #[Test]
    public function invoices_it_keeps_the_open_listing_scoped_to_the_guests_clients(): void
    {
        /* Arrange */
        $this->invoicesPaidSeedMatrix();
        $this->invoicesPaidLoginAsGuest();

        /* Act */
        $response = $this->get('/guest/invoices/status/open');

        /* Assert: own sent/viewed invoices with a balance, never the foreign one */
        $this->assertResponseStatusCode($response, 200);
        self::assertSame(['TQ-O1-OPEN', 'TQ-O2-OPEN'], $this->invoicesPaidListedNumbers($response));
    }

    #[Test]
    public function invoices_it_lists_every_matching_invoice_for_an_admin_without_client_scoping(): void
    {
        /* Arrange: positive control, the same data set seen without the guest where_in() */
        $this->invoicesPaidSeedMatrix();
        $this->actingAsAdmin();

        /* Act */
        $response = $this->get('/invoices/status/paid');

        /* Assert: is_paid() itself keeps both arms and still excludes the open invoices */
        $this->assertResponseStatusCode($response, 200);
        self::assertSame(
            ['TQ-F-PAID', 'TQ-F-PAIDBAL', 'TQ-F-ZERO', 'TQ-O1-PAID', 'TQ-O1-PAIDBAL', 'TQ-O1-ZERO', 'TQ-O2-PAID'],
            $this->invoicesPaidListedNumbers($response),
        );
    }

    #[Test]
    public function invoices_it_hides_own_draft_invoices_from_the_guest_paid_listing(): void
    {
        /* Arrange */
        $this->seedInvoice($this->invoicesPaidClientOwn1, ['invoice_number' => 'TQ-O1-DRAFT', 'invoice_status_id' => 1], ['invoice_balance' => '0.00']);
        $this->seedInvoice($this->invoicesPaidClientOwn1, ['invoice_number' => 'TQ-O1-PAID', 'invoice_status_id' => 4], ['invoice_balance' => '0.00']);
        $this->invoicesPaidLoginAsGuest();

        /* Act */
        $response = $this->get('/guest/invoices/status/paid');

        /* Assert */
        self::assertSame(['TQ-O1-PAID'], $this->invoicesPaidListedNumbers($response));
    }

    #[Test]
    public function invoices_it_lists_only_the_guests_own_overdue_invoices_in_the_overdue_listing(): void
    {
        /* Arrange */
        $past = date('Y-m-d', strtotime('-10 days'));
        $this->seedInvoice($this->invoicesPaidClientOwn1, ['invoice_number' => 'TQ-O1-LATE', 'invoice_status_id' => 2, 'invoice_date_due' => $past], ['invoice_balance' => '30.00']);
        $this->seedInvoice($this->invoicesPaidClientOwn1, ['invoice_number' => 'TQ-O1-FUTURE', 'invoice_status_id' => 2], ['invoice_balance' => '30.00']);
        $this->seedInvoice($this->invoicesPaidClientOwn1, ['invoice_number' => 'TQ-O1-LATEDRAFT', 'invoice_status_id' => 1, 'invoice_date_due' => $past], ['invoice_balance' => '30.00']);
        $this->seedInvoice($this->invoicesPaidClientForeign, ['invoice_number' => 'TQ-F-LATE', 'invoice_status_id' => 2, 'invoice_date_due' => $past], ['invoice_balance' => '30.00']);
        $this->invoicesPaidLoginAsGuest();

        /* Act */
        $response = $this->get('/guest/invoices/status/overdue');

        /* Assert: only the own, sent, past-due invoice; not a not-yet-due one, a draft or a foreign one */
        $this->assertResponseStatusCode($response, 200);
        self::assertSame(['TQ-O1-LATE'], $this->invoicesPaidListedNumbers($response));
    }

    private function invoicesPaidSeedMatrix(): void
    {
        $rows = [
            // [client, number, status, balance]
            [$this->invoicesPaidClientOwn1, 'TQ-O1-PAID', 4, '0.00'],     // arm 1 and arm 2
            [$this->invoicesPaidClientOwn1, 'TQ-O1-PAIDBAL', 4, '10.00'], // arm 1 only
            [$this->invoicesPaidClientOwn1, 'TQ-O1-ZERO', 2, '0.00'],     // arm 2 only
            [$this->invoicesPaidClientOwn1, 'TQ-O1-OPEN', 3, '25.00'],    // neither arm
            [$this->invoicesPaidClientOwn2, 'TQ-O2-PAID', 4, '0.00'],
            [$this->invoicesPaidClientOwn2, 'TQ-O2-OPEN', 2, '40.00'],
            [$this->invoicesPaidClientForeign, 'TQ-F-PAID', 4, '0.00'],
            [$this->invoicesPaidClientForeign, 'TQ-F-PAIDBAL', 4, '10.00'],
            [$this->invoicesPaidClientForeign, 'TQ-F-ZERO', 2, '0.00'],
            [$this->invoicesPaidClientForeign, 'TQ-F-OPEN', 2, '99.00'],
        ];

        foreach ($rows as [$clientId, $number, $status, $balance]) {
            $this->seedInvoice($clientId, ['invoice_number' => $number, 'invoice_status_id' => $status], [
                'invoice_total'   => '100.00',
                'invoice_balance' => $balance,
            ]);
        }
    }

    /** @return list<string> sorted, de-duplicated invoice numbers rendered in the listing */
    private function invoicesPaidListedNumbers($response): array
    {
        preg_match_all('/TQ-[A-Z0-9]+(?:-[A-Z0-9]+)*/', $response->body(), $matches);
        $numbers = array_values(array_unique($matches[0]));
        sort($numbers);

        return $numbers;
    }

    // -------------------------------------------------------------------------
    // Guest view controller — invoice/quote viewer and approve/reject actions
    // -------------------------------------------------------------------------

    private int $guestViewClientId;

    #[Test]
    public function invoices_it_returns_404_for_an_empty_invoice_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/invoice/');

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_returns_404_for_an_unknown_invoice_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/invoice/does-not-exist');

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_returns_404_for_a_draft_invoice_key(): void
    {
        /* Arrange: draft (status 1) is never guest_visible() */
        $clientId = $this->seedClient();
        $urlKey   = 'draft-inv-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 1, 'invoice_number' => 'DRAFT-LEAK-001']);

        /* Act */
        $response = $this->get('/guest/view/invoice/' . $urlKey);

        /* Assert: 404, and the draft's number never reaches the guest */
        $this->assertResponseStatusCode($response, 404);
        $this->assertResponseBodyNotContains($response, 'DRAFT-LEAK-001');
    }

    #[Test]
    public function invoices_it_renders_a_guest_visible_invoice(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'visible-inv-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 2, 'payment_method' => 0, 'invoice_number' => 'GV-INV-77']);

        /* Act */
        $response = $this->get('/guest/view/invoice/' . $urlKey);

        /* Assert */
        $this->assertResponseOk($response);
        $this->assertResponseBodyContains($response, 'GV-INV-77');
        $this->assertResponseBodyContains($response, 'guest/view/generate_invoice_pdf/' . $urlKey);
    }

    #[Test]
    public function invoices_it_returns_404_for_an_empty_quote_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/quote/');

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_returns_404_for_an_unknown_quote_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/quote/does-not-exist');

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_returns_404_for_a_draft_quote_key(): void
    {
        /* Arrange: draft (status 1) is never guest_visible() */
        $clientId = $this->seedClient();
        $urlKey   = 'draft-quo-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 1]);

        /* Act */
        $response = $this->get('/guest/view/quote/' . $urlKey);

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_renders_a_guest_visible_quote(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'visible-quo-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2, 'quote_number' => 'GV-QUO-88']);

        /* Act */
        $response = $this->get('/guest/view/quote/' . $urlKey);

        /* Assert */
        $this->assertResponseOk($response);
        $this->assertResponseBodyContains($response, 'GV-QUO-88');
        $this->assertResponseBodyContains($response, 'guest/view/generate_quote_pdf/' . $urlKey);
    }

    #[Test]
    public function invoices_it_returns_404_for_a_non_post_approve_quote_request(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'get-approve-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->invoicesGuestViewActingAsGuestUser($clientId);

        /* Act */
        $response = $this->get('/guest/view/approve_quote/' . $urlKey);

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_denies_approve_quote_for_an_unauthenticated_guest(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'anon-approve-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->actingAsGuest();

        /* Act */
        $response = $this->post('/guest/view/approve_quote/' . $urlKey);

        /* Assert */
        $this->assertResponseStatusCode($response, 403);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_denies_approving_a_quote_belonging_to_a_different_client(): void
    {
        /* Arrange: guest is assigned to ownClient only */
        $ownClientId   = $this->seedClient(['client_name' => 'Own Client']);
        $otherClientId = $this->seedClient(['client_name' => 'Other Client']);
        $urlKey        = 'idor-approve-' . bin2hex(random_bytes(4));
        $this->seedQuote($otherClientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->invoicesGuestViewActingAsGuestUser($ownClientId);

        /* Act */
        $response = $this->post('/guest/view/approve_quote/' . $urlKey);

        /* Assert: 404, not leaked as an authorization error, and never mutated */
        $this->assertResponseStatusCode($response, 404);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_approves_a_quote_for_its_own_client(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'own-approve-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->invoicesGuestViewActingAsGuestUser($clientId);

        /* Act */
        $response = $this->post('/guest/view/approve_quote/' . $urlKey);

        /* Assert */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 4]);
    }

    #[Test]
    public function invoices_it_denies_rejecting_a_quote_belonging_to_a_different_client(): void
    {
        /* Arrange */
        $ownClientId   = $this->seedClient(['client_name' => 'Own Client 2']);
        $otherClientId = $this->seedClient(['client_name' => 'Other Client 2']);
        $urlKey        = 'idor-reject-' . bin2hex(random_bytes(4));
        $this->seedQuote($otherClientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->invoicesGuestViewActingAsGuestUser($ownClientId);

        /* Act */
        $response = $this->post('/guest/view/reject_quote/' . $urlKey);

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_rejects_a_quote_for_its_own_client(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'own-reject-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $this->invoicesGuestViewActingAsGuestUser($clientId);

        /* Act */
        $response = $this->post('/guest/view/reject_quote/' . $urlKey);

        /* Assert */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 5]);
    }

    #[Test]
    public function invoices_it_refuses_approve_quote_after_the_guest_password_was_changed(): void
    {
        /* Arrange: a guest session bound to password hash A, then the password is changed to B */
        $clientId = $this->seedClient();
        $urlKey   = 'revoke-approve-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $guestUserId = $this->invoicesGuestViewActingAsGuestUser($clientId);

        /* Act: change the password behind the session's back (simulating a reset) */
        $this->databaseUpdate(
            'ip_users',
            ['user_password' => password_hash('new-secret', PASSWORD_DEFAULT)],
            ['user_id' => $guestUserId]
        );

        $response = $this->post('/guest/view/approve_quote/' . $urlKey);

        /* Assert: the revoked session is redirected to login; nothing leaks, nothing mutates */
        $this->assertResponseStatusCode($response, 303);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_refuses_reject_quote_after_the_guest_password_was_changed(): void
    {
        /* Arrange: a guest session bound to password hash A, then the password is changed to B */
        $clientId = $this->seedClient();
        $urlKey   = 'revoke-reject-' . bin2hex(random_bytes(4));
        $this->seedQuote($clientId, ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
        $guestUserId = $this->invoicesGuestViewActingAsGuestUser($clientId);

        /* Act: change the password behind the session's back (simulating a reset) */
        $this->databaseUpdate(
            'ip_users',
            ['user_password' => password_hash('new-secret', PASSWORD_DEFAULT)],
            ['user_id' => $guestUserId]
        );

        $response = $this->post('/guest/view/reject_quote/' . $urlKey);

        /* Assert: the revoked session is redirected to login; nothing leaks, nothing mutates */
        $this->assertResponseStatusCode($response, 303);
        $this->assertDatabaseHas('ip_quotes', ['quote_url_key' => $urlKey, 'quote_status_id' => 2]);
    }

    // -------------------------------------------------------------------------
    // PDF generation guard clauses
    // -------------------------------------------------------------------------

    #[Test]
    public function invoices_it_silently_produces_no_invoice_pdf_for_an_unknown_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/generate_invoice_pdf/does-not-exist');

        /* Assert: no matching invoice means no document: empty body, no PDF headers */
        self::assertSame('', $response->body());
        self::assertStringNotContainsString('pdf', (string) $response->header('Content-Type'));
    }

    #[Test]
    public function invoices_it_returns_404_for_sumex_pdf_when_the_invoice_has_no_sumex_id(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'no-sumex-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 2]);

        /* Act */
        $response = $this->get('/guest/view/generate_sumex_pdf/' . $urlKey);

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    #[Test]
    public function invoices_it_returns_404_for_quote_pdf_on_an_unknown_key(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/guest/view/generate_quote_pdf/does-not-exist');

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
    }

    // -------------------------------------------------------------------------
    // InvoiceAmountsCalculation — Mdl_Invoice_Amounts::calculate()
    // -------------------------------------------------------------------------

    private int $invoicesAmountsClientId;

    protected function invoicesAmountsSetUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'tax_rate_decimal_places', 'setting_value' => '2']);
        $this->invoicesAmountsClientId = $this->seedClient();
    }

    private function invoicesAmountsInvoice(array $overrides = []): int
    {
        return $this->seedInvoice($this->invoicesAmountsClientId, $overrides);
    }

    private function invoicesAmountsTaxRate(string $name, string $percent): int
    {
        return $this->databaseInsert('ip_tax_rates', ['tax_rate_name' => $name, 'tax_rate_percent' => $percent]);
    }

    /** @return array<string,string> */
    private function invoicesAmountsItem(int $invoiceId, string $name, string $quantity, string $price, ?int $taxRateId = null): array
    {
        return [
            'invoice_id'           => (string) $invoiceId, 'item_id' => '', 'item_name' => $name, 'item_description' => '', 'item_quantity' => $quantity,
            'item_price'           => $price, 'item_discount_amount' => '', 'item_product_id' => '', 'item_product_unit_id' => '',
            'item_task_id'         => '', 'item_tax_rate_id' => (string) ($taxRateId ?? 0),
        ];
    }

    /**
     * @param list<array<string,string>> $items
     * @param array<string,string>       $overrides
     */
    private function invoicesAmountsSave(int $invoiceId, array $items, array $overrides = []): void
    {
        $response = $this->ajax('POST', '/invoices/ajax/save', array_merge([
            'invoice_id'               => (string) $invoiceId,
            'invoice_number'           => 'AMTS-' . $invoiceId,
            'invoice_date_created'     => date('Y-m-d'),
            'invoice_date_due'         => date('Y-m-d', strtotime('+30 days')),
            'invoice_time_created'     => date('H:i:s'),
            'invoice_status_id'        => (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_status_id'],
            'invoice_discount_percent' => '0',
            'invoice_discount_amount'  => '0',
            'items'                    => json_encode($items),
        ], $overrides));

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Save failed: ' . $response->body());
    }

    private function invoicesAmountsAssertAmounts(int $invoiceId, float $subtotal, float $itemTax, float $total, float $paid, float $balance): void
    {
        $row = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertNotNull($row, 'No ip_invoice_amounts row was written.');
        self::assertEqualsWithDelta($subtotal, (float) $row['invoice_item_subtotal'], 0.11, 'item subtotal');
        self::assertEqualsWithDelta($itemTax, (float) $row['invoice_item_tax_total'], 0.11, 'item tax total');
        self::assertEqualsWithDelta($total, (float) $row['invoice_total'], 0.11, 'invoice total');
        self::assertEqualsWithDelta($paid, (float) $row['invoice_paid'], 0.11, 'paid');
        self::assertEqualsWithDelta($balance, (float) $row['invoice_balance'], 0.11, 'balance');
    }

    #[Test]
    public function invoices_it_sums_item_subtotals_and_item_level_tax(): void
    {
        /* Arrange: 2 x 50 taxed at 21% (tax 21) + 1 x 30 untaxed */
        $vat       = $this->invoicesAmountsTaxRate('VAT 21', '21.00');
        $invoiceId = $this->invoicesAmountsInvoice();

        /* Act */
        $this->invoicesAmountsSave($invoiceId, [$this->invoicesAmountsItem($invoiceId, 'Taxed', '2', '50', $vat), $this->invoicesAmountsItem($invoiceId, 'Untaxed', '1', '30')]);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 130.00, itemTax: 21.00, total: 151.00, paid: 0.00, balance: 151.00);
    }

    #[Test]
    public function invoices_it_applies_a_global_percent_discount_to_subtotal_plus_tax(): void
    {
        /* Arrange: 151.00 gross, 10% off -> 151 - round(15.10) = 135.90 */
        $vat       = $this->invoicesAmountsTaxRate('VAT 21', '21.00');
        $invoiceId = $this->invoicesAmountsInvoice();

        /* Act */
        $this->invoicesAmountsSave($invoiceId, [$this->invoicesAmountsItem($invoiceId, 'Taxed', '2', '50', $vat), $this->invoicesAmountsItem($invoiceId, 'Untaxed', '1', '30')], ['invoice_discount_percent' => '10']);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 130.00, itemTax: 21.00, total: 135.90, paid: 0.00, balance: 135.90);
    }

    #[Test]
    public function invoices_it_applies_a_global_fixed_discount(): void
    {
        /* Arrange: 130.00 - 20.00 = 110.00 (no tax) */
        $invoiceId = $this->invoicesAmountsInvoice();

        /* Act */
        $this->invoicesAmountsSave($invoiceId, [$this->invoicesAmountsItem($invoiceId, 'Plain', '2', '65')], ['invoice_discount_amount' => '20']);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 130.00, itemTax: 0.00, total: 110.00, paid: 0.00, balance: 110.00);
    }

    #[Test]
    public function invoices_it_deducts_payments_from_the_balance_without_settling_a_part_paid_invoice(): void
    {
        /* Arrange: 100.00 invoice, 40.00 already paid */
        $invoiceId = $this->invoicesAmountsInvoice(['invoice_status_id' => 2]);
        $this->seedPayment($invoiceId, ['payment_amount' => '40.00']);

        /* Act */
        $this->invoicesAmountsSave($invoiceId, [$this->invoicesAmountsItem($invoiceId, 'Plain', '1', '100')]);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 100.00, itemTax: 0.00, total: 100.00, paid: 40.00, balance: 60.00);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_marks_the_invoice_paid_when_payments_cover_the_total(): void
    {
        /* Arrange */
        $invoiceId = $this->invoicesAmountsInvoice(['invoice_status_id' => 2]);
        $this->seedPayment($invoiceId, ['payment_amount' => '100.00', 'payment_method_id' => 3]);

        /* Act */
        $this->invoicesAmountsSave($invoiceId, [$this->invoicesAmountsItem($invoiceId, 'Plain', '1', '100')]);

        /* Assert: balance zero -> invoice paid */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 100.00, itemTax: 0.00, total: 100.00, paid: 100.00, balance: 0.00);
    }

    #[Test]
    public function invoices_it_does_not_mark_a_zero_total_invoice_as_paid(): void
    {
        /* Arrange: nothing billable yet, so the balance is zero but there is nothing to be "paid" */
        $invoiceId = $this->invoicesAmountsInvoice(['invoice_status_id' => 2]);

        /* Act */
        $this->invoicesAmountsSave($invoiceId, []);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($invoiceId, subtotal: 0.00, itemTax: 0.00, total: 0.00, paid: 0.00, balance: 0.00);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Test]
    public function invoices_it_adds_an_invoice_level_tax_on_the_item_subtotal_only(): void
    {
        /* Arrange: 130.00 subtotal, item tax 21.00, plus a 10% invoice tax that excludes item tax (13.00) */
        $vat       = $this->invoicesAmountsTaxRate('VAT 21', '21.00');
        $surcharge = $this->invoicesAmountsTaxRate('Surcharge 10', '10.00');
        $invoiceId = $this->invoicesAmountsInvoice();
        $items     = [$this->invoicesAmountsItem($invoiceId, 'Taxed', '2', '50', $vat), $this->invoicesAmountsItem($invoiceId, 'Untaxed', '1', '30')];
        $this->invoicesAmountsSave($invoiceId, $items);

        /* Act */
        $response = $this->ajax('POST', '/invoices/ajax/save_invoice_tax_rate', [
            'invoice_id' => (string) $invoiceId, 'tax_rate_id' => (string) $surcharge, 'include_item_tax' => '0',
        ]);
        $this->invoicesAmountsSave($invoiceId, []); // recalculate only; re-posting items without an item_id would insert them twice

        /* Assert: 130 + 21 + 13 = 164.00 */
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, $response->body());
        $this->assertDatabaseHas('ip_invoice_tax_rates', ['invoice_id' => $invoiceId, 'tax_rate_id' => $surcharge, 'invoice_tax_rate_amount' => '13.00']);
        $row = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(13.00, (float) $row['invoice_tax_total'], 0.001);
        self::assertEqualsWithDelta(164.00, (float) $row['invoice_total'], 0.001);
    }

    #[Test]
    public function invoices_it_taxes_item_tax_too_when_the_invoice_tax_includes_it(): void
    {
        /* Arrange: 10% on (130 + 21) = 15.10 -> total 130 + 21 + 15.10 = 166.10 */
        $vat       = $this->invoicesAmountsTaxRate('VAT 21', '21.00');
        $surcharge = $this->invoicesAmountsTaxRate('Surcharge 10', '10.00');
        $invoiceId = $this->invoicesAmountsInvoice();
        $items     = [$this->invoicesAmountsItem($invoiceId, 'Taxed', '2', '50', $vat), $this->invoicesAmountsItem($invoiceId, 'Untaxed', '1', '30')];
        $this->invoicesAmountsSave($invoiceId, $items);

        /* Act */
        $this->ajax('POST', '/invoices/ajax/save_invoice_tax_rate', ['invoice_id' => (string) $invoiceId, 'tax_rate_id' => (string) $surcharge, 'include_item_tax' => '1']);
        $this->invoicesAmountsSave($invoiceId, []);

        /* Assert */
        $row = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(166.10, (float) $row['invoice_total'], 0.11);
    }

    #[Test]
    public function invoices_it_keeps_each_invoices_totals_separate(): void
    {
        /* Arrange */
        $first  = $this->invoicesAmountsInvoice();
        $second = $this->invoicesAmountsInvoice();

        /* Act */
        $this->invoicesAmountsSave($first, [$this->invoicesAmountsItem($first, 'A', '1', '10')]);
        $this->invoicesAmountsSave($second, [$this->invoicesAmountsItem($second, 'B', '1', '99')]);

        /* Assert */
        $this->invoicesAmountsAssertAmounts($first, subtotal: 10.00, itemTax: 0.00, total: 10.00, paid: 0.00, balance: 10.00);
        $this->invoicesAmountsAssertAmounts($second, subtotal: 99.00, itemTax: 0.00, total: 99.00, paid: 0.00, balance: 99.00);
    }

    // -------------------------------------------------------------------------
    // InvoiceCreditSignBoundary — credit invoice sign validation
    // -------------------------------------------------------------------------

    #[Test]
    public function invoices_it_rejects_a_negative_item_discount_and_a_negative_global_discount_on_a_credit_invoice(): void
    {
        /* Arrange */
        [$creditId, $itemId] = $this->invoicesCreditInvoiceWithItem();
        $item                         = $this->invoicesExistingItem($creditId, $itemId, '-2', '150');
        $item['item_discount_amount'] = '-5';

        /* Act */
        $response = $this->invoicesSaveItems($creditId, [$item], ['invoice_discount_amount' => '-10', 'invoice_discount_percent' => '-3']);

        /* Assert */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertEqualsCanonicalizing(['item_discount_amount', 'invoice_discount_amount', 'invoice_discount_percent'], array_keys($json['validation_errors']));
        $this->invoicesAssertInvoiceTotal($creditId, '-300.00');
    }

    #[Test]
    public function invoices_it_accepts_a_zero_quantity_line_on_a_credit_invoice(): void
    {
        /* Arrange */
        [$creditId, $itemId] = $this->invoicesCreditInvoiceWithItem();

        /* Act */
        $response = $this->invoicesSaveItems($creditId, [$this->invoicesExistingItem($creditId, $itemId, '0', '150')]);

        /* Assert */
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->invoicesAssertInvoiceTotal($creditId, '0.00');
    }

    #[Test]
    public function invoices_it_names_the_credit_message_for_a_positive_quantity_on_a_credit_invoice_and_the_plain_one_on_a_regular_invoice(): void
    {
        /* Arrange */
        [$creditId, $creditItem] = $this->invoicesCreditInvoiceWithItem();
        [$regularId, $regItem]   = $this->invoicesRegularInvoiceWithItem();

        /* Act */
        $credit  = json_decode($this->invoicesSaveItems($creditId, [$this->invoicesExistingItem($creditId, (int) $creditItem, '1', '150')])->body(), true);
        $regular = json_decode($this->invoicesSaveItems($regularId, [$this->invoicesExistingItem($regularId, (int) $regItem, '-1', '150')])->body(), true);

        /* Assert */
        self::assertSame('Quantities on a credit invoice must be zero or negative.', $credit['validation_errors']['item_quantity'] ?? null);
        self::assertSame('The item quantity cannot be negative.', $regular['validation_errors']['item_quantity'] ?? null);
        $this->invoicesAssertInvoiceTotal($creditId, '-300.00');
    }

    #[Test]
    public function invoices_it_keeps_the_stored_amounts_of_a_regular_invoice_intact_when_the_negative_total_guard_trips(): void
    {
        /* Arrange */
        [$invoiceId] = $this->invoicesRegularInvoiceWithItem();
        $this->invoicesSmuggleBadRow($invoiceId);
        $small  = $this->invoicesDatabaseInsertSmallRow($invoiceId);
        $before = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);

        /* Act */
        $this->ajax('POST', '/invoices/ajax/delete_item/' . $invoiceId, ['item_id' => (string) $small]);

        /* Assert */
        $after = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertSame($before['invoice_total'], $after['invoice_total']);
        self::assertSame($before['invoice_balance'], $after['invoice_balance']);
        self::assertSame($before['invoice_item_subtotal'], $after['invoice_item_subtotal']);
    }

    #[Test]
    public function invoices_it_lets_the_same_recalculation_store_a_negative_total_for_a_credit_invoice(): void
    {
        /* Arrange: identical rows, but the invoice is a credit invoice (positive control for the guard) */
        [$invoiceId] = $this->invoicesRegularInvoiceWithItem();
        $this->invoicesSmuggleBadRow($invoiceId);
        $small = $this->invoicesDatabaseInsertSmallRow($invoiceId);
        $this->databaseUpdate('ip_invoice_amounts', ['invoice_sign' => -1], ['invoice_id' => $invoiceId]);

        /* Act */
        $this->ajax('POST', '/invoices/ajax/delete_item/' . $invoiceId, ['item_id' => (string) $small]);

        /* Assert: 300 - 500 */
        $this->invoicesAssertInvoiceTotal($invoiceId, '-200.00');
    }

    #[Test]
    public function invoices_it_lets_the_recalculation_store_a_negative_total_when_the_invoice_credits_a_parent(): void
    {
        /* Arrange */
        [$invoiceId] = $this->invoicesRegularInvoiceWithItem();
        $this->invoicesSmuggleBadRow($invoiceId);
        $small = $this->invoicesDatabaseInsertSmallRow($invoiceId);
        $this->databaseUpdate('ip_invoices', ['creditinvoice_parent_id' => 1], ['invoice_id' => $invoiceId]);

        /* Act */
        $this->ajax('POST', '/invoices/ajax/delete_item/' . $invoiceId, ['item_id' => (string) $small]);

        /* Assert */
        $this->invoicesAssertInvoiceTotal($invoiceId, '-200.00');
    }

    // ---- invoiceAmountsCalculation helpers ------------------------------------------------------------------------

    /** @return array{0: int, 1: int} */
    private function invoicesRegularInvoiceWithItem(): array
    {
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'CSB-' . bin2hex(random_bytes(3))]);
        $response  = $this->invoicesSaveItems($invoiceId, [$this->invoicesNewItem($invoiceId, 'Widget', '2', '150')]);
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Setup save failed: ' . $response->body());

        $itemId = (int) $this->databaseFetchOne('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Widget'])['item_id'];

        return [$invoiceId, $itemId];
    }

    /** @return array{0: int, 1: int} */
    private function invoicesCreditInvoiceWithItem(): array
    {
        [$sourceId] = $this->invoicesRegularInvoiceWithItem();
        $response   = $this->ajax('POST', '/invoices/ajax/create_credit', [
            'client_id'            => (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $sourceId])['client_id'],
            'invoice_date_created' => date('Y-m-d'), 'invoice_time_created' => date('H:i:s'), 'invoice_group_id' => '1', 'user_id' => '1',
            'invoice_id'           => (string) $sourceId,
        ]);
        $creditId = (int) json_decode($response->body(), true)['invoice_id'];

        return [$creditId, (int) $this->databaseFetchOne('ip_invoice_items', ['invoice_id' => $creditId])['item_id']];
    }

    private function invoicesDatabaseInsertSmallRow(int $invoiceId): int
    {
        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId, 'item_name' => 'Small', 'item_description' => '', 'item_quantity' => '1', 'item_price' => '10',
            'item_order'       => 2, 'item_date_added' => date('Y-m-d'),
        ]);
        $this->databaseInsert('ip_invoice_item_amounts', ['item_id' => $itemId, 'item_subtotal' => '10.00', 'item_tax_total' => '0.00', 'item_discount' => '0.00', 'item_total' => '10.00']);

        return $itemId;
    }

    private function invoicesSmuggleBadRow(int $invoiceId): void
    {
        $bad = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId, 'item_name' => 'Smuggled', 'item_description' => '', 'item_quantity' => '-10', 'item_price' => '50',
            'item_order'       => 3, 'item_date_added' => date('Y-m-d'),
        ]);
        $this->databaseInsert('ip_invoice_item_amounts', ['item_id' => $bad, 'item_subtotal' => '-500.00', 'item_tax_total' => '0.00', 'item_discount' => '0.00', 'item_total' => '-500.00']);
    }

    // -------------------------------------------------------------------------
    // InvoiceItemAmountSign — sign validation on invoice save
    // -------------------------------------------------------------------------

    /** @return array<string, array{string, string, string, string}> */
    private function invoicesItemSignNegativeAmounts(): array
    {
        return [
            'negative quantity'  => ['-1', '10', '', 'item_quantity'],
            'negative price'     => ['1', '-10', '', 'item_price'],
            'negative discount'  => ['1', '10', '-5', 'item_discount_amount'],
            'localised negative' => ['-1,5', '10', '', 'item_quantity'],
        ];
    }

    /** @return array<string, array<string, string>> */
    private function invoicesItemSignSmallNonNegativeTotals(): array
    {
        return ['zero' => ['0', '0.00'], 'one unit' => ['1', '1.00']];
    }

    /** @return array<string, array{array<string, string>}> */
    private function invoicesItemSignDiscountsLargerThanTheInvoice(): array
    {
        return [
            'amount above the subtotal' => [['invoice_discount_amount' => '700']],
            'percent above one hundred' => [['invoice_discount_percent' => '150']],
        ];
    }

    #[Test]
    public function invoices_it_rejects_the_double_negative_that_inflates_the_total(): void
    {
        /* Arrange: a 300.00 invoice (2 x 150) */
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        /* Act: add a line of -3 x -150 = +450 */
        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId), $this->invoicesNewItem($invoiceId, 'Adjustment', '-3', '-150')]);

        /* Assert */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame('The item quantity cannot be negative.', $json['validation_errors']['item_quantity'] ?? null);
        self::assertSame('The item price cannot be negative.', $json['validation_errors']['item_price'] ?? null);
        $this->assertDatabaseMissing('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Adjustment']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    #[Test]
    public function invoices_it_rejects_the_hidden_credit_line_that_makes_the_bill_negative(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId), $this->invoicesNewItem($invoiceId, 'Adjustment', '-10', '50')]);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertArrayHasKey('item_quantity', $json['validation_errors']);
        self::assertArrayNotHasKey('item_price', $json['validation_errors']);
        $this->assertDatabaseMissing('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Adjustment']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    #[Test]
    #[DataProvider('invoicesItemSignNegativeAmounts')]
    public function invoices_it_rejects_each_negative_amount_on_its_own(string $quantity, string $price, string $discount, string $field): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId), $this->invoicesNewItem($invoiceId, 'Extra', $quantity, $price, $discount)]);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame([$field], array_keys($json['validation_errors']));
        $this->assertDatabaseMissing('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Extra']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    #[Test]
    public function invoices_it_rejects_a_negative_global_discount_amount_and_percent(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId)], ['invoice_discount_amount' => '-50', 'invoice_discount_percent' => '-10']);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame('The discount cannot be negative.', $json['validation_errors']['invoice_discount_amount'] ?? null);
        self::assertSame('The discount cannot be negative.', $json['validation_errors']['invoice_discount_percent'] ?? null);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    #[Test]
    #[DataProvider('invoicesItemSignDiscountsLargerThanTheInvoice')]
    public function invoices_it_rolls_back_the_whole_save_when_the_discounts_would_make_the_total_negative(array $discount): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId, '3', '200')], $discount);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null, 'Body: ' . $response->body());
        self::assertSame('The discounts exceed the invoice total, so the total would be negative.', $json['validation_errors']['invoice_total'] ?? null);
        self::assertSame('150', rtrim(rtrim($this->databaseFetchOne('ip_invoice_items', ['item_id' => $itemId])['item_price'], '0'), '.'), 'the item edit must be rolled back');
        $header = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        self::assertSame('0.00', $header['invoice_discount_amount']);
        self::assertSame('0.00', $header['invoice_discount_percent']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    #[Test]
    public function invoices_it_rolls_back_earlier_items_when_a_later_line_has_no_name(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId, '3', '200'), $this->invoicesNewItem($invoiceId, '', '1', '10')]);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null, 'Body: ' . $response->body());
        self::assertArrayHasKey('item_name', $json['validation_errors'] ?? []);
        $this->invoicesAssertItemUntouched($invoiceId, $itemId);
    }

    #[Test]
    public function invoices_it_rolls_back_the_items_when_the_invoice_number_is_invalid(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId, '3', '200')], ['invoice_number' => 'bad<number>']);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null, 'Body: ' . $response->body());
        self::assertArrayHasKey('invoice_number', $json['validation_errors'] ?? []);
        $this->invoicesAssertItemUntouched($invoiceId, $itemId);
    }

    #[Test]
    public function invoices_it_accepts_a_discount_that_brings_the_total_to_exactly_zero(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId)], ['invoice_discount_amount' => '300']);

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->invoicesAssertInvoiceTotal($invoiceId, '0.00');
    }

    // ---- what must keep working ----------------------------------------------------------------

    #[Test]
    public function invoices_it_still_saves_zero_and_positive_amounts(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [
            $this->invoicesExistingItem($invoiceId, $itemId),
            $this->invoicesNewItem($invoiceId, 'Free sample', '0', '0'),
            $this->invoicesNewItem($invoiceId, 'Paid extra', '3', '10', '5'),
        ]);

        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Free sample']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '315.00'); // 300 + 3 x (10 - 5): the item discount is per unit
    }

    #[Test]
    public function invoices_it_writes_nothing_when_a_later_item_is_invalid(): void
    {
        /* Arrange: the first item is valid and changes the stored price, the second is not */
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();
        $edited               = $this->invoicesExistingItem($invoiceId, $itemId);
        $edited['item_price'] = '999';

        /* Act */
        $this->invoicesSaveItems($invoiceId, [$edited, $this->invoicesNewItem($invoiceId, 'Bad', '-1', '10')]);

        /* Assert: the valid edit before the bad line was not applied either */
        $this->assertDatabaseHas('ip_invoice_items', ['item_id' => $itemId, 'item_price' => '150.00']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    // ---- items of other invoices ---------------------------------------------------------------

    #[Test]
    public function invoices_it_refuses_an_item_id_that_belongs_to_another_invoice(): void
    {
        [$invoiceA, $itemA]   = $this->invoicesInvoiceWithOneItem();
        [$invoiceB, $itemB]   = $this->invoicesInvoiceWithOneItem();
        $hijack               = $this->invoicesExistingItem($invoiceA, $itemB);
        $hijack['item_price'] = '1';

        $response = $this->invoicesSaveItems($invoiceA, [$this->invoicesExistingItem($invoiceA, $itemA), $hijack]);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertSame('One of the submitted items does not belong to this document.', $json['validation_errors']['item_id'] ?? null);
        $this->assertDatabaseHas('ip_invoice_items', ['item_id' => $itemB, 'invoice_id' => $invoiceB, 'item_price' => '150.00']);
        $this->invoicesAssertInvoiceTotal($invoiceB, '300.00');
    }

    #[Test]
    public function invoices_it_refuses_an_item_id_that_does_not_exist(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId), $this->invoicesExistingItem($invoiceId, 987654)]);

        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        self::assertArrayHasKey('item_id', $json['validation_errors']);
    }

    #[Test]
    public function invoices_it_saves_a_new_item_to_the_posted_invoice_even_if_the_item_names_another(): void
    {
        [$invoiceA] = $this->invoicesInvoiceWithOneItem();
        [$invoiceB] = $this->invoicesInvoiceWithOneItem();

        $response = $this->invoicesSaveItems($invoiceA, [$this->invoicesNewItem($invoiceB, 'Misdirected', '1', '10')]);

        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_invoice_items', ['invoice_id' => $invoiceA, 'item_name' => 'Misdirected']);
        $this->assertDatabaseMissing('ip_invoice_items', ['invoice_id' => $invoiceB, 'item_name' => 'Misdirected']);
    }

    // ---- credit invoices -----------------------------------------------------------------------

    #[Test]
    public function invoices_it_creates_a_credit_invoice_with_a_negative_total(): void
    {
        /* Arrange */
        [$sourceId] = $this->invoicesInvoiceWithOneItem();

        $response = $this->ajax('POST', '/invoices/ajax/create_credit', [
            'client_id'            => (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $sourceId])['client_id'],
            'invoice_date_created' => date('Y-m-d'), 'invoice_time_created' => date('H:i:s'), 'invoice_group_id' => '1', 'user_id' => '1',
            'invoice_id'           => (string) $sourceId,
        ]);

        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());
        $credit = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $json['invoice_id']]);
        self::assertSame('-300.00', $credit['invoice_total'], 'A credit invoice legitimately totals less than zero.');
        self::assertSame('-1', (string) $credit['invoice_sign']);

        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $json['invoice_id'], 'creditinvoice_parent_id' => $sourceId]);
        [$bystander] = $this->invoicesInvoiceWithOneItem();
        self::assertSame(1, $this->databaseCount('ip_invoices', ['creditinvoice_parent_id' => $sourceId]), 'Only the new credit invoice points at its source.');
        self::assertSame(0, (int) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $sourceId])['creditinvoice_parent_id']);
        self::assertSame(0, (int) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $bystander])['creditinvoice_parent_id']);
    }

    #[Test]
    public function invoices_it_still_lets_a_credit_invoice_be_saved_with_its_negative_quantities(): void
    {
        $creditId = $this->invoicesCreditInvoice();
        $item     = $this->databaseFetchOne('ip_invoice_items', ['invoice_id' => $creditId]);

        $response = $this->invoicesSaveItems($creditId, [$this->invoicesExistingItem($creditId, (int) $item['item_id'], '-2', '150')]);

        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->invoicesAssertInvoiceTotal($creditId, '-300.00');
    }

    #[Test]
    public function invoices_it_rejects_a_positive_quantity_or_a_negative_price_on_a_credit_invoice(): void
    {
        $creditId = $this->invoicesCreditInvoice();
        $item     = $this->databaseFetchOne('ip_invoice_items', ['invoice_id' => $creditId]);

        $positive = json_decode($this->invoicesSaveItems($creditId, [$this->invoicesExistingItem($creditId, (int) $item['item_id'], '2', '150')])->body(), true);
        $negative = json_decode($this->invoicesSaveItems($creditId, [$this->invoicesExistingItem($creditId, (int) $item['item_id'], '-2', '-150')])->body(), true);

        self::assertSame('Quantities on a credit invoice must be zero or negative.', $positive['validation_errors']['item_quantity'] ?? null);
        self::assertSame('The item price cannot be negative.', $negative['validation_errors']['item_price'] ?? null);
        $this->invoicesAssertInvoiceTotal($creditId, '-300.00');
    }

    #[Test]
    public function invoices_it_treats_a_legacy_credit_invoice_marked_only_by_its_sign_as_a_credit_invoice(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();
        $this->databaseUpdate('ip_invoice_amounts', ['invoice_sign' => -1], ['invoice_id' => $invoiceId]);

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId, '-2', '150')]);

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->invoicesAssertInvoiceTotal($invoiceId, '-300.00');
    }

    #[Test]
    public function invoices_it_treats_an_invoice_that_names_a_credited_parent_as_a_credit_invoice(): void
    {
        [$invoiceId, $itemId] = $this->invoicesInvoiceWithOneItem();
        $this->databaseUpdate('ip_invoices', ['creditinvoice_parent_id' => 1], ['invoice_id' => $invoiceId]);

        $response = $this->invoicesSaveItems($invoiceId, [$this->invoicesExistingItem($invoiceId, $itemId, '-2', '150')]);

        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Body: ' . $response->body());
        $this->invoicesAssertInvoiceTotal($invoiceId, '-300.00');
    }

    // ---- invoiceAmountsCalculation helpers ------------------------------------------------------------------------

    /** @return array{0: int, 1: int} */
    private function invoicesInvoiceWithOneItem(): array
    {
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'SIGN-' . bin2hex(random_bytes(3))]);
        $response  = $this->invoicesSaveItems($invoiceId, [$this->invoicesNewItem($invoiceId, 'Widget', '2', '150')]);
        self::assertSame(1, json_decode($response->body(), true)['success'] ?? null, 'Setup save failed: ' . $response->body());

        $itemId = (int) $this->databaseFetchOne('ip_invoice_items', ['invoice_id' => $invoiceId, 'item_name' => 'Widget'])['item_id'];
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');

        return [$invoiceId, $itemId];
    }

    private function seedQuote(int $clientId, array $overrides = []): int
    {
        return $this->databaseInsert('ip_quotes', array_merge([
            'user_id'             => 1,
            'client_id'           => $clientId,
            'invoice_group_id'    => 1,
            'quote_status_id'     => 2,
            'quote_date_created'  => date('Y-m-d'),
            'quote_date_modified' => date('Y-m-d H:i:s'),
            'quote_date_expires'  => date('Y-m-d', strtotime('+30 days')),
            'quote_number'        => 'QUO-' . time() . '-' . random_int(100, 999),
            'quote_url_key'       => bin2hex(random_bytes(16)),
        ], $overrides));
    }

    private function invoicesCreditInvoice(): int
    {
        [$sourceId] = $this->invoicesInvoiceWithOneItem();
        $response   = $this->ajax('POST', '/invoices/ajax/create_credit', [
            'client_id'            => (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $sourceId])['client_id'],
            'invoice_date_created' => date('Y-m-d'), 'invoice_time_created' => date('H:i:s'), 'invoice_group_id' => '1', 'user_id' => '1',
            'invoice_id'           => (string) $sourceId,
        ]);

        return (int) json_decode($response->body(), true)['invoice_id'];
    }

    /**
     * @param list<array<string, string>> $items
     * @param array<string, string>       $extra
     */
    private function invoicesSaveItems(int $invoiceId, array $items, array $extra = [])
    {
        return $this->ajax('POST', '/invoices/ajax/save', array_merge([
            'invoice_id'               => (string) $invoiceId,
            'invoice_number'           => 'SIGN-' . $invoiceId,
            'invoice_date_created'     => date('Y-m-d'),
            'invoice_date_due'         => date('Y-m-d', strtotime('+30 days')),
            'invoice_time_created'     => date('H:i:s'),
            'invoice_status_id'        => '2',
            'invoice_discount_percent' => '0',
            'invoice_discount_amount'  => '0',
            'items'                    => json_encode($items),
        ], $extra));
    }

    /** @return array<string, string> */
    private function invoicesNewItem(int $invoiceId, string $name, string $quantity, string $price, string $discount = ''): array
    {
        return [
            'invoice_id'   => (string) $invoiceId, 'item_id' => '', 'item_name' => $name, 'item_description' => '', 'item_quantity' => $quantity,
            'item_price'   => $price, 'item_discount_amount' => $discount, 'item_product_id' => '', 'item_product_unit_id' => '',
            'item_task_id' => '', 'item_tax_rate_id' => '0',
        ];
    }

    /** @return array<string, string> */
    private function invoicesExistingItem(int $invoiceId, int $itemId, string $quantity = '2', string $price = '150'): array
    {
        return ['item_id' => (string) $itemId] + $this->invoicesNewItem($invoiceId, 'Widget', $quantity, $price);
    }

    /** @return array<string, string> */
    private function invoicesAssertInvoiceTotal(int $invoiceId, string $total): void
    {
        self::assertSame($total, $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId])['invoice_total'] ?? null);
    }

    private function invoicesAssertItemUntouched(int $invoiceId, int $itemId): void
    {
        $item = $this->databaseFetchOne('ip_invoice_items', ['item_id' => $itemId]);
        self::assertSame(150.0, (float) $item['item_price'], 'the item edit must be rolled back');
        self::assertSame(2.0, (float) $item['item_quantity']);
        $this->invoicesAssertInvoiceTotal($invoiceId, '300.00');
    }

    private function invoicesGuestViewActingAsGuestUser(int $clientId): int
    {
        $guestUserId = $this->databaseInsert('ip_users', [
            'user_name'          => 'Guest View Test',
            'user_email'         => 'guest-view-' . bin2hex(random_bytes(4)) . '@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 2,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $guestUserId, 'client_id' => $clientId]);
        $this->actingAs([
            'user_id'   => $guestUserId, 'user_type' => 2, 'user_email' => 'guest-view@test.local',
            'user_name' => 'Guest View Test', 'user_company' => '', 'user_language' => 'system',
        ]);

        return $guestUserId;
    }
}