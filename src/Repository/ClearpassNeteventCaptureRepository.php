<?php

namespace App\Repository;

use App\Entity\ClearpassNeteventCapture;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ClearpassNeteventCapture>
 */
class ClearpassNeteventCaptureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClearpassNeteventCapture::class);
    }

    /**
     * Deletes everything except the newest $keep captures so the table can't grow unbounded.
     *
     * @return int number of rows deleted
     */
    public function pruneToNewest(int $keep): int
    {
        if ($keep <= 0) {
            return $this->createQueryBuilder('c')->delete()->getQuery()->execute();
        }

        $cutoffId = $this->createQueryBuilder('c')
            ->select('c.id')
            ->orderBy('c.id', 'DESC')
            ->setFirstResult($keep)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($cutoffId === null) {
            return 0;
        }

        return $this->createQueryBuilder('c')
            ->delete()
            ->where('c.id <= :id')
            ->setParameter('id', $cutoffId['id'])
            ->getQuery()
            ->execute();
    }
}
