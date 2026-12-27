<?php

namespace Tests\Feature\Quotes;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;
use Tests\Concerns\SeedsQuotes;

/**
 * QuotesController - application/modules/quotes/controllers/Quotes.php.
 *
 * Tests for quote management: view, edit, delete, approval, and revocation.
 *
 * @see application/modules/quotes/controllers/Quotes.php
 */
#[Group('quotes')]
#[Group('security')]
final class QuotesControllerTest extends AbstractTestCase
{
    use SeedsUsers;
    use SeedsQuotes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_quote_index(): void
    {
        /* Act */
        $response = $this->get('/quotes');

        /* Assert */
        $this->assertSame(307, $response->statusCode());
    }

    #[Test]
    public function it_returns_404_for_unknown_quote_view(): void
    {
        /* Act */
        $response = $this->get('/quotes/view/999999999');

        /* Assert: unknown quote returns 404 */
        $this->assertSame(404, $response->statusCode());
    }

    #[Test]
    /* Regression for GHSA-478q-74x6-2vph: reflected XSS via quote id URL segment blocked */
    public function it_refuses_reflected_xss_via_quote_id_url_segment(): void
    {
        /* Arrange: a real quote exists */
        $clientId = $this->seedClient(['client_name' => 'Test Client']);
        $quoteId  = $this->seedQuote(['client_id' => $clientId, 'quote_number' => 'Q-XSS']);

        /* Act: visit the view page with an attacker-controlled suffix in the id segment
         * using only characters permitted by permitted_uri_chars. Before the fix, this
         * suffix was echoed into inline JavaScript unescaped (reflected XSS, CWE-79). */
        $response = $this->get('/quotes/view/' . $quoteId . '-foo(1)');

        /* Assert: the id is cast to int, so the suffix is dropped and the real quote loads;
         * the attacker-controlled text is never reflected into the page body */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyNotContains($response, '-foo(1)');
        $this->assertResponseBodyContains($response, 'Q-XSS');
    }

    #[Test]
    public function it_refuses_quote_status_change_without_authentication(): void
    {
        /* Act: unauthenticated request to change quote status */
        $this->actingAsGuest();
        $response = $this->post('/quotes/status/1/approved', []);

        /* Assert: redirected to login */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }
    #[Test]
    public function it_requires_csrf_token_for_quote_approval(): void
    {
        /* Arrange: guest tries to change quote status without CSRF token */
        $clientId = $this->seedClient(['client_name' => 'Test Client']);
        $quoteId = $this->seedQuote(['client_id' => $clientId, 'quote_number' => 'Q-001', 'quote_status_id' => 1]);
        $this->actingAsGuest();

        /* Act: guest tries to approve quote without CSRF token */
        $response = $this->post('/quotes/ajax/save', [
            'quote_id' => $quoteId,
            'quote_status_id' => 2,
        ]);

        /* Assert: request is refused */
        $this->assertSame(403, $response->statusCode(), 'Quote approval requires CSRF token');
    }

    #[Test]
    /* Regression for GHSA-rjf3-v8q7-8hvg: revoked session cannot approve quotes after password reset */
    public function it_refuses_quote_approval_with_revoked_session_after_password_reset(): void
    {
        /* Arrange: a real quote and a logged-in user */
        $clientId   = $this->seedClient(['client_name' => 'Test Client']);
        $quoteId    = $this->seedQuote(['client_id' => $clientId, 'quote_number' => 'Q-REVOKE', 'quote_status_id' => 1]);
        $userId     = $this->seedUser(['user_type' => 1, 'user_name' => 'Test Admin', 'user_email' => 'admin@test.local', 'user_password' => password_hash('secret', PASSWORD_DEFAULT)]);
        $this->actingAsAdmin($userId);

        /* Capture the session before the password change (simulating another browser tab) */
        $revokedSession = [
            'user_id'       => (string) $userId,
            'user_type'     => '1',
            'user_email'    => 'admin@test.local',
            'user_name'     => 'Test Admin',
            'user_company'  => 'Test Co',
            'user_language' => 'system',
        ];
        $revokedSession['user_auth_version'] = $this->sessionData['user_auth_version'];
        $revokedSession['user_credential']   = $this->sessionData['user_credential'];

        /* Act: change the password through the real endpoint (bumps auth_version) */
        $changeResponse = $this->post('/users/change_password/' . $userId, [
            'user_password'  => 'BrandNewPassword123!',
            'user_passwordv' => 'BrandNewPassword123!',
        ]);
        self::assertTrue($changeResponse->isRedirect(), 'Password change must redirect.');

        /* Act: the revoked session tries to approve the quote */
        $this->sessionData = $revokedSession;
        $response = $this->post('/quotes/ajax/save', [
            'quote_id'         => $quoteId,
            'quote_status_id'  => 2,
            'btn_submit'       => '1',
        ]);

        /* Assert: the revoked session is refused */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 403, 'A revoked session must be refused. Got [' . $response->statusCode() . '].');
        self::assertStringContainsString('Access denied', $response->body(), 'A revoked session must not reach the quote approval endpoint.');
    }

}
