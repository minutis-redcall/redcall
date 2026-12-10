<?php

namespace App\Tests\Controller\Management;

use App\Entity\Structure;
use App\Entity\User;
use App\Tests\Base\BaseWebTestCase;
use App\Tests\Fixtures\DataFixtures;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * A DT with two ULs:
 *   - the DT user holds the DT and, materialized, both ULs (via DT on them);
 *   - the UL manager holds UL A only (direct);
 *   - an outsider holds UL B only.
 */
class RightsControllerTest extends BaseWebTestCase
{
    private DataFixtures $fixtures;
    private $client;

    /** @var array<string, Structure> */
    private array $structures = [];

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp() : void
    {
        $this->client   = static::createClient();
        $container      = $this->client->getContainer();
        $em             = $container->get('doctrine.orm.entity_manager');
        $this->fixtures = new DataFixtures($em, $container->get('security.password_hasher'));

        $dt  = $this->structure('DT TEST', 'DT75');
        $ulA = $this->structure('UL ALPHA', 'ULA');
        $ulB = $this->structure('UL BETA', 'ULB');
        $ulA->setParentStructure($dt);
        $ulB->setParentStructure($dt);
        $em->persist($ulA);
        $em->persist($ulB);
        $em->flush();

        $this->users['dt']       = $this->user('dt', 'Zoé', 'Delta', [$dt, $ulA, $ulB]);
        $this->users['manager']  = $this->user('manager', 'Alice', 'Martin', [$ulA]);
        $this->users['outsider'] = $this->user('outsider', 'Bob', 'Bernard', [$ulB]);

        // An untrusted account on UL A must not be listed.
        $untrusted = $this->user('untrusted', 'Ghost', 'Ghost', [$ulA]);
        $untrusted->setIsTrusted(false);
        $em->persist($untrusted);

        // The manager's volunteer record belongs to UL A.
        $volunteer = $this->fixtures->createVolunteer($this->users['manager'], 'NIVOL-MANAGER', 'alice@test.com');
        $this->fixtures->assignVolunteerToStructure($volunteer, $ulA);

        $em->flush();
    }

    private function structure(string $name, string $shortcut) : Structure
    {
        $structure = $this->fixtures->createStructure($name, 'EXT-'.$shortcut.'-'.uniqid());
        $structure->setShortcut($shortcut);
        $this->structures[$shortcut] = $structure;

        return $structure;
    }

    private function user(string $key, string $firstName, string $lastName, array $structures) : User
    {
        $user = $this->fixtures->createRawUser($key.'-'.uniqid().'@test.com');
        $user->setFirstName($firstName);
        $user->setLastName($lastName);
        foreach ($structures as $structure) {
            $this->fixtures->assignUserToStructure($user, $structure);
        }

        return $user;
    }

    public function testIndexListsMyStructuresWithCounts() : void
    {
        $this->login($this->client, $this->users['manager']);
        $crawler = $this->client->request('GET', '/management/rights');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('.rights-row');
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('UL ALPHA', $rows->text());
        // 1 volunteer, 2 trusted triggerers (DT user + manager).
        $this->assertSame('1', trim($rows->filter('td.num')->eq(0)->text()));
        $this->assertSame('2', trim($rows->filter('.count-all')->text()));
        // Only the manager is direct: the DT user inherits UL A from the DT.
        $this->assertSame('1', trim($rows->filter('.count-direct')->text()));
        $this->assertCount(1, $crawler->filter('#rights-direct-only'));
        $this->assertStringContainsString('direct=1', $rows->filter('.rights-download')->attr('data-href-direct'));
    }

    public function testDirectCountOnTopStructure() : void
    {
        $this->login($this->client, $this->users['dt']);
        $crawler = $this->client->request('GET', '/management/rights');

        $this->assertResponseIsSuccessful();
        $counts = [];
        $crawler->filter('.rights-row')->each(function ($row) use (&$counts) {
            $counts[trim($row->filter('.rights-shortcut')->text())] = [
                trim($row->filter('.count-all')->text()),
                trim($row->filter('.count-direct')->text()),
            ];
        });

        // DT: the DT user, direct. UL A: DT user (via) + manager (direct).
        // UL B: DT user (via) + outsider (direct).
        $this->assertSame(['DT75' => ['1', '1'], 'ULA' => ['2', '1'], 'ULB' => ['2', '1']], $counts);
    }

    public function testTriggererRowsAreTaggedDirectOrVia() : void
    {
        $this->login($this->client, $this->users['manager']);
        $crawler = $this->client->request('GET', sprintf('/management/rights/%d/triggerers', $this->structures['ULA']->getId()));

        $this->assertCount(1, $crawler->filter('tbody tr.is-via'));
        $this->assertCount(1, $crawler->filter('tbody tr.is-direct'));
        $this->assertCount(0, $crawler->filter('.has-no-direct'));
    }

