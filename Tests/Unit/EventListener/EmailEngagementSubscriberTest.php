<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailOpenEvent;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Event\PageHitEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\EmailEngagementSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class EmailEngagementSubscriberTest extends TestCase
{
    /** @var array<int, object> */
    private array $queued = [];

    private function subscriber(bool $published = true, ?Stat $found = null, ?MirrorEvent $parent = new MirrorEvent(), bool $busFails = false): EmailEngagementSubscriber
    {
        $this->queued = [];
        $client       = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn($published);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m) use ($busFails): Envelope {
            if ($busFails) {
                throw new \RuntimeException('queue down');
            }
            $this->queued[] = $m;

            return new Envelope($m);
        });
        $statRepo = $this->createMock(ObjectRepository::class);
        $statRepo->method('findOneBy')->willReturn($found);
        $eventRepo = $this->createMock(ObjectRepository::class);
        $eventRepo->method('findOneBy')->willReturn($parent);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $c) => Stat::class === $c ? $statRepo : $eventRepo);

        return new EmailEngagementSubscriber($client, $bus, $em, new NullLogger());
    }

    private function stat(bool $lead = true, string $source = 'email'): Stat
    {
        $s = new Stat();
        $s->setTrackingHash('HASH');
        $s->setSource($source);
        $s->setDateSent(new \DateTime('now', new \DateTimeZone('UTC')));
        if ($lead) {
            $s->setLead(new Lead());
        }

        return $s;
    }

    private function open(Stat $stat, bool $first = true): EmailOpenEvent
    {
        $request = new \Symfony\Component\HttpFoundation\Request();

        return new EmailOpenEvent($stat, $request, $first);
    }

    /** @param array<string, mixed> $data */
    private function hit(array $data): PageHitEvent
    {
        $hit = new Hit();
        $hit->setDateHit(new \DateTime('2026-12-18 10:00:00', new \DateTimeZone('UTC')));
        $event = $this->createMock(PageHitEvent::class);
        $event->method('getClickthroughData')->willReturn($data);
        $event->method('getHit')->willReturn($hit);

        return $event;
    }

    public function testFirstOpenQueuesOneOpenedSubevent(): void
    {
        $sub = $this->subscriber();

        $sub->onOpen($this->open($this->stat()));

        $this->assertCount(1, $this->queued);
        $this->assertInstanceOf(MirrorSubeventMessage::class, $this->queued[0]);
        $this->assertSame('email:HASH', $this->queued[0]->wamid);
        $this->assertSame('opened', $this->queued[0]->messageStatus);
    }

    public function testRepeatedOpenQueuesNothing(): void
    {
        $sub = $this->subscriber();

        $sub->onOpen($this->open($this->stat(), first: false));

        $this->assertSame([], $this->queued);
    }

    public function testOpenIsIgnoredForN8nStatNoLeadOrUnpublished(): void
    {
        $this->subscriber()->onOpen($this->open($this->stat(source: 'n8n-dispatch')));
        $a = $this->queued;
        $this->subscriber()->onOpen($this->open($this->stat(lead: false)));
        $b = $this->queued;
        $this->subscriber(published: false)->onOpen($this->open($this->stat()));

        $this->assertSame([], array_merge($a, $b, $this->queued));
    }

    public function testOpenOfOldStatWithoutParentEventIsDropped(): void
    {
        $stat = $this->stat();
        $stat->setDateSent(new \DateTime('-2 hours', new \DateTimeZone('UTC')));

        $this->subscriber(parent: null)->onOpen($this->open($stat));

        $this->assertSame([], $this->queued);
    }

    public function testBusFailureOnOpenNeverThrows(): void
    {
        $this->subscriber(busFails: true)->onOpen($this->open($this->stat()));

        $this->assertSame([], $this->queued);
    }

    public function testEmailLinkClickQueuesClickedSubeventWithHitTime(): void
    {
        $sub = $this->subscriber(found: $this->stat());

        $sub->onHit($this->hit(['stat' => 'HASH', 'channel' => ['email' => 5]]));

        $this->assertCount(1, $this->queued);
        $this->assertSame('clicked', $this->queued[0]->messageStatus);
        $this->assertSame('email:HASH', $this->queued[0]->wamid);
        $this->assertStringStartsWith('2026-12-18T10:00:00', (string) $this->queued[0]->datetime);
    }

    public function testClickRecognisedBySourceEmailToo(): void
    {
        $sub = $this->subscriber(found: $this->stat());

        $sub->onHit($this->hit(['stat' => 'HASH', 'source' => ['email', 5]]));

        $this->assertCount(1, $this->queued);
    }

    public function testHitThatIsNotAnEmailLinkQueuesNothing(): void
    {
        $sub = $this->subscriber(found: $this->stat());

        $sub->onHit($this->hit(['stat' => 'HASH', 'channel' => ['sms' => 5]]));
        $sub->onHit($this->hit([]));

        $this->assertSame([], $this->queued);
    }

    public function testClickOfUnknownOrN8nStatQueuesNothing(): void
    {
        $this->subscriber(found: null)->onHit($this->hit(['stat' => 'HASH', 'channel' => ['email' => 5]]));
        $a = $this->queued;
        $this->subscriber(found: $this->stat(source: 'n8n-dispatch'))->onHit($this->hit(['stat' => 'HASH', 'channel' => ['email' => 5]]));

        $this->assertSame([], array_merge($a, $this->queued));
    }
}
