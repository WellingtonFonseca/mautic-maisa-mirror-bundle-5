<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;

/**
 * Listens to the DialogHSM message log (no code of DialogHSM is touched, the plugin stays optional): when a log gets a wamid and
 * the status pending_webhook or sent (360dialog accepted it: campaign, broadcast or direct send), the message goes to the Mirror CRM
 * once the flush is over (the HTTP calls never run inside a transaction).
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::postFlush)]
class DialogHsmMessageSubscriber
{
    private const LOG_CLASS = 'MauticPlugin\\DialogHSMBundle\\Entity\\MessageLog';
    private const STATUSES  = ['pending_webhook', 'sent'];

    /** @var array<string, array{leadId: int, message: string}> wamid => data */
    private array $pending = [];

    private bool $running = false;

    public function __construct(private MirrorEventSender $sender, private LoggerInterface $logger)
    {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->collect($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->collect($args->getObject());
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->running || [] === $this->pending) {
            return;
        }

        $this->running = true;
        $pending       = $this->pending;
        $this->pending = [];

        try {
            foreach ($pending as $wamid => $data) {
                try {
                    $this->sender->send($data['leadId'], (string) $wamid, $data['message']);
                } catch (\Throwable $e) {
                    $this->logger->error('MauticMaisaMirror: could not send the event', ['wamid' => $wamid, 'error' => $e->getMessage()]);
                }
            }
        } finally {
            $this->running = false;
        }
    }

    private function collect(object $log): void
    {
        if (self::LOG_CLASS !== $log::class) {
            return;
        }

        $wamid  = (string) $log->getWamid();
        $leadId = (int) $log->getLeadId();
        if ('' === $wamid || 0 === $leadId || !in_array($log->getStatus(), self::STATUSES, true)) {
            return;
        }

        // The log keeps no rendered text, only the template name (+ the phone it went to): that is what the Mirror gets as the message
        $this->pending[$wamid] = ['leadId' => $leadId, 'message' => (string) $log->getTemplateName()];
    }
}
