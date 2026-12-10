<?php

declare(strict_types=1);

use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;

return [
    'name'         => '+A Mirror',
    'description'  => '+A Mirror for Mautic: empty base, features to come.',
    'version'      => '0.3.0',
    'author'       => 'Wellington Fonseca',
    'services'     => [
        'integrations' => [
            'mautic.integration.mauticmaisamirror' => [
                'class'     => MauticMaisaMirrorIntegration::class,
                'arguments' => [
                    'event_dispatcher',
                    'mautic.helper.cache_storage',
                    'doctrine.orm.entity_manager',
                    'session',
                    'request_stack',
                    'router',
                    'translator',
                    'monolog.logger.mautic',
                    'mautic.helper.encryption',
                    'mautic.lead.model.lead',
                    'mautic.lead.model.company',
                    'mautic.helper.paths',
                    'mautic.core.model.notification',
                    'mautic.lead.model.field',
                    'mautic.plugin.model.integration_entity',
                    'mautic.lead.model.dnc',
                ],
            ],
        ],
    ],
];
