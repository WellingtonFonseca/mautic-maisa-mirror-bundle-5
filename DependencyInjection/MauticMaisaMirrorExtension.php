<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

class MauticMaisaMirrorExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Own async transport, drained by `maisamirror:queue:drain` (started on the standard Mautic crons by QueueDrainSubscriber; `messenger:consume maisa_mirror` also works). Default DSN is the Doctrine one (own queue_name), override with MAUTIC_MESSENGER_DSN_MAISA_MIRROR.
     */
    public function prepend(ContainerBuilder $container): void
    {
        $container->setParameter('env(MAUTIC_MESSENGER_DSN_MAISA_MIRROR)', 'doctrine://default?queue_name=maisa_mirror');
        $container->prependExtensionConfig('framework', [
            'messenger' => [
                'transports' => [
                    'maisa_mirror' => [
                        'dsn'            => '%env(MAUTIC_MESSENGER_DSN_MAISA_MIRROR)%',
                        'retry_strategy' => ['max_retries' => 5, 'delay' => 30000, 'multiplier' => 2, 'max_delay' => 600000],
                    ],
                ],
                'routing' => [
                    \MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage::class      => 'maisa_mirror',
                    \MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage::class => 'maisa_mirror',
                    \MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage::class      => 'maisa_mirror',
                    \MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage::class        => 'maisa_mirror',
                ],
            ],
        ]);
    }

    /**
     * @param mixed[] $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../Config'));
        $loader->load('services.php');
    }
}
