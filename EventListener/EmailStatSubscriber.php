<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailStatEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Every Mautic email to a contact (segment, campaign, direct, API) saves one Stat through EmailStatModel::saveEntities(), which fires PRE/POST_SAVE.
 * PRE notes the stats with no id yet (new sends; later saves of an old stat are an open or a bounce, not a send), POST queues one MirrorEmailMessage per
 * new stat, delayed: Mautic saves the stat before the transport sends and deletes it when the transport fails, so the handler runs after that.
 * A later save of an old stat that is now failed is a bounce (core TransportCallback sets isFailed from the transport webhook, whatever the transport): one "bounced" MirrorSubeventMessage.
 * Hot send loop: no HTTP and no entity loading here, and it never throws (a send must not fail because of the Mirror).
 */
class EmailStatSubscriber implements EventSubscriberInterface
{
    public const DELAY_MS = 120000;

    /** Seconds after the send within which the parent event may still be queued (delay + retries); older stats with no parent never get one. */
    public const PARENT_WINDOW_S = 600;

    /** Stat source n8n-dispatch gives to an email its n8n workflow sends (n8n registers that event itself): the Mirror skips it. A plain string, no n8n-dispatch class. */
    public const SKIP_SOURCE = 'n8n-dispatch';

    /** @var array<int, true> spl_object_id of the stats that were new at PRE_SAVE (a new Stat has id 0 or null) */
    private array $new = [];

    /** @var array<int, true> stat ids whose bounce was already queued in this process (the sender also keeps only the first bounced) */
    private array $bounced = [];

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
            EmailEvents::ON_EMAIL_STAT_PRE_SAVE  => 'onPreSave',
            EmailEvents::ON_EMAIL_STAT_POST_SAVE => 'onPostSave',
        ];
    }

    public function onPreSave(EmailStatEvent $event): void
    {
        try {
            $published = $this->client->isPublished();
        } catch (\Throwable) {
            $published = false;
        }

        foreach ($event->getStats() as $stat) {
            if (!$stat->getId() && null !== $stat->getLead() && self::SKIP_SOURCE !== $stat->getSource()) {
                $this->new[spl_object_id($stat)] = true;
            } elseif ($published && !$stat->getId() && null !== $stat->getLead() && '' !== (string) $stat->getTrackingHash()) {
                EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email event skipped', (int) $stat->getLead()->getId(), 'email:'.$stat->getTrackingHash(), 'the email was sent by n8n-dispatch (n8n registers it)');
            }
        }
    }

    public function onPostSave(EmailStatEvent $event): void
    {
        try {
            $published = $this->client->isPublished();
        } catch (\Throwable) {
            $published = false;
        }

        foreach ($event->getStats() as $stat) {
            $key = spl_object_id($stat);
            if (!isset($this->new[$key])) {
                $this->queueBounce($stat, $published);
                continue;
            }
            unset($this->new[$key]);

            if (!$published || !$stat->getId()) {
                continue;
            }

            try {
                $this->bus->dispatch(new MirrorEmailMessage((int) $stat->getId()), [new DelayStamp(self::DELAY_MS)]);
                EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email event queued', (int) $stat->getLead()?->getId(), 'email:'.$stat->getTrackingHash(), 'stat '.$stat->getId().', delay '.(self::DELAY_MS / 1000).' s');
            } catch (\Throwable $e) {
                $this->logger->error('MauticMaisaMirror: could not queue the email event', ['stat' => $stat->getId(), 'error' => $e->getMessage()]);
            }
        }
    }

    /** UTC ISO time of the last bounce recorded on the stat (openDetails.bounces[].datetime, UTC "Y-m-d H:i:s"); now when missing. */
    public static function bounceTime(Stat $stat): ?string
    {
        $bounces = $stat->getOpenDetails()['bounces'] ?? [];
        $last    = is_array($bounces) && $bounces ? end($bounces) : null;
        try {
            $date = is_array($last) && !empty($last['datetime']) ? new \DateTimeImmutable((string) $last['datetime'], new \DateTimeZone('UTC')) : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            $date = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        return MirrorEventSender::isoUtc($date);
    }

    /**
     * True when the stat has no Mirror parent event and none will come (sent before the plugin sent emails, or while it was unpublished): its
     * subevents would only retry and store a failed row. Within the window after the send the parent may still be queued, so false.
     */
    public static function parentMissing(EntityManagerInterface $em, Stat $stat): bool
    {
        $sent = $stat->getDateSent();
        if (null === $sent || $sent->getTimestamp() > time() - self::PARENT_WINDOW_S) {
            return false;
        }

        return null === $em->getRepository(MirrorEvent::class)->findOneBy(['wamid' => 'email:'.$stat->getTrackingHash()]);
    }

    private function queueBounce(Stat $stat, bool $published): void
    {
        $id = (int) $stat->getId();
        if (!$published || !$id || !$stat->isFailed() || isset($this->bounced[$id]) || null === $stat->getLead()
            || self::SKIP_SOURCE === $stat->getSource() || '' === (string) $stat->getTrackingHash()) {
            return;
        }
        try {
            if (self::parentMissing($this->em, $stat)) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not check the email parent', ['stat' => $id, 'error' => $e->getMessage()]);
        }
        $this->bounced[$id] = true;
        try {
            // Bounced before the parent event: the subevent retries until the parent is stored (the handler stores it even for a failed stat)
            $this->bus->dispatch(new MirrorSubeventMessage('email:'.$stat->getTrackingHash(), 'bounced', self::bounceTime($stat)));
            EventLog::note($this->log, EventLogEntry::SOURCE_QUEUE, 'email subevent queued', (int) $stat->getLead()->getId(), 'email:'.$stat->getTrackingHash(), 'status bounced');
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not queue the email bounce', ['stat' => $id, 'error' => $e->getMessage()]);
        }
    }
}
