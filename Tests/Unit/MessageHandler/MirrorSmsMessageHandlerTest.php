<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\MessageHandler;

use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorSmsMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorSmsMessageHandlerTest extends TestCase
{
    /** @return array<int, mixed> args of MirrorEventSender::send */
    private function handle(MirrorSmsMessage $m): array
    {
        $args   = [];
        $sender = $this->createMock(MirrorEventSender::class);
        $sender->expects($this->once())->method('send')->willReturnCallback(function (...$a) use (&$args): void {
            $args = $a;
        });
        (new MirrorSmsMessageHandler($sender))($m);

        return $args;
    }

    public function testAcceptedSmsIsSentAsSmsEventWithStatusSentAndSendId(): void
    {
        $a = $this->handle(new MirrorSmsMessage(55, 367, '5511999', 'Oi aluno', true, false, '2026-12-11T10:00:00-03:00'));

        $this->assertSame(367, $a[0]);
        $this->assertSame('sms:55', $a[1]);
        $this->assertSame('Oi aluno', $a[2]);
        $this->assertSame(MirrorEventSender::CHANNEL_SMS, $a[3]);
        $this->assertSame('2026-12-11T10:00:00-03:00', $a[5]->format(\DATE_ATOM));
        $this->assertSame('SENT', $a[6]['lastStatus']);
        $this->assertSame('5511999', $a[6]['phone']);
        $this->assertSame('Oi aluno', $a[6]['body']);
        $this->assertEquals(new \stdClass(), $a[6]['metadata']);
        $this->assertSame(55, $a[7]);
    }

    public function testRefusedSmsIsFailed(): void
    {
        $a = $this->handle(new MirrorSmsMessage(56, 367, '5511999', 'x', false, false, null));

        $this->assertSame('FAILED', $a[6]['lastStatus']);
        $this->assertNull($a[5]);
    }

    public function testTestSendIsMarkedAsTestInTextAndMetadata(): void
    {
        $a = $this->handle(new MirrorSmsMessage(57, 367, '5511999', 'Oi', true, true, null));

        $this->assertSame('[TESTE] Oi', $a[2]);
        $this->assertSame('[TESTE] Oi', $a[6]['body']);
        $this->assertSame(['test' => true], $a[6]['metadata']);
    }
}
