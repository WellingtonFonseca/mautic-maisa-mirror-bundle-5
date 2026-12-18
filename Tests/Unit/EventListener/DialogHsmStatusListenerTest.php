<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use MauticPlugin\DialogHSMBundle\Entity\MessageLog;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\DialogHsmStatusListener;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorSubeventMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class DialogHsmStatusListenerTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];
    private int $publishedChecks = 0;

    private function listener(bool $published): DialogHsmStatusListener
    {
        $this->dispatched      = [];
        $this->publishedChecks = 0;
        $bus                   = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m): Envelope {
            $this->dispatched[] = $m;

            return new Envelope($m);
        });
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturnCallback(function () use ($published): bool {
            ++$this->publishedChecks;

            return $published;
        });

        return new DialogHsmStatusListener($bus, $this->createMock(LoggerInterface::class), $client);
    }

    private function update(DialogHsmStatusListener $l, string $wamid, string $status, bool $changed = true): void
    {
        $log = new MessageLog();
        $log->setWamid($wamid);
        $changes = $changed ? ['status' => ['old', $status]] : ['other' => [1, 2]];
        $l->preUpdate(new PreUpdateEventArgs($log, $this->createMock(EntityManagerInterface::class), $changes));
    }

    private function flush(DialogHsmStatusListener $l): void
    {
        $l->postFlush(new PostFlushEventArgs($this->createMock(EntityManagerInterface::class)));
    }

    public function testSubeventCarriesTheRealStatusTimeFromTheLog(): void
    {
        $l   = $this->listener(true);
        $log = new MessageLog();
        $log->setWamid('wamid.T');
        $log->setDateDelivered(new \DateTimeImmutable('2026-12-11 11:00:00.250', new \DateTimeZone('America/Sao_Paulo')));
        $log->setDateRead(new \DateTimeImmutable('2026-12-11T14:05:00.000Z'));
        $em = $this->createMock(EntityManagerInterface::class);
        $c1 = ['status' => ['sent', 'delivered']];
        $c2 = ['status' => ['delivered', 'read']];
        $l->preUpdate(new PreUpdateEventArgs($log, $em, $c1));
        $l->preUpdate(new PreUpdateEventArgs($log, $em, $c2));
        $this->flush($l);

        $this->assertSame('2026-12-11T14:00:00.250Z', $this->dispatched[0]->datetime);
        $this->assertSame('2026-12-11T14:05:00.000Z', $this->dispatched[1]->datetime);
    }

    public function testPreUpdateOnlyCollectsAndPostFlushQueuesOncePerStatus(): void
    {
        $l = $this->listener(true);
        $this->update($l, 'wamid.A', 'sent');
        $this->update($l, 'wamid.A', 'delivered');
        $this->assertSame([], $this->dispatched, 'nothing is queued before the flush ends');
        $this->assertSame(0, $this->publishedChecks);

        $this->flush($l);
        $this->assertSame(1, $this->publishedChecks, 'isPublished is checked once per flush');
        $this->assertCount(2, $this->dispatched);
        $this->assertContainsOnlyInstancesOf(MirrorSubeventMessage::class, $this->dispatched);

        $this->flush($l);
        $this->assertCount(2, $this->dispatched, 'pending is cleared after the flush');
    }

    public function testUnpublishedDropsPending(): void
    {
        $l = $this->listener(false);
        $this->update($l, 'wamid.B', 'read');
        $this->flush($l);
        $this->assertSame([], $this->dispatched);
        $this->assertSame(1, $this->publishedChecks);
    }

    public function testIgnoresUnmappedStatusEmptyWamidAndUnchangedStatus(): void
    {
        $l = $this->listener(true);
        $this->update($l, 'wamid.C', 'replied');
        $this->update($l, '', 'sent');
        $this->update($l, 'wamid.C', 'sent', false);
        $this->flush($l);
        $this->assertSame([], $this->dispatched, 'nothing is sent to the Mirror');
    }

    public function testUnmappedStatusIsLoggedAsSkippedAndNeverSent(): void
    {
        // Arrange
        $l = $this->listener(true);
        $this->update($l, 'wamid.C', 'replied');
        $steps = [];
        $repo  = $this->createMock(\MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntryRepository::class);
        $repo->method('record')->willReturnCallback(function ($now, $src, $step) use (&$steps): void {
            $steps[] = $step;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $ref = new \ReflectionProperty($l, 'log');
        $ref->setValue($l, new \MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog($em, $this->createMock(LoggerInterface::class)));

        // Act
        $this->flush($l);

        // Assert
        $this->assertSame([], $this->dispatched);
        $this->assertSame(['whatsapp status skipped'], $steps);
    }

    public function testPreFlushAndClearDropStatusesOfAFailedFlush(): void
    {
        $l = $this->listener(true);
        $this->update($l, 'wamid.D', 'sent');
        $l->preFlush(new PreFlushEventArgs($this->createMock(EntityManagerInterface::class)));
        $this->flush($l);
        $this->assertSame([], $this->dispatched);

        $this->update($l, 'wamid.D', 'failed');
        $l->onClear();
        $this->flush($l);
        $this->assertSame([], $this->dispatched);
    }
}
