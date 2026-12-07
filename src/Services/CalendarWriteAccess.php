<?php

namespace App\Services;

use App\Entity\CalendarInstance;
use App\Entity\Principal;
use App\Repository\CalendarInstanceRepository;
use App\Repository\PrincipalRepository;
use Sabre\DAV\Sharing\Plugin as SharingPlugin;

/**
 * Works out, for every calendar, which user accounts can write to it over CalDAV.
 *
 * It mirrors the rules sabre/dav applies, so the overview matches what the DAV server enforces:
 *  - {DAV:}write is granted to the principal of every instance with owner or read-write access,
 *    and to that principal's `calendar-proxy-write` group (\Sabre\CalDAV\SharedCalendar::getACL()).
 *    A read-only instance (a read share, the birthday calendar) grants nothing;
 *  - a principal holds whatever is granted to a group it belongs to, recursively
 *    (\Sabre\DAVACL\Plugin::getPrincipalMembership()). Delegates are the members of the
 *    `calendar-proxy-write` group, stored in `groupmembers`;
 *  - admin principals hold every privilege on every node (\Sabre\DAVACL\Plugin::$adminPrincipals).
 *
 * Share invitations are not checked: sabre/dav grants access to a sharee whatever the invite status.
 *
 * In a reason, `of` is the account whose write delegate the user is, null for the other types.
 *
 * @psalm-type WriteReason = array{type: string, of: ?string}
 * @psalm-type Writer = array{username: string, displayName: ?string, via: list<WriteReason>}
 * @psalm-type CalendarWriters = array{calendarId: int, owner: ?string, uri: ?string, displayName: ?string, writers: list<Writer>}
 */
class CalendarWriteAccess
{
    /** The user owns the calendar */
    public const VIA_OWNER = 'owner';
    /** The calendar was shared with the user with read-write access */
    public const VIA_SHARE = 'share';
    /** The user is a write delegate (calendar-proxy-write member) of `of`, who owns the calendar or has it shared read-write */
    public const VIA_DELEGATION = 'delegation';
    /** The user is an administrator, who can write everywhere */
    public const VIA_ADMIN = 'admin';

    public function __construct(
        private CalendarInstanceRepository $instanceRepository,
        private PrincipalRepository $principalRepository,
    ) {
    }

    /**
     * @param bool        $includeAdmins add administrators, who can write to every calendar, to each list
     * @param string|null $owner         only report the calendars owned by this username
     *
     * @return list<CalendarWriters> sorted by owner then calendar uri; writers sorted by username
     */
    public function collect(bool $includeAdmins = false, ?string $owner = null): array
    {
        $principals = $this->principalRepository->findAllWithDelegeesByUri();

        $admins = [];
        if ($includeAdmins) {
            foreach ($principals as $principal) {
                if ($principal->getIsMain() && $principal->getIsAdmin()) {
                    $admins[] = $principal->getUri();
                }
            }
        }

        $instancesByCalendar = [];
        foreach ($this->instanceRepository->findAllWithCalendars() as $instance) {
            $instancesByCalendar[$instance->getCalendar()->getId()][] = $instance;
        }

        $report = [];
        foreach ($instancesByCalendar as $calendarId => $instances) {
            $ownerInstance = $this->findOwnerInstance($instances);
            $ownerUsername = $ownerInstance ? self::username($ownerInstance->getPrincipalUri()) : null;

            if (null !== $owner && $ownerUsername !== $owner) {
                continue;
            }

            /** @var array<string, Writer> $writers */
            $writers = [];
            foreach ($instances as $instance) {
                $access = $instance->getAccess();
                $principalUri = $instance->getPrincipalUri();
                if (null === $principalUri || !in_array($access, [SharingPlugin::ACCESS_NOTSHARED, SharingPlugin::ACCESS_SHAREDOWNER, SharingPlugin::ACCESS_READWRITE], true)) {
                    continue;
                }

                $grantee = self::username($principalUri);

                // The principal itself (and anyone who is a member of it, should it be used as a group)
                $direct = SharingPlugin::ACCESS_READWRITE === $access ? self::VIA_SHARE : self::VIA_OWNER;
                foreach ($this->resolveMembers($principalUri, $principals) as $uri) {
                    if ($uri === $principalUri) {
                        $this->addWriter($writers, $uri, $principals, $direct, null);
                    } else {
                        $this->addWriter($writers, $uri, $principals, self::VIA_DELEGATION, $grantee);
                    }
                }

                // Its write delegates
                foreach ($this->resolveMembers($principalUri.Principal::WRITE_PROXY_SUFFIX, $principals) as $uri) {
                    $this->addWriter($writers, $uri, $principals, self::VIA_DELEGATION, $grantee);
                }
            }

            foreach ($admins as $uri) {
                $this->addWriter($writers, $uri, $principals, self::VIA_ADMIN, null);
            }

            ksort($writers, SORT_NATURAL | SORT_FLAG_CASE);

            $reference = $ownerInstance ?? $instances[0];
            $report[] = [
                'calendarId' => $calendarId,
                'owner' => $ownerUsername,
                'uri' => $reference->getUri(),
                'displayName' => $reference->getDisplayName(),
                'writers' => array_values($writers),
            ];
        }

        usort($report, fn (array $a, array $b) => [(string) $a['owner'], (string) $a['uri']] <=> [(string) $b['owner'], (string) $b['uri']]);

        return $report;
    }

