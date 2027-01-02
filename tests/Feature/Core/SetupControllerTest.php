<?php

namespace Tests\Feature\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Setup;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SetupController Feature Tests.
 */
#[CoversClass(Setup::class)]
class SetupControllerTest extends AbstractTestCase
{
    use SeedsUsers;
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    #[Group('smoke')]
    public function it_allows_the_setup_flow_when_setup_is_explicitly_unlocked(): void
    {
        /* Arrange */
        $this->withEnvironment([
            'SETUP_COMPLETED' => 'false',
            'DISABLE_SETUP'   => 'false',
        ]);

        /* Act */
        $response = $this->get('/setup/language');

        /* Assert */
        $this->assertResponseBodyContains($response, 'setup');
    }

    #[Test]
    #[Group('security')]
    /* Regression for GHSA-pp5w-98m2-gvc8: setup routes locked after setup completed */
    public function it_locks_every_http_setup_route_after_setup_is_completed(): void
    {
        /* Arrange */
        $this->withEnvironment([
            'SETUP_COMPLETED' => 'true',
            'DISABLE_SETUP'   => 'false',
        ]);

        $setupRoutes = [
            '/setup',
            '/setup/language',
            '/setup/prerequisites',
            '/setup/configure_database',
            '/setup/install_tables',
            '/setup/upgrade_tables',
            '/setup/create_user',
            '/setup/calculation_info',
            '/setup/complete',
        ];

        foreach ($setupRoutes as $route) {
            /* Act */
            $response = $this->get($route);

            /* Assert */
            self::assertSame(
                403,
                $response->statusCode(),
                "Completed installations must block HTTP setup route [{$route}]."
            );
            $this->assertResponseBodyContains($response, 'The setup is locked because installation has already been completed.');
        }
    }

