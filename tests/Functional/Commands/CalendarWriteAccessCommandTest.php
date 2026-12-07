<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Tests\Functional\WriteAccessScenarioTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CalendarWriteAccessCommandTest extends KernelTestCase
{
    use WriteAccessScenarioTrait;

    private EntityManagerInterface $em;
    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->commandTester = new CommandTester((new Application($kernel))->find('davis:calendar:write-access'));

        $this->em->getConnection()->beginTransaction();
        $this->buildWriteAccessScenario($this->em);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    /**
     * @return array<string, array> calendars of the json output, keyed by owner/uri
     */
    private function runJson(array $options = []): array
    {
        $this->commandTester->execute(['--format' => 'json'] + $options);
        $this->commandTester->assertCommandIsSuccessful();

        $calendars = [];
        foreach (json_decode($this->commandTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR) as $calendar) {
            $calendars[$calendar['owner'].'/'.$calendar['uri']] = $calendar;
        }

        return $calendars;
    }

    private static function usernames(array $calendar): array
    {
        return array_column($calendar['writers'], 'username');
    }

    public function testListsEveryAccountThatCanWrite(): void
    {
        $calendars = $this->runJson();

        $this->assertSame(['alice', 'bob', 'dave', 'erin', 'gina'], self::usernames($calendars['alice/work']));

        $via = array_column($calendars['alice/work']['writers'], 'via', 'username');
        $this->assertSame([['type' => 'owner', 'of' => null]], $via['alice']);
        $this->assertSame([['type' => 'delegation', 'of' => 'alice']], $via['bob']);
        $this->assertSame([['type' => 'share', 'of' => null]], $via['dave']);
        $this->assertSame([['type' => 'delegation', 'of' => 'dave']], $via['erin']);
        // Through the `team` group; being a write delegate of frank (read-only sharee) gives nothing
        $this->assertSame([['type' => 'delegation', 'of' => 'alice']], $via['gina']);
    }

    public function testReadOnlyCalendarHasNoWriter(): void
    {
        $calendars = $this->runJson();

        // A calendar with no owner instance is reported without an owner
        $this->assertArrayHasKey('/readonly', $calendars);
        $this->assertSame([], $calendars['/readonly']['writers']);
    }

    public function testFixtureCalendarsAreListedToo(): void
    {
        $calendars = $this->runJson();

        $this->assertSame(['test_user'], self::usernames($calendars['test_user/default']));
    }

    public function testAdminsAreOnlyListedOnDemand(): void
    {
        $this->assertNotContains('root', self::usernames($this->runJson()['alice/work']));

        $calendars = $this->runJson(['--include-admins' => true]);
        $this->assertContains('root', self::usernames($calendars['alice/work']));
        // Only admins (the fixtures' test_user is one too) can write to a read-only calendar
        $this->assertContains('root', self::usernames($calendars['/readonly']));
        foreach ($calendars['/readonly']['writers'] as $writer) {
            $this->assertSame([['type' => 'admin', 'of' => null]], $writer['via']);
        }
    }

    public function testOwnerFilter(): void
    {
        $this->assertSame(['alice/work'], array_keys($this->runJson(['--owner' => 'alice'])));
    }

    public function testTable(): void
    {
        $this->commandTester->execute(['--owner' => 'alice']);
        $this->commandTester->assertCommandIsSuccessful();
        $display = $this->commandTester->getDisplay();

        $this->assertStringContainsString('alice, bob, dave, erin, gina', $display);
        $this->assertStringNotContainsString('carol', $display);
        $this->assertStringNotContainsString('frank', $display);

        $this->commandTester->execute(['--owner' => 'alice', '--details' => true]);
        $display = $this->commandTester->getDisplay();
        $this->assertStringContainsString('erin (delegate of dave)', $display);
        $this->assertStringContainsString('dave (share)', $display);
    }

    public function testCsv(): void
    {
        $this->commandTester->execute(['--format' => 'csv', '--owner' => 'alice']);
        $this->commandTester->assertCommandIsSuccessful();

        $lines = array_values(array_filter(explode("\n", $this->commandTester->getDisplay())));
        $this->assertSame('calendar_id,owner,calendar_uri,calendar_name,username,display_name,via', $lines[0]);
        $this->assertCount(6, $lines);
        $this->assertStringEndsWith(',alice,work,Work,erin,Erin,"delegate of dave"', $lines[4]);
    }

    public function testUnknownFormat(): void
    {
        $this->assertSame(Command::INVALID, $this->commandTester->execute(['--format' => 'xml']));
    }
}
