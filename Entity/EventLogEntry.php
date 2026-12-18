<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One step of a Mirror send, for the "Log" tab of the plugin settings: what the plugin did, in which order, and how it ended.
 * Rows are written by EventLogEntryRepository::record() (plain SQL), never through the entity manager, and dropped after
 * EventLogEntryRepository::KEEP_DAYS days. A fresh install creates the table from this metadata; an upgrade, Migrations/Version_0_24_0.
 */
class EventLogEntry
{
    public const TABLE_NAME = 'maisa_mirror_event_log';

    public const LEVEL_INFO  = 'info';
    public const LEVEL_ERROR = 'error';

    public const SOURCE_QUEUE    = 'queue';
    public const SOURCE_EVENT    = 'event';
    public const SOURCE_SUBEVENT = 'subevent';
    public const SOURCE_RETRY    = 'retry';
    public const SOURCE_DRAIN    = 'drain';

    /** Longest short note (message column) and longest masked Mirror answer (response column), in characters. */
    public const MESSAGE_MAX  = 2000;
    public const RESPONSE_MAX = 100000;

    private ?int $id = null;
    private \DateTimeImmutable $createdAt;
    private string $source = '';
    private string $step = '';
    private string $level = self::LEVEL_INFO;
    private ?int $contactId = null;
    private ?string $messageId = null;
    private ?string $message = null;
    private ?string $response = null;

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE_NAME)->setCustomRepositoryClass(EventLogEntryRepository::class);
        $builder->addId();
        $builder->createField('createdAt', Types::DATETIME_IMMUTABLE)->columnName('created_at')->build();
        $builder->createField('source', Types::STRING)->columnName('source')->length(32)->build();
        $builder->createField('step', Types::STRING)->columnName('step')->length(191)->build();
        $builder->createField('level', Types::STRING)->columnName('level')->length(8)->build();
        $builder->createField('contactId', Types::INTEGER)->columnName('contact_id')->nullable()->build();
        $builder->createField('messageId', Types::STRING)->columnName('message_id')->length(255)->nullable()->build();
        $builder->createField('message', Types::TEXT)->columnName('message')->nullable()->build();
        $builder->createField('response', Types::TEXT)->columnName('response')->length(16777215)->nullable()->build();
        $builder->addIndex(['created_at'], 'maisa_mirror_event_log_created');
        $builder->addIndex(['message_id'], 'maisa_mirror_event_log_message');
    }
}
