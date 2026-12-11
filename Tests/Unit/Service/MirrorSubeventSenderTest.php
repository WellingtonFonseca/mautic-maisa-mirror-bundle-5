<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorSubeventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorSubeventSenderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $inserts = [];
    /** @var array<int, array<string, mixed>> */
    private array $posts = [];

    private function sender(MirrorEvent $event): MirrorSubeventSender
    {
        $this->inserts = $this->posts = [];
        $conn          = $this->createMock(Connection::class);
        $conn->method('insert')->willReturnCallback(function (string $t, array $row): int {
            $this->inserts[] = $row;

            return 1;
        });
        $meta = $this->createMock(ClassMetadata::class);
        $meta->method('getTableName')->willReturn('maisa_mirror_subevent');
        $eventRepo = $this->createMock(EntityRepository::class);
        $eventRepo->method('findOneBy')->willReturn($event);
        $subRepo = $this->createMock(EntityRepository::class);
        $subRepo->method('findBy')->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $em->method('getClassMetadata')->willReturn($meta);
        $em->method('getRepository')->willReturnCallback(fn (string $c) => MirrorEvent::class === $c ? $eventRepo : $subRepo);

        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn(true);
        $client->method('postToSetting')->willReturnCallback(function (string $key, array $body): array {
            $this->posts[] = [$key, $body];

            return ['status' => 200, 'body' => '{}'];
        });

        return new MirrorSubeventSender($em, $client, new NullLogger());
    }

    private function event(string $channel): MirrorEvent
    {
        $e = new MirrorEvent();
        $e->setWamid('wamid.S')->setChannel($channel)->setMirrorContactId(55)->setSortKey('SK')->setCompanyId('49')->setSourceChannel('mautic dialoghsm');
        $e->setStatus(MirrorEvent::STATUS_SENT);

        return $e;
    }

    public function testWhatsappSubeventSendsParentTypeAndRealDatetimeAndStoresIt(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->send('wamid.S', 'delivered', '2026-12-11T14:00:00.250Z');

        $body = $this->posts[0][1];
        $this->assertSame('whatsapp', $body['event']);
        $this->assertSame('2026-12-11T14:00:00.250Z', $body['datetime']);
        $this->assertSame('2026-12-11T14:00:00.250Z', $this->inserts[0]['event_datetime']);
        $this->assertSame('sent', $this->inserts[0]['status']);
    }

    public function testEmailParentEventTypeIsContactEmail(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_EMAIL));

        $s->send('wamid.S', 'delivered', '2026-12-11T14:00:00.250Z');

        $this->assertSame('contact-email', $this->posts[0][1]['event']);
    }

    public function testUnknownDatetimeIsOmittedNotInvented(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->send('wamid.S', 'read');

        $this->assertArrayNotHasKey('datetime', $this->posts[0][1]);
        $this->assertNull($this->inserts[0]['event_datetime']);
    }

    public function testRecordFailureStoresTheDatetime(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->recordFailure('wamid.S', 'read', 'gave up', '2026-12-11T14:05:00.000Z');

        $this->assertSame('failed', $this->inserts[0]['status']);
        $this->assertSame('2026-12-11T14:05:00.000Z', $this->inserts[0]['event_datetime']);
        $this->assertSame([], $this->posts);
    }

    public function testSmsSubeventSendsSmsParentTypeUppercaseStatusAndRealDatetime(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->send('sms:55', 'DELIVERED', '2026-12-11T14:00:00.250Z');

        $body = $this->posts[0][1];
        $this->assertSame('sms', $body['event']);
        $this->assertSame('DELIVERED', $body['message-status']);
        $this->assertSame('sms:55', $body['message-id']);
        $this->assertSame('2026-12-11T14:00:00.250Z', $body['datetime']);
        $this->assertSame('DELIVERED', $this->inserts[0]['message_status']);
    }

    public function testSmsUnknownStatusSendsNothing(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->send('sms:55', 'delivered');
        $s->send('sms:55', 'PENDING');

        $this->assertSame([], $this->posts);
    }

    public function testSmsRecordFailureStoresUppercaseStatus(): void
    {
        $s = $this->sender($this->event(MirrorEventSender::CHANNEL_DIALOGHSM));

        $s->recordFailure('sms:55', 'UNDELIVERED', 'event not found', '2026-12-11T14:05:00.000Z');

        $this->assertSame('failed', $this->inserts[0]['status']);
        $this->assertSame('UNDELIVERED', $this->inserts[0]['message_status']);
        $this->assertSame([], $this->posts);
    }
}
