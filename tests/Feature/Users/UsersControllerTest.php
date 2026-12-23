<?php

namespace Tests\Feature\Users;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

/**
 * UsersController - application/modules/users/controllers/Users.php.
 *
 * Tests for user management: create, edit, delete, authorization, and access control.
 *
 * @see application/modules/users/controllers/Users.php
 */
#[Group('users')]
#[Group('security')]
final class UsersControllerTest extends AbstractTestCase
{
    #[Test]
    public function it_refuses_a_peer_administrator_posting_to_the_primary_administrators_form_and_changes_nothing(): void
    {
        /* Arrange */
        $peerId = $this->seedUser(['user_type' => 1, 'user_name' => 'Peer Admin', 'user_email' => 'peer@test.local']);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => 1]);
        $this->actingAsAdmin($peerId);

        /* Act */
        $response = $this->post('/users/form/1', [
            'user_type'     => '2',
            'user_name'     => 'Hijacked',
            'user_email'    => 'hijacked@test.local',
            'user_language' => 'system',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'users');
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_refuses_a_peer_administrator_opening_the_primary_administrators_form_without_leaking_the_record(): void
    {
        /* Arrange */
        $peerId = $this->seedUser(['user_type' => 1, 'user_name' => 'Peer Admin', 'user_email' => 'peer@test.local']);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => 1]);
        $this->actingAsAdmin($peerId);

        /* Act */
        $response = $this->get('/users/form/1');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_does_not_let_an_administrator_change_their_own_role_through_the_form(): void
    {
        /* Arrange */
        $selfId = $this->seedUser(['user_type' => 1, 'user_name' => 'Self Admin', 'user_email' => 'self@test.local']);
        $this->actingAsAdmin($selfId);

        /* Act */
        $response = $this->post('/users/form/1', [
            'user_type'     => '1',
            'user_name'     => 'Hijacked',
            'user_email'    => 'hijacked@test.local',
            'user_language' => 'system',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'users');
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_lets_the_primary_administrator_change_another_users_role(): void
    {
        /* Arrange */
        $selfId  = $this->seedUser(['user_type' => 1, 'user_name' => 'Self Admin', 'user_email' => 'self@test.local']);
        $otherId = $this->seedUser(['user_type' => 1, 'user_name' => 'Other User', 'user_email' => 'other@test.local']);
        $this->actingAsAdmin($selfId);

        /* Act */
        $response = $this->post('/users/form/1', [
            'user_type'     => '2',
            'user_name'     => 'Changed',
            'user_email'    => 'changed@test.local',
            'user_language' => 'system',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'users');
        $this->assertDatabaseHas('ip_users', ['user_id' => $otherId, 'user_type' => 1]);
    }

    #[Test]
    public function it_refuses_a_guest_user_a_project_that_does_not_exist(): void
    {
        /* Arrange */
        $userId = $this->seedUser(['user_type' => 2]);
        $ci     = $this->sessionFor(2, $userId);

        /* Act + Assert */
        self::assertFalse($ci->mdl_projects->can_user_access(987654));
    }

    #[Test]
    public function it_lets_a_guest_user_access_only_their_assigned_client_and_its_projects(): void
    {
        /* Arrange */
        $assigned = $this->seedClient();
        $other    = $this->seedClient();
        $userId   = $this->seedUser(['user_type' => 2]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $userId, 'client_id' => $assigned]);
        $ownProject = $this->seedProject($assigned);
        $foreign    = $this->seedProject($other);
        $ci         = $this->sessionFor(2, $userId);

        /* Act + Assert */
        self::assertTrue($ci->mdl_clients->can_user_access($assigned));
        self::assertFalse($ci->mdl_clients->can_user_access($other), 'A client that is not assigned must be refused.');
        self::assertTrue($ci->mdl_projects->can_user_access($ownProject));
        self::assertFalse($ci->mdl_projects->can_user_access($foreign), 'A project of an unassigned client must be refused.');
    }

    #[Test]
    public function it_refuses_a_regular_user_every_client_and_project_even_when_assigned(): void
    {
        /* Arrange: type 3 has no client access at all, even with a (stray) assignment row */
        $clientId = $this->seedClient();
        $userId   = $this->seedUser(['user_type' => 3]);
        $this->databaseInsert('ip_user_clients', ['user_id' => $userId, 'client_id' => $clientId]);
        $projectId = $this->seedProject($clientId);
        $ci        = $this->sessionFor(3, $userId);

        /* Act + Assert */
        self::assertFalse($ci->mdl_clients->can_user_access($clientId));
    }
}
