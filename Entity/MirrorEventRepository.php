<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<MirrorEvent>
 */
class MirrorEventRepository extends EntityRepository
{
    public function existsForWamid(string $wamid): bool
    {
        return (int) $this->createQueryBuilder('e')->select('COUNT(e.id)')->where('e.wamid = :w')->setParameter('w', $wamid)->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * @return list<MirrorEvent>
     */
    public function getPage(int $start, int $limit): array
    {
        return $this->createQueryBuilder('e')->orderBy('e.id', 'DESC')->setFirstResult($start)->setMaxResults($limit)->getQuery()->getResult();
    }

    public function countAll(): int
    {
        return (int) $this->createQueryBuilder('e')->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }
}
