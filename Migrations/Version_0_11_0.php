<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds sms_send_id (the Infobip send row of an sms event) to maisa_mirror_event. Other channels: NULL.
 */
class Version_0_11_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event';

    protected function isApplicable(Schema $schema): bool
    {
        try {
            return false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$this->concatPrefix(self::TABLE).'` LIKE ?', ['sms_send_id']);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $name = $this->concatPrefix(self::TABLE);
        $this->addSql("ALTER TABLE `{$name}` ADD `sms_send_id` INT DEFAULT NULL");
        $this->addSql("CREATE INDEX `{$this->concatPrefix('maisa_mirror_event_sms_send_idx')}` ON `{$name}` (sms_send_id)");
    }
}
