<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Listens to DialogHSM without touching it (the plugin stays optional): every SendWhatsAppMessage, alone or inside a SendWhatsAppDirectBatchMessage (broadcast and campaign batches; the batch handler calls the
 * send handler directly, so no per-item event exists) that the worker handled and that 360dialog accepted goes to the Mirror CRM. The message carries the payload
 * that was sent; the log row it produced carries the wamid.
 */
class DialogHsmMessageSubscriber implements EventSubscriberInterface
{
    private const MESSAGE  = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppMessage';
    private const BATCH   = 'MauticPlugin\\DialogHSMBundle\\Message\\SendWhatsAppDirectBatchMessage';
    private const LOG      = 'MauticPlugin\\DialogHSMBundle\\Entity\\MessageLog';
    private const STATUSES = ['pending_webhook', 'sent'];

    public function __construct(
        private EntityManagerInterface $em,
        private MirrorEventSender $sender,
        private HsmMessageRenderer $renderer,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageHandledEvent::class => 'onHandled'];
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (self::BATCH === $message::class) {
            foreach ($message->items as $item) {
                $this->mirror($item);
            }
        } elseif (self::MESSAGE === $message::class) {
            $this->mirror($message);
        }
    }

    private function mirror(object $message): void
    {
        try {
            $repo = $this->em->getRepository(self::LOG);
            $log  = null !== $message->queueLogId ? $repo->find($message->queueLogId) : null;
            $log ??= $repo->findOneBy(['leadId' => $message->leadId, 'templateName' => $message->templateName], ['id' => 'DESC']);
            if (null === $log) {
                return;
            }
            // The handler changed the row after it was loaded: read it again before looking at status and wamid
            $this->em->refresh($log);
            if (!in_array($log->getStatus(), self::STATUSES, true) || '' === (string) $log->getWamid()) {
                return;
            }

            $text = $this->renderer->render($message->apiKey, $message->baseUrl, $message->templateName, $message->payloadData);
            $this->sender->send($message->leadId, (string) $log->getWamid(), $text);
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not send the event', ['lead' => $message->leadId, 'error' => $e->getMessage()]);
        }
    }
}
