<?php

namespace OCA\Appointments\Backend;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * "Members" of an appointment are the owners of the shared calendars selected in
 * "Check for conflicts in…" when BackendUtils::CLS_TMM_INCLUDE_SHARED_OWNERS is on.
 *
 * - When an appointment is booked, members are added as ATTENDEEs carrying the
 *   BackendUtils::X_MEMBER_PARAM parameter (value = Nextcloud user id).
 * - Every time the appointment is updated or deleted in the destination calendar,
 *   a copy is synced into the default calendar of each member listed in the event.
 *   Copies are written directly (like CalDAV scheduling does for local users),
 *   so a read-only share is enough.
 * - Members receive the emails (@see DavListener).
 *
 * A copy has the same UID and URI as the original, carries BackendUtils::X_COPY_OF
 * (set to the destination calendar id) and does not carry the private app properties,
 * which makes DavListener ignore it (no emails, no hash changes).
 */
class SharedCalendarMembers
{
    public const SYNC_UPDATE = 'update';
    public const SYNC_TRASH = 'trash';
    public const SYNC_DELETE = 'delete';
    public const SYNC_RESTORE = 'restore';

    /** app properties that must not be copied */
    private const STRIP_PROPS = [
        ApptDocProp::PROP_NAME,
        BackendUtils::TZI_PROP,
        BackendUtils::X_TKN,
        BackendUtils::X_DSR,
    ];

    public function __construct(
        private CalDavBackend   $backend,
        private BackendUtils    $utils,
        private IDBConnection   $db,
        private IConfig         $config,
        private IUserManager    $userManager,
        private LoggerInterface $logger,
    )
    {
    }

    /**
     * Owners of the shared calendars selected for conflict check
     *
     * @return array<string, array{name: string, email: string}> [userId => info]
     */
    public function getMembers(string $userId, array $settings): array
    {
        if ($settings[BackendUtils::CLS_TS_MODE] !== BackendUtils::CLS_TS_MODE_TEMPLATE
            || $settings[BackendUtils::CLS_TMM_INCLUDE_SHARED_OWNERS] !== true
            || count($settings[BackendUtils::CLS_TMM_MORE_CALS]) === 0) {
            return [];
        }

        $wanted = array_flip(array_map('strval', $settings[BackendUtils::CLS_TMM_MORE_CALS]));

        $ret = [];
        foreach ($this->backend->getCalendarsForUser(BackendManager::PRINCIPAL_PREFIX . $userId) as $c) {
            if (!isset($wanted[(string)$c['id']])) {
                continue;
            }
            $info = $this->utils->transformCalInfo($c, false);
            // ownerId is '' for own calendars and for non-user owners (ex: rooms)
            $ownerId = $info['ownerId'] ?? '';
            if ($ownerId === '' || $ownerId === $userId || isset($ret[$ownerId])) {
                continue;
            }
            $user = $this->getEligibleOwner($ownerId);
            if ($user === null) {
                $this->logger->warning('Shared calendar owner ' . $ownerId . ' is disabled or has no email address, not added to appointments');
                continue;
            }
            $ret[$ownerId] = [
                'name' => $user->getDisplayName(),
                'email' => (string)$user->getEMailAddress(),
            ];
        }
        return $ret;
    }

    /**
     * An owner can be a member only when enabled and with an email address (ATTENDEE needs one)
     */
    public function getEligibleOwner(string $ownerId): ?IUser
    {
        $user = $this->userManager->get($ownerId);
        if ($user === null || !$user->isEnabled() || empty($user->getEMailAddress())) {
            return null;
        }
        return $user;
    }

    /**
     * Adds members as attendees, called when an appointment is booked
     */
    public function addMemberAttendees(string $data, string $userId, array $settings): string
    {
        try {
            $members = $this->getMembers($userId, $settings);
            if (count($members) === 0) {
                return $data;
            }

            /** @var VCalendar $vo */
            $vo = Reader::read($data);
            if (!isset($vo->VEVENT)) {
                return $data;
            }
            /** @var VEvent $evt */
            $evt = $vo->VEVENT;
            foreach ($members as $memberId => $member) {
                // added after the booker, BackendUtils::getAttendee() uses the first attendee
                $a = $evt->add('ATTENDEE', 'mailto:' . $member['email']);
                $a['CN'] = $member['name'];
                $a['CUTYPE'] = 'INDIVIDUAL';
                $a['ROLE'] = 'REQ-PARTICIPANT';
                $a['PARTSTAT'] = 'ACCEPTED';
                // the copy in the member's calendar is managed by this class, not by CalDAV scheduling
                $a['SCHEDULE-AGENT'] = 'CLIENT';
                $a[BackendUtils::X_MEMBER_PARAM] = $memberId;
            }
            return $vo->serialize();
        } catch (\Throwable $e) {
            $this->logger->error('Can not add members to appointment: ' . $e->getMessage(), [
                'exception' => $e
            ]);
            return $data;
        }
    }