    public function testDownloadDirectOnly() : void
    {
        $this->login($this->client, $this->users['manager']);
        $this->client->request('GET', sprintf('/management/rights/%d/download?direct=1', $this->structures['ULA']->getId()));

        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertStringContainsString('declencheurs-directs.ULA.xlsx', $response->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $response->getContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);

        // Header + the manager only: the DT user's access is inherited.
        $this->assertCount(2, $rows);
        $this->assertSame(['Martin', 'direct'], [$rows[1][1], $rows[1][4]]);
    }

    public function testTriggerersShowScope() : void
    {
        $this->login($this->client, $this->users['manager']);
        $crawler = $this->client->request('GET', sprintf('/management/rights/%d/triggerers', $this->structures['ULA']->getId()));

        $this->assertResponseIsSuccessful();
        $lines = $crawler->filter('tbody tr');
        $this->assertCount(2, $lines);

        // Sorted by last name: Delta (DT user), then Martin (manager).
        $this->assertStringContainsString('Delta', $lines->eq(0)->text());
        $this->assertStringContainsString('via DT75', $lines->eq(0)->text());
        // can_trigger collapses the materialized sub-tree to the DT.
        $this->assertSame('DT75', trim($lines->eq(0)->filter('td.structures')->eq(1)->text()));

        $this->assertStringContainsString('Martin', $lines->eq(1)->text());
        $this->assertCount(1, $lines->eq(1)->filter('.scope-badge.is-direct'));
        $this->assertSame('ULA', trim($lines->eq(1)->filter('td.structures')->eq(0)->text()));

        $this->assertSame('Alice Martin (NIVOL-MANAGER)', $lines->eq(1)->filter('.select-triggerer')->attr('data-label'));
    }

    /**
     * Volunteer attachments are explicit, not a materialized sub-tree: a
     * volunteer on both the DT and UL A belongs to both, UL A included.
     */
    public function testVolunteerBelongingIsNotCollapsedToTheDt() : void
    {
        $volunteer = $this->fixtures->createVolunteer($this->users['dt'], 'NIVOL-DT', 'zoe@test.com');
        $this->fixtures->assignVolunteerToStructure($volunteer, $this->structures['DT75']);
        $this->fixtures->assignVolunteerToStructure($volunteer, $this->structures['ULA']);

        $this->login($this->client, $this->users['manager']);
        $ulA = $this->structures['ULA']->getId();

        $crawler = $this->client->request('GET', sprintf('/management/rights/%d/triggerers', $ulA));
        $delta   = $crawler->filter('tbody tr')->eq(0);
        $this->assertStringContainsString('Delta', $delta->text());
        $this->assertSame('DT75, ULA', trim($delta->filter('td.structures')->eq(0)->text()));
        // What they can trigger is still collapsed to the DT.
        $this->assertSame('DT75', trim($delta->filter('td.structures')->eq(1)->text()));

        $this->client->request('GET', sprintf('/management/rights/%d/download', $ulA));
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->client->getResponse()->getContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);
        $this->assertSame(['Delta', 'DT75, ULA', 'DT75'], [$rows[1][1], $rows[1][5], $rows[1][6]]);

        $this->client->request('GET', sprintf('/management/structures/export/%d', $ulA));
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $this->client->getResponse()->getContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);
        $byNivol = array_column($rows, 6, 0);
        $this->assertSame('DT75, ULA', $byNivol['NIVOL-DT']);
    }

    public function testCannotSeeAStructureOutsideMyScope() : void
    {
        $this->login($this->client, $this->users['manager']);

        $this->client->request('GET', sprintf('/management/rights/%d/triggerers', $this->structures['ULB']->getId()));
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/management/rights/%d/download', $this->structures['ULB']->getId()));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testDetailsOnlyForSomeoneWhoCanTriggerTheStructure() : void
    {
        $this->login($this->client, $this->users['manager']);
        $ulA = $this->structures['ULA']->getId();

        $this->client->request('GET', sprintf('/management/rights/%d/triggerers/%s', $ulA, $this->users['dt']->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('DT TEST', $this->client->getResponse()->getContent());

        // The outsider holds UL B only: not reachable through UL A.
        $this->client->request('GET', sprintf('/management/rights/%d/triggerers/%s', $ulA, $this->users['outsider']->getId()));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testDownloadIsAnXlsx() : void
    {
        $this->login($this->client, $this->users['manager']);
        $this->client->request('GET', sprintf('/management/rights/%d/download', $this->structures['ULA']->getId()));

        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('declencheurs.ULA.xlsx', $response->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $response->getContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);

        $this->assertSame(
            ['nivol', 'nom', 'prenom', 'email', 'perimetre', 'volunteer_belongs_to', 'can_trigger', 'derniere_connexion', 'dernier_declenchement'],
            $rows[0]
        );
        $this->assertCount(3, $rows);
        $this->assertSame(['Delta', 'via DT75', 'DT75'], [$rows[1][1], $rows[1][4], $rows[1][6]]);
        $this->assertSame(['NIVOL-MANAGER', 'Martin', 'direct', 'ULA', 'ULA'], [$rows[2][0], $rows[2][1], $rows[2][4], $rows[2][5], $rows[2][6]]);
    }
}
