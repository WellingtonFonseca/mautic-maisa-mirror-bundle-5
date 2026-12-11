<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\MessageHandler;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends one Infobip SMS as an sms event. Accepted by Infobip = SENT, refused at send = FAILED. A test send (number screen, MCP) is sent too, marked as test.
 */
#[AsMessageHandler]
class MirrorSmsMessageHandler
{
    public const TEST_PREFIX = '[TESTE] ';

    public function __construct(private MirrorEventSender $sender)
    {
    }

    public function __invoke(MirrorSmsMessage $message): void
    {
        $text = ($message->test ? self::TEST_PREFIX : '').$message->text;
        $sms  = [
            'phone'      => $message->phone,
            'body'       => $text,
            'lastStatus' => $message->accepted ? 'SENT' : 'FAILED',
            'metadata'   => $message->test ? ['test' => true] : new \stdClass(),
        ];
        $sentAt = null === $message->sentAt ? null : new \DateTimeImmutable($message->sentAt);

        $this->sender->send($message->leadId, 'sms:'.$message->sendId, $text, MirrorEventSender::CHANNEL_SMS, null, $sentAt, $sms, $message->sendId);
    }
}