    #[Test]
    public function it_redirects_direct_setup_steps_to_the_wizard_when_setup_is_unlocked(): void
    {
        /* Arrange */
        $this->withEnvironment([
            'SETUP_COMPLETED' => 'false',
            'DISABLE_SETUP'   => 'false',
        ]);

        /* Act */
        $response = $this->get('/setup/upgrade_tables');

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            sprintf('Unlocked direct setup step should redirect into the wizard. Got [%d].', $response->statusCode())
        );
        self::assertNotSame(403, $response->statusCode());
    }

    #[Test]
    #[Group('security')]
    public function it_does_not_advance_the_wizard_past_upgrade_tables_when_setup_is_completed(): void
    {
        /* Arrange: the session state an attacker reaches after detecting an existing install */
        $this->withEnvironment(['SETUP_COMPLETED' => 'true', 'DISABLE_SETUP' => 'false']);
        $this->sessionData = ['install_step' => 'upgrade_tables', 'is_upgrade' => true];

        /* Act */
        $response = $this->post('/setup/upgrade_tables', ['btn_continue' => '1']);

        /* Assert */
        $this->assertResponseStatusCode($response, 403);
        $this->assertResponseBodyContains($response, 'The setup is locked because installation has already been completed.');
        self::assertSame(
            'upgrade_tables',
            $response->sessionValue('install_step'),
            'A locked setup must not move the wizard to its next step.'
        );
    }

    #[Test]
    #[Group('security')]
    public function it_does_not_run_the_upgrade_when_setup_is_completed_and_the_wizard_state_is_primed(): void
    {
        /* Arrange */
        $this->withEnvironment(['SETUP_COMPLETED' => 'true', 'DISABLE_SETUP' => 'false']);
        $this->sessionData = ['install_step' => 'upgrade_tables', 'is_upgrade' => true];
        $versionsBefore    = $this->databaseCount('ip_versions');
        $settingsBefore    = $this->databaseCount('ip_settings');

        /* Act: GET /setup/upgrade_tables is the request that executes Mdl_setup::upgrade_tables() */
        $response = $this->get('/setup/upgrade_tables');

        /* Assert */
        $this->assertResponseStatusCode($response, 403);
        self::assertSame($versionsBefore, $this->databaseCount('ip_versions'), 'No migration may be recorded.');
        self::assertSame($settingsBefore, $this->databaseCount('ip_settings'), 'No default setting may be (re)installed.');
    }

    #[Test]
    #[Group('security')]
    public function it_does_not_start_the_wizard_when_setup_is_completed(): void
    {
        /* Arrange */
        $this->withEnvironment(['SETUP_COMPLETED' => 'true', 'DISABLE_SETUP' => 'false']);

        /* Act: the first wizard POST stores the language and sets install_step */
        $locked = $this->post('/setup/language', ['btn_continue' => '1', 'ip_lang' => 'english']);

        /* Assert */
        $this->assertResponseStatusCode($locked, 403);
        $this->assertResponseBodyContains($locked, 'The setup is locked because installation has already been completed.');
        self::assertNull($locked->sessionValue('install_step'), 'A locked setup must not initialise wizard state.');
    }

    #[Test]
    #[Group('security')]
    public function it_starts_the_wizard_when_setup_is_unlocked(): void
    {
        /* Arrange: positive control for the locked case above */
        $this->withEnvironment(['SETUP_COMPLETED' => 'false', 'DISABLE_SETUP' => 'false']);

        /* Act */
        $response = $this->post('/setup/language', ['btn_continue' => '1', 'ip_lang' => 'english']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'setup/prerequisites');
        self::assertSame('prerequisites', $response->sessionValue('install_step'));
    }

    #[Test]
    #[Group('security')]
    public function it_tells_the_visitor_why_the_setup_is_blocked(): void
    {
        /* Arrange */
        $this->withEnvironment(['SETUP_COMPLETED' => 'true', 'DISABLE_SETUP' => 'false']);

        /* Act */
        $response = $this->get('/setup/language');

        /* Assert */
        $this->assertResponseStatusCode($response, 403);
        $this->assertResponseBodyContains($response, 'The setup is locked because installation has already been completed.');
        $this->assertResponseBodyNotContains($response, 'btn_continue');
    }

    #[Test]
    #[Group('security')]
    public function it_locks_the_setup_for_every_truthy_spelling_of_setup_completed(): void
    {
        foreach (['1', 'TRUE', 'yes', 'on'] as $value) {
            /* Arrange */
            $this->withEnvironment(['SETUP_COMPLETED' => $value, 'DISABLE_SETUP' => 'false']);

            /* Act */
            $response = $this->get('/setup/language');

            /* Assert */
            self::assertSame(
                403,
                $response->statusCode(),
                "SETUP_COMPLETED={$value} is a truthy env_bool() value and must lock the setup."
            );
            $this->assertResponseBodyContains($response, 'The setup is locked because installation has already been completed.');
            $this->assertResponseBodyNotContains($response, 'btn_continue');
        }
    }

    #[Test]
    #[Group('security')]
    public function it_leaves_the_setup_open_for_every_falsy_spelling_of_setup_completed(): void
    {
        foreach (['0', 'no', 'off', 'false', ''] as $value) {
            /* Arrange */
            $this->withEnvironment(['SETUP_COMPLETED' => $value, 'DISABLE_SETUP' => 'false']);

            /* Act */
            $response = $this->get('/setup/language');

            /* Assert: a fresh install must stay reachable */
            self::assertSame(
                200,
                $response->statusCode(),
                "SETUP_COMPLETED='{$value}' is falsy and must not lock a fresh install."
            );
            $this->assertResponseBodyContains($response, 'btn_continue');
        }
    }

    #[Test]
    #[Group('security')]
    public function it_refuses_every_wizard_route_when_setup_is_disabled_even_if_it_is_not_completed(): void
    {
        /* Arrange: the documented "security purposes" flag alone, SETUP_COMPLETED left at its default */
        $this->withEnvironment(['SETUP_COMPLETED' => 'false', 'DISABLE_SETUP' => 'true']);
        $this->sessionData = ['install_step' => 'upgrade_tables', 'is_upgrade' => true];
        $versionsBefore    = $this->databaseCount('ip_versions');
        $settingsBefore    = $this->databaseCount('ip_settings');

        /* Act */
        $upgrade   = $this->get('/setup/upgrade_tables');
        $language  = $this->get('/setup/language');
        $configure = $this->post('/setup/configure_database', ['btn_continue' => '1']);

        /* Assert */
        $this->assertResponseStatusCode($upgrade, 403);
        $this->assertResponseStatusCode($language, 403);
        $this->assertResponseStatusCode($configure, 403);
        self::assertSame($versionsBefore, $this->databaseCount('ip_versions'), 'No migration may be recorded.');
        self::assertSame($settingsBefore, $this->databaseCount('ip_settings'), 'No default setting may be (re)installed.');
    }
    #[Test]
    /* Regression for GHSA-83qx-qhxp-crhc: unauthenticated access to setup wizard refused */
    public function it_refuses_unauthenticated_access_to_setup_wizard(): void
    {
        /* Arrange: unauthenticated guest */
        $this->actingAsGuest();

        /* Act: try to access setup wizard */
        $response = $this->get('/setup/language');

        /* Assert: request is refused */
        $this->assertResponseStatusCode($response, 403);
    }

    #[Test]
    #[Group('setup')]
    #[Group('security')]
    /* Regression for GHSA-gv27-4fgh-73j2: setup routes refused without auth when users exist */
    public function it_refuses_setup_routes_without_authentication_when_users_exist(): void
    {
        /* Arrange: an existing installation has users, SETUP_COMPLETED is false
         * (the documented "re-run setup after upgrade" window). Override the
         * setUp() authentication to be unauthenticated. */
        $this->actingAsGuest();
        $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Existing Admin',
            'user_email' => 'admin@test.local',
        ]);
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);

        /* Act */
        $language  = $this->get('/setup/language');
        $configure = $this->post('/setup/configure_database', ['btn_continue' => '1']);

        /* Assert: every setup route returns 403 */
        $this->assertResponseStatusCode($language, 403);
        $this->assertResponseStatusCode($configure, 403);
    }

    #[Test]
    #[Group('setup')]
    #[Group('security')]
    public function it_allows_setup_routes_unauthenticated_when_no_users_exist(): void
    {
        /* Arrange: fresh install simulation -- no users at all, SETUP_COMPLETED is false.
         * Override setUp() authentication to be unauthenticated. */
        $this->actingAsGuest();
        $this->databaseTruncate('ip_users');
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);

        /* Act */
        $language = $this->get('/setup/language');

        /* Assert: unauthenticated access is allowed to create the first administrator */
        $this->assertResponseStatusCode($language, 200);
    }

    #[Test]
    #[Group('setup')]
    #[Group('security')]
    public function it_allows_setup_routes_for_primary_administrator_when_users_exist(): void
    {
        /* Arrange: existing installation with users, SETUP_COMPLETED is false.
         * setUp() already authenticates as user_id = 1. */
        $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Primary Admin',
            'user_email' => 'primary@test.local',
        ]);
        $this->withEnvironment(['SETUP_COMPLETED' => 'false']);

        /* Act */
        $language = $this->get('/setup/language');

        /* Assert: the primary administrator can access setup */
        $this->assertResponseStatusCode($language, 200);
    }

    #[Test]
    #[Group('setup')]
    #[Group('security')]
    public function it_refuses_setup_routes_for_peer_administrator_when_users_exist(): void
    {
        /* Arrange: existing installation has the baseline primary admin (user_id = 1).
         * Act as a peer administrator (user_id != 1), overriding setUp(). */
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
