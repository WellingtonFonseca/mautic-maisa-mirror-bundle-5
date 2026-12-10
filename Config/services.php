<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    // Integration/MauticMaisaMirrorIntegration.php is registered in Config/config.php (services.integrations) with core's service ids, as every
    // Mautic Integration is, so autowiring does not load it.
    $services->load('MauticPlugin\\MauticMaisaMirrorBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Integration/MauticMaisaMirrorIntegration.php', 'Message/'])).'}');

    // Watches the DialogHSM log rows (class checked inside); the flush hooks need the explicit tags.
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\EventListener\DialogHsmStatusListener::class)
        ->tag('doctrine.event_listener', ['event' => 'preFlush'])
        ->tag('doctrine.event_listener', ['event' => 'onClear'])
        ->tag('doctrine.event_listener', ['event' => 'preUpdate'])
        ->tag('doctrine.event_listener', ['event' => 'postFlush']);
};
