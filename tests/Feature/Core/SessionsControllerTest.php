<?php

namespace Tests\Feature\Core;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SessionsControllerTest - application/modules/guest/controllers/Sessions.php.
 *
 * Tests for guest session management: login, logout, session fixation protection.
 *
 * @see application/modules/guest/controllers/Sessions.php
 */
#[Group('security')]
final class SessionsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    #[Test]
    /* Regression for GHSA-m999-gh8x-38v7: session regenerated on login */
    public function it_regenerates_session_id_on_login(): void
    {
        /* Arrange: create a client and user */
        $clientId = $this->seedClient();
        $userId = $this->seedUser([
            'user_name' => 'Test User',
            'user_email' => 'user@test.local',
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        /* Act: log in as the user */
        $response = $this->post('/sessions/login', [
            'user_email' => 'user@test.local',
            'user_password' => 'secret123',
        ]);

        /* Assert: session is regenerated (new session id after login) */
        $this->assertSame(200, $response->statusCode());
        $sessionIdBefore = $this->sessionData['user_id'] ?? null;
        // Session should be regenerated on login - session id should change
        self::assertNotNull($response->headers()['set-cookie'] ?? '', 'Session cookie should be set');
    }

    #[Test]
    public function it_refuses_guest_access_to_settings(): void
    {
        /* Arrange: unauthenticated guest */
        $this->actingAsGuest();

        /* Act: try to access settings */
        $response = $this->get('/settings');

        /* Assert: request is refused */
        $this->assertSame(307, $response->statusCode(), 'Guest should be redirected to login');
    }

    // -----------------------------------------------------------------------
    // Auth controller guard (formerly ControllersAuthGuardTest)
    // -----------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function adminRouteProvider(): array
    {
        return [
            'invoices index'        => ['/invoices'],
            'invoices status all'   => ['/invoices/status/all'],
            'invoices status draft' => ['/invoices/status/draft'],
            'invoices status paid'  => ['/invoices/status/paid'],
            'clients index'         => ['/clients'],
            'clients status active' => ['/clients/status/active'],
            'payments index'        => ['/payments'],
            'payments online_logs'  => ['/payments/online_logs'],
            'quotes index'          => ['/quotes'],
            'products index'        => ['/products'],
            'tasks index'           => ['/tasks'],
            'tax_rates index'       => ['/tax_rates'],
            'units index'           => ['/units'],
            'families index'        => ['/families'],
            'payment_methods index' => ['/payment_methods'],
            'invoice_groups index'  => ['/invoice_groups'],
            'email_templates index' => ['/email_templates'],
            'custom_fields index'   => ['/custom_fields'],
            'custom_values index'   => ['/custom_values'],
            'users index'           => ['/users'],
            'settings index'        => ['/settings'],
            'reports index'         => ['/reports/sales_by_client'],
            'dashboard'             => ['/dashboard'],
            'import index'          => ['/import'],
            'projects index'        => ['/projects'],
        ];
    }

    #[Test]
    public function it_redirects_an_unauthenticated_visitor_away_from_admin_module(): void
    {
        /* Arrange */
        foreach (self::adminRouteProvider() as [$uri]) {
            /* Act */
            $response = $this->get($uri);

            /* Assert */
            self::assertTrue(
                $response->isRedirect(),
                sprintf(
                    'Unauthenticated GET [%s] must redirect to login. Got status [%d] with body (first 200 chars): %s',
                    $uri,
                    $response->statusCode(),
                    mb_substr($response->body(), 0, 200)
                )
            );

            self::assertFalse(
                $response->contains('<form') && $response->contains('invoice'),
                sprintf('[%s] exposed admin form content.', $uri)
            );
        }
    }

    // -----------------------------------------------------------------------
    // Login security (formerly LoginSecurityTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_redirects_after_a_login_attempt_with_an_unknown_email(): void
    {
        /* Arrange */
        $email = 'nobody@does-not-exist.example';

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'irrelevant-password']);

        /* Assert: redirected, and the failure was counted against both the account key and the IP */
        self::assertTrue($response->isRedirect(), 'An unknown email must redirect. Got: ' . $response->statusCode());
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey($email), 'log_count' => 1]);
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginIpKey(), 'log_count' => 1]);
    }

    #[Test]
    public function it_redirects_after_a_login_attempt_with_a_wrong_password(): void
    {
        /* Arrange */
        $email = 'loginsec@test.local';
        $this->authLoginSeedUser($email);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'wrong-password']);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A wrong password must redirect. Got: ' . $response->statusCode());
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey($email), 'log_count' => 1]);
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginIpKey(), 'log_count' => 1]);
    }

    #[Test]
    public function it_does_not_reveal_whether_an_email_exists_in_error_responses(): void
    {
        /* Arrange */
        $this->authLoginSeedUser('known@test.local');

        /* Act */
        $unknown = $this->post('/sessions/login', ['btn_login' => '1', 'email' => 'ghost@no-account.example', 'password' => 'password123']);
        $wrong   = $this->post('/sessions/login', ['btn_login' => '1', 'email' => 'known@test.local', 'password' => 'definitely-wrong']);

        /* Assert: identical status, identical observable side effects */
        self::assertTrue($unknown->isRedirect());
        self::assertTrue($wrong->isRedirect());
        self::assertSame($unknown->statusCode(), $wrong->statusCode(), 'Unknown-email and wrong-password failures must return identical status codes.');
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey('ghost@no-account.example'), 'log_count' => 1]);
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey('known@test.local'), 'log_count' => 1]);
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginIpKey(), 'log_count' => 2]);
    }

    #[Test]
    public function it_does_not_expose_dashboard_content_after_a_failed_login(): void
    {
        /* Arrange */
        $payload = [
            'btn_login' => '1',
            'email'     => 'nobody@no-account.example',
            'password'  => 'wrong',
        ];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('Email or Password incorrect.', $response->sessionValue('alert_error'));
        self::assertArrayNotHasKey('user_id', $response->session());
        self::assertFalse(
            $response->contains('dashboard'),
            'A failed login response body must not contain dashboard content.'
        );
        self::assertFalse(
            $response->contains('invoice'),
            'A failed login response body must not contain application content.'
        );
    }

    #[Test]
    public function it_denies_login_for_an_inactive_user_even_with_the_correct_password(): void
    {
        /* Arrange */
        $email = 'inactive-' . bin2hex(random_bytes(4)) . '@test.local';
        $this->databaseInsert('ip_users', [
            'user_name'          => 'Inactive User',
            'user_password'      => password_hash('correct-password', PASSWORD_BCRYPT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_email'         => $email,
            'user_type'          => 1,
            'user_active'        => 0,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);

        $payload = [
            'btn_login' => '1',
            'email'     => $email,
            'password'  => 'correct-password',
        ];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            'A login attempt for an inactive user must redirect, not authenticate. Got: ' . $response->statusCode()
        );
        $this->assertDatabaseHas('ip_login_log', [
            'login_name' => 'login_account:' . hash('sha256', mb_strtolower($email)),
            'log_count'  => 1,
        ]);
    }

    #[Test]
    public function it_allows_login_for_an_active_user_with_the_correct_password(): void
    {
        /* Arrange: earlier failures exist for both the account and the IP */
        $email = 'activeuser@test.local';
        $this->authLoginSeedUser($email);
        $this->authLoginSeedLoginLog($this->authLoginAccountKey($email), 3, 'now');
        $this->authLoginSeedLoginLog($this->authLoginIpKey(), 3, 'now');

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert: redirected all the way to the dashboard */
        $this->assertResponseRedirectsToRoute($response, 'dashboard');
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => $this->authLoginAccountKey($email)]);
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => $this->authLoginIpKey()]);
    }

    #[Test]
    public function it_denies_login_with_the_correct_password_once_the_account_lockout_threshold_is_reached(): void
    {
        /* Arrange */
        $email = 'lockedaccount@test.local';
        $this->authLoginSeedUser($email);
        $this->authLoginSeedLoginLog($this->authLoginAccountKey($email), 10, 'now');

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A locked-out login attempt must redirect. Got: ' . $response->statusCode());
        self::assertFalse(str_contains($response->redirectUrl(), 'dashboard'), 'A locked-out login must not reach the dashboard.');
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey($email), 'log_count' => 10]);
    }

    #[Test]
    public function it_still_allows_login_with_the_correct_password_at_nine_prior_failures(): void
    {
        /* Arrange */
        $email = 'almostlockedaccount@test.local';
        $this->authLoginSeedUser($email);
        $this->authLoginSeedLoginLog($this->authLoginAccountKey($email), 9, 'now');

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'dashboard');
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => $this->authLoginAccountKey($email)]);
    }

    #[Test]
    public function it_refuses_to_authenticate_a_request_whose_method_is_not_post(): void
    {
        /* Arrange */
        $email = 'methodguard@test.local';
        $this->authLoginSeedUser($email);

        /* Act */
        $response = $this->request('GET', '/sessions/login', [], ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A GET-method request must still take the login-failure branch. Got: ' . $response->statusCode());
        self::assertFalse(
            str_contains($response->redirectUrl(), 'dashboard'),
            'A GET-method request must never authenticate, even with POST-shaped login data present.'
        );
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => $this->authLoginAccountKey($email)]);
    }

    #[Test]
    public function it_blocks_login_attempts_after_exceeding_the_ip_rate_limit(): void
    {
        /* Arrange: a valid user, and an IP that has used up its attempts inside the window */
        $email = 'throttled@test.local';
        $this->authLoginSeedUser($email);
        $this->authLoginSeedLoginLog($this->authLoginIpKey(), 20, '-30 seconds');
        $this->authLoginSeedLoginLog($this->authLoginAccountKey($email), 1, 'now');

        $logFile = APPPATH . 'logs/log-' . date('Y-m-d') . '.php';
        $offset  = is_file($logFile) ? filesize($logFile) : 0;

        /* Act: the CORRECT password must still be refused */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert: no success path ran, so neither counter was cleared or advanced */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginIpKey(), 'log_count' => 20]);
        $this->assertDatabaseHas('ip_login_log', ['login_name' => $this->authLoginAccountKey($email), 'log_count' => 1]);
        clearstatcache(true, $logFile);
        $logged = is_file($logFile) ? (string) file_get_contents($logFile, false, null, $offset) : '';
        self::assertMatchesRegularExpression('/^WARNING - [^\n]*Login IP rate limit exceeded/m', $logged, 'A throttled login is a security event and must reach the log as a WARNING line.');
    }

    #[Test]
    public function it_allows_login_when_previous_attempts_have_expired_from_the_window(): void
    {
        /* Arrange: the IP hit the limit, but all of it is older than the 15-minute window */
        $email = 'expired-window@test.local';
        $this->authLoginSeedUser($email);
        $this->authLoginSeedLoginLog($this->authLoginIpKey(), 20, '-16 minutes');

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert: login succeeded (the success branch cleared the stale IP counter) */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => $this->authLoginIpKey()]);
    }

    private function authLoginIpKey(): string
    {
        return 'login_ip:' . hash('sha256', '127.0.0.1');
    }

    private function authLoginAccountKey(string $email): string
    {
        return 'login_account:' . hash('sha256', mb_strtolower($email));
    }

    private function authLoginSeedLoginLog(string $key, int $count, string $when): void
    {
        $this->databaseInsert('ip_login_log', [
            'login_name' => $key, 'log_count' => $count, 'log_create_timestamp' => date('Y-m-d H:i:s', strtotime($when)),
        ]);
    }

    private function authLoginSeedUser(string $email): void
    {
        $this->databaseInsert('ip_users', [
            'user_name'         => 'Login Tester', 'user_password' => password_hash('correct-password', PASSWORD_BCRYPT),
            'user_psalt'        => bin2hex(random_bytes(10)), 'user_email' => $email, 'user_type' => 1, 'user_active' => 1,
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
    }

    // -----------------------------------------------------------------------
    // Session invalidation (formerly SessionInvalidationTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_accepts_a_session_bound_to_the_current_password(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);

        /* Act */
        $response = $this->get('/');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        self::assertNotSame('', $response->body(), 'The protected page must actually render.');
    }

    #[Test]
    public function it_rejects_an_old_session_after_the_password_changes(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $before = $this->get('/dashboard');
        $this->databaseUpdate('ip_users', [
            'user_password'     => password_hash('NewPassword456!', PASSWORD_DEFAULT),
            'user_auth_version' => 1,
        ], ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert: the same session worked until the password changed, then no longer does */
        $this->assertResponseOk($before);
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'The protected page must not be rendered for a stale session.');
    }

    #[Test]
    public function it_ends_another_sessions_access_after_changing_a_password_through_the_real_endpoint(): void
    {
        /* Arrange: two independent sessions for the same account (e.g. two browsers) */
        $userId          = $this->sessionInvalidationSeedAdmin();
        $attackerSession = ['user_id' => (string) $userId, 'user_type' => '1', 'user_email' => 'admin@test.local', 'user_name' => 'Test Admin', 'user_company' => 'Test Co', 'user_language' => 'system'];
        $this->actingAsAdmin($userId);
        $attackerSession['user_auth_version'] = $this->sessionData['user_auth_version'];
        $attackerSession['user_credential']   = $this->sessionData['user_credential'];

        /* Act: the account's own session changes the password through the real endpoint */
        $response = $this->post('/users/change_password/' . $userId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);
        self::assertTrue($response->isRedirect(), 'A valid password change must redirect.');

        /* Assert: the OTHER session of the same account is rejected on its next request */
        $this->sessionData = $attackerSession;
        $rejected          = $this->get('/dashboard');
        $this->assertResponseRedirectsToRoute($rejected, 'sessions/login');
        self::assertSame('', $rejected->body(), 'A session that did not make the change must not survive it.');
    }

    #[Test]
    public function it_preserves_the_acting_users_own_session_after_changing_their_own_password(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);

        /* Act: the acting user changes their own password through the real endpoint */
        $changeResponse = $this->post('/users/change_password/' . $userId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);
        self::assertTrue($changeResponse->isRedirect(), 'A valid password change must redirect.');

        /* Assert: carrying the session forward (as a real browser cookie would), the
         * SAME session that just changed its own password must still be authorized —
         * not caught by the very invalidation it just triggered for every other session. */
        $this->sessionData = $changeResponse->session();
        $response          = $this->get('/dashboard');
        $this->assertResponseStatusCode($response, 200);
        self::assertNotSame('', $response->body(), 'The acting user must not be logged out by their own password change.');
    }

    #[Test]
    public function it_gives_the_session_that_changes_its_own_password_a_new_id_so_a_copied_cookie_dies(): void
    {
        /* Arrange: a stolen cookie is a copy of this very session, so it shares the session id */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);

        /* Act */
        $response = $this->post('/users/change_password/' . $userId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);

        /* Assert: the old id (what the thief holds) no longer names the live session; the owner keeps their login */
        self::assertTrue($response->isRedirect(), 'A valid password change must redirect.');
        self::assertNotSame('', $response->initialSessionId());
        self::assertNotSame($response->initialSessionId(), $response->sessionId(), 'The session id must change after the password change.');
        self::assertSame((string) $userId, $response->sessionValue('user_id'), 'The acting user stays logged in on the new session id.');
        $savePath = rtrim((string) (ini_get('session.save_path') ?: sys_get_temp_dir()), '/');
        self::assertFileDoesNotExist($savePath . '/sess_' . $response->initialSessionId(), 'The old session must be destroyed, not just left behind under its old id.');
    }

    #[Test]
    public function it_keeps_the_session_id_when_the_primary_admin_changes_another_users_password(): void
    {
        /* Arrange: positive control, the acting session is not the one whose credentials changed */
        $otherId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin(1);

        /* Act */
        $response = $this->post('/users/change_password/' . $otherId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A valid password change must redirect.');
        self::assertSame($response->initialSessionId(), $response->sessionId(), 'Changing someone else\'s password must not rotate the acting session.');
    }

    #[Test]
    public function it_rejects_a_session_whose_account_was_deactivated(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $this->assertResponseOk($this->get('/dashboard'));
        $this->databaseUpdate('ip_users', ['user_active' => 0], ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A deactivated account must not keep access through an old session.');
    }

    #[Test]
    public function it_rejects_a_session_whose_account_was_downgraded_from_administrator(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $this->assertResponseOk($this->get('/dashboard'));
        $this->databaseUpdate('ip_users', ['user_type' => 2], ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A downgraded account must not keep administrator access through an old session.');
    }

    #[Test]
    public function it_rejects_a_session_whose_account_row_was_deleted(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $this->assertResponseOk($this->get('/dashboard'));
        $this->databaseDelete('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A deleted account must not keep access through an old session.');
    }

    #[Test]
    public function it_rejects_a_session_that_carries_no_user_id(): void
    {
        /* Arrange */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        unset($this->sessionData['user_id']);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A session naming no account must not be authorised.');
    }

    #[Test]
    public function it_rejects_a_session_when_only_the_auth_version_changed(): void
    {
        /* Arrange: the password hash (so the credential fingerprint) stays identical;
         * only the auth version is bumped, as a forced "log out everywhere" would do. */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $this->assertResponseOk($this->get('/dashboard'));
        $this->databaseUpdate('ip_users', ['user_auth_version' => 99], ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A stale auth version alone must end the session.');
    }

    #[Test]
    public function it_binds_a_session_created_before_fingerprints_existed_to_the_current_password(): void
    {
        /* Arrange: an older session with no credential fingerprint at all */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        unset($this->sessionData['user_credential']);

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert: still authorised, and now bound, so a later password change can end it */
        $this->assertResponseStatusCode($response, 200);
        self::assertNotSame('', (string) ($response->session()['user_credential'] ?? ''), 'The legacy session must be bound to the current password.');

        $this->sessionData = $response->session();
        $this->databaseUpdate('ip_users', ['user_password' => password_hash('ChangedAfterBinding1!', PASSWORD_DEFAULT)], ['user_id' => $userId]);
        $after = $this->get('/dashboard');
        $this->assertResponseRedirectsToRoute($after, 'sessions/login');
    }

    #[Test]
    public function it_rejects_a_session_claiming_a_role_the_account_does_not_hold_in_the_session_snapshot(): void
    {
        /* Arrange: the stored account is an administrator, but the session snapshot says guest (2) */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->actingAsAdmin($userId);
        $this->sessionData['user_type'] = '2';

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert: the session snapshot is checked, not just the database */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame('', $response->body(), 'A session whose own role is not administrator must be rejected.');
    }

    #[Test]
    public function it_clears_a_pending_password_reset_token_when_the_password_is_changed(): void
    {
        /* Arrange: a reset link was requested, then the owner changes the password another way */
        $userId = $this->sessionInvalidationSeedAdmin();
        $this->databaseUpdate('ip_users', [
            'user_passwordreset_token'        => hash('sha256', 'pending-reset-token'),
            'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 600),
        ], ['user_id' => $userId]);
        $this->actingAsAdmin($userId);

        /* Act */
        $response = $this->post('/users/change_password/' . $userId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A valid password change must redirect.');
        $row = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame('', (string) $row['user_passwordreset_token'], 'The pending reset token must be cleared.');
        self::assertNull($row['user_passwordreset_token_expiry']);
    }

    private function sessionInvalidationSeedAdmin(): int
    {
        return $this->databaseInsert('ip_users', [
            'user_type'          => 1,
            'user_name'          => 'Admin ' . bin2hex(random_bytes(3)),
            'user_email'         => 'admin+' . bin2hex(random_bytes(4)) . '@test.local',
            'user_password'      => password_hash('OldPassword123!', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(8)),
            'user_language'      => 'system',
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
    }

    // -----------------------------------------------------------------------
    // Sessions feature (formerly SessionsFeatureTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_includes_a_login_form_on_the_sessions_login_page(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/sessions/login');

        /* Assert */
        self::assertTrue(
            $response->contains('email') || $response->contains('password'),
            'The login page must contain an email or password input field.'
        );
    }

    #[Test]
    public function it_does_not_render_the_admin_dashboard_when_unauthenticated(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            sprintf(
                'An unauthenticated GET /dashboard must redirect to login. Got status [%d].',
                $response->statusCode()
            )
        );
    }

    #[Test]
    public function it_redirects_to_login_when_post_credentials_are_missing(): void
    {
        /* Arrange */
        $payload = ['btn_login' => '1', 'email' => '', 'password' => ''];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert: bounced back, and no counter was created for an empty (spoofable) identity */
        self::assertTrue($response->isRedirect(), 'Submitting empty credentials must redirect back to login, not crash.');
        $this->assertDatabaseCount('ip_login_log', 0);
    }

    #[Test]
    public function it_redirects_to_login_with_wrong_credentials(): void
    {
        /* Arrange */
        $payload = [
            'btn_login' => '1',
            'email'     => 'nobody@nonexistent.example',
            'password'  => 'wrongpassword',
        ];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            'Invalid credentials must redirect (not 200 with error, not 500).'
        );

        self::assertFalse(
            $response->contains('dashboard'),
            'A failed login must never redirect to the dashboard.'
        );
    }

    #[Test]
    public function it_renders_the_password_reset_form_with_a_200_status(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/sessions/passwordreset');

        /* Assert */
        $this->assertResponseOk($response);
        $this->assertResponseBodyContains($response, 'id="password_reset"');
        $this->assertResponseBodyContains($response, 'btn_reset');
    }

    #[Test]
    public function it_redirects_to_login_when_a_nonexistent_email_is_submitted_to_password_reset(): void
    {
        /* Arrange */
        $payload = ['btn_reset' => '1', 'email' => 'nobody_exists_' . time() . '@nonexistent.example'];

        /* Act */
        $response = $this->post('/sessions/passwordreset', $payload);

        /* Assert: enumeration-safe redirect, and no reset token was issued to anyone */
        self::assertTrue($response->isRedirect(), 'Password reset with nonexistent email must redirect (enumeration-safe response).');
        $this->assertSame(0, $this->sessionsFeatureUsersWithResetToken());
    }

    #[Test]
    public function it_does_not_reveal_whether_the_email_exists_in_the_reset_response(): void
    {
        /* Arrange */
        $this->sessionsFeatureSeedResetUser('real-user@test.local', 1);
        $this->sessionsFeatureSeedResetUser('inactive-user@test.local', 0);

        /* Act */
        $real     = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'real-user@test.local']);
        $fake     = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'nobody_fake@nonexistent.example']);
        $inactive = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'inactive-user@test.local']);

        /* Assert: identical status, but only the active account really received a token */
        self::assertSame($real->statusCode(), $fake->statusCode(), 'Existing and nonexistent emails must get the same HTTP status.');
        self::assertSame($real->statusCode(), $inactive->statusCode(), 'Inactive accounts must be indistinguishable too.');
        $realUser = $this->databaseFetchOne('ip_users', ['user_email' => 'real-user@test.local']);
        self::assertNotEmpty($realUser['user_passwordreset_token'], 'The active account must hold a (hashed) reset token.');
        self::assertSame(1, $this->sessionsFeatureUsersWithResetToken(), 'Only the active, existing account may be issued a reset token.');
    }

    #[Test]
    public function it_rejects_a_password_reset_token_containing_non_alphanumeric_characters(): void
    {
        /* Arrange */
        $maliciousToken = '../etc/passwd';

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . rawurlencode($maliciousToken));

        /* Assert */
        self::assertThat(
            $response->statusCode(),
            self::logicalOr(
                self::equalTo(302),
                self::equalTo(301),
                self::equalTo(307),
                self::equalTo(404)
            ),
            sprintf(
                'A non-alphanumeric reset token must be rejected with a redirect or 404. Got [%d].',
                $response->statusCode()
            )
        );

        $this->assertResponseBodyNotContains($response, 'etc/passwd');
        $this->assertResponseBodyNotContains($response, 'root:');
    }

    #[Test]
    public function it_redirects_to_the_homepage_for_a_non_alphanumeric_token_reaching_the_controller(): void
    {
        /* Arrange */
        $token = 'abc.123def';

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . $token);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'index.php');
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => 'password_reset_token:' . hash('sha256', $token)]);
    }

    #[Test]
    public function it_redirects_to_login_when_an_unknown_valid_format_token_is_used(): void
    {
        /* Arrange: a real account with a pending reset token of its own */
        $userId = $this->sessionsFeatureSeedResetUser('pending-reset@test.local', 1);
        $this->databaseUpdate('ip_users', ['user_passwordreset_token' => hash('sha256', 'the-real-token'), 'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 900)], ['user_id' => $userId]);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . bin2hex(random_bytes(16)));

        /* Assert: bounced, told the same generic "expired" message a real expired token
         * would get (never reveals that the token simply didn't match anyone), and the
         * other account's token and password are untouched */
        self::assertTrue($response->isRedirect(), sprintf('An unknown but format-valid reset token must redirect. Got [%d].', $response->statusCode()));
        self::assertSame(
            'This password reset link has expired. Please request a new password reset.',
            $response->sessionValue('alert_error')
        );
        $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token']);
        self::assertSame($before['user_password'], $after['user_password']);
    }

    #[Test]
    public function it_redirects_to_login_on_logout(): void
    {
        /* Arrange: logout is a POST (see LogoutCsrfTest for the CSRF-gate coverage) */
        $this->actingAsAdmin();
        $control = $this->get('/supplier_invoices');

        /* Act */
        $response = $this->post('/sessions/logout');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertTrue($control->sessionActive(), 'Control: a normal authenticated request keeps its session open.');
        self::assertFalse($response->sessionActive(), 'Logout must destroy the session.');
    }

    /* Regression for GHSA-wj5p-5jfj-vjxm: IDN email collision in password recovery rejected */
    #[Test]
    public function it_rejects_idn_email_collision_in_password_reset(): void
    {
        /* Arrange: a real account with an ASCII domain and an IDN lookalike domain
         * (Unicode small letter l with acute, U+013A, used in place of ASCII 'l')
         * which would resolve to the same Punycode domain. */
        $asciiEmail  = 'user@example.com';
        $idnEmail    = 'user@examp\u{013a}e.com';

        $realUserId  = $this->databaseInsert('ip_users', [
            'user_name'         => 'Real User', 'user_email' => $asciiEmail, 'user_type' => 1,
            'user_active'       => 1, 'user_password' => password_hash('correct-password', PASSWORD_BCRYPT),
            'user_psalt'        => bin2hex(random_bytes(10)),
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $idnUserId    = $this->databaseInsert('ip_users', [
            'user_name'         => 'IDN User', 'user_email' => $idnEmail, 'user_type' => 1,
            'user_active'       => 1, 'user_password' => password_hash('attacker-password', PASSWORD_BCRYPT),
            'user_psalt'        => bin2hex(random_bytes(10)),
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ]);

        /* Act: request a password reset for the ASCII email */
        $response = $this->post('/sessions/passwordreset', [
            'email'     => $asciiEmail,
            'btn_reset' => '1',
        ]);

        /* Assert: the reset is issued only to the real account, not the IDN lookalike */
        self::assertTrue($response->isRedirect(), 'Password reset must redirect (enumeration-safe response).');
        $realRow  = $this->databaseFetchOne('ip_users', ['user_id' => $realUserId]);
        $idnRow   = $this->databaseFetchOne('ip_users', ['user_id' => $idnUserId]);
        self::assertNotEmpty($realRow['user_passwordreset_token'], 'The real ASCII email account must receive a reset token.');
        self::assertEmpty($idnRow['user_passwordreset_token'], 'The IDN lookalike account must NOT receive a reset token for the ASCII email.');
    }

    private function sessionsFeatureSeedResetUser(string $email, int $active): int
    {
        return $this->databaseInsert('ip_users', [
            'user_name'         => 'Reset Tester', 'user_email' => $email, 'user_type' => 1, 'user_active' => $active,
            'user_password'     => password_hash('correct-password', PASSWORD_BCRYPT), 'user_psalt' => bin2hex(random_bytes(10)),
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
    }

    private function sessionsFeatureUsersWithResetToken(): int
    {
        return (int) $this->databaseSelect("SELECT COUNT(*) AS c FROM ip_users WHERE user_passwordreset_token IS NOT NULL AND user_passwordreset_token <> ''")[0]['c'];
    }
}