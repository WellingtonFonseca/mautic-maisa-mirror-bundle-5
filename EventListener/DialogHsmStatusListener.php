<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Watches the DialogHSM log row (MessageLog) without touching DialogHSM (the plugin stays optional): when the webhook processor changes its status
 * to sent, delivered, read or failed, one MirrorSubeventMessage is queued once the flush is done. Doctrine listener (tags in Config/services.php).
 */
class DialogHsmStatusListener
{
    private const LOG = 'MauticPlugin\\DialogHSMBundle\\Entity\\MessageLog';

    /** @var list<array{string, string, string}> wamid, status, datetime */
    private array $pending = [];

    /** @var list<array{string, string}> wamid, status: DialogHSM statuses the Mirror has no name for (only logged, after the flush) */
    private array $unmapped = [];

    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ContactSearchClient $client,
        private ?EventLog $log = null,
    ) {
    }

    /** A new flush starts: statuses left by a flush that failed or was rolled back are dropped. */
    public function preFlush(PreFlushEventArgs $args): void
    {
        $this->pending  = [];
        $this->unmapped = [];
    }

    public function onClear(): void
    {
        $this->pending  = [];
        $this->unmapped = [];
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $log = $args->getObject();
        if (!is_a($log, self::LOG) || !$args->hasChangedField('status')) {
            return;
        }

        $status = (string) $args->getNewValue('status');
        $wamid  = (string) $log->getWamid();
        if ('' !== $wamid && isset(MirrorSubeventSender::STATUS_MAP[$status])) {
            $this->pending[] = [$wamid, $status, MirrorEventSender::isoUtc($this->statusDate($log, $status))];
        } elseif ('' !== $wamid) {
            $this->unmapped[] = [$wamid, $status];
        }
    }

    /** The time DialogHSM recorded for the status (set by the webhook processor before the flush); "now" for sent and failed. */
    private function statusDate(object $log, string $status): \DateTimeInterface
    {
        $date = match ($status) {
            'delivered' => $log->getDateDelivered(),
            'read'      => $log->getDateRead(),
            default     => null,
        };

        return $date ?? new \DateTimeImmutable();
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending        = $this->pending;
        $unmapped       = $this->unmapped;
        $this->pending  = [];
        $this->unmapped = [];

        if (([] === $pending && [] === $unmapped) || !$this->client->isPublished()) {
            return;
        }

        foreach ($unmapped as [$wamid, $status]) {
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'whatsapp status skipped', null, $wamid, 'status "'.$status.'" is not sent to the Mirror');
        }

        foreach ($pending as [$wamid, $status, $datetime]) {
            try {
                $this->bus->dispatch(new MirrorSubeventMessage($wamid, $status, $datetime));
                EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'whatsapp subevent queued', null, $wamid, 'status '.$status);
            } catch (\Throwable $e) {
                $this->logger->error('MauticMaisaMirror: could not queue the subevent', ['wamid' => $wamid, 'error' => $e->getMessage()]);
            }
        }
    }
}
