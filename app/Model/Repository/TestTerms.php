<?php

declare(strict_types=1);

namespace App\Model\Repository;

use App\Model\Entity\TestTerm;
use App\Model\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @extends BaseSoftDeleteRepository<TestTerm>
 */
class TestTerms extends BaseSoftDeleteRepository
{
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, TestTerm::class);
    }

    /**
     * Retrieve a list of terms for which a user is enrolled for.
     * @param User $user
     * @param bool $onlyActive list only tests currently being written (not finished yet)
     * @return TestTerm[]
     */
    public function getTermsUserIsEnrolledFor(User $user, bool $onlyActive = false): array
    {
        $qb = $this->createQueryBuilder("tt");
        $qb->innerJoin("tt.enrolledUsers", "eu")
            ->andWhere($qb->expr()->eq("eu.user", ":user"))
            ->andWhere($qb->expr()->isNull("tt.archivedAt"))
            ->orderBy('tt.scheduledAt');
        $qb->setParameter('user', $user->getId());

        if ($onlyActive) {
            $qb->andWhere($qb->expr()->isNull("tt.finishedAt"));
        }
        return $qb->getQuery()->getResult();
    }

    /**
     * Retrieve a list of terms for which a user is (pre)registered.
     * @param User $user
     * @return TestTerm[]
     */
    public function getTermsUserIsRegisteredFor(User $user): array
    {
        $qb = $this->createQueryBuilder('tt');
        $qb->innerJoin("tt.registrations", "er")
            ->andWhere($qb->expr()->eq("er.user", ":user"))
            ->andWhere($qb->expr()->isNull("tt.archivedAt"))
            ->orderBy('tt.scheduledAt');
        $qb->setParameter('user', $user->getId());
        return $qb->getQuery()->getResult();
    }

    /**
     * Retrieve a list of terms which the user supervises.
     * @param User $user
     * @return TestTerm[]
     */
    public function getTermsUserSupervises(User $user): array
    {
        $qb = $this->createQueryBuilder('tt');
        $qb->andWhere(':uid MEMBER OF tt.supervisors')
            ->andWhere($qb->expr()->isNull("tt.archivedAt"))
            ->orderBy('tt.scheduledAt');
        $qb->setParameter('uid', $user->getId());
        return $qb->getQuery()->getResult();
    }

    /**
     * Retrieve a list of terms which the user manages (is an owner of the template).
     * Owner of the template may not be the supervisor of the term.
     * @param User $user who owns the template
     * @return TestTerm[]
     */
    public function getTermsUserManages(User $user): array
    {
        $qb = $this->createQueryBuilder('tt');
        $qb->innerJoin("tt.template", "t")
            ->andWhere($qb->expr()->isNull("t.deletedAt"))
            ->andWhere($qb->expr()->isMemberOf(':uid', 't.owners'))
            ->andWhere($qb->expr()->isNull("tt.archivedAt"))
            ->orderBy('tt.scheduledAt');
        $qb->setParameter('uid', $user->getId());
        return $qb->getQuery()->getResult();
    }

    /**
     * Retrieve a list of terms which the user supervises or manages.
     * @param User $user
     * @return TestTerm[]
     */
    public function getTermsUserSupervisesOrManages(User $user, ?string $testId = null): array
    {
        $qb = $this->createQueryBuilder('tt');
        $qb->innerJoin("tt.template", "t")
            ->andWhere($qb->expr()->isNull("t.deletedAt"))
            ->andWhere($qb->expr()->isNull("tt.archivedAt"))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isMemberOf(':uid', 't.owners'),
                $qb->expr()->isMemberOf(':uid', 'tt.supervisors')
            ))
            ->orderBy('tt.scheduledAt');

        if ($testId) {
            $qb->andWhere($qb->expr()->eq("t.externalId", ":testId"));
            $qb->setParameter('testId', $testId);
        }

        $qb->setParameter('uid', $user->getId());
        return $qb->getQuery()->getResult();
    }
}
