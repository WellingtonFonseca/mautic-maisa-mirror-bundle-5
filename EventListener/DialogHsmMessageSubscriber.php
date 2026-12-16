<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Listens to DialogHSM without touching it (the plugin stays optional): every SendWhatsAppMessage, alone or inside a SendWhatsAppDirectBatchMessage (broadcast and campaign batches; the batch handler calls the
 * send handler directly, so no per-item event exists) that the worker handled becomes one MirrorHsmMessage on the plugin's own async transport; the handler does the log lookup, the CRM calls and the storing, off the DialogHSM ack path.
 */
class DialogHsmMessageSubscriber implements EventSubscriberInterface
{
    private const MESSAGE  = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppMessage';
    /** Fired by n8n-dispatch after a direct (non-worker) DialogHSM send was accepted: subject = the SendWhatsAppMessage, arguments wamid, logId. A plain string: no n8n-dispatch class. */
    private const DIRECT_EVENT = 'dialoghsm.direct_send_handled';
    private const BATCH   = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppDirectBatchMessage';

    public function __construct(
        private ContactSearchClient $client,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageHandledEvent::class => 'onHandled',
            self::DIRECT_EVENT               => 'onDirectSend',
        ];
    }

    public function onDirectSend(object $event): void
    {
        try {
            $item = $event->getSubject();
            if (!is_object($item) || self::MESSAGE !== $item::class || !$this->client->isPublished()) {
                return;
            }
            $logId = $event->hasArgument('logId') ? $event->getArgument('logId') : null;
            $this->bus->dispatch(new MirrorHsmMessage((int) $item->leadId, $logId ?? $item->queueLogId, $item->templateName, $item->apiKey, $item->baseUrl, $item->payloadData));
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the direct send event', ['error' => $e->getMessage()]);
        }
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        $items   = match ($message::class) {
            self::BATCH   => $message->items,
            self::MESSAGE => [$message],
            default       => [],
        };
        if ([] === $items || !$this->client->isPublished()) {
            return;
        }

        foreach ($items as $item) {
            try {
                $this->bus->dispatch(new MirrorHsmMessage((int) $item->leadId, $item->queueLogId, $item->templateName, $item->apiKey, $item->baseUrl, $item->payloadData));
            } catch (\Throwable $e) {
                $this->logger->error('MauticMaisaMirror: could not queue the event', ['lead' => $item->leadId, 'error' => $e->getMessage()]);
            }
        }
    }
}
