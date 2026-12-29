<?php

namespace Tests\Feature\Settings;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SettingsController - application/modules/settings/controllers/Settings.php.
 *
 * Tests for settings management: general, invoices, quotes, etc.
 *
 * @see application/modules/settings/controllers/Settings.php
 */
#[Group('settings')]
#[Group('security')]
final class SettingsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_general_settings(): void
    {
        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'settings');
    }

    #[Test]
    public function it_updates_general_settings(): void
    {
        /* Act */
        $response = $this->post('/settings', [
            'settings' => ['cron_key' => 'updated-cron-key-123'],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertResponseStatusCode($response, 303);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'updated-cron-key-123']);
    }

    #[Test]
    #[Group('security')]
    public function it_validates_date_format_against_allowlist(): void
    {
        /* Act: post an invalid date_format (JavaScript attribute breakout) */
        $response = $this->post('/settings', [
            'settings' => [
                'date_format' => '\o\n\f\o\c\u\s=\a\l\e\r\t(1) \a\u\t\o\f\o\c\u\s \x=',
                'btn_submit' => '1',
            ],
        ]);

        /* Assert: invalid date_format is rejected (303 redirect) */
        $this->assertResponseStatusCode($response, 303, 'Invalid date_format must redirect back to settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'date_format', 'setting_value' => '\o\n\f\o\c\u\s=\a\l\e\r\t(1) \a\u\t\o\f\o\c\u\s \x=']);
    }

    #[Test]
    #[Group('security')]
    public function it_allows_valid_date_format(): void
    {
        /* Act: post a valid date format */
        $response = $this->post('/settings', [
            'settings' => [
                'date_format' => 'd/m/Y',
                'btn_submit' => '1',
            ],
        ]);

        /* Assert: valid date_format is accepted */
        $this->assertResponseStatusCode($response, 303, 'Valid date_format must redirect back to settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'date_format', 'setting_value' => 'd/m/Y']);
    }

    #[Test]
    #[Group('security')]
    public function it_allows_other_valid_date_formats(): void
    {
        /* Arrange: list of all 12 valid date_format settings */
        $validFormats = [
            'd/m/Y',
            'd-m-Y',
            'd-M-Y',
            'd.m.Y',
            'j.n.Y',
            'd M,Y',
            'm/d/Y',
            'm-d-Y',
            'm.d.Y',
            'Y/m/d',
            'Y-m-d',
            'Y.m.d',
        ];

        foreach ($validFormats as $format) {
            /* Act: post each valid date format */
            $response = $this->post('/settings', [
                'settings' => [
                    'date_format' => $format,
                    'btn_submit' => '1',
                ],
            ]);

            /* Assert: each valid format is accepted */
            $this->assertResponseStatusCode($response, 303, sprintf('Valid date_format %s must be accepted', $format));
            $this->assertDatabaseHas('ip_settings', ['setting_key' => 'date_format', 'setting_value' => $format]);
        }
    }

    #[Test]
    public function it_manages_logos(): void
    {
        /* Act: remove a logo that doesn't exist - should not crash */
        $response = $this->post('/settings/remove_logo/invoice', []);

        /* Assert: graceful handling of missing logo */
        $this->assertResponseRedirectsToRoute($response, 'settings');
    }
}
