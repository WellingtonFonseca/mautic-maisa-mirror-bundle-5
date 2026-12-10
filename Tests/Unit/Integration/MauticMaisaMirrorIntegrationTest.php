<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Integration;

use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * MAU-200: the settings modal stayed on "Carregando" (404) because core finds an integration by its file name.
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MauticMaisaMirrorIntegrationTest extends TestCase
{
    public function testNameMatchesFileNameThatCoreLooksUp(): void
    {
        $file = (new \ReflectionClass(MauticMaisaMirrorIntegration::class))->getFileName();

        $this->assertSame(MauticMaisaMirrorIntegration::NAME.'Integration', basename((string) $file, '.php'));
    }

    public function testIntegrationIsRegisteredUnderCoreServiceId(): void
    {
        $config = require __DIR__.'/../../../Config/config.php';
        $ids    = array_keys($config['services']['integrations'] ?? []);

        $this->assertContains('mautic.integration.'.strtolower(MauticMaisaMirrorIntegration::NAME), array_map('strtolower', $ids));
    }

    public function testStaticMetadata(): void
    {
        $this->assertFileExists(__DIR__.'/../../../Assets/img/'.strtolower(MauticMaisaMirrorIntegration::NAME).'.png');
        $this->assertSame('none', (new \ReflectionClass(MauticMaisaMirrorIntegration::class))->newInstanceWithoutConstructor()->getAuthenticationType());
    }
}