    /**
     * Members listed in the event (X_MEMBER_PARAM) that are allowed: the parameter is part of the
     * event data, so anyone who can edit the event could add any user id or email address.
     * Only eligible owners of a calendar shared with the page owner are kept.
     *
     * @return array<string, IUser> [userId => user]
     */
    public function getEventMembers(?VEvent $evt, string $pageOwnerId): array
    {
        $ids = [];
        if ($evt !== null && isset($evt->ATTENDEE)) {
            foreach ($evt->ATTENDEE as $a) {
                if (isset($a[BackendUtils::X_MEMBER_PARAM])) {
                    $ids[(string)$a[BackendUtils::X_MEMBER_PARAM]] = true;
                }
            }
        }
        if (count($ids) === 0) {
            return [];
        }

        $ret = [];
        foreach ($this->backend->getCalendarsForUser(BackendManager::PRINCIPAL_PREFIX . $pageOwnerId) as $c) {
            $info = $this->utils->transformCalInfo($c, false);
            $ownerId = $info['ownerId'] ?? '';
            if ($ownerId === '' || !isset($ids[$ownerId]) || isset($ret[$ownerId])) {
                continue;
            }
            $user = $this->getEligibleOwner($ownerId);
            if ($user !== null) {
                $ret[$ownerId] = $user;
            }
        }
        if (count($ret) !== count($ids)) {
            $this->logger->debug('Appointment members ignored (no calendar shared with ' . $pageOwnerId . ', disabled or no email): '
                . implode(', ', array_keys(array_diff_key($ids, $ret))));
        }
        return $ret;
    }

    /**
     * @return string[] emails of the allowed members, taken from their accounts (not from the event)
     */
    public function getMemberEmails(?VEvent $evt, string $pageOwnerId): array
    {
        $ret = [];
        foreach ($this->getEventMembers($evt, $pageOwnerId) as $user) {
            $ret[] = (string)$user->getEMailAddress();
        }
        return array_values(array_unique($ret));
    }

