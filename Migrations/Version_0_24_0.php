<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Creates maisa_mirror_event_log: the step-by-step log of the "Log" tab (Entity\EventLogEntry).
 */
class Version_0_24_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event_log';

    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->concatPrefix(self::TABLE));
    }

    protected function up(): void
    {
        $name = $this->concatPrefix(self::TABLE);
        $this->addSql("CREATE TABLE `{$name}` (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, source VARCHAR(32) NOT NULL, step VARCHAR(191) NOT NULL, level VARCHAR(8) NOT NULL, contact_id INT DEFAULT NULL, message_id VARCHAR(255) DEFAULT NULL, message TEXT DEFAULT NULL, response MEDIUMTEXT DEFAULT NULL, INDEX maisa_mirror_event_log_created (created_at), INDEX maisa_mirror_event_log_message (message_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
    }
}
