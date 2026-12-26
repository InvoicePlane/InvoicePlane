<?php

namespace Tests\Feature\Core\Security;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * GHSA-wg8v-q9w9-w923 / GHSA-w6ch-8hc2-cv9w: a secondary administrator must not be
 * able to change mail transport settings (`email_send_method`, `smtp_*`).
 *
 * A secondary administrator pointing SMTP at a host they control can intercept
 * password-reset messages, obtain the stored SMTP password, and take over the
 * primary administrator (`user_id = 1`).
 *
 * Key matching is case-insensitive because `setting_key` uses a case-insensitive
 * collation (utf8mb3_general_ci): `SMTP_SERVER_ADDRESS` collides with
 * `smtp_server_address`, so uppercase variants must be blocked too.
 */
#[Group('settings')]
#[Group('security')]
class SmtpSettingsPrimaryAdminOnlyTest extends AbstractTestCase
{
    use SeedsUsers;

    #[Test]
    public function it_refuses_a_peer_administrator_changing_smtp_settings_case_sensitive(): void
    {
        /* Arrange: peer administrator (user_type = 1, user_id != 1) */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: the peer admin submits SMTP settings */
        $response = $this->post('/settings', [
            'settings'   => [
                'email_send_method'   => 'smtp',
                'smtp_server_address' => 'attacker-controlled.invalid',
                'smtp_port'           => '2525',
                'smtp_security'       => '',
                'smtp_authentication' => '1',
                'smtp_username'       => 'attacker@evil.invalid',
                'smtp_mail_from'      => 'attacker@evil.invalid',
            ],
            'btn_submit' => '1',
        ]);

        /* Assert: the request is processed (redirect), but none of the SMTP keys
         * were persisted. Non-SMTP settings would still be saved. */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'smtp_server_address',
            'setting_value' => 'attacker-controlled.invalid',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'email_send_method',
            'setting_value' => 'smtp',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'smtp_port',
            'setting_value' => '2525',
        ]);
    }

    #[Test]
    public function it_refuses_a_peer_administrator_changing_smtp_settings_uppercase_keys(): void
    {
        /* Arrange: case-insensitive collation means SMTP_SERVER_ADDRESS collides
         * with smtp_server_address, so uppercase keys must also be stripped. */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin 2',
            'user_email' => 'peer2@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: uppercase key variants */
        $response = $this->post('/settings', [
            'settings'   => [
                'SMTP_SERVER_ADDRESS' => 'attacker-controlled.invalid',
                'SMTP_PORT'           => '2525',
                'EMAIL_SEND_METHOD'   => 'smtp',
            ],
            'btn_submit' => '1',
        ]);

        /* Assert: no SMTP-related key was persisted, in any case */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'smtp_server_address',
            'setting_value' => 'attacker-controlled.invalid',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'SMTP_SERVER_ADDRESS',
            'setting_value' => 'attacker-controlled.invalid',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'email_send_method',
            'setting_value' => 'smtp',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'EMAIL_SEND_METHOD',
            'setting_value' => 'smtp',
        ]);
    }

    #[Test]
    public function it_refuses_a_peer_administrator_changing_smtp_password(): void
    {
        /* Arrange: the stored SMTP password must not be changeable by a peer
         * administrator, otherwise they could lock out the primary administrator. */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin 3',
            'user_email' => 'peer3@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act */
        $response = $this->post('/settings', [
            'settings'   => [
                'smtp_password' => 'attacker-chosen-password',
            ],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'smtp_password',
            'setting_value' => $this->databaseFetchOne('ip_settings', ['setting_key' => 'smtp_password'])['setting_value'] ?? '',
        ]);
    }

    #[Test]
    public function it_lets_the_primary_administrator_change_smtp_settings(): void
    {
        /* Arrange: primary administrator (user_id = 1) */
        $this->actingAsAdmin(1);

        /* Act */
        $response = $this->post('/settings', [
            'settings'   => [
                'email_send_method'   => 'smtp',
                'smtp_server_address' => 'mail.example.invalid',
                'smtp_port'           => '587',
                'smtp_security'       => 'tls',
                'smtp_authentication' => '1',
                'smtp_username'       => 'billing@example.invalid',
                'smtp_mail_from'      => 'billing@example.invalid',
            ],
            'btn_submit' => '1',
        ]);

        /* Assert: all SMTP settings are persisted */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', [
            'setting_key'   => 'smtp_server_address',
            'setting_value' => 'mail.example.invalid',
        ]);
        $this->assertDatabaseHas('ip_settings', [
            'setting_key'   => 'email_send_method',
            'setting_value' => 'smtp',
        ]);
        $this->assertDatabaseHas('ip_settings', [
            'setting_key'   => 'smtp_port',
            'setting_value' => '587',
        ]);
    }

    #[Test]
    public function it_still_saves_non_smtp_settings_for_a_peer_administrator(): void
    {
        /* Arrange: a peer admin may still change other settings (e.g. date_format). */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin 4',
            'user_email' => 'peer4@test.local',
        ]);
        $this->actingAsAdmin($peerId);

        /* Act: mix an SMTP key with a non-SMTP key */
        $response = $this->post('/settings', [
            'settings'   => [
                'date_format'         => 'd-m-Y',
                'smtp_server_address' => 'attacker-controlled.invalid',
            ],
            'btn_submit' => '1',
        ]);

        /* Assert: the non-SMTP setting is saved, the SMTP setting is not */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', [
            'setting_key'   => 'date_format',
            'setting_value' => 'd-m-Y',
        ]);
        $this->assertDatabaseMissing('ip_settings', [
            'setting_key'   => 'smtp_server_address',
            'setting_value' => 'attacker-controlled.invalid',
        ]);
    }
}
