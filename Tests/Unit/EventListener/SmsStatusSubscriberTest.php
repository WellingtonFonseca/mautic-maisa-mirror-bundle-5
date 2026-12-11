<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use MauticPlugin\MauticMaisaMirrorBundle\EventListener\SmsStatusSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSmsMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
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

    private function event(string $source = 'send', string $old = 'pending', string $new = 'sent', ?int $contact = 367, ?int $sendId = 55, string $sendSource = 'campaign'): object
    {
        $send = new class($sendSource) {
            public function __construct(private string $source)
            {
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

    public function testLaterStatusesAreNotQueuedHere(): void
    {
        $s = $this->subscriber();
        $s->onStatusChanged($this->event(source: 'callback', old: 'sent', new: 'delivered'));
        $s->onStatusChanged($this->event(old: 'sent', new: 'failed'));
        $s->onStatusChanged($this->event(new: 'delivered'));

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
}
