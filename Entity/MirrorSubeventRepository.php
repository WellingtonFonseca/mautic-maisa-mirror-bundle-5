<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<MirrorSubevent>
 */
class MirrorSubeventRepository extends EntityRepository
{
    /**
     * The subevents of the given messages, oldest first, grouped by wamid.
     *
     * @param list<string> $wamids
     *
     * @return array<string, list<MirrorSubevent>>
     */
    public function groupedByWamid(array $wamids): array
    {
        if ([] === $wamids) {
            return [];
        }

        $grouped = [];
        foreach ($this->createQueryBuilder('s')->where('s.wamid IN (:w)')->setParameter('w', $wamids)->orderBy('s.id', 'ASC')->getQuery()->getResult() as $subevent) {
            $grouped[$subevent->getWamid()][] = $subevent;
        }

        return $grouped;
    }
}
