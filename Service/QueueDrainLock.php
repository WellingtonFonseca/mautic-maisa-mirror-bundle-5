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

    private bool $ready = false;

    /** Fresh installs only get entity tables, so the lease table is created here the first time (idempotent). */
    private function ensureTable(): void
    {
        if ($this->ready) {
            return;
        }
        $this->connection->executeStatement("CREATE TABLE IF NOT EXISTS `{$this->table}` (id TINYINT UNSIGNED NOT NULL, locked_until DATETIME NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->connection->executeStatement("INSERT IGNORE INTO `{$this->table}` (id, locked_until) VALUES (1, '2000-01-01 00:00:00')");
        $this->ready = true;
    }

    public function isHeld(\DateTimeImmutable $now): bool
    {
        $this->ensureTable();

        return (string) $this->connection->fetchOne("SELECT locked_until FROM `{$this->table}` WHERE id = 1") > $now->format('Y-m-d H:i:s');
    }

    /** Atomic: the UPDATE only matches while the lease is expired. */
    public function acquire(\DateTimeImmutable $now, int $leaseSeconds): bool
    {
        $this->ensureTable();

        return 1 === $this->connection->executeStatement(
            "UPDATE `{$this->table}` SET locked_until = ? WHERE id = 1 AND locked_until <= ?",
            [$now->modify('+'.$leaseSeconds.' seconds')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]
        );
    }

    public function release(): void
    {
        $this->ensureTable();

        $this->connection->executeStatement("UPDATE `{$this->table}` SET locked_until = '2000-01-01 00:00:00' WHERE id = 1");
    }
}
