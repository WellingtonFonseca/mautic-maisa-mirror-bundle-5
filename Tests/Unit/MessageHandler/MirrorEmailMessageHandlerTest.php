<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorEmailMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorEmailMessageHandlerTest extends TestCase
{
    /** @var array<int, object> */
    private array $queued = [];

    private function handle(?Stat $stat, bool $expectSend, string $parentStatus = MirrorEvent::STATUS_SENT, bool $busFails = false): void
    {
        $this->queued = [];
        $statRepo = $this->createMock(ObjectRepository::class);
        $statRepo->method('find')->willReturn($stat);
        $parent = new MirrorEvent();
        $parent->setStatus($parentStatus);
        $eventRepo = $this->createMock(ObjectRepository::class);
        $eventRepo->method('findOneBy')->willReturn($parent);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $c) => Stat::class === $c ? $statRepo : $eventRepo);

        $sender   = $this->createMock(MirrorEventSender::class);
        $renderer = $this->createMock(EmailMessageRenderer::class);
        if ($expectSend) {
            $renderer->method('render')->willReturn(['subject' => 'Subj', 'email' => 'a@b.com']);
            $sender->expects($this->once())->method('send')
                ->with(367, 'email:HASH', 'Subj', MirrorEventSender::CHANNEL_EMAIL, ['subject' => 'Subj', 'email' => 'a@b.com']);
        } else {
            $sender->expects($this->never())->method('send');
        }
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m) use ($busFails): Envelope {
            if ($busFails) {
                throw new \RuntimeException('queue down');
            }
            $this->queued[] = $m;

            return new Envelope($m);
        });

        $h = new MirrorEmailMessageHandler($em, $sender, $renderer, $bus, new NullLogger());
        $h(new MirrorEmailMessage(1));
    }

    private function stat(bool $failed = false, bool $lead = true, string $hash = 'HASH'): Stat
    {
        $stat = new Stat();
        if ($lead) {
            $l = new Lead();
            (new \ReflectionProperty(Lead::class, 'id'))->setValue($l, 367);
            $stat->setLead($l);
        }
        $stat->setTrackingHash($hash);
        $stat->setIsFailed($failed);
        $stat->setDateSent(new \DateTime('2026-12-18 10:00:00', new \DateTimeZone('UTC')));

        return $stat;
    }

    /** @return array<int, string> statuses of the queued subevents */
    private function queuedStatuses(): array
    {
        return array_map(fn (MirrorSubeventMessage $m) => $m->messageStatus, $this->queued);
    }

    public function testDeliveredStatIsSentAsEmailEventWithTrackingHashMessageId(): void
    {
        $this->handle($this->stat(), true);
    }

    public function testSentParentQueuesSentAndDeliveredSubevents(): void
    {
        $this->handle($this->stat(), true);

        $this->assertSame(['sent', 'delivered'], $this->queuedStatuses());
        $this->assertSame('email:HASH', $this->queued[0]->wamid);
    }

    public function testStatBouncedInsideTheDelayStillSendsParentThenOnlyBounced(): void
    {
        $this->handle($this->stat(failed: true), true);

        $this->assertSame(['bounced'], $this->queuedStatuses());
    }

    public function testFailedParentQueuesNoSubevents(): void
    {
        $this->handle($this->stat(), true, MirrorEvent::STATUS_FAILED);

        $this->assertSame([], $this->queued);
    }

    public function testBusFailureAfterTheParentIsStoredNeverThrows(): void
    {
        $this->handle($this->stat(), true, MirrorEvent::STATUS_SENT, busFails: true);

        $this->assertSame([], $this->queued);
    }

    public function testDeletedStatIsSkipped(): void
    {
        $this->handle(null, false);
        $this->assertSame([], $this->queued);
    }

    public function testStatWithoutLeadIsSkipped(): void
    {
        $this->handle($this->stat(lead: false), false);
        $this->assertSame([], $this->queued);
    }

    public function testStatWithoutTrackingHashIsSkipped(): void
    {
        $this->handle($this->stat(hash: ''), false);
        $this->assertSame([], $this->queued);
    }

    public function testN8nDispatchStatQueuedBeforeTheSkipIsDropped(): void
    {
        $stat = $this->stat();
        $stat->setSource('n8n-dispatch');
        $this->handle($stat, false);
        $this->assertSame([], $this->queued);
    }
}
