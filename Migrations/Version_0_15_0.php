<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds email_type (transactional|campaign, the emailType of an email event) to maisa_mirror_event. Other channels and old rows: NULL.
 */
class Version_0_15_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_event';

    protected function isApplicable(Schema $schema): bool
    {
        try {
            return false === $this->entityManager->getConnection()->fetchOne('SHOW COLUMNS FROM `'.$this->concatPrefix(self::TABLE).'` LIKE ?', ['email_type']);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function up(): void
    {
        $name = $this->concatPrefix(self::TABLE);
        $this->addSql("ALTER TABLE `{$name}` ADD `email_type` VARCHAR(16) DEFAULT NULL");
    }
}
