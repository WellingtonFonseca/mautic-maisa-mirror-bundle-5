<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Finds the DialogHSM log row of the message (it carries the wamid), renders the text that was sent and sends the event to the Mirror CRM.
 */
#[AsMessageHandler]
class MirrorHsmMessageHandler
{
    private const LOG      = 'MauticPlugin\\DialogHSMBundle\\Entity\\MessageLog';
    // A wamid exists once the message was accepted; delivered/read mean it was sent too. Not these:
    private const NUMBER   = 'MauticPlugin\\DialogHSMBundle\\Entity\\WhatsAppNumber';
    private const EXCLUDED = ['failed', 'dlq', 'invalid', 'queued'];

    public function __construct(
        private EntityManagerInterface $em,
        private MirrorEventSender $sender,
        private HsmMessageRenderer $renderer,
    ) {
    }

    public function __invoke(MirrorHsmMessage $message): void
    {
        // No catch: an error before the claim must reach the messenger retry_strategy. MirrorEventSender::send() catches the ones after its claim.
        $repo = $this->em->getRepository(self::LOG);
        // queueLogId can be a UUID string: only a numeric one is a row id
        $log  = null !== $message->wamid && '' !== $message->wamid ? $repo->findOneBy(['wamid' => $message->wamid], ['id' => 'DESC']) : null;
        $log ??= null !== $message->queueLogId && ctype_digit((string) $message->queueLogId) ? $repo->find((int) $message->queueLogId) : null;
        // a wamid that matches no log never falls back to the newest log of the lead
        $log ??= null !== $message->wamid ? null : $repo->findOneBy(['leadId' => $message->leadId, 'templateName' => $message->templateName], ['id' => 'DESC']);
        if (null === $log) {
            return;
        }
        $this->em->refresh($log);
        $status = (string) $log->getStatus();
        if ('' === $status || in_array($status, self::EXCLUDED, true) || '' === (string) $log->getWamid()) {
            return;
        }

        $apiKey  = $message->apiKey;
        $baseUrl = $message->baseUrl;
        // direct send (n8n-dispatch): the message carries no credentials, only the number id; DialogHSM stays optional (class name as string)
        if ('' === $apiKey && null !== $message->numberId && class_exists(self::NUMBER)) {
            $number = $this->em->getRepository(self::NUMBER)->find($message->numberId);
            $apiKey  = (string) $number?->getApiKey();
            $baseUrl = (string) $number?->getBaseUrl();
        }

        $text = $this->renderer->render($apiKey, $baseUrl, $message->templateName, $message->payloadData);
        $this->sender->send($message->leadId, (string) $log->getWamid(), $text, MirrorEventSender::CHANNEL_DIALOGHSM, null, $log->getDateSent());
    }
}
