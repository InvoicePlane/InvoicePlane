<?php

namespace Tests\Feature\Core;

use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

class SettingsAjaxAndVersionsTest extends AbstractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
    }

    #[Test]
    public function it_generates_a_16_character_hex_cron_key(): void
    {
        /* Arrange */
        /* Act */
        $response = $this->ajax('GET', '/settings/ajax/get_cron_key', []);

        /* Assert */
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', trim($response->body()));
    }

    #[Test]
    public function it_generates_a_different_cron_key_on_each_call(): void
    {
        /* Arrange */
        /* Act */
        $first  = trim($this->ajax('GET', '/settings/ajax/get_cron_key', [])->body());
        $second = trim($this->ajax('GET', '/settings/ajax/get_cron_key', [])->body());

        /* Assert: each call yields a fresh, well-formed key, not a constant or an error string */
        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $second);
    }

    #[Test]
    public function it_requires_an_ajax_request_for_get_cron_key(): void
    {
        /* Arrange */
        /* Act */
        $response = $this->get('/settings/ajax/get_cron_key');

        /* Assert: non-AJAX requests to an ajax controller are refused with 403 */
        self::assertResponseStatusCode($response, 403);
        $this->assertResponseBodyContains($response, 'Access denied');
    }

    #[Test]
    public function it_lists_applied_versions(): void
    {
        /* Arrange */
        $this->databaseInsert('ip_versions', ['version_date_applied' => 1700000000, 'version_file' => '998_probe_versions_listing.sql', 'version_sql_errors' => 0]);

        /* Act */
        $response = $this->get('/settings/versions');

        /* Assert */
        $this->assertResponseOk($response);
        $this->assertResponseBodyContains($response, '998_probe_versions_listing.sql');
    }

    #[Test]
    public function it_denies_versions_access_to_a_guest(): void
    {
        /* Arrange */
        $this->databaseInsert('ip_versions', ['version_date_applied' => 1700000000, 'version_file' => '998_probe_versions_listing.sql', 'version_sql_errors' => 0]);
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/settings/versions');

        /* Assert */
        self::assertTrue($response->isRedirect());
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        $this->assertResponseBodyNotContains($response, '998_probe_versions_listing.sql');
    }
}
