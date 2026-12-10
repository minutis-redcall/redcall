<?php

namespace App\Tests\Controller\Management;

use App\Entity\VolunteerList;
use App\Tests\Base\BaseWebTestCase;
use App\Tests\Fixtures\DataFixtures;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

class VolunteerListControllerTest extends BaseWebTestCase
{
    private function getFixtures($container) : DataFixtures
    {
        return new DataFixtures(
            $container->get('doctrine.orm.entity_manager'),
            $container->get('security.password_hasher')
        );
    }

    private function getCsrfToken($container, string $tokenId = 'csrf') : string
    {
        /** @var CsrfTokenManagerInterface $tokenManager */
        $tokenManager = $container->get('security.csrf.token_manager');

        if (!$container->get('request_stack')->getMainRequest()) {
            $req = \Symfony\Component\HttpFoundation\Request::create('/');
            $req->setSession(new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()));
            $container->get('request_stack')->push($req);
        }

        return $tokenManager->getToken($tokenId)->getValue();
    }

    private function bootUserWithStructure($client): array
    {
        $container = $client->getContainer();
        $fixtures  = $this->getFixtures($container);

        $suffix    = uniqid();
        $user      = $fixtures->createRawUser("vol_list-{$suffix}@test.com", 'password');
        $structure = $fixtures->createStructure("VL-STR-{$suffix}", "EXT-VL-{$suffix}");
        $fixtures->assignUserToStructure($user, $structure);
        $this->login($client, $user);

        return [$user, $structure];
    }

    public function testHomeAction(): void
    {
        $client = static::createClient();
        $this->bootUserWithStructure($client);

        $client->request('GET', '/management/structures/volunteer-lists/');
        $this->assertResponseIsSuccessful();
    }

    public function testIndexAction(): void
    {
        $client            = static::createClient();
        [, $structure]     = $this->bootUserWithStructure($client);

        $client->request('GET', sprintf('/management/structures/volunteer-lists/%d/', $structure->getId()));
        $this->assertResponseIsSuccessful();
    }

    public function testIndexForbiddenForOutsider(): void
    {
        $client    = static::createClient();
        $fixtures  = $this->getFixtures($client->getContainer());
        $user      = $fixtures->createRawUser('vol_list_out-'.uniqid().'@test.com', 'password');
        $structure = $fixtures->createStructure('VL-OUT-STR-'.uniqid(), 'EXT-VLO-'.uniqid());

        $this->login($client, $user);
        $client->request('GET', sprintf('/management/structures/volunteer-lists/%d/', $structure->getId()));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateActionRenders(): void
    {
        $client            = static::createClient();
        [, $structure]     = $this->bootUserWithStructure($client);

        $client->request('GET', sprintf('/management/structures/volunteer-lists/%d/create', $structure->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function testCardsRendersExistingList(): void
    {
        $client            = static::createClient();
        $container         = $client->getContainer();
        [, $structure]     = $this->bootUserWithStructure($client);

        $fixtures = $this->getFixtures($container);
        $list     = $fixtures->createVolunteerList($structure, 'Cards-List-'.uniqid());

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/cards/%d',
            $structure->getId(),
            $list->getId()
        ));
        $this->assertResponseIsSuccessful();
    }

    public function testDeleteListRedirectsToIndex(): void
    {
        $client            = static::createClient();
        $container         = $client->getContainer();
        [, $structure]     = $this->bootUserWithStructure($client);

        $fixtures = $this->getFixtures($container);
        $list     = $fixtures->createVolunteerList($structure, 'Del-List-'.uniqid());
        $listId   = $list->getId();
        $csrf     = $this->getCsrfToken($container);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/remove/%s/%d',
            $structure->getId(),
            $csrf,
            $listId
        ));

        $this->assertResponseRedirects(sprintf(
            '/management/structures/volunteer-lists/%d/',
            $structure->getId()
        ));

        $em = $container->get('doctrine.orm.entity_manager');
        $em->clear();
        $this->assertNull($em->getRepository(VolunteerList::class)->find($listId));
    }

    public function testDeleteOneVolunteerRedirectsToCards(): void
    {
        $client            = static::createClient();
        $container         = $client->getContainer();
        [$user, $structure] = $this->bootUserWithStructure($client);

        $fixtures  = $this->getFixtures($container);
        $volunteer = $fixtures->createStandaloneVolunteer('VL-STD-'.uniqid());
        $fixtures->assignVolunteerToStructure($volunteer, $structure);
        $list      = $fixtures->createVolunteerList($structure, 'D1V-List-'.uniqid(), [$volunteer]);

        $csrf = $this->getCsrfToken($container);
        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/remove-one-volunteer/%s/%d/%d',
            $structure->getId(),
            $csrf,
            $list->getId(),
            $volunteer->getId()
        ));

        $this->assertResponseRedirects(sprintf(
            '/management/structures/volunteer-lists/%d/cards/%d',
            $structure->getId(),
            $list->getId()
        ));
    }

    // ──────────────────────────────────────────────
    // Cross-structure access (CERT-FR RM #1080870, audit H3/H4)
    //
    // Only {structureId} went through the STRUCTURE voter; {volunteerListId}
    // was never checked against it, so any list could be read, moved into
    // the caller's structure or deleted.
    // ──────────────────────────────────────────────

    /**
     * A list owned by a structure the logged-in user does not manage, with
     * one member whose email is easy to spot in a response.
     */
    private function createForeignList($client): array
    {
        $fixtures  = $this->getFixtures($client->getContainer());
        $suffix    = uniqid();
        $structure = $fixtures->createStructure("VL-FOREIGN-{$suffix}", "EXT-VLF-{$suffix}");
        $email     = "vl-foreign-{$suffix}@leak.test";
        $volunteer = $fixtures->createStandaloneVolunteer("VLF-{$suffix}", $email);
        $fixtures->assignVolunteerToStructure($volunteer, $structure);
        $list      = $fixtures->createVolunteerList($structure, "Foreign-List-{$suffix}", [$volunteer]);

        return compact('structure', 'volunteer', 'list', 'email');
    }

    private function reloadList($container, int $listId): ?VolunteerList
    {
        $em = $container->get('doctrine.orm.entity_manager');
        $em->clear();

        return $em->getRepository(VolunteerList::class)->find($listId);
    }

    public function testCardsRejectsListOfAnotherStructure(): void
    {
        $client        = static::createClient();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/cards/%d',
            $structure->getId(),
            $foreign['list']->getId()
        ));

        $this->assertResponseStatusCodeSame(404);
        $this->assertStringNotContainsString($foreign['email'], $client->getResponse()->getContent());
    }

    public function testDownloadReturnsListMembersAsXlsx(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $fixtures      = $this->getFixtures($container);

        $suffix  = uniqid();
        $member  = $fixtures->createStandaloneVolunteer("VLD-{$suffix}", "vld-{$suffix}@test.com");
        $member->setLastName('Martin');
        $member->setFirstName('=1+1');
        $fixtures->assignVolunteerToStructure($member, $structure);
        // Same structure, but not in the list: must not be exported.
        $outsider = $fixtures->createStandaloneVolunteer("VLX-{$suffix}", "vlx-{$suffix}@test.com");
        $fixtures->assignVolunteerToStructure($outsider, $structure);
        $list = $fixtures->createVolunteerList($structure, "RLU/{$suffix}", [$member]);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/download/%d',
            $structure->getId(),
            $list->getId()
        ));

        $this->assertResponseIsSuccessful();
        $disposition = $client->getResponse()->headers->get('Content-Disposition');
        $this->assertStringContainsString('liste-RLU-'.$suffix, $disposition);
        $this->assertStringContainsString('.xlsx', $disposition);

        $sheet = $this->readXlsx($client->getResponse()->getContent());
        $this->assertSame(
            ['nivol', 'nom', 'prenom', 'telephone', 'email', 'actif', 'volunteer_belongs_to', 'redcall_user', 'can_trigger'],
            array_slice($sheet[0], 0, 9)
        );
        $this->assertCount(2, $sheet);
        $this->assertSame("VLD-{$suffix}", $sheet[1][0]);
        $this->assertSame('Martin', $sheet[1][1]);
        // Written as text, never as a formula.
        $this->assertSame('=1+1', $sheet[1][2]);
    }

    public function testDownloadRejectsListOfAnotherStructure(): void
    {
        $client        = static::createClient();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/download/%d',
            $structure->getId(),
            $foreign['list']->getId()
        ));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDownloadForbiddenForOutsider(): void
    {
        $client    = static::createClient();
        $fixtures  = $this->getFixtures($client->getContainer());
        $user      = $fixtures->createRawUser('vol_list_dl_out-'.uniqid().'@test.com', 'password');
        $foreign   = $this->createForeignList($client);
        $this->login($client, $user);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/download/%d',
            $foreign['structure']->getId(),
            $foreign['list']->getId()
        ));

        $this->assertResponseStatusCodeSame(403);
    }

    private function readXlsx(string $content) : array
    {
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $content);
        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
            $rows  = [];
            foreach ($sheet->getRowIterator() as $row) {
                $values = [];
                foreach ($row->getCellIterator() as $cell) {
                    $this->assertNotSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA, $cell->getDataType());
                    $values[] = (string) $cell->getValue();
                }
                $rows[] = $values;
            }

            return $rows;
        } finally {
            unlink($file);
        }
    }

    public function testCardsReturns404ForUnknownList(): void
    {
        $client        = static::createClient();
        [, $structure] = $this->bootUserWithStructure($client);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/cards/%d',
            $structure->getId(),
            999999999
        ));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateRejectsListOfAnotherStructure(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);

        $client->request('POST', sprintf(
            '/management/structures/volunteer-lists/%d/create/%d',
            $structure->getId(),
            $foreign['list']->getId()
        ));

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame(
            $foreign['structure']->getId(),
            $this->reloadList($container, $foreign['list']->getId())->getStructure()->getId(),
            'A foreign list must never be moved into the caller\'s structure'
        );
    }

    public function testDeleteRejectsListOfAnotherStructure(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/remove/%s/%d',
            $structure->getId(),
            $this->getCsrfToken($container),
            $foreign['list']->getId()
        ));

        $this->assertResponseStatusCodeSame(404);
        $this->assertNotNull($this->reloadList($container, $foreign['list']->getId()));
    }

    public function testDeleteOneVolunteerRejectsListOfAnotherStructure(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);

        $client->request('GET', sprintf(
            '/management/structures/volunteer-lists/%d/remove-one-volunteer/%s/%d/%d',
            $structure->getId(),
            $this->getCsrfToken($container),
            $foreign['list']->getId(),
            $foreign['volunteer']->getId()
        ));

        $this->assertResponseStatusCodeSame(404);
        $this->assertCount(1, $this->reloadList($container, $foreign['list']->getId())->getVolunteers());
    }

    public function testCardsAddVolunteerRejectsVolunteerOutsidePerimeter(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $foreign       = $this->createForeignList($client);
        $ownList       = $this->getFixtures($container)->createVolunteerList($structure, 'Own-List-'.uniqid());
        $url           = sprintf('/management/structures/volunteer-lists/%d/cards/%d', $structure->getId(), $ownList->getId());

        $client->request('POST', $url, [
            'add_volunteer' => ['externalId' => $foreign['volunteer']->getExternalId()],
        ]);

        $this->assertCount(0, $this->reloadList($container, $ownList->getId())->getVolunteers());

        $client->request('GET', $url);
        $this->assertStringNotContainsString($foreign['email'], $client->getResponse()->getContent());
    }

    public function testCardsAddVolunteerStillAddsOwnVolunteer(): void
    {
        $client        = static::createClient();
        $container     = $client->getContainer();
        [, $structure] = $this->bootUserWithStructure($client);
        $fixtures      = $this->getFixtures($container);
        $own           = $fixtures->createStandaloneVolunteer('VL-OWN-'.uniqid(), 'vl-own-'.uniqid().'@test.com');
        $fixtures->assignVolunteerToStructure($own, $structure);
        $ownList       = $fixtures->createVolunteerList($structure, 'Own-List-'.uniqid());

        $client->request('POST', sprintf(
            '/management/structures/volunteer-lists/%d/cards/%d',
            $structure->getId(),
            $ownList->getId()
        ), [
            'add_volunteer' => ['externalId' => $own->getExternalId()],
        ]);

        $this->assertCount(1, $this->reloadList($container, $ownList->getId())->getVolunteers());
    }
}
