<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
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

    /** @var list<array{string, string}> */
    private array $pending = [];

    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ContactSearchClient $client,
    ) {
    }

    /** A new flush starts: statuses left by a flush that failed or was rolled back are dropped. */
    public function preFlush(PreFlushEventArgs $args): void
    {
        $this->pending = [];
    }

    public function onClear(): void
    {
        $this->pending = [];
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
            $this->pending[] = [$wamid, $status];
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending       = $this->pending;
        $this->pending = [];

        if ([] === $pending || !$this->client->isPublished()) {
            return;
        }

        foreach ($pending as [$wamid, $status]) {
            try {
                $this->bus->dispatch(new MirrorSubeventMessage($wamid, $status));
            } catch (\Throwable $e) {
                $this->logger->error('MauticMaisaMirror: could not queue the subevent', ['wamid' => $wamid, 'error' => $e->getMessage()]);
            }
        }
    }
}
