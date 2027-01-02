<?php

namespace Tests\Feature\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Settings;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;
use Tests\Concerns\SeedsUsers;

/**
 * Settings controller — application/modules/settings/controllers/Settings.php.
 *
 * Settings is a single large form plus a logo-removal action. Absorbs
 * Issue1551SettingsRemoveLogoTest and Settings/SettingsRemoveLogoRegressionTest.
 */
#[Group('settings')]
#[Group('security')]
#[CoversClass(Settings::class)]
class SettingsControllerTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
        $this->withEnvironment([
            'SETUP_COMPLETED' => 'true',
        ]);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function unsafeLogoNames(): array
    {
        return [
            'invoice traversal' => ['invoice_logo', '../../ipconfig.php'],
            'login traversal'   => ['login_logo', '../bootstrap/kernel.php'],
            'absolute path'     => ['invoice_logo', '/etc/passwd'],
            'windows traversal' => ['login_logo', '..\\..\\ipconfig.php'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidAdminSettingValues(): array
    {
        return [
            'decimal_point xss'          => ['decimal_point', '<script>'],
            'decimal_point multi-char'   => ['decimal_point', '..'],
            'decimal_point empty'        => ['decimal_point', ''],
            'thousands_separator xss'    => ['thousands_separator', '<img src=x onerror=alert(1)>'],
            'thousands_separator event'  => ['thousands_separator', 'onclick=1'],
            'currency_symbol xss'        => ['currency_symbol', '<script>alert(1)</script>'],
            'currency_symbol too long'   => ['currency_symbol', 'ABCDE'],
            'date_format xss'            => ['date_format', "d/m/Y'];alert(1);//"],
            'date_format unknown'        => ['date_format', 'not-a-real-format'],
            'number_format unknown'      => ['number_format', 'not_a_real_format'],
            'system_theme xss'           => ['system_theme', 'x" onerror="alert(1)" x="'],
            'system_theme unknown'       => ['system_theme', 'not_a_real_theme'],
            'system_theme traversal'     => ['system_theme', '../../../etc/passwd'],
            'pdf_watermark not boolean'  => ['pdf_watermark', 'true'],
            'pdf_watermark xss'          => ['pdf_watermark', '<script>alert(1)</script>'],
            'default_language traversal' => ['default_language', '../../../etc/passwd'],
            'default_country xss'        => ['default_country', '<script>alert(1)</script>'],
            'default_country unknown'    => ['default_country', 'zz'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function validAdminSettingValues(): array
    {
        return [
            'currency_symbol'       => ['currency_symbol', '€'],
            'date_format'           => ['date_format', 'd-m-Y'],
            'number_format'         => ['number_format', 'number_format_european'],
            'system_theme'          => ['system_theme', 'invoiceplane_blue'],
            'pdf_watermark on'      => ['pdf_watermark', '1'],
            'pdf_watermark off'     => ['pdf_watermark', '0'],
            'default_language'      => ['default_language', 'english'],
            'default_country empty' => ['default_country', ''],
        ];
    }

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    #[Test]
    public function it_renders_the_settings_page_with_a_stored_value(): void
    {
        /* Arrange */
        $this->setSetting('cron_key', 'visible-cron-key-42');

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyContains($response, 'visible-cron-key-42');
        $this->assertResponseBodyNotContains($response, 'A PHP Error was encountered');
    }

    #[Test]
    public function it_lists_the_real_shipped_themes_in_the_theme_dropdown(): void
    {
        /*
         * Regression for THEME_FOLDER pointing at a missing directory (bootstrap/kernel.php):
         * Mdl_Settings::get_themes() calls directory_map(THEME_FOLDER, 1), which returns false for
         * a missing directory, so the <select> silently had zero <option> elements and every
         * system_theme value -- including the one already stored -- would have failed the
         * allowlist in Settings::index(). The theme descriptors are tracked sources under
         * resources/assets/ (invoiceplane/, invoiceplane_blue/, core/); the built files in
         * public/assets/ are generated and absent on a fresh checkout, so the list must not
         * depend on them.
         */

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyContains($response, 'settings[system_theme]');
        $this->assertResponseBodyContains($response, 'value="invoiceplane_blue"');
    }

    // -------------------------------------------------------------------------
    // Save
    // -------------------------------------------------------------------------

    #[Test]
    public function it_persists_a_changed_setting(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/settings', [
            'settings'   => ['cron_key' => 'abc123def456'],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'abc123def456']);
    }

    #[Test]
    public function it_saves_settings_without_reading_logo_uploads_that_were_not_sent(): void
    {
        /* Arrange: a settings post without the invoice_logo and login_logo file inputs, as an API client or a test sends it */
        $logFile = APPPATH . 'logs/log-' . date('Y-m-d') . '.php';
        $offset  = is_file($logFile) ? (int) filesize($logFile) : 0;

        /* Act */
        $response = $this->post('/settings', ['settings' => ['cron_key' => 'abc123def456'], 'btn_submit' => '1']);

        /* Assert: saved, and no "Undefined array key" warning for the uploads that do not exist */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        clearstatcache(true, $logFile);
        $logged = is_file($logFile) ? (string) file_get_contents($logFile, false, null, $offset) : '';
        self::assertStringNotContainsString('Undefined array key', $logged);
    }

    // -------------------------------------------------------------------------
    // Logo removal — Settings::remove_logo (absorbed regressions)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_removes_the_invoice_logo(): void
    {
        /* Arrange */
        $this->setSetting('invoice_logo', 'invoice-logo.png');

        /* Act */
        $response = $this->post('/settings/remove_logo/invoice', []);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => '']);
    }

    #[Test]
    public function it_removes_the_login_logo(): void
    {
        /* Arrange */
        $this->setSetting('login_logo', 'login-logo.png');

        /* Act */
        $response = $this->post('/settings/remove_logo/login', []);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'login_logo', 'setting_value' => '']);
    }

    #[Test]
    public function it_ignores_an_unknown_logo_type(): void
    {
        /* Arrange */
        $this->setSetting('invoice_logo', 'keep-me.png');

        /* Act */
        $response = $this->post('/settings/remove_logo/not_a_real_type', []);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'An unknown logo type redirects without touching any setting.');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'keep-me.png']);
    }

    #[Test]
    public function it_does_not_remove_a_logo_when_the_csrf_token_is_missing(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $this->setSetting('invoice_logo', 'guarded.png');

        /* Act */
        $response = $this->postWithoutCsrfToken('/settings/remove_logo/invoice');

        /* Assert */
        self::assertFalse($response->isRedirect(), 'A token-less request must not reach the controller.');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'guarded.png']);
    }

    // -------------------------------------------------------------------------
    // Setup / custom-template warnings (retained from the old SettingsControllerTest)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_warns_admins_when_setup_security_flags_are_not_enabled(): void
    {
        /* Arrange */
        $this->withEnvironment([
            'SETUP_COMPLETED' => 'true',
            'DISABLE_SETUP'   => 'false',
        ]);

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyContains($response, 'Security Warning');
        $this->assertResponseBodyContains($response, 'DISABLE_SETUP is set to false');
    }

    #[Test]
    public function it_warns_when_a_saved_custom_invoice_template_is_missing_from_ipconfig(): void
    {
        /* Arrange */
        $this->setSetting('pdf_invoice_template', 'Legacy Custom Invoice');

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyContains($response, 'Custom template configuration required');
        $this->assertResponseBodyContains($response, 'Legacy Custom Invoice');
    }

    #[Test]
    public function it_does_not_warn_when_a_saved_custom_invoice_template_is_allowlisted_in_ipconfig(): void
    {
        /* Arrange */
        $this->setSetting('pdf_invoice_template', 'Legacy Custom Invoice');
        $this->withEnvironment(['CUSTOM_INVOICE_TEMPLATES_PDF' => 'Legacy Custom Invoice']);

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyNotContains($response, 'Custom template configuration required');
        $this->assertResponseBodyContains($response, 'Legacy Custom Invoice');
    }

    // -------------------------------------------------------------------------
    // Guest access — always last
    // -------------------------------------------------------------------------

    #[Test]
    public function it_redirects_a_guest_away_from_settings(): void
    {
        /* Arrange */
        $this->setSetting('cron_key', 'guest-must-not-see-this');
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Unauthenticated request must redirect to login.');
        $this->assertResponseBodyNotContains($response, 'guest-must-not-see-this');
    }

    // -------------------------------------------------------------------------
    // Save — field handling rules
    // -------------------------------------------------------------------------

    #[Test]
    /* Regression for GHSA-f5p4-g442-828c: SMTP password encrypted, never plain text */
    public function it_stores_password_settings_encrypted_never_in_plain_text(): void
    {
        /* Act */
        $this->post('/settings', [
            'settings'   => ['smtp_password' => 'S3cret-Pa55', 'smtp_password_field_is_password' => '1'],
            'btn_submit' => '1',
        ]);

        /* Assert: stored, but not as the plain text, and the meta flag is not persisted as a setting */
        $stored = $this->databaseFetchOne('ip_settings', ['setting_key' => 'smtp_password']);
        self::assertNotNull($stored);
        self::assertNotSame('S3cret-Pa55', $stored['setting_value']);
        self::assertStringNotContainsString('S3cret-Pa55', $stored['setting_value']);
        self::assertGreaterThan(20, strlen($stored['setting_value']), 'An encrypted value is longer than the secret.');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'smtp_password_field_is_password']);
    }

    #[Test]
    public function it_keeps_the_stored_password_when_the_password_field_is_left_blank(): void
    {
        /* Arrange */
        $this->setSetting('smtp_password', 'previously-encrypted-blob');

        /* Act: the form re-posts the password input empty unless the admin retypes it */
        $this->post('/settings', [
            'settings'   => ['smtp_password' => '', 'smtp_password_field_is_password' => '1', 'cron_key' => 'touched-' . 'cron'],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'smtp_password', 'setting_value' => 'previously-encrypted-blob']);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'touched-cron']);
    }

    #[Test]
    public function it_normalizes_amount_fields_using_the_configured_number_format(): void
    {
        /* Arrange: European format */
        $this->setSetting('decimal_point', ',');
        $this->setSetting('thousands_separator', '.');

        /* Act */
        $this->post('/settings', [
            'settings'   => ['default_amount_probe' => '1.234,56', 'default_amount_probe_field_is_amount' => '1'],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $stored = $this->databaseFetchOne('ip_settings', ['setting_key' => 'default_amount_probe']);
        self::assertEquals(1234.56, (float) $stored['setting_value']);
    }

    #[Test]
    public function it_derives_the_separators_from_the_selected_number_format(): void
    {
        /* Act */
        $this->post('/settings', ['settings' => ['number_format' => 'number_format_european'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'decimal_point', 'setting_value' => ',']);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'thousands_separator', 'setting_value' => '.']);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeLogoNames')]
    public function it_refuses_an_unsafe_logo_filename_and_saves_none_of_the_batch(string $key, string $value): void
    {
        /* Arrange */
        $this->setSetting('cron_key', 'original-cron-key');

        /* Act */
        $response = $this->post('/settings', ['settings' => [$key => $value, 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert: rejected before the batch write, so even the harmless sibling field is not persisted */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_persists_a_valid_first_day_of_week(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/settings', ['settings' => ['first_day_of_week' => '1'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'first_day_of_week', 'setting_value' => '1']);
    }

    #[Test]
    public function it_refuses_a_first_day_of_week_xss_payload_and_saves_none_of_the_batch(): void
    {
        /*
         * Regression for GHSA-x3r7-qm3m-hc48: first_day_of_week was echoed unescaped into a
         * JavaScript string literal in head.php. A value that breaks out of the literal must
         * be rejected server-side, not merely relied on to be escaped at render time.
         */

        /* Arrange */
        $this->setSetting('cron_key', 'original-cron-key');
        $payload = "1' + window['ale'+'rt']('XSS') + '";

        /* Act */
        $response = $this->post('/settings', ['settings' => ['first_day_of_week' => $payload, 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert: rejected before the batch write, so even the harmless sibling field is not persisted */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'first_day_of_week', 'setting_value' => $payload]);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_refuses_an_out_of_range_first_day_of_week(): void
    {
        /* Arrange */
        $this->setSetting('cron_key', 'original-cron-key');

        /* Act */
        $response = $this->post('/settings', ['settings' => ['first_day_of_week' => '7', 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'first_day_of_week', 'setting_value' => '7']);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_refuses_a_case_variant_key_bypassing_first_day_of_week_validation(): void
    {
        /*
         * Whack-a-mole sweep of the case-insensitive setting_key collation
         * (utf8mb3_general_ci): the === key comparisons below the save loop are case sensitive,
         * so settings[FIRST_DAY_OF_WEEK] skipped the allowlist. As warned in the
         * GHSA-wg8v-q9w9-w923 report, the double-write then lands the unvalidated value on the
         * canonical row. The payload must be refused, not merely escaped at render time.
         */

        /* Arrange */
        $this->setSetting('cron_key', 'original-cron-key');
        $this->setSetting('first_day_of_week', '0');
        $payload = "1' + window['ale'+'rt']('XSS') + '";

        /* Act */
        $response = $this->post('/settings', ['settings' => ['FIRST_DAY_OF_WEEK' => $payload, 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert: refused before any write, in either casing */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'first_day_of_week', 'setting_value' => $payload]);
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'FIRST_DAY_OF_WEEK', 'setting_value' => $payload]);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_refuses_a_case_variant_logo_key_bypassing_filename_validation(): void
    {
        /* Arrange: the canonical row exists, as it does on any install with a logo configured */
        $this->setSetting('cron_key', 'original-cron-key');
        $this->setSetting('invoice_logo', 'legit-logo.png');

        /* Act: INVOICE_LOGO skips the === 'invoice_logo' validate_safe_filename() check */
        $response = $this->post('/settings', ['settings' => ['INVOICE_LOGO' => '../../evil.png', 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'INVOICE_LOGO', 'setting_value' => '../../evil.png']);
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => '../../evil.png']);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_normalizes_a_valid_case_variant_key_to_the_stored_form(): void
    {
        /*
         * Positive control: a case-variant key carrying a VALID value is normalized to the
         * canonical stored form, so the setting still saves (under the lowercase key) and no
         * duplicate case-variant row is created.
         */

        /* Arrange */
        $this->setSetting('first_day_of_week', '0');

        /* Act */
        $response = $this->post('/settings', ['settings' => ['FIRST_DAY_OF_WEEK' => '1'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'first_day_of_week', 'setting_value' => '1']);

        // Case-sensitive: the collation makes setting_key = 'FIRST_DAY_OF_WEEK' match the
        // lowercase row too, so check the exact stored form with BINARY.
        $variant_rows = $this->databaseSelect('SELECT COUNT(*) AS c FROM ip_settings WHERE setting_key = BINARY ?', ['FIRST_DAY_OF_WEEK']);
        self::assertSame(0, (int) $variant_rows[0]['c'], 'A case-variant key must be normalized, not stored as a duplicate row.');
    }

    #[Test]
    #[DataProvider('invalidAdminSettingValues')]
    public function it_refuses_an_invalid_admin_setting_and_saves_none_of_the_batch(string $key, string $value): void
    {
        /*
         * Regression for upstream #1725 (Phases 1-4): every one of these settings is already
         * HTML-escaped at its output sinks, but the POST handler itself accepted any key/value
         * pair in the submitted settings array with no server-side allowlist. This is a second,
         * defense-in-depth layer: a crafted request bypassing the settings form's <select>/
         * single-character inputs entirely must still be rejected before anything is persisted.
         */

        /* Arrange */
        $this->setSetting('cron_key', 'original-cron-key');
        $this->setSetting('decimal_point', '.');
        $this->setSetting('thousands_separator', ',');

        /* Act */
        $response = $this->post('/settings', ['settings' => [$key => $value, 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert: rejected before the batch write, so even the harmless sibling field is not persisted */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_refuses_a_decimal_point_identical_to_the_thousands_separator(): void
    {
        /* Arrange: the two separators must remain distinguishable in a formatted amount */
        $this->setSetting('cron_key', 'original-cron-key');
        $this->setSetting('thousands_separator', '.');

        /* Act */
        $response = $this->post('/settings', ['settings' => ['decimal_point' => '.', 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    public function it_persists_a_system_theme_whose_directory_name_is_purely_numeric(): void
    {
        /*
         * array_keys() on an array with a purely-numeric string key ('42') returns the
         * PHP-cast int (42), not the original string, because PHP always normalizes a
         * numeric-string array key to int. in_array($value, array_keys($themes), true) then
         * compares the submitted string '42' against the int 42 with strict ===, which is
         * never true -- so a real, legitimately-shipped theme named e.g. "42" or "2025" could
         * never be selected. Reproduced with a real theme directory (mirroring how
         * Mdl_Settings::get_themes() discovers themes by directory scan), not a mock.
         */

        /* Arrange */
        $themeDir = THEME_FOLDER . '42';
        mkdir($themeDir);
        file_put_contents($themeDir . '/42.theme', "TITLE='Numeric Theme'\n");

        try {
            /* Act */
            $response = $this->post('/settings', ['settings' => ['system_theme' => '42'], 'btn_submit' => '1']);

            /* Assert */
            $this->assertResponseRedirectsToRoute($response, 'settings');
            $this->assertDatabaseHas('ip_settings', ['setting_key' => 'system_theme', 'setting_value' => '42']);
        } finally {
            @unlink($themeDir . '/42.theme');
            @rmdir($themeDir);
        }
    }

    #[Test]
    public function it_refuses_an_array_submitted_as_system_theme_without_a_fatal_error(): void
    {
        /* Arrange: a crafted request bypassing the <select> entirely, e.g. settings[system_theme][]=x */
        $this->setSetting('cron_key', 'original-cron-key');

        /* Act */
        $response = $this->post('/settings', ['settings' => ['system_theme' => ['x'], 'cron_key' => 'must-not-be-saved'], 'btn_submit' => '1']);

        /* Assert: rejected cleanly (redirect + flash), not a 500 from an uncaught TypeError */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'original-cron-key']);
    }

    #[Test]
    #[DataProvider('validAdminSettingValues')]
    public function it_persists_a_valid_admin_setting(string $key, string $value): void
    {
        /* Arrange: $key/$value come from the data provider, each one a value the settings
         * form itself would submit. */

        /* Act */
        $response = $this->post('/settings', ['settings' => [$key => $value], 'btn_submit' => '1']);

        /* Assert: the new validation does not reject values the form itself would submit */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
    }

    #[Test]
    public function it_persists_a_valid_single_character_decimal_point(): void
    {
        /* Arrange */
        $this->setSetting('thousands_separator', ',');

        /* Act */
        $response = $this->post('/settings', ['settings' => ['decimal_point' => '.'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'decimal_point', 'setting_value' => '.']);
    }

    #[Test]
    public function it_renders_the_week_start_setting_escaped_for_the_javascript_context(): void
    {
        /* Arrange: a value that cannot currently be stored (validation blocks it going forward),
         * but proves the view-layer encoding independently of the controller guard — defense in
         * depth, per the fix's own two-layer design. */
        $this->setSetting('first_day_of_week', "1' + alert(1) + '");

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseBodyNotContains($response, "weekStart: '1' + alert(1) + ''");
    }

    #[Test]
    public function it_blocks_svg_logo_uploads_and_records_the_attempt_in_the_log(): void
    {
        /* Arrange: SVG can carry script, so it is refused before any upload handling. The audit line is also
         * what distinguishes this guard from a generic upload failure (both redirect and save nothing). */
        $this->withFiles([
            'invoice_logo' => ['name' => 'logo.SVG', 'type' => 'image/svg+xml', 'tmp_name' => '/tmp/none', 'error' => 0, 'size' => 120],
            'login_logo'   => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0],
        ]);
        $logFile = APPPATH . 'logs/log-' . date('Y-m-d') . '.php';
        $offset  = is_file($logFile) ? filesize($logFile) : 0;

        /* Act */
        $response = $this->post('/settings', ['settings' => ['cron_key' => 'x'], 'btn_submit' => '1']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'logo.SVG']);
        self::assertFileDoesNotExist(ROOT_PATH . '/uploads/logo.SVG');
        clearstatcache(true, $logFile);
        $logged = is_file($logFile) ? (string) file_get_contents($logFile, false, null, $offset) : '';
        self::assertStringContainsString('WARNING - ', $logged);
        self::assertStringContainsString('SVG upload attempt blocked for invoice_logo', $logged);
        self::assertStringNotContainsString('Undefined array key "WARNING"', $logged, 'CodeIgniter must know the warning level.');
    }

    // -------------------------------------------------------------------------
    // Logo removal — refusal paths
    // -------------------------------------------------------------------------

    #[Test]
    public function it_refuses_to_remove_a_logo_whose_stored_name_escapes_the_uploads_folder(): void
    {
        /* Arrange: a tampered setting pointing at a real, important file */
        $this->setSetting('invoice_logo', '../ipconfig.php');

        /* Act */
        $response = $this->post('/settings/remove_logo/invoice', []);

        /* Assert: the file survives and the setting is left for an operator to inspect */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        self::assertFileExists(ROOT_PATH . '/ipconfig.php');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => '../ipconfig.php']);
    }

    #[Test]
    public function it_deletes_the_logo_file_and_clears_the_setting(): void
    {
        /* Arrange */
        $file = ROOT_PATH . '/uploads/test-remove-logo.png';
        file_put_contents($file, 'png-bytes');
        $this->setSetting('login_logo', 'test-remove-logo.png');

        try {
            /* Act */
            $response = $this->post('/settings/remove_logo/login', []);

            /* Assert */
            $this->assertResponseRedirectsToRoute($response, 'settings');
            self::assertFileDoesNotExist($file);
            $this->assertDatabaseHas('ip_settings', ['setting_key' => 'login_logo', 'setting_value' => '']);
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function it_renders_the_remove_logo_buttons_inside_the_settings_form_instead_of_nesting_forms(): void
    {
        /*
         * GHSA-qx8h-35wf-cgqf made logo removal a POST. The buttons were wrapped in their own <form>, but the
         * settings tabs render inside <form id="form-settings">: browsers drop a nested form tag, so the button
         * submitted the settings form and the logo could not be removed from the UI.
         */

        /* Arrange */
        $this->setSetting('login_logo', 'login-logo.png');
        $this->setSetting('invoice_logo', 'invoice-logo.png');
        $this->withEnvironment(['REMOVE_INDEXPHP' => 'true']);

        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $body      = $response->body();
        $formOpen  = strpos($body, 'id="form-settings"');
        $formClose = strpos($body, '</form>', (int) $formOpen);
        self::assertNotFalse($formOpen);
        foreach (['login', 'invoice'] as $kind) {
            $needle = 'formaction="http://localhost/settings/remove_logo/' . $kind . '"';
            $at     = strpos($body, $needle);
            self::assertNotFalse($at, "No remove-logo button for the {$kind} logo.");
            self::assertGreaterThan($formOpen, $at);
            self::assertLessThan($formClose, $at, 'The button must sit inside the settings form, which carries the CSRF field.');
        }
        self::assertStringNotContainsString('<form method="post" action="http://localhost/settings/remove_logo', $body, 'A nested form is dropped by browsers.');
    }

    private function setSetting(string $key, string $value): void
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => $key, 'setting_value' => '']);
        $this->databaseUpdate('ip_settings', ['setting_value' => $value], ['setting_key' => $key]);
    }
    #[Test]
    /* Regression for GHSA-82h8-735g-3pfp: DISABLE_SETUP flag blocks peer-admin settings changes */
    public function it_refuses_peer_admin_changing_settings_when_disable_setup_is_true(): void
    {
        /* Arrange: peer administrator tries to change settings when DISABLE_SETUP is true */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);
        $this->withEnvironment(['DISABLE_SETUP' => 'true']);

        /* Act: peer admin tries to post settings */
        $response = $this->post('/settings', [
            'settings' => ['date_format' => 'd-m-Y'],
            'btn_submit' => '1',
        ]);

        /* Assert: nothing was persisted */
        $this->assertSame(303, $response->statusCode());
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'date_format', 'setting_value' => 'd-m-Y']);
    }

    #[Test]
    /* Regression for GHSA-vwmm-rxhr-424r: session cookie Secure flag enforced */
    public function it_ensures_session_cookies_have_secure_flag(): void
    {
        /* Arrange: peer administrator submits settings with encryption key configured */
        $peerId = $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'Peer Admin',
            'user_email' => 'peer@test.local',
        ]);
        $this->actingAsAdmin($peerId);
        $this->withEnvironment(['ENCRYPTION_KEY' => 'base64:' . base64_encode(random_bytes(16))]);

        /* Act: peer admin posts settings */
        $response = $this->post('/settings', [
            'settings'   => [
                'date_format'   => 'd-m-Y',
                'btn_submit'    => '1',
            ],
        ]);

        /* Assert: session cookie has Secure flag */
        $headers = $response->headers();
        self::assertStringContainsString($headers['set-cookie'] ?? '', 'Secure', 'Session cookie must have Secure flag');
    }

    // -----------------------------------------------------------------------
    // Gateway secrets not rendered (formerly GatewaySecretsNotRenderedTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_never_renders_a_stored_gateway_secret_into_the_settings_page(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->setSetting('gateway_stripe_apiKey', 'sk_live_SECRETGATEWAYVALUE123');
        $this->setSetting('gateway_stripe_apiKeyPublic', 'pk_test_PUBLISHABLE');

        /* Act */
        $response = $this->get('/settings');

        /* Assert: the field is on the page (positive control), but empty, and the secret is nowhere in the HTML */
        $this->assertResponseStatusCode($response, 200);
        self::assertStringContainsString('settings[gateway_stripe_apiKey]', $response->body(), 'The gateway key field must be rendered.');
        self::assertStringNotContainsString('SECRETGATEWAYVALUE123', $response->body(), 'A stored gateway secret must never be printed into the settings page.');
        self::assertMatchesRegularExpression('/name="settings\[gateway_stripe_apiKey\]"[^>]*value=""/s', $response->body());
    }

    #[Test]
    public function it_still_renders_a_non_secret_gateway_field_with_its_stored_value(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->setSetting('gateway_stripe_apiKeyPublic', 'pk_test_PUBLISHABLE');

        /* Act */
        $response = $this->get('/settings');

        /* Assert: only password-type fields are blanked */
        self::assertMatchesRegularExpression('/name="settings\[gateway_stripe_apiKeyPublic\]"[^>]*value="pk_test_PUBLISHABLE"/s', $response->body());
    }

    // -----------------------------------------------------------------------
    // Settings remove logo (formerly SettingsRemoveLogoGetTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_does_not_clear_the_logo_setting_on_a_get_request(): void
    {
        /* Arrange: a stale logo setting (file absent), which the POST path would happily clear */
        $this->actingAsAdmin();
        $this->databaseDelete('ip_settings', ['setting_key' => 'invoice_logo']);
        $this->databaseInsert('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'removed-by-get-probe.png']);

        /* Act */
        $response = $this->get('/settings/remove_logo/invoice');

        /* Assert: redirected away and the setting survived */
        self::assertTrue(
            $response->isRedirect() || $response->statusCode() === 404,
            'A GET must be refused, not served. Got ' . $response->statusCode()
        );
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'removed-by-get-probe.png']);
    }

    #[Test]
    public function it_clears_a_stale_logo_setting_on_a_valid_post_request(): void
    {
        /* Arrange: same stale setting, as the positive control */
        $this->actingAsAdmin();
        $this->databaseDelete('ip_settings', ['setting_key' => 'invoice_logo']);
        $this->databaseInsert('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'removed-by-post-probe.png']);

        /* Act */
        $response = $this->postWithValidCsrfToken('/settings/remove_logo/invoice');

        /* Assert */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => '']);
    }

    #[Test]
    public function it_rejects_an_unknown_logo_type_without_touching_any_setting(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->databaseDelete('ip_settings', ['setting_key' => 'invoice_logo']);
        $this->databaseInsert('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'keep-me.png']);

        /* Act: a type outside the allowlist ("invoice", "login") with a valid token */
        $response = $this->postWithValidCsrfToken('/settings/remove_logo/favicon');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        self::assertSame('Invalid file path. Operation not permitted.', $response->sessionValue('alert_error'));
        self::assertNull($response->sessionValue('alert_success'));
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'keep-me.png']);
    }

    #[Test]
    public function it_clears_the_login_logo_setting_for_the_login_type_only(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        foreach (['login_logo' => 'login-stale.png', 'invoice_logo' => 'invoice-stays.png'] as $key => $value) {
            $this->databaseDelete('ip_settings', ['setting_key' => $key]);
            $this->databaseInsert('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
        }

        /* Act */
        $response = $this->postWithValidCsrfToken('/settings/remove_logo/login');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'login_logo', 'setting_value' => '']);
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => 'invoice-stays.png']);
    }

    #[Test]
    public function it_reports_success_without_error_when_no_logo_is_configured(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->databaseDelete('ip_settings', ['setting_key' => 'invoice_logo']);
        $this->databaseInsert('ip_settings', ['setting_key' => 'invoice_logo', 'setting_value' => '']);

        /* Act */
        $response = $this->postWithValidCsrfToken('/settings/remove_logo/invoice');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        self::assertSame('Invoice logo successfully removed', $response->sessionValue('alert_success'));
        self::assertNull($response->sessionValue('alert_error'));
    }

    // -----------------------------------------------------------------------
    // SMTP settings primary admin only (formerly SmtpSettingsPrimaryAdminOnlyTest)
    // -----------------------------------------------------------------------

    #[Test]
    public function it_refuses_a_peer_administrator_changing_smtp_settings_case_sensitive(): void
    {
        /* Arrange: peer administrator (user_type = 1, user_id != 1) */
        $peerId = $this->databaseInsert('ip_users', [
            'user_name'          => 'Peer Admin',
            'user_email'         => 'peer@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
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
        $peerId = $this->databaseInsert('ip_users', [
            'user_name'          => 'Peer Admin 2',
            'user_email'         => 'peer2@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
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
        $peerId = $this->databaseInsert('ip_users', [
            'user_name'          => 'Peer Admin 3',
            'user_email'         => 'peer3@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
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
        $peerId = $this->databaseInsert('ip_users', [
            'user_name'          => 'Peer Admin 4',
            'user_email'         => 'peer4@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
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
}
