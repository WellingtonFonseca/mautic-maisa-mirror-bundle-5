<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds search_request / search_response to maisa_mirror_event: the Contact Search call is the first step of a Disparo, kept for checking.
 */
class Version_0_7_1 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event';

    protected function isApplicable(Schema $schema): bool
    {
        try {
            return false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$this->concatPrefix(self::TABLE).'` LIKE ?', ['search_request']);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $table = $this->concatPrefix(self::TABLE);

        $this->addSql("ALTER TABLE `{$table}` ADD `search_request` LONGTEXT DEFAULT NULL, ADD `search_response` LONGTEXT DEFAULT NULL");
    }
}
