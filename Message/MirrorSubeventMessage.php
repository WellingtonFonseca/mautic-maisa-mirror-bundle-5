<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Message;

/**
 * One status change (sent, delivered, read, failed) of a DialogHSM message to send to Mirror as a subevent. Routed to the maisa_mirror transport.
 */
final class MirrorSubeventMessage
{
    public function __construct(
        public readonly string $wamid,
        public readonly string $messageStatus,
        /** UTC ISO 8601 (ms) time of the status, taken when the webhook changed the log row; null = unknown */
        public readonly ?string $datetime = null,
    ) {
    }
}
