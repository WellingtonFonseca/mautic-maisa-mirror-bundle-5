<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Command\QueueDrainCommand;
use MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Starts the queue drain in the background when a cron command every Mautic install runs (segments/campaigns) starts, so the
 * plugin needs no cron entry of its own (same idea as n8n-dispatch ScheduledJobsSubscriber, duplicated on purpose: plugins are
 * independent). Nothing that goes wrong here may reach the command that woke us up.
 */
class QueueDrainSubscriber implements EventSubscriberInterface
{
    public const CRON_COMMANDS = [
        'mautic:segments:update',
        'mautic:campaigns:update',
        'mautic:campaigns:trigger',
    ];

    public function __construct(
        private QueueDrainLock $lock,
        private IntegrationHelper $integrationHelper,
        private LoggerInterface $logger,
        private string $projectDir,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::COMMAND => 'onCommand'];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        if (!in_array($event->getCommand()?->getName(), self::CRON_COMMANDS, true)) {
            return;
        }

        try {
            // getIntegrationObject() returns false when the plugin is not installed.
            $integration = $this->integrationHelper->getIntegrationObject(MauticMaisaMirrorIntegration::NAME);
            $settings = $integration ? $integration->getIntegrationSettings() : null;
            if (!$settings || !$settings->getIsPublished()) {
                return;
            }

            if ($this->lock->isHeld(new \DateTimeImmutable())) {
                return;
            }

            $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';
            // Detached with nohup: Process kills its child when the PHP process ends.
            $shell = 'nohup '.implode(' ', array_map('escapeshellarg', [$phpBinary, $this->projectDir.'/bin/console', QueueDrainCommand::NAME])).' >/dev/null 2>&1 &';
            Process::fromShellCommandline($shell, $this->projectDir)->run();
        } catch (\Throwable $e) {
            $this->logger->error('MaisaMirror: could not start the queue drain: '.$e->getMessage());
        }
    }
}
