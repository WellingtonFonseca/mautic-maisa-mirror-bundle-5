<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailStatEvent;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\EmailStatSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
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

    private function subscriber(bool $published = true, bool $busFails = false, bool $clientFails = false): EmailStatSubscriber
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

        return new EmailStatSubscriber($client, $bus, new NullLogger());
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
}
