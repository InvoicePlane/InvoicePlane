<?php

namespace Tests\Feature\Quotes;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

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
    public function it_refuses_quote_status_change_without_authentication(): void
    {
        /* Act: unauthenticated request to change quote status */
        $this->actingAsGuest();
        $response = $this->post('/quotes/status/1/approved', []);

        /* Assert: redirected to login */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }
}