    /**
     * Syncs the copies of an appointment in the members' calendars
     *
     * @param array $objectData calendar object data from a CalDAV event
     * @param array $calendarData calendar data from a CalDAV event
     * @param string $action one of self::SYNC_*
     */
    public function sync(array $objectData, array $calendarData, string $action): void
    {
        if (!isset($objectData['calendardata'], $objectData['uri'], $calendarData['id'])) {
            return;
        }

        $cd = $objectData['calendardata'];
        if (is_resource($cd)) {
            // ex: CalendarObjectRestoredEvent passes the DB stream
            $cd = stream_get_contents($cd);
        }
        if (!is_string($cd)) {
            return;
        }
        // unfold long lines
        $cd = str_replace(["\r\n ", "\r\n\t"], '', $cd);
        if (!str_contains($cd, "\r\nCATEGORIES:" . BackendUtils::APPT_CAT . "\r\n")
            || str_contains($cd, "\r\n" . BackendUtils::X_COPY_OF . ":")) {
            // not an appointment, or already a copy
            return;
        }

        try {
            /** @var VCalendar $vo */
            $vo = Reader::read($cd);
            if (!isset($vo->VEVENT) || !isset($vo->VEVENT->UID)) {
                return;
            }
            $uid = $vo->VEVENT->UID->getValue();
            $calId = (string)$calendarData['id'];

            $uri = (string)$objectData['uri'];
            [$live, $trashed] = $this->findCopies($vo, $uri, $calId, (string)($calendarData['principaluri'] ?? ''));
            switch ($action) {
                case self::SYNC_TRASH:
                    $this->forEachCopy($live, $uid, fn($id, $row) => $this->backend->deleteCalendarObject($id, $row['uri']));
                    break;
                case self::SYNC_DELETE:
                    $this->forEachCopy($live + $trashed, $uid, fn($id, $row) => $this->deletePermanently($id, $row['uri']));
                    break;
                case self::SYNC_RESTORE:
                    $this->forEachCopy(array_diff_key($trashed, $live), $uid, fn($id, $row) => $this->backend->restoreCalendarObject($row));
                    break;
                default:
                    $this->update($vo, $uid, $uri, $calId, $live, $trashed);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Can not sync appointment copies: ' . $e->getMessage(), [
                'exception' => $e
            ]);
        }
    }

    /**
     * @param array<string,array> $copies [calendarId => row]
     */
    private function forEachCopy(array $copies, string $uid, callable $fn): void
    {
        foreach ($copies as $copyCalId => $row) {
            try {
                $fn((string)$copyCalId, $row);
            } catch (\Throwable $e) {
                $this->logger->error('Can not sync appointment copy ' . $uid . ' in calendar ' . $copyCalId . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<string,array> $live existing copies [calendarId => row]
     * @param array<string,array> $trashed copies in the trash bin [calendarId => row]
     */
    private function update(VCalendar $vo, string $uid, string $uri, string $calId, array $live, array $trashed): void
    {
        $hashRow = $this->utils->getApptHashRow($uid);
        $managed = $hashRow !== null && !empty($hashRow['user_id']) && !empty($hashRow['page_id'])
            && $this->utils->loadSettingsForUserAndPage($hashRow['user_id'], $hashRow['page_id']);
        if ($managed) {
            $settings = $this->utils->getUserSettings();
            $managed = $settings[BackendUtils::CLS_TS_MODE] === BackendUtils::CLS_TS_MODE_TEMPLATE
                && (string)$settings[BackendUtils::CLS_TMM_DST_ID] === $calId;
        }
        if (!$managed) {
            // ex: restored from trash or destination calendar changed, only update existing copies
            if (count($live) > 0) {
                $copyData = $this->makeCopyData($vo, $calId);
                $this->forEachCopy($live, $uid, fn($id, $row) => $this->backend->updateCalendarObject($id, $row['uri'], $copyData));
            }
            return;
        }

        // members are taken from the event, so each appointment keeps its own members
        $targets = [];
        foreach (array_keys($this->getEventMembers($vo->VEVENT, $hashRow['user_id'])) as $memberId) {
            $targetId = $this->getDefaultCalendarId((string)$memberId);
            if ($targetId !== null && $targetId !== $calId) {
                $targets[$targetId] = true;
            }
        }

        $copyData = count($targets) > 0 ? $this->makeCopyData($vo, $calId) : '';
        foreach (array_keys($targets) as $targetId) {
            $targetId = (string)$targetId;
            try {
                if (isset($live[$targetId])) {
                    $this->backend->updateCalendarObject($targetId, $live[$targetId]['uri'], $copyData);
                    unset($live[$targetId]);
                } else {
                    if (isset($trashed[$targetId])) {
                        // the UID must be unique per calendar, including the trash bin
                        $this->deletePermanently($targetId, $trashed[$targetId]['uri']);
                    }
                    $this->backend->createCalendarObject($targetId, $uri, $copyData);
                }
            } catch (\Throwable $e) {
                $this->logger->error('Can not copy appointment ' . $uid . ' to calendar ' . $targetId . ': ' . $e->getMessage());
            }
        }

        // copies that are no longer wanted (member removed)
        $this->forEachCopy($live, $uid, fn($id, $row) => $this->deletePermanently($id, $row['uri']));
    }

    /**
     * Same calendar as CalDAV scheduling uses for invitations,
     * with a fallback to the first calendar the user owns that accepts events
     */
    private function getDefaultCalendarId(string $memberId): ?string
    {
        $principal = BackendManager::PRINCIPAL_PREFIX . $memberId;

        $defaultUri = $this->config->getUserValue($memberId, 'dav', 'defaultCalendar', CalDavBackend::PERSONAL_CALENDAR_URI);
        $cal = $this->backend->getCalendarByUri($principal, $defaultUri);
        if ($cal !== null && $this->isUsableOwnCalendar($cal)) {
            return (string)$cal['id'];
        }

        foreach ($this->backend->getCalendarsForUser($principal) as $c) {
            if ($this->isUsableOwnCalendar($c)) {
                return (string)$c['id'];
            }
        }
        $this->logger->warning('No calendar found for appointment member ' . $memberId);
        return null;
    }

    private function isUsableOwnCalendar(array $c): bool
    {
        // transformCalInfo() rejects trashed and read-only calendars
        $info = $this->utils->transformCalInfo($c);
        if ($info === null || $info['isShared'] === '1' || $c['uri'] === 'contact_birthdays') {
            return false;
        }
        $components = $c['{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set'] ?? null;
        if ($components !== null && method_exists($components, 'getValue')
            && !in_array('VEVENT', $components->getValue(), true)) {
            return false;
        }
        return true;
    }

    /**
     * Copies are derived data, they do not go to the trash bin of the calendar owner
     */
    private function deletePermanently(string $calId, string $uri): void
    {
        $this->backend->deleteCalendarObject($calId, $uri, CalDavBackend::CALENDAR_TYPE_CALENDAR, true);
    }

    /**
     * Copies are in calendars of users who share a calendar with the page owner or are listed as members.
     * They have the X_COPY_OF marker, or the same URI as the original (if a client dropped the marker).
     *
     * @return array{0: array<string,array>, 1: array<string,array>} [live, trashed], each [calendarId => row(id, calendarid, uri)]
     */
    private function findCopies(VCalendar $vo, string $uri, string $dstCalId, string $ownerPrincipal): array
    {
        $owners = [];
        foreach ($vo->VEVENT->select('ATTENDEE') as $a) {
            if (isset($a[BackendUtils::X_MEMBER_PARAM])) {
                $owners[BackendManager::PRINCIPAL_PREFIX . $a[BackendUtils::X_MEMBER_PARAM]] = true;
            }
        }
        if ($ownerPrincipal !== '') {
            foreach ($this->backend->getCalendarsForUser($ownerPrincipal) as $c) {
                $o = $c['{http://owncloud.org/ns}owner-principal'] ?? '';
                if ($o !== '' && $o !== $ownerPrincipal) {
                    $owners[$o] = true;
                }
            }
        }
        unset($owners[$ownerPrincipal]);
        if (count($owners) === 0) {
            return [[], []];
        }

        $qb = $this->db->getQueryBuilder();
        $calIds = $qb->select('id')->from('calendars')
            ->where($qb->expr()->in('principaluri', $qb->createNamedParameter(array_keys($owners), IQueryBuilder::PARAM_STR_ARRAY)))
            ->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
        if (count($calIds) === 0) {
            return [[], []];
        }

        $qb = $this->db->getQueryBuilder();
        $result = $qb->select(['id', 'calendarid', 'uri', 'calendardata', 'deleted_at'])
            ->from('calendarobjects')
            ->where($qb->expr()->in('calendarid', $qb->createNamedParameter(array_map('intval', $calIds), IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter(CalDavBackend::CALENDAR_TYPE_CALENDAR)))
            ->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($vo->VEVENT->UID->getValue())))
            ->executeQuery();

        $marker = "\r\n" . BackendUtils::X_COPY_OF . ':' . $dstCalId . "\r\n";
        $live = [];
        $trashed = [];
        while ($row = $result->fetch()) {
            $rowUri = (string)$row['uri'];
            $isCopy = $rowUri === $uri || $rowUri === str_replace('.ics', '-deleted.ics', $uri);
            if (!$isCopy) {
                $data = is_resource($row['calendardata'])
                    ? stream_get_contents($row['calendardata'])
                    : (string)$row['calendardata'];
                $isCopy = str_contains(str_replace(["\r\n ", "\r\n\t"], '', $data), $marker);
            }
            if ($isCopy) {
                $copy = [
                    'id' => $row['id'],
                    'calendarid' => $row['calendarid'],
                    'uri' => $rowUri,
                ];
                if ($row['deleted_at'] === null) {
                    $live[(string)$row['calendarid']] = $copy;
                } else {
                    $trashed[(string)$row['calendarid']] = $copy;
                }
            }
        }
        $result->closeCursor();
        return [$live, $trashed];
    }

    /**
     * Used by the conflict check: a copy is skipped only if its original really exists
     */
    public function originalExists(string $calId, string $uid): bool
    {
        $qb = $this->db->getQueryBuilder();
        $r = $qb->select('id')->from('calendarobjects')
            ->where($qb->expr()->eq('calendarid', $qb->createNamedParameter((int)$calId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter(CalDavBackend::CALENDAR_TYPE_CALENDAR)))
            ->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->isNull('deleted_at'))
            ->setMaxResults(1)
            ->executeQuery();
        $found = $r->fetchOne() !== false;
        $r->closeCursor();
        return $found;
    }

    private function makeCopyData(VCalendar $vo, string $dstCalId): string
    {
        $copy = clone $vo;
        foreach ($copy->select('VEVENT') as $evt) {
            foreach (self::STRIP_PROPS as $prop) {
                $evt->remove($prop);
            }
            $evt->add(BackendUtils::X_COPY_OF, $dstCalId);
            // members' changes to their copy (decline, delete...) must not send an iTIP REPLY
            // to the organizer, even if a client drops SCHEDULE-AGENT from the member ATTENDEE
            if (isset($evt->ORGANIZER)) {
                $evt->ORGANIZER['SCHEDULE-AGENT'] = 'CLIENT';
            }
        }
        return $copy->serialize();
    }
}
