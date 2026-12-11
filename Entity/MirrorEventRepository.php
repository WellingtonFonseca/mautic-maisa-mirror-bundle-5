<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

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
     * Newest first (the list cannot be sorted).
     *
     * @param array{status?: string, channel?: string, from?: \DateTimeInterface, to?: \DateTimeInterface} $filters
     *
     * @return list<MirrorEvent>
     */
    public function getPage(array $filters, int $start, int $limit): array
    {
        return $this->filtered($filters)->orderBy('e.id', 'DESC')->setFirstResult($start)->setMaxResults($limit)->getQuery()->getResult();
    }

    /**
     * @param array{status?: string, channel?: string, from?: \DateTimeInterface, to?: \DateTimeInterface} $filters
     */
    public function countFiltered(array $filters): int
    {
        return (int) $this->filtered($filters)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * @param array{status?: string, channel?: string, from?: \DateTimeInterface, to?: \DateTimeInterface} $filters
     */
    private function filtered(array $filters): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e');
        if (!empty($filters['status'])) {
            $qb->andWhere('e.status = :status')->setParameter('status', $filters['status']);
        }
        if (!empty($filters['channel'])) {
            $qb->andWhere('e.channel = :channel')->setParameter('channel', $filters['channel']);
        }
        if (isset($filters['from'])) {
            $qb->andWhere('e.dateAdded >= :from')->setParameter('from', $filters['from']);
        }
        if (isset($filters['to'])) {
            $qb->andWhere('e.dateAdded < :to')->setParameter('to', $filters['to']);
        }

        return $qb;
    }
}
