<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\EventListener\SmsStatusSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class SmsStatusSubscriberTest extends TestCase
{
    /** @var array<int, object> */
    private array $dispatched = [];

    private function subscriber(bool $published = true, bool $busFails = false): SmsStatusSubscriber
    {
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn($published);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m) use ($busFails): Envelope {
            if ($busFails) {
                throw new \RuntimeException('queue down');
            }
            $this->dispatched[] = $m;

            return new Envelope($m);
        });

        return new SmsStatusSubscriber($client, $bus, new NullLogger());
    }

    private function event(string $source = 'send', string $old = 'pending', string $new = 'sent', ?int $contact = 367, ?int $sendId = 55, string $sendSource = 'campaign', array $report = []): object
    {
        $send = new class($sendSource, $report) {
            public function __construct(private string $source, private array $report)
            {
            }

            public function getReport(): array
            {
                return $this->report;
            }

            public function getText(): string
            {
                return 'Oi aluno';
            }

            public function getSource(): string
            {
                return $this->source;
            }
        };

        return new class($source, $old, $new, $contact, $sendId, $send) {
            public function __construct(private string $source, private string $old, private string $new, private ?int $contact, private ?int $sendId, private object $send)
            {
            }

            public function getSource(): string
            {
                return $this->source;
            }

            public function getOldStatus(): string
            {
                return $this->old;
            }

            public function getNewStatus(): string
            {
                return $this->new;
            }

            public function getContactId(): ?int
            {
                return $this->contact;
            }

            public function getSendId(): ?int
            {
                return $this->sendId;
            }

            public function getPhone(): string
            {
                return '5511999';
            }

            public function getSend(): object
            {
                return $this->send;
            }

            public function getOccurredAt(): \DateTimeInterface
            {
                return new \DateTimeImmutable('2026-12-11T10:00:00-03:00');
            }
        };
    }

    public function testSubscribesToInfobipStatusEventByName(): void
    {
        $this->assertArrayHasKey('mautic.infobip.sms_status_changed', SmsStatusSubscriber::getSubscribedEvents());
    }

    public function testAcceptedSendQueuesOneMessage(): void
    {
        $this->subscriber()->onStatusChanged($this->event());

        $this->assertCount(1, $this->dispatched);
        $this->assertEquals(new MirrorSmsMessage(55, 367, '5511999', 'Oi aluno', true, false, '2026-12-11T10:00:00-03:00'), $this->dispatched[0]);
    }

    public function testRefusedSendQueuesFailedMessage(): void
    {
        $this->subscriber()->onStatusChanged($this->event(new: 'failed'));

        $this->assertFalse($this->dispatched[0]->accepted);
    }

    public function testTestSendIsFlaggedAsTest(): void
    {
        $this->subscriber()->onStatusChanged($this->event(sendSource: 'test'));

        $this->assertTrue($this->dispatched[0]->test);
    }

    public function testSendWithoutContactIsSkipped(): void
    {
        $this->subscriber()->onStatusChanged($this->event(contact: null));

        $this->assertSame([], $this->dispatched);
    }

    public function testDeliveredCallbackQueuesDeliveredSubevent(): void
    {
        $this->subscriber()->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'delivered'));

        $this->assertCount(1, $this->dispatched);
        $this->assertEquals(new MirrorSubeventMessage('sms:55', 'DELIVERED', '2026-12-11T13:00:00.000Z'), $this->dispatched[0]);
    }

    /** @return array<string, array{string, string}> */
    public static function failedReports(): array
    {
        return ['undelivered' => ['undelivered', 'UNDELIVERED'], 'expired' => ['expired', 'UNDELIVERED'], 'rejected' => ['rejected', 'FAILED']];
    }

    #[DataProvider('failedReports')]
    public function testFailedCallbackMapsReportState(string $state, string $expected): void
    {
        $this->subscriber()->onStatusChanged($this->event(source: 'recover', old: 'sent', new: 'failed', report: ['state' => $state]));

        $this->assertCount(1, $this->dispatched);
        $this->assertSame($expected, $this->dispatched[0]->messageStatus);
        $this->assertSame('sms:55', $this->dispatched[0]->wamid);
    }

    public function testFailedWithUnknownReportQueuesNothing(): void
    {
        $this->subscriber()->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'failed', report: ['state' => 'weird']));
        $this->subscriber()->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'failed'));

        $this->assertSame([], $this->dispatched);
    }

    public function testPendingAndNotSentQueueNothing(): void
    {
        $s = $this->subscriber();
        $s->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'pending'));
        $s->onStatusChanged($this->event(source: 'callback', old: 'pending', new: 'not_sent'));

        $this->assertSame([], $this->dispatched);
    }

    public function testCallbackWithoutContactOrSendIdIsDropped(): void
    {
        $s = $this->subscriber();
        $s->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'delivered', contact: null));
        $s->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'delivered', sendId: null));

        $this->assertSame([], $this->dispatched);
    }

    public function testUnpublishedIntegrationQueuesNoSubevent(): void
    {
        $this->subscriber(published: false)->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'delivered'));

        $this->assertSame([], $this->dispatched);
    }

    public function testUnpublishedIntegrationQueuesNothing(): void
    {
        $this->subscriber(published: false)->onStatusChanged($this->event());

        $this->assertSame([], $this->dispatched);
    }

    public function testQueueFailureNeverThrows(): void
    {
        $this->subscriber(busFails: true)->onStatusChanged($this->event());

        $this->assertSame([], $this->dispatched);
    }

    public function testN8nSendIsIgnoredForParentAndSubevents(): void
    {
        $sub = $this->subscriber();
        $sub->onStatusChanged($this->event(sendSource: 'n8n'));
        $sub->onStatusChanged($this->event(source: 'webhook', old: 'sent', new: 'delivered', sendSource: 'n8n'));

        $this->assertCount(0, $this->dispatched);
    }

    public function testN8nDispatchStepSendIsStillMirrored(): void
    {
        $this->subscriber()->onStatusChanged($this->event(sendSource: 'n8n-dispatch'));

        $this->assertCount(1, $this->dispatched);
    }
}
