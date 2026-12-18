<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailOpenEvent;
use Mautic\PageBundle\Event\PageHitEvent;
use Mautic\PageBundle\PageEvents;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An open of an email (tracking pixel) and a click on a link of an email (redirect) become one MirrorSubeventMessage each (opened / clicked, message-id
 * "email:<tracking hash>"). Only the first of each is sent: the sender drops a status ranked at or below one already sent. Stats from n8n-dispatch are skipped.
 * Public hot paths (pixel, redirect): no HTTP, never throws; only the click looks the stat up (one indexed query) to know its source.
 */
class EmailEngagementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ContactSearchClient $client,
        private MessageBusInterface $bus,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EmailEvents::EMAIL_ON_OPEN => 'onOpen',
            PageEvents::PAGE_ON_HIT    => 'onHit',
        ];
    }

    public function onOpen(EmailOpenEvent $event): void
    {
        try {
            $stat = $event->getStat();
            if (!$event->isFirstTime() || !$this->client->isPublished()) {
                return;
            }
            $this->skipIfN8n($stat, 'opened');
            if (!$this->eligible($stat) || EmailStatSubscriber::parentMissing($this->em, $stat)) {
                return;
            }
            $this->bus->dispatch(new MirrorSubeventMessage('email:'.$stat->getTrackingHash(), 'opened', MirrorEventSender::isoUtc(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent queued', (int) $stat->getLead()?->getId(), 'email:'.$stat->getTrackingHash(), 'status opened');
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the email open', ['error' => $e->getMessage()]);
        }
    }

    public function onHit(PageHitEvent $event): void
    {
        try {
            $data = $event->getClickthroughData();
            $hash = is_array($data) ? (string) ($data['stat'] ?? '') : '';
            // A hit of an email link carries the stat hash and the email channel; any other hit is not ours
            $isEmail = is_array($data) && (isset($data['channel']['email']) || 'email' === ($data['source'][0] ?? null));
            if ('' === $hash || !$isEmail || !$this->client->isPublished()) {
                return;
            }
            $stat = $this->em->getRepository(Stat::class)->findOneBy(['trackingHash' => $hash]);
            $this->skipIfN8n($stat, 'clicked');
            if (!$stat instanceof Stat || !$this->eligible($stat) || EmailStatSubscriber::parentMissing($this->em, $stat)) {
                return;
            }
            $this->bus->dispatch(new MirrorSubeventMessage('email:'.$hash, 'clicked', MirrorEventSender::isoUtc($event->getHit()->getDateHit() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent queued', (int) $stat->getLead()?->getId(), 'email:'.$hash, 'status clicked');
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the email click', ['error' => $e->getMessage()]);
        }
    }

    /** An email the n8n workflow sent: n8n registers its events itself, so the Mirror plugin skips it (and says so in the log). */
    private function skipIfN8n(?Stat $stat, string $status): void
    {
        if (null !== $stat && null !== $stat->getLead() && EmailStatSubscriber::SKIP_SOURCE === $stat->getSource() && '' !== (string) $stat->getTrackingHash()) {
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent skipped', (int) $stat->getLead()->getId(), 'email:'.$stat->getTrackingHash(), 'status '.$status.': the email was sent by n8n-dispatch (n8n registers it)');
        }
    }

    private function eligible(?Stat $stat): bool
    {
        return null !== $stat && null !== $stat->getLead() && '' !== (string) $stat->getTrackingHash() && EmailStatSubscriber::SKIP_SOURCE !== $stat->getSource();
    }
}
