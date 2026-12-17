<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use MauticPlugin\MauticMaisaMirrorBundle\Command\QueueDrainCommand;
use MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class QueueDrainLockTest extends TestCase
{
    private function conn(bool $tableExists = true): Connection
    {
        $sm = $this->createMock(AbstractSchemaManager::class);
        $sm->method('tablesExist')->willReturn($tableExists);
        $c = $this->createMock(Connection::class);
        $c->method('createSchemaManager')->willReturn($sm);

        return $c;
    }

    private function lock(?Connection $c = null): QueueDrainLock
    {
        return new QueueDrainLock($c ?? $this->conn(), 'x_');
    }

    public function testHeldWhileLeaseIsInTheFuture(): void
    {
        $c = $this->conn();
        $c->method('fetchOne')->willReturn('2026-01-01 10:05:00');
        $this->assertTrue($this->lock($c)->isHeld(new \DateTimeImmutable('2026-01-01 10:00:00')));
    }

    public function testNotHeldWhenLeaseExpired(): void
    {
        $c = $this->conn();
        $c->method('fetchOne')->willReturn('2026-01-01 09:00:00');
        $this->assertFalse($this->lock($c)->isHeld(new \DateTimeImmutable('2026-01-01 10:00:00')));
    }

    public function testAcquireSetsLeaseEndAndReportsWinner(): void
    {
        $seen = null;
        $c = $this->conn();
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
        $c = $this->conn();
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

    public function testMissingTableNeverRunsDdlAndSkipsTheDrain(): void
    {
        $c = $this->conn(false);
        $c->expects($this->never())->method('executeStatement');
        $c->expects($this->never())->method('executeQuery');
        $lock = $this->lock($c);
        $now  = new \DateTimeImmutable('2026-01-01 10:00:00');
        $this->assertTrue($lock->isHeld($now), 'missing table reports held so no drain starts');
        $this->assertFalse($lock->acquire($now, 360));
        $lock->release();
    }

    public function testCommandSkipsDrainWhenTableIsMissing(): void
    {
        $t = new CommandTester(new QueueDrainCommand($this->lock($this->conn(false)), '/nonexistent'));
        $this->assertSame(0, $t->execute([]));
        $this->assertStringContainsString('Another drain is running', $t->getDisplay());
    }

    public function testConsumerIsNeverStartedWithUnsupportedStopWhenEmpty(): void
    {
        $dir = sys_get_temp_dir().'/maisa-drain-'.getmypid();
        @mkdir($dir.'/bin', 0777, true);
        file_put_contents($dir.'/bin/console', "<?php file_put_contents(__DIR__.'/args.txt', implode(' ', \$argv));\n");
        $lock = $this->createMock(QueueDrainLock::class);
        $lock->method('acquire')->willReturn(true);
        $t = new CommandTester(new QueueDrainCommand($lock, $dir));
        $this->assertSame(0, $t->execute([]));
        $args = (string) file_get_contents($dir.'/bin/args.txt');
        $this->assertStringContainsString('messenger:consume maisa_mirror', $args);
        $this->assertStringContainsString('--time-limit=', $args);
        $this->assertStringNotContainsString('--stop-when-empty', $args);
        @unlink($dir.'/bin/args.txt');
        @unlink($dir.'/bin/console');
        @rmdir($dir.'/bin');
        @rmdir($dir);
    }
}
