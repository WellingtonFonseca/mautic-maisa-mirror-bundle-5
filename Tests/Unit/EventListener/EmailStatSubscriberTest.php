<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailStatEvent;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\EmailStatSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class EmailStatSubscriberTest extends TestCase
{
    /** @var array<int, array{0: object, 1: array<object>}> */
    private array $dispatched = [];

    private function subscriber(bool $published = true, bool $busFails = false, bool $clientFails = false, ?MirrorEvent $parent = new MirrorEvent()): EmailStatSubscriber
    {
        $client = $this->createMock(ContactSearchClient::class);
        if ($clientFails) {
            $client->method('isPublished')->willThrowException(new \RuntimeException('db'));
        } else {
            $client->method('isPublished')->willReturn($published);
        }
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m, array $stamps = []) use ($busFails): Envelope {
            if ($busFails) {
                throw new \RuntimeException('queue down');
            }
            $this->dispatched[] = [$m, $stamps];

            return new Envelope($m);
        });

        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('findOneBy')->willReturn($parent);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return new EmailStatSubscriber($client, $bus, $em, new NullLogger());
    }

    private function stat(?int $id, bool $lead = true): Stat
    {
        $stat = new Stat();
        if ($lead) {
            $stat->setLead(new Lead());
        }
        if (null !== $id) {
            (new \ReflectionProperty(Stat::class, 'id'))->setValue($stat, $id);
        }

        return $stat;
    }

    /** Core: PRE with id 0, then the ORM assigns ids, then POST. */
    private function save(EmailStatSubscriber $sub, Stat $stat, int $newId): void
    {
        $event = new EmailStatEvent([$stat]);
        $sub->onPreSave($event);
        (new \ReflectionProperty(Stat::class, 'id'))->setValue($stat, $newId);
        $sub->onPostSave($event);
    }

    public function testNewStatQueuesOneDelayedMessage(): void
    {
        $sub = $this->subscriber();
        $this->save($sub, $this->stat(null), 55);

        $this->assertCount(1, $this->dispatched);
        $this->assertEquals(new MirrorEmailMessage(55), $this->dispatched[0][0]);
        $delay = $this->dispatched[0][1][0];
        $this->assertInstanceOf(DelayStamp::class, $delay);
        $this->assertSame(EmailStatSubscriber::DELAY_MS, $delay->getDelay());
    }

    public function testResaveOfExistingStatIsNotASendAndQueuesNothing(): void
    {
        $sub  = $this->subscriber();
        $stat = $this->stat(55);
        $event = new EmailStatEvent([$stat]);
        $sub->onPreSave($event);
        $sub->onPostSave($event);

        $this->assertSame([], $this->dispatched);
    }

    public function testSameStatSavedTwiceQueuesOnlyOnce(): void
    {
        $sub  = $this->subscriber();
        $stat = $this->stat(null);
        $this->save($sub, $stat, 9);
        $sub->onPostSave(new EmailStatEvent([$stat]));

        $this->assertCount(1, $this->dispatched);
    }

    public function testUnpublishedIntegrationQueuesNothing(): void
    {
        $this->save($this->subscriber(published: false), $this->stat(null), 5);

        $this->assertSame([], $this->dispatched);
    }

    public function testStatWithoutLeadIsIgnored(): void
    {
        $this->save($this->subscriber(), $this->stat(null, lead: false), 5);

        $this->assertSame([], $this->dispatched);
    }

    public function testBusFailureNeverBreaksTheSend(): void
    {
        $this->save($this->subscriber(busFails: true), $this->stat(null), 5);
        $this->assertSame([], $this->dispatched);
    }

    public function testClientErrorNeverBreaksTheSend(): void
    {
        $this->save($this->subscriber(clientFails: true), $this->stat(null), 5);
        $this->assertSame([], $this->dispatched);
    }

    public function testN8nDispatchStatIsNotMirrored(): void
    {
        $sub  = $this->subscriber();
        $stat = $this->stat(0);
        $stat->setSource('n8n-dispatch');
        $this->save($sub, $stat, 77);

        $this->assertCount(0, $this->dispatched);
    }

    public function testOtherSourceStatIsStillMirrored(): void
    {
        $sub  = $this->subscriber();
        $stat = $this->stat(0);
        $stat->setSource('email');
        $this->save($sub, $stat, 78);

        $this->assertCount(1, $this->dispatched);
    }

    private function resave(EmailStatSubscriber $sub, Stat $stat): void
    {
        $event = new EmailStatEvent([$stat]);
        $sub->onPreSave($event);
        $sub->onPostSave($event);
    }

    private function failedStat(int $id = 55): Stat
    {
        $stat = $this->stat($id);
        $stat->setTrackingHash('HASH');
        $stat->setIsFailed(true);
        $stat->setDateSent(new \DateTime('now', new \DateTimeZone('UTC')));
        $stat->setOpenDetails(['bounces' => [['datetime' => '2026-12-18 10:05:00', 'reason' => 'x']]]);

        return $stat;
    }

    public function testWebhookBounceOfOldStatQueuesOneBouncedSubeventWithBounceTime(): void
    {
        $sub = $this->subscriber();
        $this->resave($sub, $this->failedStat());

        $this->assertCount(1, $this->dispatched);
        $msg = $this->dispatched[0][0];
        $this->assertInstanceOf(MirrorSubeventMessage::class, $msg);
        $this->assertSame('email:HASH', $msg->wamid);
        $this->assertSame('bounced', $msg->messageStatus);
        $this->assertStringStartsWith('2026-12-18T10:05:00', (string) $msg->datetime);
    }

    public function testSameBounceSavedTwiceQueuesOnlyOnce(): void
    {
        $sub  = $this->subscriber();
        $stat = $this->failedStat();
        $this->resave($sub, $stat);
        $this->resave($sub, $stat);

        $this->assertCount(1, $this->dispatched);
    }

    public function testBounceIsIgnoredWhenUnpublishedOrN8nOrNotFailed(): void
    {
        $this->resave($this->subscriber(published: false), $this->failedStat());
        $n8n = $this->failedStat(56);
        $n8n->setSource('n8n-dispatch');
        $this->resave($this->subscriber(), $n8n);
        $ok = $this->failedStat(57);
        $ok->setIsFailed(false);
        $this->resave($this->subscriber(), $ok);

        $this->assertSame([], $this->dispatched);
    }

    public function testBounceOfStatSentLongAgoWithNoParentEventIsDropped(): void
    {
        $stat = $this->failedStat();
        $stat->setDateSent(new \DateTime('-2 hours', new \DateTimeZone('UTC')));
        $this->resave($this->subscriber(parent: null), $stat);

        $this->assertSame([], $this->dispatched);
    }

    public function testBounceInsideTheParentWindowIsQueuedEvenWithoutParentYet(): void
    {
        $this->resave($this->subscriber(parent: null), $this->failedStat());

        $this->assertCount(1, $this->dispatched);
    }

    public function testBusFailureOnBounceNeverThrows(): void
    {
        $this->resave($this->subscriber(busFails: true), $this->failedStat());

        $this->assertSame([], $this->dispatched);
    }
}
