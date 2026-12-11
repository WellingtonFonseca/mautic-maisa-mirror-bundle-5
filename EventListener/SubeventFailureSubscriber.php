<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * A MirrorSubeventMessage that ran out of retries (its event never became ready) is recorded as a failed subevent with the reason.
 */
class SubeventFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(private MirrorSubeventSender $sender)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onFailed'];
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$message instanceof MirrorSubeventMessage) {
            return;
        }

        try {
            $this->sender->recordFailure($message->wamid, $message->messageStatus, 'sem evento no Mirror para esta mensagem: '.$event->getThrowable()->getMessage(), $message->datetime ?? null);
        } catch (\Throwable) {
            // the failure is already in the messenger failure log
        }
    }
}
