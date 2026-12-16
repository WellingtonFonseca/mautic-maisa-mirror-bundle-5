<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Stat;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\EmailStatSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Loads the Stat of a send and sends it as an email event. A stat that is gone (core deletes it when the transport failed) or marked failed was never delivered: skipped.
 */
#[AsMessageHandler]
class MirrorEmailMessageHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MirrorEventSender $sender,
        private EmailMessageRenderer $renderer,
    ) {
    }

    public function __invoke(MirrorEmailMessage $message): void
    {
        // No catch: an error before the claim must reach the messenger retry_strategy. MirrorEventSender::send() catches the ones after its claim.
        $stat = $this->em->getRepository(Stat::class)->find($message->statId);
        if (!$stat instanceof Stat || $stat->isFailed() || null === $stat->getLead() || '' === (string) $stat->getTrackingHash()
            // Queued before the subscriber skipped this source (deploy order): n8n registers these itself
            || EmailStatSubscriber::SKIP_SOURCE === $stat->getSource()) {
            return;
        }

        $block = $this->renderer->render($stat);
        $this->sender->send((int) $stat->getLead()->getId(), 'email:'.$stat->getTrackingHash(), (string) $block['subject'], MirrorEventSender::CHANNEL_EMAIL, $block, $stat->getDateSent());
    }
}
