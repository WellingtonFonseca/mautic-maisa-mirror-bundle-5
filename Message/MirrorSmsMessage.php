<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Message;

/**
 * One Infobip SMS to mirror. Carries what the status event had (the handler needs no Infobip class and no extra query). Routed to the maisa_mirror transport.
 */
final class MirrorSmsMessage
{
    public function __construct(
        public readonly int $sendId,
        public readonly int $leadId,
        public readonly string $phone,
        public readonly string $text,
        public readonly bool $accepted,
        public readonly bool $test,
        public readonly ?string $sentAt,
    ) {
    }
}
