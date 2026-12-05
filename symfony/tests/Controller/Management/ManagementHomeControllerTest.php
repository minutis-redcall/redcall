<?php

namespace App\Tests\Controller\Management;

use App\Tests\Base\BaseWebTestCase;
use App\Tests\Fixtures\DataFixtures;

class ManagementHomeControllerTest extends BaseWebTestCase
{
    private function getFixtures($container) : DataFixtures
    {
        return new DataFixtures(
            $container->get('doctrine.orm.entity_manager'),
            $container->get('security.password_hasher')
        );
    }

    public function testAnonymousIsRedirected(): void
    {
        $client = static::createClient();
        $client->request('GET', '/management/');

        $this->assertResponseStatusCodeSame(302);
    }

    public function testManagementHomeRendersForTrustedUser(): void
    {
        $client = static::createClient();
        $user   = $this->getFixtures($client->getContainer())
                       ->createRawUser('mgmt-home-'.uniqid().'@test.com', 'password', false, true);

        $this->login($client, $user);
        $client->request('GET', '/management/');

        $this->assertResponseIsSuccessful();
        // The page exposes the management actions; assert a stable structural marker.
        $this->assertSelectorExists('h1');
    }

    public function testManagementHomeListsSectionsForTrustedUser(): void
    {
        $client = static::createClient();
        $user   = $this->getFixtures($client->getContainer())
                       ->createRawUser('mgmt-hub-'.uniqid().'@test.com', 'password', false, true);

        $this->login($client, $user);
        $crawler = $client->request('GET', '/management/');

        $this->assertResponseIsSuccessful();
        // Structures, volunteers, volunteer lists and RedCall rights; badges are admin-only.
        $this->assertCount(4, $crawler->filter('.hub-item'));
        $this->assertCount(1, $crawler->filter('a.hub-go[href="/management/rights"]'));
        $this->assertCount(0, $crawler->filter('a.hub-go[href*="/admin/"]'));
    }

    public function testManagementHomeShowsBadgesToAdmins(): void
    {
        $client = static::createClient();
        $user   = $this->getFixtures($client->getContainer())
                       ->createRawUser('mgmt-hub-admin-'.uniqid().'@test.com', 'password', true, true);

        $this->login($client, $user);
        $crawler = $client->request('GET', '/management/');

        $this->assertResponseIsSuccessful();
        $this->assertCount(5, $crawler->filter('.hub-item'));
    }
}
