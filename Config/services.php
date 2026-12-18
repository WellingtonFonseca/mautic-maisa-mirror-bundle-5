<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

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

    // Plain string arguments cannot be autowired.
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock::class)
        ->args([service('doctrine.dbal.default_connection'), '%mautic.db_table_prefix%']);
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\Command\QueueDrainCommand::class)
        ->args([service(MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock::class), '%kernel.project_dir%', service(MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog::class)]);
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\EventListener\QueueDrainSubscriber::class)
        ->args([service(MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock::class), service(Mautic\PluginBundle\Helper\IntegrationHelper::class), service(Psr\Log\LoggerInterface::class), '%kernel.project_dir%']);

    // Throttle file of the log prune lives in the Mautic cache dir (shared by web and CLI).
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog::class)
        ->args([service('doctrine.orm.entity_manager'), service(Psr\Log\LoggerInterface::class), '%kernel.cache_dir%']);

    // Watches the DialogHSM log rows (class checked inside); the flush hooks need the explicit tags.
    $services->set(MauticPlugin\MauticMaisaMirrorBundle\EventListener\DialogHsmStatusListener::class)
        ->tag('doctrine.event_listener', ['event' => 'preFlush'])
        ->tag('doctrine.event_listener', ['event' => 'onClear'])
        ->tag('doctrine.event_listener', ['event' => 'preUpdate'])
        ->tag('doctrine.event_listener', ['event' => 'postFlush']);
};
