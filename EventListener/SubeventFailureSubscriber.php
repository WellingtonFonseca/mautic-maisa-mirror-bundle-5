<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * A MirrorSubeventMessage that ran out of retries (its event never became ready) is recorded as a failed subevent with the reason.
 */
class SubeventFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(private MirrorSubeventSender $sender, private ?EventLog $log = null, private ?\Doctrine\ORM\EntityManagerInterface $em = null)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onFailed'];
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        $this->logFailure($event, $message);
        if ($event->willRetry() || !$message instanceof MirrorSubeventMessage) {
            return;
        }

        try {
            $this->sender->recordFailure($message->wamid, $message->messageStatus, 'sem evento no Mirror para esta mensagem: '.$event->getThrowable()->getMessage(), $message->datetime ?? null);
        } catch (\Throwable) {
            // the failure is already in the messenger failure log
        }
    }

    /** Email rows of the log use 'email:<trackingHash>': the stat id only goes in the message text when the hash cannot be read. */
    private function emailMessageId(MirrorEmailMessage $message): string
    {
        try {
            $hash = $this->em?->getConnection()->fetchOne('SELECT tracking_hash FROM `'.$this->em->getClassMetadata(\Mautic\EmailBundle\Entity\Stat::class)->getTableName().'` WHERE id = ?', [$message->statId]);
        } catch (\Throwable) {
            $hash = null;
        }

        return is_string($hash) && '' !== $hash ? 'email:'.$hash : 'email:stat-'.$message->statId;
    }

    /**
     * The retry trail of the "Log" tab, for the four Mirror messages. A subevent that gave up is logged by MirrorSubeventSender::recordFailure().
     */
    private function logFailure(WorkerMessageFailedEvent $event, object $message): void
    {
        [$contact, $messageId] = match (true) {
            $message instanceof MirrorSubeventMessage => [null, $message->wamid],
            $message instanceof MirrorHsmMessage      => [$message->leadId, $message->wamid],
            $message instanceof MirrorEmailMessage    => [null, $this->emailMessageId($message)],
            $message instanceof MirrorSmsMessage      => [$message->leadId, 'sms:'.$message->sendId],
            default                                   => [false, null],
        };
        if (false === $contact || (!$event->willRetry() && $message instanceof MirrorSubeventMessage)) {
            return;
        }

        $attempt = ($event->getEnvelope()->last(RedeliveryStamp::class)?->getRetryCount() ?? 0) + 1;
        $kind    = (new \ReflectionClass($message))->getShortName();
        EventLog::note(
            $this->log,
            EventLogEntry::SOURCE_RETRY,
            $event->willRetry() ? 'retry scheduled' : 'gave up',
            $contact,
            $messageId,
            $kind.', attempt '.$attempt.' failed: '.mb_substr($event->getThrowable()->getMessage(), 0, 300),
            !$event->willRetry()
        );
    }
}
