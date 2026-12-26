<?php

namespace Tests\Feature\Core\Setup;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * GHSA-gv27-4fgh-73j2: the setup wizard must require administrator authentication
 * when setup is being re-run on an existing installation (users already present in
 * ip_users).
 *
 * A fresh install with no users is intentionally left unauthenticated so the first
 * administrator can be created. When users exist, every setup action requires an
 * authenticated primary-administrator session, preventing an unauthenticated attacker
 * from re-pointing the database and creating a new administrator during the
 * documented upgrade window.
 */
#[Group('setup')]
#[Group('security')]
class SetupAuthenticationTest extends AbstractTestCase
{
    use SeedsUsers;

    #[Test]
    public function it_refuses_setup_routes_without_authentication_when_users_exist(): void
    {
        /* Arrange: an existing installation has users, SETUP_COMPLETED is false
         * (the documented "re-run setup after upgrade" window). */
        $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Existing Admin',
            'user_email' => 'admin@test.local',
        ]);
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);

        /* No session identity: unauthenticated request */

        /* Act */
        $language  = $this->get('/setup/language');
        $configure = $this->post('/setup/configure_database', ['btn_continue' => '1']);

        /* Assert: every setup route returns 403 */
        $this->assertResponseStatusCode($language, 403);
        $this->assertResponseStatusCode($configure, 403);
    }

    #[Test]
    public function it_allows_setup_routes_unauthenticated_when_no_users_exist(): void
    {
        /* Arrange: fresh install simulation -- no users at all, SETUP_COMPLETED is false.
         * The baseline always seeds user_id 1, so truncate ip_users to simulate a
         * genuinely empty installation. */
        $this->databaseTruncate('ip_users');
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);

        /* Act */
        $language = $this->get('/setup/language');

        /* Assert: unauthenticated access is allowed to create the first administrator */
        $this->assertResponseStatusCode($language, 200);
    }

    #[Test]
    public function it_allows_setup_routes_for_primary_administrator_when_users_exist(): void
    {
        /* Arrange: existing installation with users, SETUP_COMPLETED is false */
        $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Primary Admin',
            'user_email' => 'primary@test.local',
        ]);
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);
        $this->actingAsAdmin(1);

        /* Act */
        $language = $this->get('/setup/language');

        /* Assert: the primary administrator can access setup */
        $this->assertResponseStatusCode($language, 200);
    }

    #[Test]
    public function it_refuses_setup_routes_for_peer_administrator_when_users_exist(): void
    {
        /* Arrange: existing installation has the baseline primary admin (user_id = 1).
         * Act as a peer administrator (user_id != 1). */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);
        $this->actingAsAdmin($peerId);

        /* Act */
        $language = $this->get('/setup/language');

        /* Assert: a peer administrator (user_id != 1) is refused */
        $this->assertResponseStatusCode($language, 403);
    }
}
