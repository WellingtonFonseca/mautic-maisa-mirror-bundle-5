<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Stat;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\EmailStatSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Loads the Stat of a send and sends it as an email event. A stat that is gone (core deletes it when the transport failed) was never sent: skipped.
 * A stat already marked failed (bounced inside the delay) is still sent as the parent event, then only its "bounced" subevent follows (decision 2026-12-18).
 * After the parent event is stored, the subevents are queued: "sent" and "delivered" (Mautic has no delivery signal: an accepted email counts as delivered).
 */
#[AsMessageHandler]
class MirrorEmailMessageHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MirrorEventSender $sender,
        private EmailMessageRenderer $renderer,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
    ) {
    }

    public function __invoke(MirrorEmailMessage $message): void
    {
        // No catch: an error before the claim must reach the messenger retry_strategy. MirrorEventSender::send() catches the ones after its claim.
        $stat = $this->em->getRepository(Stat::class)->find($message->statId);
        if (!$stat instanceof Stat || null === $stat->getLead() || '' === (string) $stat->getTrackingHash()
            // Queued before the subscriber skipped this source (deploy order): n8n registers these itself
            || EmailStatSubscriber::SKIP_SOURCE === $stat->getSource()) {
            return;
        }

        $block = $this->renderer->render($stat);
        $wamid = 'email:'.$stat->getTrackingHash();
        $this->sender->send((int) $stat->getLead()->getId(), $wamid, (string) $block['subject'], MirrorEventSender::CHANNEL_EMAIL, $block, $stat->getDateSent());
        $this->queueSubevents($stat, $wamid);
    }

    /** Only when the parent event was stored as sent; a failed parent has nothing to attach a subevent to. Never throws: the parent is already stored. */
    private function queueSubevents(Stat $stat, string $wamid): void
    {
        try {
            $event = $this->em->getRepository(MirrorEvent::class)->findOneBy(['wamid' => $wamid]);
            if (!$event instanceof MirrorEvent) {
                return;
            }
            $this->em->refresh($event);
            if (MirrorEvent::STATUS_SENT !== $event->getStatus()) {
                return;
            }
            if ($stat->isFailed()) {
                $this->bus->dispatch(new MirrorSubeventMessage($wamid, 'bounced', EmailStatSubscriber::bounceTime($stat)));
                EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent queued', (int) $stat->getLead()?->getId(), $wamid, 'status bounced');

                return;
            }
            $at = MirrorEventSender::isoUtc($stat->getDateSent());
            $this->bus->dispatch(new MirrorSubeventMessage($wamid, 'sent', $at));
            $this->bus->dispatch(new MirrorSubeventMessage($wamid, 'delivered', $at));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent queued', (int) $stat->getLead()?->getId(), $wamid, 'status sent and delivered');
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the email subevents', ['stat' => $stat->getId(), 'error' => $e->getMessage()]);
        }
    }
}
