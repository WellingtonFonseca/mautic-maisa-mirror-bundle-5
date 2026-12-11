<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds channel (dialoghsm | email) and email (the address the Mautic email went to) to maisa_mirror_event. Existing rows are WhatsApp: default dialoghsm.
 */
class Version_0_8_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event';

    protected function isApplicable(Schema $schema): bool
    {
        try {
            return false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$this->concatPrefix(self::TABLE).'` LIKE ?', ['channel']);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $table = $this->concatPrefix(self::TABLE);

        $this->addSql("ALTER TABLE `{$table}` ADD `channel` VARCHAR(32) NOT NULL DEFAULT 'dialoghsm', ADD `email` VARCHAR(255) DEFAULT NULL");
        $this->addSql("CREATE INDEX `{$this->concatPrefix('maisa_mirror_event_channel_idx')}` ON `{$table}` (`channel`)");
    }
}
