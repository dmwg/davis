<?php

namespace App\Tests\Functional;

use App\Entity\Calendar;
use App\Entity\CalendarInstance;
use App\Entity\Principal;
use Doctrine\ORM\EntityManagerInterface;
use Sabre\DAV\Sharing\Plugin as SharingPlugin;

/**
 * Builds calendars covering every way to get (or not get) write access:
 *
 *  alice/work      owned by alice
 *                  bob is a write delegate of alice, carol only a read delegate
 *                  gina is in the `team` group, which is a write delegate of alice
 *                  shared read-write with dave, whose write delegate is erin
 *                  shared read-only with frank
 *  alice/readonly  only a read-only instance (like the birthday calendar)
 *  root            an administrator
 */
trait WriteAccessScenarioTrait
{
    private function buildWriteAccessScenario(EntityManagerInterface $em): void
    {
        $principals = [];
        foreach (['alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'gina', 'root'] as $name) {
            $principals[$name] = (new Principal())
                ->setUri(Principal::PREFIX.$name)
                ->setEmail($name.'@example.com')
                ->setDisplayName(ucfirst($name))
                ->setIsAdmin('root' === $name);
            $em->persist($principals[$name]);
        }

        $proxy = function (string $uri, array $members) use ($em): Principal {
            $principal = (new Principal())->setUri($uri)->setIsMain(false);
            foreach ($members as $member) {
                $principal->addDelegee($member);
            }
            $em->persist($principal);

            return $principal;
        };

        $team = $proxy(Principal::PREFIX.'team', [$principals['gina']]);
        $proxy(Principal::PREFIX.'alice'.Principal::WRITE_PROXY_SUFFIX, [$principals['bob'], $team]);
        $proxy(Principal::PREFIX.'alice'.Principal::READ_PROXY_SUFFIX, [$principals['carol']]);
        $proxy(Principal::PREFIX.'dave'.Principal::WRITE_PROXY_SUFFIX, [$principals['erin']]);
        $proxy(Principal::PREFIX.'frank'.Principal::WRITE_PROXY_SUFFIX, [$principals['gina']]);

        $work = new Calendar();
        $instance = fn (Calendar $calendar, string $owner, string $uri, int $access) => $em->persist(
            (new CalendarInstance())
                ->setCalendar($calendar)
                ->setPrincipalUri(Principal::PREFIX.$owner)
                ->setUri($uri)
                ->setDisplayName('Work')
                ->setAccess($access)
        );
        $instance($work, 'alice', 'work', SharingPlugin::ACCESS_SHAREDOWNER);
        $instance($work, 'dave', 'shared-work-dave', SharingPlugin::ACCESS_READWRITE);
        $instance($work, 'frank', 'shared-work-frank', SharingPlugin::ACCESS_READ);

        $instance(new Calendar(), 'alice', 'readonly', SharingPlugin::ACCESS_READ);

        $em->flush();
    }
}
