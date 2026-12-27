<?php

namespace Tests\Feature\Clients;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;
use Tests\Concerns\SeedsUsers;
use User_Clients;

/**
 * User_Clients controller — application/modules/user_clients/controllers/User_clients.php.
 *
 * A user-client row assigns a client to a (non-admin) user. Required fields
 * (Mdl_User_Clients::validation_rules): user_id, client_id. There is no edit
 * action — the row is created or deleted. Routes:
 *   list   GET  /user_clients/user/{user_id}
 *   create POST /user_clients/create/{user_id}      -> /user_clients/user/{user_id}
 *   delete POST /user_clients/delete/{user_client_id} -> /user_clients/user/{user_id}
 * delete is admin-only (Mdl_User_Clients::can_user_manage). Absorbs
 * UserClientsServiceTest and Issue1694UserClientsDeleteCsrfTest.
 */
#[Group('user_clients')]
#[CoversClass(User_Clients::class)]
class UserClientsControllerTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
    }

    // -------------------------------------------------------------------------
    // List
    // -------------------------------------------------------------------------

    #[Test]
    public function it_lists_every_client_assigned_to_a_user(): void
    {
        /* Arrange */
        $userId  = $this->seedSecondaryUser();
        $clientA = $this->seedClient(['client_name' => 'Assigned Client One']);
        $clientB = $this->seedClient(['client_name' => 'Assigned Client Two']);
        $this->seedAssignment($userId, $clientA);
        $this->seedAssignment($userId, $clientB);

        /* Act */
        $response = $this->get('/user_clients/user/' . $userId);

        /* Assert */
        $this->assertResponseBodyContains($response, 'Assigned Client One');
        $this->assertResponseBodyContains($response, 'Assigned Client Two');
    }

    // -------------------------------------------------------------------------
    // Create — happy path
    // -------------------------------------------------------------------------

    #[Test]
    public function it_assigns_a_client_to_a_user(): void
    {
        /* Arrange: a second, unrelated client exists that this request never names — only
         * an explicit user_all_clients=1 request should ever pull it in. */
        $userId          = $this->seedSecondaryUser();
        $clientId        = $this->seedClient(['client_name' => 'Freshly Assigned Client']);
        $unnamedClientId = $this->seedClient(['client_name' => 'Unrelated Client']);

        /* Act */
        $response = $this->post('/user_clients/create/' . $userId, [
            'user_id'    => (string) $userId,
            'client_id'  => (string) $clientId,
            'btn_submit' => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A successful assignment redirects to the user client list.');
        $this->assertDatabaseHas('ip_user_clients', ['user_id' => $userId, 'client_id' => $clientId]);
        $this->assertDatabaseHas('ip_users', ['user_id' => $userId, 'user_all_clients' => 0]);
        $this->assertDatabaseMissing('ip_user_clients', ['user_id' => $userId, 'client_id' => $unnamedClientId]);
    }

    // -------------------------------------------------------------------------
    // Create — validation (one omitted required field per test)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_fails_to_assign_without_client_id(): void
    {
        /* Arrange */
        $userId = $this->seedSecondaryUser();

        /* Act */
        $response = $this->post('/user_clients/create/' . $userId, [
            'user_id'    => (string) $userId,
            'client_id'  => '',
            'btn_submit' => '1',
        ]);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'Invalid assignment must re-render the form, not redirect.');
        $this->assertDatabaseMissing('ip_user_clients', ['user_id' => $userId]);
    }

    #[Test]
    public function it_fails_to_assign_without_user_id(): void
    {
        /* Arrange */
        $userId   = $this->seedSecondaryUser();
        $clientId = $this->seedClient(['client_name' => 'Orphan Assignment Client']);

        /* Act */
        $response = $this->post('/user_clients/create/' . $userId, [
            'user_id'    => '',
            'client_id'  => (string) $clientId,
            'btn_submit' => '1',
        ]);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'Invalid assignment must re-render the form, not redirect.');
        $this->assertDatabaseMissing('ip_user_clients', ['client_id' => $clientId]);
    }

    // -------------------------------------------------------------------------
    // Delete — happy path
    // -------------------------------------------------------------------------

    #[Test]
    public function it_unassigns_a_client_from_a_user(): void
    {
        /* Arrange */
        $userId   = $this->seedSecondaryUser();
        $clientId = $this->seedClient();
        $keptId   = $this->seedClient();
        $id       = $this->seedAssignment($userId, $clientId);
        $keep     = $this->seedAssignment($userId, $keptId);

        /* Act */
        $response = $this->post('/user_clients/delete/' . $id, []);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A successful unassign redirects to the user client list.');
        $this->assertDatabaseMissing('ip_user_clients', ['user_client_id' => $id]);
        $this->assertDatabaseHas('ip_user_clients', ['user_client_id' => $keep]);
    }

    // -------------------------------------------------------------------------
    // Delete — CSRF regression (#1694)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_still_unassigns_when_csrf_protection_is_on_and_the_token_is_valid(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $userId = $this->seedSecondaryUser();
        $id     = $this->seedAssignment($userId, $this->seedClient());

        /* Act */
        $response = $this->postWithValidCsrfToken('/user_clients/delete/' . $id);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A valid-token unassign redirects.');
        $this->assertDatabaseMissing('ip_user_clients', ['user_client_id' => $id]);
    }

    #[Test]
    public function it_does_not_unassign_when_the_csrf_token_is_missing(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $userId = $this->seedSecondaryUser();
        $id     = $this->seedAssignment($userId, $this->seedClient());

        /* Act */
        $response = $this->postWithoutCsrfToken('/user_clients/delete/' . $id);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'A token-less unassign must not reach the controller.');
        $this->assertDatabaseHas('ip_user_clients', ['user_client_id' => $id]);
    }

    // -------------------------------------------------------------------------
    // Edge cases
    // -------------------------------------------------------------------------

    #[Test]
    public function it_blocks_a_non_admin_from_unassigning_a_client(): void
    {
        /* Arrange */
        $ownerId = $this->seedSecondaryUser();
        $id      = $this->seedAssignment($ownerId, $this->seedClient());
        $this->actingAs(['user_id' => $ownerId, 'user_type' => 2, 'user_email' => 'assignee-nonadmin@test.local']);

        /* Act */
        $response = $this->post('/user_clients/delete/' . $id, []);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A non-admin is bounced off the admin controller entirely.');
        $this->assertDatabaseHas('ip_user_clients', ['user_client_id' => $id]);
    }

    #[Test]
    public function it_404s_when_deleting_a_nonexistent_mapping_instead_of_erroring(): void
    {
        /*
         * Regression for a mutation-check survivor: delete()'s `if (! $ref) { show_404(); }`
         * guard had no test at all. Without it, a nonexistent id falls through to
         * (int) $ref->user_id on the `false` MY_Model::get_by_id() returns for no match —
         * a PHP Error, not a clean 404.
         */

        /* Arrange */
        $nonexistentId = 999999;
        $survivorId    = $this->seedAssignment($this->seedSecondaryUser(), $this->seedClient());

        /* Act */
        $response = $this->postWithValidCsrfToken('/user_clients/delete/' . $nonexistentId);

        /* Assert */
        $this->assertResponseStatusCode($response, 404);
        $this->assertDatabaseHas('ip_user_clients', ['user_client_id' => $survivorId]);
    }

    // -------------------------------------------------------------------------
    // Guest access — always last
    // -------------------------------------------------------------------------

    #[Test]
    public function it_redirects_a_guest_to_login_and_leaks_no_assignment(): void
    {
        /* Arrange */
        $userId   = $this->seedSecondaryUser();
        $clientId = $this->seedClient(['client_name' => 'Secret Assigned Client']);
        $this->seedAssignment($userId, $clientId);
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/user_clients/user/' . $userId);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Unauthenticated request must redirect to login.');
        $this->assertResponseBodyNotContains($response, 'Secret Assigned Client');
    }

    protected function seedSecondaryUser(): int
    {
        // Delegate to the shared seedModel() row-builder instead of
        // duplicating its ip_users defaults here; only the type differs.
        return (int) $this->seedModel('User', ['user_type' => 2])->user_id;
    }

    protected function seedAssignment(int $userId, int $clientId): int
    {
        return $this->databaseInsert('ip_user_clients', ['user_id' => $userId, 'client_id' => $clientId]);
    }

    // -------------------------------------------------------------------------
    // Peer admin authorization (GHSA-5rqm-w9p8-gp7w, GHSA-ppgp-rvmx-2wp5)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_refuses_peer_admin_creating_client_assignment_for_another_user(): void
    {
        /* Arrange: a peer administrator (user_type=1, user_id != 1) tries to
         * assign a client to a different user. Only the primary administrator
         * or the account owner may manage user-client assignments. */
        $targetUserId = $this->seedModel('User', ['user_type' => 3])->user_id;
        $clientId     = $this->seedClient();
        $peerId       = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: peer admin tries to assign a client to the target user */
        $response = $this->post('/user_clients/create/' . $targetUserId, [
            'user_id'    => (string) $targetUserId,
            'client_id'  => (string) $clientId,
            'btn_submit' => '1',
        ]);

        /* Assert: request is refused */
        self::assertSame(403, $response->statusCode(), 'Peer admin cannot create client assignment for another user');
        $this->assertDatabaseMissing('ip_user_clients', ['user_id' => $targetUserId, 'client_id' => $clientId]);
    }

    #[Test]
    public function it_refuses_peer_admin_deleting_client_assignment_for_another_user(): void
    {
        /* Arrange: a peer administrator tries to delete another user's
         * client assignment. Only the primary administrator may do so. */
        $targetUserId = $this->seedModel('User', ['user_type' => 3])->user_id;
        $clientId     = $this->seedClient();
        $assignmentId = $this->seedAssignment($targetUserId, $clientId);
        $peerId       = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: peer admin tries to delete the target user's assignment */
        $response = $this->post('/user_clients/delete/' . $assignmentId, [
            'btn_submit' => '1',
        ]);

        /* Assert: request is refused */
        self::assertSame(403, $response->statusCode(), 'Peer admin cannot delete client assignment for another user');
        $this->assertDatabaseHas('ip_user_clients', ['user_client_id' => $assignmentId]);
    }

    #[Test]
    public function it_allows_peer_admin_managing_own_client_assignments(): void
    {
        /* Arrange: a peer administrator manages their own client assignments */
        $peerId       = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $clientId     = $this->seedClient();
        $this->actingAsAdmin($peerId);

        /* Act: peer admin assigns a client to themselves */
        $response = $this->post('/user_clients/create/' . $peerId, [
            'user_id'    => (string) $peerId,
            'client_id'  => (string) $clientId,
            'btn_submit' => '1',
        ]);

        /* Assert: request succeeds */
        self::assertTrue($response->isRedirect(), 'Peer admin can manage own client assignments');
        $this->assertDatabaseHas('ip_user_clients', ['user_id' => $peerId, 'client_id' => $clientId]);
    }
}
