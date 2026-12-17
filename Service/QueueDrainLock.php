<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Lease on the single row of maisa_mirror_drain_lock: one background queue drain at a time. The lease expires by itself,
 * so a drain that was killed never blocks the next one for long.
 */
class QueueDrainLock
{
    private string $table;

    public function __construct(private Connection $connection, ?string $tablePrefix = null)
    {
        $this->table = (string) $tablePrefix.'maisa_mirror_drain_lock';
    }

    private ?bool $exists = null;

    /** The table comes from Entity\MirrorDrainLock (fresh install) or Migrations/Version_0_20_0 (upgrade); never created at runtime. */
    private function tableExists(): bool
    {
        if (true !== $this->exists) {
            $this->exists = $this->connection->createSchemaManager()->tablesExist([$this->table]);
        }

        return $this->exists;
    }

    private bool $seeded = false;

    /** Idempotent DML (no implicit commit): the single lease row, already expired. */
    private function seed(): void
    {
        if (!$this->seeded) {
            $this->connection->executeStatement("INSERT IGNORE INTO `{$this->table}` (id, locked_until) VALUES (1, '2000-01-01 00:00:00')");
            $this->seeded = true;
        }
    }

    public function isHeld(\DateTimeImmutable $now): bool
    {
        if (!$this->tableExists()) {
            // Missing table: report held so no drain is started.
            return true;
        }

        return (string) $this->connection->fetchOne("SELECT locked_until FROM `{$this->table}` WHERE id = 1") > $now->format('Y-m-d H:i:s');
    }

    /** Atomic: the UPDATE only matches while the lease is expired. */
    public function acquire(\DateTimeImmutable $now, int $leaseSeconds): bool
    {
        if (!$this->tableExists()) {
            return false;
        }
        $this->seed();

        return 1 === $this->connection->executeStatement(
            "UPDATE `{$this->table}` SET locked_until = ? WHERE id = 1 AND locked_until <= ?",
            [$now->modify('+'.$leaseSeconds.' seconds')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]
        );
    }

    public function release(): void
    {
        if (!$this->tableExists()) {
            return;
        }

        $this->connection->executeStatement("UPDATE `{$this->table}` SET locked_until = '2000-01-01 00:00:00' WHERE id = 1");
    }
}
