<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Creates maisa_mirror_event: what was sent to the Mirror CRM (Entity/MirrorEvent.php).
 */
class Version_0_6_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event';

    protected function isApplicable(Schema $schema): bool
    {
        try {
            return false === $this->entityManager->getConnection()->fetchOne('SHOW TABLES LIKE ?', [$this->concatPrefix(self::TABLE)]);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $table = $this->concatPrefix(self::TABLE);

        $this->addSql("
            CREATE TABLE IF NOT EXISTS `{$table}` (
                `id` INT AUTO_INCREMENT NOT NULL,
                `wamid` VARCHAR(255) NOT NULL,
                `lead_id` INT DEFAULT NULL,
                `company_id` VARCHAR(64) DEFAULT NULL,
                `mirror_contact_id` BIGINT DEFAULT NULL,
                `source_channel` VARCHAR(255) DEFAULT NULL,
                `phone` VARCHAR(64) DEFAULT NULL,
                `message` LONGTEXT DEFAULT NULL,
                `status` VARCHAR(16) NOT NULL,
                `reason` VARCHAR(255) DEFAULT NULL,
                `event_id` VARCHAR(64) DEFAULT NULL,
                `sort_key` VARCHAR(64) DEFAULT NULL,
                `request_body` LONGTEXT DEFAULT NULL,
                `response` LONGTEXT DEFAULT NULL,
                `date_added` DATETIME NOT NULL,
                UNIQUE INDEX `{$this->concatPrefix('maisa_mirror_event_wamid_idx')}` (`wamid`),
                INDEX `{$this->concatPrefix('maisa_mirror_event_lead_idx')}` (`lead_id`),
                INDEX `{$this->concatPrefix('maisa_mirror_event_status_idx')}` (`status`),
                PRIMARY KEY(`id`)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        ");
    }
}
