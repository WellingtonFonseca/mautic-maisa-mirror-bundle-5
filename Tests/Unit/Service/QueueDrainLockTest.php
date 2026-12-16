<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use MauticPlugin\MauticMaisaMirrorBundle\Command\QueueDrainCommand;
use MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class QueueDrainLockTest extends TestCase
{
    private function lock(?Connection $c = null): QueueDrainLock
    {
        return new QueueDrainLock($c ?? $this->createMock(Connection::class), 'x_');
    }

    public function testHeldWhileLeaseIsInTheFuture(): void
    {
        $c = $this->createMock(Connection::class);
        $c->method('fetchOne')->willReturn('2026-01-01 10:05:00');
        $this->assertTrue($this->lock($c)->isHeld(new \DateTimeImmutable('2026-01-01 10:00:00')));
    }

    public function testNotHeldWhenLeaseExpired(): void
    {
        $c = $this->createMock(Connection::class);
        $c->method('fetchOne')->willReturn('2026-01-01 09:00:00');
        $this->assertFalse($this->lock($c)->isHeld(new \DateTimeImmutable('2026-01-01 10:00:00')));
    }

    public function testAcquireSetsLeaseEndAndReportsWinner(): void
    {
        $seen = null;
        $c = $this->createMock(Connection::class);
        $c->method('executeStatement')->willReturnCallback(function (string $sql, array $p = []) use (&$seen): int {
            if (str_starts_with($sql, 'UPDATE') && $p) {
                $seen = $p;

                return 1;
            }

            return 0;
        });
        $this->assertTrue($this->lock($c)->acquire(new \DateTimeImmutable('2026-01-01 10:00:00'), 360));
        $this->assertSame(['2026-01-01 10:06:00', '2026-01-01 10:00:00'], $seen);
    }

    public function testAcquireLosesWhenLeaseStillValid(): void
    {
        $c = $this->createMock(Connection::class);
        $c->method('executeStatement')->willReturn(0);
        $this->assertFalse($this->lock($c)->acquire(new \DateTimeImmutable(), 360));
    }

    public function testCommandDoesNotConsumeWhenAnotherDrainRuns(): void
    {
        $lock = $this->createMock(QueueDrainLock::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        $t = new CommandTester(new QueueDrainCommand($lock, '/nonexistent'));
        $this->assertSame(0, $t->execute([]));
        $this->assertStringContainsString('Another drain is running', $t->getDisplay());
    }

    public function testCommandReleasesLeaseEvenWhenConsumerFails(): void
    {
        $lock = $this->createMock(QueueDrainLock::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');
        $t = new CommandTester(new QueueDrainCommand($lock, sys_get_temp_dir())); // no bin/console there: consumer fails
        $this->assertSame(1, $t->execute([]));
    }
}
