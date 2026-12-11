<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Message;

/**
 * One Mautic email stat (email_stats row, one send to one contact) to mirror. Routed to the maisa_mirror transport, with a delay.
 */
final class MirrorEmailMessage
{
    public function __construct(public readonly int $statId)
    {
    }
}
