<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * Schema holder of maisa_mirror_drain_lock (the lease row used by Service\QueueDrainLock). Mapped so a fresh install creates the
 * table from entity metadata; the row itself is read and written by QueueDrainLock with plain SQL.
 */
class MirrorDrainLock
{
    private int $id = 1;
    private \DateTimeInterface $lockedUntil;

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable('maisa_mirror_drain_lock');
        $builder->createField('id', Types::SMALLINT)->makePrimaryKey()->build();
        $builder->createField('lockedUntil', Types::DATETIME_MUTABLE)->columnName('locked_until')->build();
    }
}
