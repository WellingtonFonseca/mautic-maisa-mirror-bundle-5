<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Listens to the Infobip plugin by the event name (a string, no Infobip class: the plugin stays optional). The Infobip send fires pending -> sent|failed
 * once, when Infobip answers; that one becomes one MirrorSmsMessage. Later statuses (callback, recover) become one MirrorSubeventMessage (DELIVERED / UNDELIVERED / FAILED, message-id "sms:<send id>").
 * A send with no contact (number screen test) has no CRM contact: skipped. Never throws.
 */
class SmsStatusSubscriber implements EventSubscriberInterface
{
    private const EVENT = 'mautic.infobip.sms_status_changed';

    /** Send source of an SMS the n8n workflow sent through the Infobip API (n8n registers that event itself): parent and subevents are skipped. Not 'n8n-dispatch' (the infobip step), which the Mirror registers. */
    private const SKIP_SOURCE = 'n8n';

    public function __construct(
        private ContactSearchClient $client,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [self::EVENT => 'onStatusChanged'];
    }

    public function onStatusChanged(object $event): void
    {
        try {
            if (self::SKIP_SOURCE === $event->getSend()?->getSource()) {
                if ($this->client->isPublished()) {
                    EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'sms skipped', $event->getContactId() ? (int) $event->getContactId() : null, $event->getSendId() ? 'sms:'.$event->getSendId() : null, 'the SMS was sent by the n8n workflow (n8n registers it)');
                }

                return;
            }
            if ('send' !== $event->getSource()) {
                $this->queueSubevent($event);

                return;
            }
            if ('pending' !== $event->getOldStatus() || !in_array($event->getNewStatus(), ['sent', 'failed'], true)) {
                return;
            }
            $leadId = $event->getContactId();
            $sendId = $event->getSendId();
            if (!$leadId || !$sendId || !$this->client->isPublished()) {
                return;
            }

            $this->bus->dispatch(new MirrorSmsMessage(
                (int) $sendId,
                (int) $leadId,
                $event->getPhone(),
                (string) $event->getSend()->getText(),
                'sent' === $event->getNewStatus(),
                'test' === $event->getSend()->getSource(),
                $event->getOccurredAt()->format(\DATE_ATOM),
            ));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'sms event queued', (int) $leadId, 'sms:'.$sendId, 'status '.$event->getNewStatus());
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the SMS event', ['error' => $e->getMessage()]);
        }
    }

    /** delivered -> DELIVERED; failed + undelivered|expired -> UNDELIVERED; failed + rejected -> FAILED; anything else: nothing. */
    private function queueSubevent(object $event): void
    {
        $sendId = $event->getSendId();
        // No contact: no parent event was ever stored, the subevent would only retry and end as a failed row
        if (!$sendId || !$event->getContactId() || !$this->client->isPublished()) {
            return;
        }
        $status = null;
        if ('delivered' === $event->getNewStatus()) {
            $status = 'DELIVERED';
        } elseif ('failed' === $event->getNewStatus()) {
            $state  = (string) ($event->getSend()->getReport()['state'] ?? '');
            $status = match ($state) {
                'undelivered', 'expired' => 'UNDELIVERED',
                'rejected' => 'FAILED',
                default    => null,
            };
        }
        if (null !== $status) {
            // No event stored (send from before the activation): the retries run out and a failed row is recorded, no loop
            $this->bus->dispatch(new MirrorSubeventMessage('sms:'.$sendId, $status, (string) MirrorEventSender::isoUtc($event->getOccurredAt())));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'sms subevent queued', (int) $event->getContactId(), 'sms:'.$sendId, 'status '.$status);
        }
    }
}
