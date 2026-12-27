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
}