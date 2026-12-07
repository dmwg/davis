<?php

namespace App\Tests\Functional;

use App\Security\AdminUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class WriteAccessControllerTest extends WebTestCase
{
    use WriteAccessScenarioTrait;

    public function testOverview(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));
        $this->buildWriteAccessScenario(static::getContainer()->get('doctrine.orm.entity_manager'));

        $crawler = $client->request('GET', '/write-access');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Calendar write access');

        $row = $crawler->filter('#write-access tbody tr')->reduce(fn ($tr) => str_contains($tr->text(), 'alice') && str_contains($tr->text(), 'work'));
        $this->assertCount(1, $row);
        $this->assertSame(['alice', 'bob', 'dave', 'erin', 'gina'], $row->filter('.writer code')->each(fn ($code) => $code->text()));
        $this->assertStringContainsString('delegate of dave', $row->text());
        $this->assertStringNotContainsString('root', $row->text());

        $crawler = $client->request('GET', '/write-access?admins=1');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('administrator', $crawler->filter('#write-access')->text());
    }

    public function testLinkedFromUsersPage(): void
    {
        $client = static::createClient();
        $client->loginUser(new AdminUser('admin', 'test'));

        $client->request('GET', '/users/');

        $this->assertSelectorExists('a[href="/write-access"]');
    }

    public function testRequiresLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/write-access');

        $this->assertResponseRedirects();
    }
}
