<?php

namespace App\Tests\EventSubscriber;

use App\Entity\User;
use App\Tests\Base\BaseWebTestCase;
use App\Tests\Fixtures\DataFixtures;

class UserActivitySubscriberTest extends BaseWebTestCase
{
    private function lastSeenAt($client, User $user) : ?\DateTimeInterface
    {
        $em = $client->getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        return $em->getRepository(User::class)->find($user->getId())->getLastSeenAt();
    }

    private function setLastSeenAt($client, User $user, ?\DateTime $at) : void
    {
        $em = $client->getContainer()->get('doctrine.orm.entity_manager');
        $em->createQuery('UPDATE App\Entity\User u SET u.lastSeenAt = :at WHERE u.id = :id')
           ->setParameter('at', $at)
           ->setParameter('id', $user->getId())
           ->execute();
        // Each production request starts with an empty identity map.
        $em->clear();
    }

    public function testAuthenticatedRequestRecordsLastSeen() : void
    {
        $client   = static::createClient();
        $fixtures = new DataFixtures(
            $client->getContainer()->get('doctrine.orm.entity_manager'),
            $client->getContainer()->get('security.password_hasher')
        );
        $data = $fixtures->createUserWithStructure();
        $user = $data['user'];

        $this->assertNull($user->getLastSeenAt());

        $this->login($client, $user);
        $client->request('GET', '/');

        $this->assertNotNull($this->lastSeenAt($client, $user));
    }

    public function testLastSeenIsRefreshedAtMostOnceAnHour() : void
    {
        $client   = static::createClient();
        $fixtures = new DataFixtures(
            $client->getContainer()->get('doctrine.orm.entity_manager'),
            $client->getContainer()->get('security.password_hasher')
        );
        $data = $fixtures->createUserWithStructure();
        $user = $data['user'];
        $this->login($client, $user);

        $recent = new \DateTime('-10 minutes');
        $this->setLastSeenAt($client, $user, $recent);
        $client->request('GET', '/');
        $this->assertSame($recent->getTimestamp(), $this->lastSeenAt($client, $user)->getTimestamp());

        $this->setLastSeenAt($client, $user, new \DateTime('-2 hours'));
        $client->request('GET', '/');
        $this->assertGreaterThan(time() - 60, $this->lastSeenAt($client, $user)->getTimestamp());
    }
}
