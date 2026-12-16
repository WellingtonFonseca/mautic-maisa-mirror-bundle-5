<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Creates maisa_mirror_drain_lock: one row, the lease of the background queue drain (QueueDrainLock).
 */
class Version_0_20_0 extends AbstractMigration
{
    private const TABLE = 'maisa_mirror_drain_lock';

    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->concatPrefix(self::TABLE));
    }

    protected function up(): void
    {
        $name = $this->concatPrefix(self::TABLE);
        $this->addSql("CREATE TABLE `{$name}` (id TINYINT UNSIGNED NOT NULL, locked_until DATETIME NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("INSERT INTO `{$name}` (id, locked_until) VALUES (1, '2000-01-01 00:00:00')");
    }
}
