<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds event_datetime (the "datetime" sent to the Mirror, UTC ISO 8601 with ms) to maisa_mirror_event and maisa_mirror_subevent. Old rows: NULL.
 */
class Version_0_9_1 extends AbstractMigration
{
    private const TABLES = ['maisa_mirror_event', 'maisa_mirror_subevent'];

    protected function isApplicable(Schema $schema): bool
    {
        try {
            foreach (self::TABLES as $table) {
                if (false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$this->concatPrefix($table).'` LIKE ?', ['event_datetime'])) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    protected function up(): void
    {
        foreach (self::TABLES as $table) {
            $name = $this->concatPrefix($table);
            if (false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$name.'` LIKE ?', ['event_datetime'])) {
                $this->addSql("ALTER TABLE `{$name}` ADD `event_datetime` VARCHAR(32) DEFAULT NULL");
            }
        }
    }
}
