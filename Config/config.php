<?php

declare(strict_types=1);

use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;

return [
    'name'         => '+A Mirror',
    'description'  => '+A Mirror for Mautic: empty base, features to come.',
    'version'      => '0.24.0',
    'author'       => 'Wellington Fonseca',
    'routes'       => [
        'main' => [
            'mautic_maisamirror_event_index' => [
                'path'       => '/maisamirror/events/{page}',
                'controller' => 'MauticPlugin\\MauticMaisaMirrorBundle\\Controller\\MirrorEventController::indexAction',
                'defaults'   => ['page' => 1],
                'requirements' => ['page' => '\\d+'],
            ],
            'mautic_maisamirror_event_details' => [
                'path'         => '/maisamirror/events/details/{id}',
                'controller'   => 'MauticPlugin\\MauticMaisaMirrorBundle\\Controller\\MirrorEventController::detailsAction',
                'requirements' => ['id' => '\\d+'],
            ],
            'mautic_maisamirror_eventlog_download' => [
                'path'       => '/maisamirror/log/download',
                'controller' => 'MauticPlugin\\MauticMaisaMirrorBundle\\Controller\\EventLogController::downloadAction',
            ],
        ],
    ],
    'menu'         => [
        'main' => [
            'items' => [
                'mautic.maisamirror.menu.root' => [
                    'id'        => 'mautic_maisamirror_root',
                    'iconClass' => 'ri-exchange-line',
                    'priority'  => 34,
                ],
                'mautic.maisamirror.menu.events' => [
                    'route'    => 'mautic_maisamirror_event_index',
                    'parent'   => 'mautic.maisamirror.menu.root',
                    'priority' => 0,
                    'checks'   => ['integration' => ['MauticMaisaMirror' => ['enabled' => true]]],
                ],
            ],
        ],
    ],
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
