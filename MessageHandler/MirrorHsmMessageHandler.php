<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Finds the DialogHSM log row of the message (it carries the wamid), renders the text that was sent and sends the event to the Mirror CRM.
 */
#[AsMessageHandler]
class MirrorHsmMessageHandler
{
    private const LOG      = 'MauticPlugin\\DialogHSMBundle\\Entity\\MessageLog';
    private const STATUSES = ['pending_webhook', 'sent'];

    public function __construct(
        private EntityManagerInterface $em,
        private MirrorEventSender $sender,
        private HsmMessageRenderer $renderer,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(MirrorHsmMessage $message): void
    {
        try {
            $repo = $this->em->getRepository(self::LOG);
            // queueLogId can be a UUID string: only a numeric one is a row id
            $log  = null !== $message->queueLogId && ctype_digit((string) $message->queueLogId) ? $repo->find((int) $message->queueLogId) : null;
            $log ??= $repo->findOneBy(['leadId' => $message->leadId, 'templateName' => $message->templateName], ['id' => 'DESC']);
            if (null === $log) {
                return;
            }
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