    /**
     * The account name of a principal, i.e. its uri without the `principals/` prefix.
     */
    public static function username(string $principalUri): string
    {
        return str_starts_with($principalUri, Principal::PREFIX) ? substr($principalUri, strlen(Principal::PREFIX)) : $principalUri;
    }

    /**
     * @param CalendarInstance[] $instances
     */
    private function findOwnerInstance(array $instances): ?CalendarInstance
    {
        foreach ($instances as $instance) {
            if (!$instance->isShared()) {
                return $instance;
            }
        }

        return null;
    }

    /**
     * The uris of the user principals that hold what is granted to $groupUri: the principal
     * itself if it is a user, and the members of the group, recursively.
     *
     * @param array<string, Principal> $principals
     *
     * @return list<string>
     */
    private function resolveMembers(string $groupUri, array $principals): array
    {
        $users = [];
        $queue = [$groupUri];
        $seen = [$groupUri => true];

        while ($queue) {
            $uri = array_shift($queue);
            $principal = $principals[$uri] ?? null;

            if ($principal) {
                if ($principal->getIsMain()) {
                    $users[] = $uri;
                }
                foreach ($principal->getDelegees() as $member) {
                    if (!isset($seen[$member->getUri()])) {
                        $seen[$member->getUri()] = true;
                        $queue[] = $member->getUri();
                    }
                }
            } elseif ($uri === $groupUri && !str_ends_with($uri, Principal::WRITE_PROXY_SUFFIX) && !str_ends_with($uri, Principal::READ_PROXY_SUFFIX)) {
                // An instance can point at a principal that no longer exists: still report the account
                $users[] = $uri;
            }
        }

        return $users;
    }

    /**
     * @param array<string, Writer>    $writers
     * @param array<string, Principal> $principals
     */
    private function addWriter(array &$writers, string $principalUri, array $principals, string $type, ?string $of): void
    {
        $username = self::username($principalUri);

        if (!isset($writers[$username])) {
            $writers[$username] = [
                'username' => $username,
                'displayName' => isset($principals[$principalUri]) ? $principals[$principalUri]->getDisplayName() : null,
                'via' => [],
            ];
        }

        $reason = ['type' => $type, 'of' => $of];
        if (!in_array($reason, $writers[$username]['via'], true)) {
            $writers[$username]['via'][] = $reason;
        }
    }
}
