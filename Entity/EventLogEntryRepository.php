<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\ORM\EntityRepository;

/**
 * Plain-SQL access to the step log (maisa_mirror_event_log). Same shape as the n8n Dispatch plugin's log, copied on purpose: plugins are independent.
 *
 * @extends EntityRepository<EventLogEntry>
 */
class EventLogEntryRepository extends EntityRepository
{
    public const KEEP_DAYS = 30;

    /** Rows a downloaded file may hold: the filter narrows it, the cap keeps a file sendable. */
    public const MAX_ROWS = 50000;

    /** Rows of the Excel file: the whole sheet is built in memory, so it holds far fewer than the CSV. */
    public const XLSX_MAX_ROWS = 5000;

    private const CHUNK = 1000;

    /** The old rows are dropped at most once per this many seconds (a send writes many rows). */
    private const PRUNE_EVERY_SECONDS = 600;

    private const COLUMNS = 'id, created_at, source, step, level, contact_id, message_id, message, response';

    private static int $lastPrune = 0;

    private ?bool $exists = null;

    private function table(): string
    {
        return $this->getEntityManager()->getClassMetadata(EventLogEntry::class)->getTableName();
    }

    /** The table comes from the entity metadata (fresh install) or Migrations/Version_0_24_0 (upgrade): reads survive until it exists. */
    private function tableExists(): bool
    {
        if (true !== $this->exists) {
            $this->exists = $this->getEntityManager()->getConnection()->createSchemaManager()->tablesExist([$this->table()]);
        }

        return $this->exists;
    }

    public function record(\DateTimeImmutable $now, string $source, string $step, string $level, ?int $contactId, ?string $messageId, ?string $message, ?string $response = null): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $table      = $this->table();
        $utcNow     = $now->setTimezone(new \DateTimeZone('UTC'));

        if ($utcNow->getTimestamp() - self::$lastPrune >= self::PRUNE_EVERY_SECONDS) {
            self::$lastPrune = $utcNow->getTimestamp();
            $connection->executeStatement(
                "DELETE FROM `{$table}` WHERE created_at < :oldest",
                ['oldest' => $utcNow->modify('-'.self::KEEP_DAYS.' days')->format('Y-m-d H:i:s')]
            );
        }

        $connection->insert($table, [
            'created_at' => $utcNow->format('Y-m-d H:i:s'),
            'source'     => mb_substr($source, 0, 32),
            'step'       => mb_substr($step, 0, 191),
            'level'      => $level,
            'contact_id' => $contactId,
            'message_id' => null === $messageId ? null : mb_substr($messageId, 0, 255),
            'message'    => null === $message ? null : mb_substr($message, 0, EventLogEntry::MESSAGE_MAX),
            'response'   => null === $response ? null : mb_substr($response, 0, EventLogEntry::RESPONSE_MAX),
        ]);
    }

    /**
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter from/to in UTC
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private function conditions(array $filter): array
    {
        $where  = [];
        $params = [];

        if (($filter['from'] ?? null) instanceof \DateTimeImmutable) {
            $where[]        = 'created_at >= :from';
            $params['from'] = $filter['from']->format('Y-m-d H:i:s');
        }

        if (($filter['to'] ?? null) instanceof \DateTimeImmutable) {
            $where[]      = 'created_at <= :to';
            $params['to'] = $filter['to']->format('Y-m-d H:i:s');
        }

        return [$where, $params];
    }

    /**
     * Oldest first inside the filter; with a cap, the newest rows are kept. A limit of cap + 1 lets the caller tell the cap was hit.
     * Loads every row in memory: for a small cap only (the Excel file); the CSV reads stream().
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     *
     * @return list<array<string, mixed>>
     */
    public function filtered(array $filter, int $limit = self::MAX_ROWS): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        [$where, $params] = $this->conditions($filter);

        $sql = 'SELECT '.self::COLUMNS.' FROM `'.$this->table().'`'
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT '.max(1, min($limit, self::MAX_ROWS + 1));

        return array_reverse($this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params));
    }

    /**
     * Where the newest $limit rows of the filter start, and whether older rows were left out.
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     *
     * @return array{truncated: bool, start: array{string, int}|null} start: [created_at, id] of the oldest kept row; null = from the first row
     */
    public function window(array $filter, int $limit): array
    {
        if (!$this->tableExists()) {
            return ['truncated' => false, 'start' => null];
        }
        $limit            = max(1, $limit);
        [$where, $params] = $this->conditions($filter);

        $sql = 'SELECT created_at, id FROM `'.$this->table().'`'
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT 2 OFFSET '.($limit - 1);

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params);

        if ([] === $rows) {
            return ['truncated' => false, 'start' => null];
        }

        return ['truncated' => isset($rows[1]), 'start' => [(string) $rows[0]['created_at'], (int) $rows[0]['id']]];
    }

    /**
     * The rows from $start on, oldest first, read in small chunks (never the whole set in memory): for the CSV.
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     * @param array{string, int}|null                                             $start from window()
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function stream(array $filter, ?array $start, int $limit): \Generator
    {
        if (!$this->tableExists()) {
            return;
        }
        $connection       = $this->getEntityManager()->getConnection();
        [$where, $params] = $this->conditions($filter);
        $after            = null;
        $sent             = 0;

        while ($sent < $limit) {
            $conditions = $where;
            $bound      = $params;

            if (null !== $after) {
                $conditions[] = '(created_at > :c OR (created_at = :c AND id > :i))';
                $bound['c']   = $after[0];
                $bound['i']   = $after[1];
            } elseif (null !== $start) {
                $conditions[] = '(created_at > :c OR (created_at = :c AND id >= :i))';
                $bound['c']   = $start[0];
                $bound['i']   = $start[1];
            }

            $want = min(self::CHUNK, $limit - $sent);
            $sql  = 'SELECT '.self::COLUMNS.' FROM `'.$this->table().'`'
                .($conditions ? ' WHERE '.implode(' AND ', $conditions) : '')
                .' ORDER BY created_at ASC, id ASC LIMIT '.$want;

            $rows = $connection->fetchAllAssociative($sql, $bound);

            foreach ($rows as $row) {
                ++$sent;
                $after = [(string) $row['created_at'], (int) $row['id']];

                yield $row;
            }

            if (count($rows) < $want) {
                return;
            }
        }
    }
}
