<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Entity\UserAuditLog;
use App\Form\Model\Campaign as CampaignModel;
use App\Form\Model\SmsTrigger;
use App\Manager\CampaignManager;
use App\Tests\Base\BaseWebTestCase;
use App\Tests\Fixtures\DataFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class ImpersonationTest extends BaseWebTestCase
{
    private KernelBrowser $client;
    private DataFixtures $fixtures;

    protected function setUp() : void
    {
        $this->client   = static::createClient();
        $container      = $this->client->getContainer();
        $this->fixtures = new DataFixtures(
            $container->get('doctrine.orm.entity_manager'),
            $container->get('security.password_hasher')
        );
    }

    private function root() : User
    {
        $root = $this->fixtures->createRawUser('root-'.uniqid().'@test.com', 'password', true);
        $root->setFirstName('Rita');
        $root->setLastName('Root');
        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $em->persist($root);
        $em->flush();

        return $root;
    }

    private function target(bool $admin = false) : User
    {
        $user      = $this->fixtures->createRawUser('target-'.uniqid().'@test.com');
        $structure = $this->fixtures->createStructure('TARGET STRUCTURE', 'EXT-TARGET-'.uniqid());
        $this->fixtures->assignUserToStructure($user, $structure);
        $user->setFirstName('Tom');
        $user->setLastName('Target');
        $user->setIsAdmin($admin);
        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function impersonate(User $target) : void
    {
        $crawler = $this->client->request('GET', '/admin/redcall-users');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('input[name="_switch_user"][value="%s"]', $target->getUsername()))
                        ->closest('form')
                        ->form();
        $this->client->submit($form);
        $this->assertResponseRedirects();
        $this->client->followRedirect();
    }

    private function currentToken()
    {
        return $this->client->getContainer()->get('security.token_storage')->getToken();
    }

    public function testRootCanImpersonateAndComeBack() : void
    {
        $root   = $this->root();
        $target = $this->target();
        $this->login($this->client, $root);

        $this->impersonate($target);

        $this->assertResponseIsSuccessful();
        $this->assertInstanceOf(SwitchUserToken::class, $this->currentToken());
        $this->assertSame($target->getUserIdentifier(), $this->currentToken()->getUserIdentifier());
        $this->assertSelectorTextContains('.alert-warning[role="status"]', 'Tom Target');
        $this->assertSelectorTextContains('.alert-warning[role="status"]', 'Rita Root');

        // "Back to my account", from the banner.
        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->filter('.alert-warning[role="status"] form')->form());
        $this->assertResponseRedirects();
        $this->client->followRedirect();

        $this->assertNotInstanceOf(SwitchUserToken::class, $this->currentToken());
        $this->assertSame($root->getUserIdentifier(), $this->currentToken()->getUserIdentifier());
        $this->assertSelectorNotExists('.alert-warning[role="status"]');
    }

    public function testSwitchThroughTheQueryStringIsRefused() : void
    {
        $root   = $this->root();
        $target = $this->target();
        $this->login($this->client, $root);

        $this->client->request('GET', '/?_switch_user='.urlencode($target->getUsername()));

        $this->assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/');
        $this->assertSelectorNotExists('.alert-warning[role="status"]');
    }

    public function testSwitchWithoutCsrfTokenIsRefused() : void
    {
        $root   = $this->root();
        $target = $this->target();
        $this->login($this->client, $root);

        $this->client->request('POST', '/', ['_switch_user' => $target->getUsername(), '_csrf_token' => 'nope']);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testAdminWhoIsNotRootCannotImpersonate() : void
    {
        $admin  = $this->target(true);
        $target = $this->target();
        $this->login($this->client, $admin);

        $crawler = $this->client->request('GET', '/admin/redcall-users');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('input[name="_switch_user"]'));

        // Even with a valid token taken from a page, the firewall says no.
        $token = $this->client->getContainer()->get('security.csrf.token_manager')->getToken('switch_user')->getValue();
        $this->client->request('POST', '/', ['_switch_user' => $target->getUsername(), '_csrf_token' => $token]);
        $this->assertNotInstanceOf(SwitchUserToken::class, $this->currentToken());
    }

    public function testAuditLogNamesTheRootBehindTheImpersonatedAdmin() : void
    {
        $root   = $this->root();
        $admin  = $this->target(true);
        $victim = $this->fixtures->createRawUser('victim-'.uniqid().'@test.com');
        $this->login($this->client, $root);

        $this->impersonate($admin);

        $csrf = $this->client->getContainer()->get('security.csrf.token_manager')->getToken('pegass')->getValue();
        $this->client->request('GET', sprintf('/admin/redcall-users/toggle-trust/%s/%s', $csrf, $victim->getId()));

        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();
        /** @var UserAuditLog $log */
        $log = $em->getRepository(UserAuditLog::class)->findOneBy(['targetUser' => $victim->getId()], ['id' => 'DESC']);
        $this->assertNotNull($log);
        $this->assertSame($root->getId(), $log->getActor()->getId());
        $this->assertSame('Rita Root (as Tom Target)', $log->getActorLabel());
    }

    public function testNoMessageIsSentWhileImpersonating() : void
    {
        $root   = $this->root();
        $target = $this->target();

        $original = new UsernamePasswordToken($root, 'main', $root->getRoles());
        $this->client->getContainer()->get('security.token_storage')->setToken(
            new SwitchUserToken($target, 'main', $target->getRoles(), $original)
        );

        $this->expectException(AccessDeniedHttpException::class);
        $this->client->getContainer()->get(CampaignManager::class)->launchNewCampaign(new CampaignModel(new SmsTrigger()));
    }
}
