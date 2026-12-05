<?php

namespace App\Tests\Sync\Reconciliation;

use App\Command\AnnuaireNationalCommand;
use App\Entity\User;
use App\Entity\UserAuditLog;
use App\Sync\Reconciliation\OrphanUserReconciliator;
use App\Tests\Fixtures\DataFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class OrphanUserReconciliatorTest extends KernelTestCase
{
    private OrphanUserReconciliator $reconciliator;
    private EntityManagerInterface $em;
    private DataFixtures $fixtures;

    protected function setUp() : void
    {
        self::bootKernel();

        $this->reconciliator = self::getContainer()->get(OrphanUserReconciliator::class);
        $this->em            = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->fixtures      = new DataFixtures(
            $this->em,
            self::getContainer()->get('security.password_hasher')
        );
    }

    private function reload(User $user) : User
    {
        $this->em->clear();

        return $this->em->find(User::class, $user->getId());
    }

    public function testTrustedUserWithoutStructureIsUntrusted()
    {
        $user = $this->fixtures->createRawUser('orphan@test.com');

        $this->assertSame(1, $this->reconciliator->reconcile());

        $this->assertFalse($this->reload($user)->isTrusted());

        $logs = $this->em->getRepository(UserAuditLog::class)->findAll();
        $labels = array_map(fn (UserAuditLog $log) => $log->getActorLabel(), $logs);
        $this->assertContains(OrphanUserReconciliator::AUDIT_LABEL, $labels);
    }

    public function testUserWithStructureIsKept()
    {
        $data = $this->fixtures->createUserWithStructure();

        $this->reconciliator->reconcile();

        $this->assertTrue($this->reload($data['user'])->isTrusted());
    }

    public function testUserWithDisabledStructureIsKept()
    {
        $data = $this->fixtures->createUserWithStructure();
        $data['structure']->setEnabled(false);
        $this->em->persist($data['structure']);
        $this->em->flush();

        $this->reconciliator->reconcile();

        $this->assertTrue($this->reload($data['user'])->isTrusted());
    }

    public function testAnnuaireNationalStructureCounts()
    {
        $user = $this->fixtures->createRawUser('annuaire@test.com');
        $an   = $this->fixtures->createStructure(AnnuaireNationalCommand::STRUCTURE_NAME, 'AN-ORPHAN');
        $an->setShortcut(AnnuaireNationalCommand::STRUCTURE_NAME);
        $this->em->persist($an);
        $this->fixtures->assignUserToStructure($user, $an);
        $this->em->flush();

        $this->reconciliator->reconcile();

        $this->assertTrue($this->reload($user)->isTrusted());
    }

    public function testAdminsRootsAndLockedUsersAreKept()
    {
        $admin = $this->fixtures->createRawUser('orphan-admin@test.com');
        $admin->setIsAdmin(true);
        $root = $this->fixtures->createRawUser('orphan-root@test.com', 'password', true);
        $locked = $this->fixtures->createRawUser('orphan-locked@test.com');
        $locked->setLocked(true);
        $this->em->persist($admin);
        $this->em->persist($locked);
        $this->em->flush();

        $this->assertSame(0, $this->reconciliator->reconcile());

        $this->assertTrue($this->reload($admin)->isTrusted());
        $this->assertTrue($this->reload($root)->isTrusted());
        $this->assertTrue($this->reload($locked)->isTrusted());
    }
}
