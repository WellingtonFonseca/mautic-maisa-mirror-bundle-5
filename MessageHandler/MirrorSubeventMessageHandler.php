<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class MirrorSubeventMessageHandler
{
    public function __construct(private MirrorSubeventSender $sender)
    {
    }

    public function __invoke(MirrorSubeventMessage $message): void
    {
        $this->sender->send($message->wamid, $message->messageStatus, $message->datetime ?? null);
    }
}
