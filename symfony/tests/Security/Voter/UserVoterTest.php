<?php

namespace App\Tests\Security\Voter;

use App\Entity\Structure;
use App\Entity\User;
use App\Security\Voter\UserVoter;
use App\Tests\Fixtures\DataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class UserVoterTest extends KernelTestCase
{
    private UserVoter $voter;
    private DataFixtures $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = static::getContainer();

        $this->voter = $container->get(UserVoter::class);
        $this->fixtures = new DataFixtures(
            $container->get('doctrine.orm.entity_manager'),
            $container->get('security.password_hasher')
        );
    }

    private function createToken($user): UsernamePasswordToken
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        static::getContainer()->get('security.token_storage')->setToken($token);

        return $token;
    }

    public function testSupportsReturnsTrueForUserSubject(): void
    {
        $rootUser = $this->fixtures->createRawUser('uv_supports_root@test.com', 'password', true);
        $subjectUser = $this->fixtures->createRawUser('uv_supports_sub@test.com', 'password', false);
        $token = $this->createToken($rootUser);

        $result = $this->voter->vote($token, $subjectUser, ['USER']);
        $this->assertNotEquals(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testSupportsReturnsFalseForNonUserSubject(): void
    {
        $rootUser = $this->fixtures->createRawUser('uv_nonsub@test.com', 'password', true);
        $token = $this->createToken($rootUser);

        $structure = $this->fixtures->createStructure('Not A User', 'NOT-USER-001');

        $result = $this->voter->vote($token, $structure, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testSupportsReturnsFalseForNullSubject(): void
    {
        $rootUser = $this->fixtures->createRawUser('uv_null@test.com', 'password', true);
        $token = $this->createToken($rootUser);

        $result = $this->voter->vote($token, null, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testRootUserIsGranted(): void
    {
        $rootUser = $this->fixtures->createRawUser('uv_root@test.com', 'password', true);
        $rootUser->setIsRoot(true);
        static::getContainer()->get('doctrine.orm.entity_manager')->persist($rootUser);
        static::getContainer()->get('doctrine.orm.entity_manager')->flush();

        $subjectUser = $this->fixtures->createRawUser('uv_root_sub@test.com', 'password', false);
        $token = $this->createToken($rootUser);

        $result = $this->voter->vote($token, $subjectUser, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testAdminUserIsGranted(): void
    {
        $adminUser = $this->fixtures->createRawUser('uv_admin@test.com', 'password', true);
        $subjectUser = $this->fixtures->createRawUser('uv_admin_sub@test.com', 'password', false);
        $token = $this->createToken($adminUser);

        $result = $this->voter->vote($token, $subjectUser, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testAdminUserCanVoteOnSelf(): void
    {
        $adminUser = $this->fixtures->createRawUser('uv_admin_self@test.com', 'password', true);
        $token = $this->createToken($adminUser);

        // Admin voting on themselves (the commented-out self-check means this is granted)
        $result = $this->voter->vote($token, $adminUser, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_GRANTED, $result);
    }

    public function testTrustedNonAdminUserIsDenied(): void
    {
        $user = $this->fixtures->createRawUser('uv_trusted@test.com', 'password', false);
        $subjectUser = $this->fixtures->createRawUser('uv_trusted_sub@test.com', 'password', false);
        $token = $this->createToken($user);

        $result = $this->voter->vote($token, $subjectUser, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testTrustedUserVotingOnSelfIsDenied(): void
    {
        $user = $this->fixtures->createRawUser('uv_self@test.com', 'password', false);
        $token = $this->createToken($user);

        // Even voting on self is denied for non-admin
        $result = $this->voter->vote($token, $user, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testUnauthenticatedUserThrowsException(): void
    {
        $subjectUser = $this->fixtures->createRawUser('uv_anon_sub@test.com', 'password', false);

        static::getContainer()->get('security.token_storage')->setToken(null);
        $token = $this->createMock(UsernamePasswordToken::class);

        // Sf6: returns DENIED instead of throwing
        $result = $this->voter->vote($token, $subjectUser, ['USER']);
        $this->assertEquals(VoterInterface::ACCESS_DENIED, $result);
    }

    /**
     * The voter used to accept any attribute: isGranted('ROLE_ROOT', $user)
     * was then granted to every admin, and the switch_user firewall asks
     * exactly that before letting someone impersonate.
     */
    public function testOtherAttributesAreAbstainedEvenForAdmins(): void
    {
        $adminUser = $this->fixtures->createRawUser('uv_anyattr@test.com', 'password', false);
        $adminUser->setIsAdmin(true);
        $subjectUser = $this->fixtures->createRawUser('uv_anyattr_sub@test.com', 'password', false);
        $token = $this->createToken($adminUser);

        $this->assertEquals(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, $subjectUser, ['WHATEVER']));
        $this->assertEquals(VoterInterface::ACCESS_ABSTAIN, $this->voter->vote($token, $subjectUser, ['ROLE_ROOT']));
    }

    // Root accounts (CERT-FR RM #1080870, audit H7): a plain admin used to
    // hold every right on every user, roots included, so they could rebind,
    // untrust, delete or take over a root account.

    private function createPlainAdmin(string $username): User
    {
        $admin = $this->fixtures->createRawUser($username, 'password', false);
        $admin->setIsAdmin(true);
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $em->persist($admin);
        $em->flush();

        return $admin;
    }

    public function testPlainAdminIsDeniedOnRootUser(): void
    {
        $admin = $this->createPlainAdmin('uv_plain_admin@test.com');
        $root  = $this->fixtures->createRawUser('uv_root_target@test.com', 'password', true);
        $token = $this->createToken($admin);

        $this->assertEquals(VoterInterface::ACCESS_DENIED, $this->voter->vote($token, $root, ['USER']));
    }

    public function testPlainAdminIsStillGrantedOnNonRootUser(): void
    {
        $admin   = $this->createPlainAdmin('uv_plain_admin2@test.com');
        $subject = $this->fixtures->createRawUser('uv_plain_sub@test.com', 'password', false);
        $token   = $this->createToken($admin);

        $this->assertEquals(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $subject, ['USER']));
    }

    public function testRootIsGrantedOnAnotherRootUser(): void
    {
        $root  = $this->fixtures->createRawUser('uv_root_actor@test.com', 'password', true);
        $other = $this->fixtures->createRawUser('uv_root_other@test.com', 'password', true);
        $token = $this->createToken($root);

        $this->assertEquals(VoterInterface::ACCESS_GRANTED, $this->voter->vote($token, $other, ['USER']));
    }
}
