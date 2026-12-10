<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Creates maisa_mirror_subevent: the status changes sent to the Mirror CRM (Entity/MirrorSubevent.php).
 */
class Version_0_7_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_subevent';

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
                `message_status` VARCHAR(16) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `reason` VARCHAR(255) DEFAULT NULL,
                `request_body` LONGTEXT DEFAULT NULL,
                `response` LONGTEXT DEFAULT NULL,
                `date_added` DATETIME NOT NULL,
                INDEX `{$this->concatPrefix('maisa_mirror_subevent_wamid_idx')}` (`wamid`),
                PRIMARY KEY(`id`)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        ");
    }
}
