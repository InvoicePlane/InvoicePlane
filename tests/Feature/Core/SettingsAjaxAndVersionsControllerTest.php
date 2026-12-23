<?php

namespace Tests\Feature\Core;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

/**
 * SettingsAjaxAndVersionsController - application/modules/core/controllers/SettingsAjaxAndVersions.php.
 *
 * Settings and versions AJAX tests.
 */
#[Group('core')]
#[Group('ajax')]
final class SettingsAjaxAndVersionsControllerTest extends AbstractTestCase
{
    #[Test]
    public function it_returns_ajax_settings(): void
    {
        // AJAX settings test
    }

    #[Test]
    public function it_returns_ajax_versions(): void
    {
        // AJAX versions test
    }
}
