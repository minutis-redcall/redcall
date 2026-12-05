<?php

namespace App\Sync\Reconciliation;

use App\Entity\User;
use App\Manager\UserAuditLogManager;
use App\Manager\UserManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Post-sync cleanup of orphan RedCall users: trusted accounts that cannot
 * trigger any structure (user.structures empty, disabled structures
 * included). They are untrusted, never deleted, so an admin can restore them.
 *
 * Out of reach:
 *   - admins and roots: their role does not depend on structures, untrusting
 *     them would lock them out;
 *   - locked users (user.locked = true): an admin asked the sync to keep its
 *     hands off.
 *
 * The Annuaire National structure is a structure like any other: a user
 * holding only it is not an orphan.
 */
class OrphanUserReconciliator
{
    public const AUDIT_LABEL = 'sync: orphan (no structure)';

    private EntityManagerInterface $em;
    private UserManager $userManager;
    private UserAuditLogManager $userAuditLogManager;

    public function __construct(EntityManagerInterface $em,
        UserManager $userManager,
        UserAuditLogManager $userAuditLogManager)
    {
        $this->em                  = $em;
        $this->userManager         = $userManager;
        $this->userAuditLogManager = $userAuditLogManager;
    }

    /**
     * @return int the number of users untrusted
     */
    public function reconcile() : int
    {
        $ids = $this->em->createQueryBuilder()
                        ->select('u.id')
                        ->from(User::class, 'u')
                        ->leftJoin('u.structures', 's')
                        ->where('u.isTrusted = true')
                        ->andWhere('u.isAdmin = false')
                        ->andWhere('u.isRoot = false')
                        ->andWhere('u.locked = false')
                        ->groupBy('u.id')
                        ->having('COUNT(s.id) = 0')
                        ->getQuery()
                        ->getSingleColumnResult();

        $count = 0;
        foreach ($ids as $id) {
            /** @var User|null $user */
            $user = $this->em->find(User::class, $id);
            if (!$user || !$user->getStructures(false)->isEmpty()) {
                continue;
            }

            $old = $this->userAuditLogManager->buildSnapshot($user);
            $user->setIsTrusted(false);
            $this->userManager->save($user);
            $this->userAuditLogManager->logUpdated(null, self::AUDIT_LABEL, $user, $old);
            $count++;
        }

        return $count;
    }
}
