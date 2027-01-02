<?php

namespace Tests\Feature\Clients;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * ClientsController - application/modules/clients/controllers/Clients.php.
 *
 * Tests for client management: view, edit, delete, and access control.
 *
 * @see application/modules/clients/controllers/Clients.php
 */
#[Group('clients')]
#[Group('security')]
final class ClientsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_a_client(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();

        /* Act */
        $response = $this->get('/clients/view/' . $clientId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'client');
    }

    #[Test]
    public function it_edits_a_client(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();

        /* Act */
        $response = $this->post('/clients/form/' . $clientId, [
            'client_name' => 'Updated Client Name',
            'client_address' => '123 Updated St',
            'client_city' => 'Updated City',
            'client_state' => 'US',
            'client_zip' => '12345',
            'client_country' => 'US',
            'client_phone' => '555-1234',
            'client_fax' => '',
            'client_website' => '',
            'client_tax_id' => '',
            'client_currency' => 'USD',
        ]);

        /* Assert */
        $this->assertSame(303, $response->statusCode());
        $this->assertDatabaseHas('ip_clients', ['client_id' => $clientId, 'client_name' => 'Updated Client Name']);
    }

    #[Test]
    public function it_deletes_a_client(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();

        /* Act */
        $response = $this->post('/clients/delete/' . $clientId, []);

        /* Assert */
        $this->assertSame(303, $response->statusCode());
        $this->assertDatabaseMissing('ip_clients', ['client_id' => $clientId]);
    }

    #[Test]
    public function it_refuses_invalid_client_access(): void
    {
        /* Arrange */
        $response = $this->get('/clients/view/999999999');

        /* Assert: non-existent client returns 404 */
        $this->assertSame(404, $response->statusCode());
    }
    #[Test]
    /* Regression for GHSA-mpf2-5f8v-7pv9: client name and country escaped in views */
    public function it_escapes_client_name_and_country_in_views(): void
    {
        /* Arrange: a client with XSS payload in name and country */
        $clientId = $this->seedClient([
            'client_name' => '<script>alert("xss")</script>',
            'client_country' => '<script>alert("xss")</script>',
        ]);
        $this->actingAsAdmin(1);

        /* Act: view client list (index redirects to status/active) */
        $response = $this->get('/clients/status/active');

        /* Assert: values are escaped - the raw XSS payload must not appear */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyNotContains($response, '<script>alert("xss")</script>');
    }

    #[Test]
    public function it_refuses_a_client_country_that_is_not_a_country_code(): void
    {
        /*
         * Write side of GHSA-mpf2-5f8v-7pv9: client_country was only trimmed. The
         * form offers a select2 of country codes, so the save refuses anything
         * outside the country list — defence in depth behind the sink-side escape.
         */

        /* Arrange */
        $clientId = $this->seedClient(['client_country' => 'US']);
        $payload  = '<xmp><p title="</xmp><svg onload=alert(1)>">';

        /* Act */
        $response = $this->post('/clients/form/' . $clientId, [
            'client_name'    => 'Country Allowlist Client',
            'client_address' => '123 Allowlist St',
            'client_city'    => 'Allowlist City',
            'client_state'   => 'US',
            'client_zip'     => '12345',
            'client_country' => $payload,
            'client_phone'   => '555-1234',
            'client_fax'     => '',
            'client_website' => '',
            'client_tax_id'  => '',
            'client_currency' => 'USD',
        ]);

        /* Assert: the stored country is unchanged and the payload never lands */
        $this->assertDatabaseHas('ip_clients', ['client_id' => $clientId, 'client_country' => 'US']);
        $this->assertDatabaseMissing('ip_clients', ['client_id' => $clientId, 'client_country' => $payload]);
    }

    #[Test]
    public function it_escapes_the_user_name_in_the_einvoicing_user_list(): void
    {
        /*
         * Regression for GHSA-mpf2-5f8v-7pv9 (second sink): the e-invoicing user
         * checklist on the client view passed user_name to anchor(), which
         * concatenates its title without escaping. xss_clean() is bypassable
         * (<xmp> is not in its naughty-tag list), so a payload planted in a user
         * name executed in every other administrator's session opening this page.
         */

        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'einvoicing', 'setting_value' => '1']);
        $payload = '<xmp><p title="</xmp><svg onload=alert(1)>">';
        $this->databaseInsert('ip_users', [
            'user_name'          => $payload,
            'user_password'      => password_hash('peer-secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_email'         => 'peer-einv@test.local',
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
        $clientId = $this->seedClient();
        $this->actingAsAdmin(1);

        /* Act */
        $response = $this->get('/clients/view/' . $clientId);

        /* Assert: the payload never reaches the page as markup */
        $this->assertResponseOk($response);
        $this->assertResponseBodyNotContains($response, '<xmp>');
        $this->assertResponseBodyNotContains($response, '<svg onload=alert(1)>');
        $this->assertResponseBodyContains($response, '&lt;xmp&gt;');
    }
}
