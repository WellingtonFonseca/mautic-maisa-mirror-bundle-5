<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Listens to the Infobip plugin by the event name (a string, no Infobip class: the plugin stays optional). The Infobip send fires pending -> sent|failed
 * once, when Infobip answers; that one becomes one MirrorSmsMessage. Later statuses (callback, recover) are the S2 subevents, not handled here.
 * A send with no contact (number screen test) has no CRM contact: skipped. Never throws.
 */
class SmsStatusSubscriber implements EventSubscriberInterface
{
    private const EVENT = 'mautic.infobip.sms_status_changed';

    public function __construct(
        private ContactSearchClient $client,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [self::EVENT => 'onStatusChanged'];
    }

    public function onStatusChanged(object $event): void
    {
        try {
            if ('send' !== $event->getSource() || 'pending' !== $event->getOldStatus() || !in_array($event->getNewStatus(), ['sent', 'failed'], true)) {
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
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the SMS event', ['error' => $e->getMessage()]);
        }
    }
}
