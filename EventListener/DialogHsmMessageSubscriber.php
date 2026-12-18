<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Listens to DialogHSM without touching it (the plugin stays optional): every SendWhatsAppMessage, alone or inside a SendWhatsAppDirectBatchMessage (broadcast and campaign batches; the batch handler calls the
 * send handler directly, so no per-item event exists) that the worker handled becomes one MirrorHsmMessage on the plugin's own async transport; the handler does the log lookup, the CRM calls and the storing, off the DialogHSM ack path.
 */
class DialogHsmMessageSubscriber implements EventSubscriberInterface
{
    private const MESSAGE  = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppMessage';
    /** Fired by n8n-dispatch (N8nDispatchEvents::ON_PROVIDER_HSM_SENT) after a direct (non-worker) DialogHSM send was accepted: GenericEvent (subject HsmSendRequest) with arguments contact_id, wamid, template, number_id, log_id, resend. A plain string: no n8n-dispatch class. */
    private const DIRECT_EVENT = 'mautic.n8ndispatch.on_provider_hsm_sent';
    private const BATCH   = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppDirectBatchMessage';

    public function __construct(
        private ContactSearchClient $client,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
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
            if (!$event instanceof GenericEvent || !$this->client->isPublished()) {
                return;
            }
            $contactId = $event->hasArgument('contact_id') ? (int) $event->getArgument('contact_id') : 0;
            $wamid     = $event->hasArgument('wamid') ? (string) $event->getArgument('wamid') : '';
            $template  = $event->hasArgument('template') ? (string) $event->getArgument('template') : '';
            if ($contactId > 0 && '' === $wamid && $event->hasArgument('wamid')) {
                $this->logger->info('MauticMaisaMirror: direct send event without wamid, nothing to mirror', ['contact' => $contactId]);

                return;
            }
            if ($contactId <= 0 || '' === $wamid || '' === $template) {
                $this->logger->warning('MauticMaisaMirror: direct send event ignored, contract mismatch (needs GenericEvent with contact_id, wamid, template)', ['event' => $event::class]);

                return;
            }
            $numberId = $event->hasArgument('number_id') ? (int) $event->getArgument('number_id') : 0;
            // payload as the worker path has it (language + vars), read from the event subject (HsmSendRequest; duck-typed: no n8n-dispatch class)
            $subject  = $event->getSubject();
            $payload  = [];
            if (is_object($subject) && isset($subject->language, $subject->variables) && is_array($subject->variables)) {
                $payload = ['language' => (string) $subject->language];
                if ([] !== $subject->variables) {
                    $payload['vars'] = implode(',', array_keys($subject->variables));
                    foreach ($subject->variables as $number => $value) {
                        $payload[(string) $number] = (string) $value;
                    }
                }
            }
            $this->bus->dispatch(new MirrorHsmMessage($contactId, null, $template, '', '', $payload, $wamid, $numberId > 0 ? $numberId : null));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'whatsapp event queued', $contactId, $wamid, 'direct send, template '.$template);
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
                EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'whatsapp event queued', (int) $item->leadId, null, 'DialogHSM log '.$item->queueLogId.', template '.$item->templateName);
            } catch (\Throwable $e) {
                $this->logger->error('MauticMaisaMirror: could not queue the event', ['lead' => $item->leadId, 'error' => $e->getMessage()]);
            }
        }
    }
}
