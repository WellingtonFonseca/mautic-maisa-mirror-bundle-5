<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Message;

/**
 * One DialogHSM message to mirror. Routed to the maisa_mirror transport, so the CRM calls never run on the DialogHSM worker's ack path.
 */
final class MirrorHsmMessage
{
    /**
     * @param array<mixed> $payloadData
     */
    public function __construct(
        public readonly int $leadId,
        public readonly int|string|null $queueLogId,
        public readonly string $templateName,
        public readonly string $apiKey,
        public readonly string $baseUrl,
        public readonly array $payloadData,
        public readonly ?string $wamid = null,
        public readonly ?int $numberId = null,
    ) {
    }
}
