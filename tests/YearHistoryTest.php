<?php
namespace AdmHistory\Tests;

use AdmHistory\MembershipTypeConfig;
use AdmHistory\YearHistory;
use PHPUnit\Framework\TestCase;

/**
 * Tests für die Jahreslogik: Welche Mitgliedsarten hatte eine Person in einem Kalenderjahr?
 */
final class YearHistoryTest extends TestCase
{
    private YearHistory $history;

    protected function setUp(): void
    {
        $config = new MembershipTypeConfig([
            'types' => [
                'A' => ['name' => 'Aktiv',  'color' => '#cfe2ff', 'roles' => ['Aktiv']],
                'J' => ['name' => 'Jugend', 'color' => '#d1e7dd', 'roles' => ['Jugend']],
                'P' => ['name' => 'Passiv', 'color' => '#f8d7da', 'roles' => ['Passiv']],
            ],
        ]);
        $this->history = new YearHistory($config);
    }

    public function testOpenMembershipCountsForEveryYearFromBegin(): void
    {
        $periods = [['type' => 'A', 'begin' => '2020-03-15', 'end' => '9999-12-31']];

        self::assertSame([], $this->history->typesInYear($periods, 2019));
        self::assertSame(['A'], $this->history->typesInYear($periods, 2020));
        self::assertSame(['A'], $this->history->typesInYear($periods, 2027));
        self::assertSame(['A'], $this->history->typesAtDate($periods, '2020-03-15'));
        self::assertSame([], $this->history->typesAtDate($periods, '2020-03-14'));
    }

    public function testEndedMembershipStopsAfterEndYear(): void
    {
        $periods = [['type' => 'P', 'begin' => '2015-01-01', 'end' => '2018-12-31']];

        self::assertSame(['P'], $this->history->typesInYear($periods, 2018));
        self::assertSame([], $this->history->typesInYear($periods, 2019));
    }

    public function testChangeWithinYearListsBothTypesInChronologicalOrder(): void
    {
        $periods = [
            ['type' => 'A', 'begin' => '2024-07-01', 'end' => '9999-12-31'],
            ['type' => 'J', 'begin' => '2018-01-01', 'end' => '2024-06-30'],
        ];

        self::assertSame(['J', 'A'], $this->history->typesInYear($periods, 2024));
        self::assertSame(['J'], $this->history->typesInYear($periods, 2023));
        self::assertSame(['A'], $this->history->typesInYear($periods, 2025));
    }

    public function testSameBeginFallsBackToConfiguredOrder(): void
    {
        $periods = [
            ['type' => 'P', 'begin' => '2020-01-01', 'end' => '9999-12-31'],
            ['type' => 'A', 'begin' => '2020-01-01', 'end' => '9999-12-31'],
        ];

        self::assertSame(['A', 'P'], $this->history->typesInYear($periods, 2021));
        self::assertSame(['A', 'P'], $this->history->typesAtDate($periods, '2021-05-05'));
    }

    public function testDuplicatePeriodsOfSameTypeAppearOnce(): void
    {
        $periods = [
            ['type' => 'A', 'begin' => '2010-01-01', 'end' => '2012-12-31'],
            ['type' => 'A', 'begin' => '2012-06-01', 'end' => '9999-12-31'],
        ];

        self::assertSame(['A'], $this->history->typesInYear($periods, 2012));
    }

    public function testYearStateUsesTypeAtYearEndAndListsOthers(): void
    {
        $periods = [
            ['type' => 'J', 'begin' => '2018-01-01', 'end' => '2026-06-30'],
            ['type' => 'A', 'begin' => '2026-07-01', 'end' => '9999-12-31'],
        ];

        self::assertSame(['value' => 'A', 'others' => ['J'], 'unknown' => false], $this->history->yearState($periods, 2026));
        self::assertSame(['value' => 'J', 'others' => [], 'unknown' => false], $this->history->yearState($periods, 2025));
        self::assertSame(['value' => 'A', 'others' => [], 'unknown' => false], $this->history->yearState($periods, 2027));
    }

    public function testYearStateOfLeaverWithinYearIsEmptyWithFormerTypeAsOther(): void
    {
        $periods = [['type' => 'P', 'begin' => '2000-01-01', 'end' => '2026-03-31']];

        self::assertSame(['value' => '', 'others' => ['P'], 'unknown' => false], $this->history->yearState($periods, 2026));
        self::assertSame(['value' => '', 'others' => [], 'unknown' => false], $this->history->yearState($periods, 2027));
    }

    public function testMemberWithoutTypeIsUnknownOnlyInYearsWithCommonRoleAndWithoutType(): void
    {
        // Mitglied seit 2010, Mitgliedsart erst ab 2015 erfasst, Austritt Mitte 2020
        $periods = [['type' => 'A', 'begin' => '2015-01-01', 'end' => '2020-06-30']];
        $common = [['begin' => '2010-05-01', 'end' => '2020-06-30']];

        self::assertFalse($this->history->isMemberWithoutType($periods, $common, 2009));
        self::assertTrue($this->history->isMemberWithoutType($periods, $common, 2010));
        self::assertTrue($this->history->isMemberWithoutType($periods, $common, 2014));
        self::assertFalse($this->history->isMemberWithoutType($periods, $common, 2015));
        self::assertFalse($this->history->isMemberWithoutType($periods, $common, 2020));
        self::assertFalse($this->history->isMemberWithoutType($periods, $common, 2021));
        self::assertFalse($this->history->isMemberWithoutType($periods, [], 2012));
    }

    public function testRolesInYearListsFeeRolesOrderedByBeginWithoutDuplicates(): void
    {
        $feePeriods = [
            ['role' => 'Bootsbeitrag', 'begin' => '2020-01-01', 'end' => '2025-12-31'],
            ['role' => 'Erstbesatz',   'begin' => '2026-01-01', 'end' => '2026-12-31'],
            ['role' => 'Bootsbeitrag', 'begin' => '2026-03-01', 'end' => '9999-12-31'],
            ['role' => 'Bootsbeitrag', 'begin' => '2027-01-01', 'end' => '9999-12-31'],
        ];

        self::assertSame(['Bootsbeitrag'], $this->history->rolesInYear($feePeriods, 2025));
        self::assertSame(['Erstbesatz', 'Bootsbeitrag'], $this->history->rolesInYear($feePeriods, 2026));
        self::assertSame(['Bootsbeitrag'], $this->history->rolesInYear($feePeriods, 2027));
        self::assertSame([], $this->history->rolesInYear($feePeriods, 2019));
        self::assertSame([], $this->history->rolesInYear([], 2026));
    }

    public function testLimitToBeginYearCutsOpenAndLaterEndsButKeepsEarlierEnds(): void
    {
        $open = ['role' => 'Erstbesatz', 'begin' => '2026-03-01', 'end' => '9999-12-31'];
        $later = ['role' => 'Erstbesatz', 'begin' => '2026-03-01', 'end' => '2028-06-30'];
        $within = ['role' => 'Erstbesatz', 'begin' => '2026-03-01', 'end' => '2026-09-30'];

        self::assertSame('2026-12-31', YearHistory::limitToBeginYear($open)['end']);
        self::assertSame('2026-12-31', YearHistory::limitToBeginYear($later)['end']);
        self::assertSame($within, YearHistory::limitToBeginYear($within));

        // einmaliger Beitrag erscheint nur im Jahr des Beginns
        $periods = [YearHistory::limitToBeginYear($open)];
        self::assertSame(['Erstbesatz'], $this->history->rolesInYear($periods, 2026));
        self::assertSame([], $this->history->rolesInYear($periods, 2027));
    }

    public function testIsMemberAtDateConsidersTypeAndCommonRoles(): void
    {
        $periods = [['type' => 'A', 'begin' => '2015-01-01', 'end' => '2020-06-30']];
        $common = [['begin' => '2010-05-01', 'end' => '2022-12-31']];

        self::assertFalse($this->history->isMemberAtDate($periods, $common, '2010-04-30'));
        self::assertTrue($this->history->isMemberAtDate($periods, $common, '2012-01-01'));
        self::assertTrue($this->history->isMemberAtDate($periods, $common, '2020-06-30'));
        self::assertTrue($this->history->isMemberAtDate($periods, $common, '2022-12-31'));
        self::assertFalse($this->history->isMemberAtDate($periods, $common, '2023-01-01'));
        self::assertFalse($this->history->isMemberAtDate($periods, [], '2021-01-01'));
        self::assertFalse($this->history->isMemberAtDate([], [], '2021-01-01'));
    }

    public function testYearStateReportsUnknownForMemberWithoutType(): void
    {
        $common = [['begin' => '2020-01-01', 'end' => '9999-12-31']];

        self::assertSame(['value' => '', 'others' => [], 'unknown' => true], $this->history->yearState([], 2026, $common));
        self::assertSame(['value' => '', 'others' => [], 'unknown' => false], $this->history->yearState([], 2019, $common));
    }

    public function testIsMemberInYearConsidersTypeAndCommonRoles(): void
    {
        $periods = [['type' => 'A', 'begin' => '2020-01-01', 'end' => '2024-12-31']];
        $commonPeriods = [['begin' => '2026-07-01', 'end' => '9999-12-31']];

        self::assertTrue($this->history->isMemberInYear($periods, $commonPeriods, 2024));
        self::assertFalse($this->history->isMemberInYear($periods, $commonPeriods, 2025));
        self::assertTrue($this->history->isMemberInYear($periods, $commonPeriods, 2026), 'nur gemeinsame Rolle');
        self::assertFalse($this->history->isMemberInYear([], [], 2026));
    }

    public function testYearStateWithFeesAddsFeeRolesOfYear(): void
    {
        $periods = [
            ['type' => 'P', 'begin' => '2020-01-01', 'end' => '2026-06-30'],
            ['type' => 'A', 'begin' => '2026-07-01', 'end' => '9999-12-31'],
        ];
        $feePeriods = [
            ['role' => 'Bootsbeitrag', 'begin' => '2026-07-01', 'end' => '9999-12-31'],
            ['role' => 'Erstbesatz', 'begin' => '2026-07-01', 'end' => '2026-12-31'],
        ];

        self::assertSame(
            ['value' => 'A', 'others' => ['P'], 'unknown' => false, 'fees' => ['Bootsbeitrag', 'Erstbesatz'], 'memberBefore' => true, 'entry' => false, 'blocked' => []],
            $this->history->yearStateWithFees($periods, [], $feePeriods, 2026)
        );
        self::assertSame(
            ['value' => 'A', 'others' => [], 'unknown' => false, 'fees' => ['Bootsbeitrag'], 'memberBefore' => true, 'entry' => false, 'blocked' => []],
            $this->history->yearStateWithFees($periods, [], $feePeriods, 2027)
        );
    }

    public function testEntryYearIsFirstYearWithTypeAfterNoMembershipAtPreviousYearEnd(): void
    {
        $periods = [
            ['type' => 'J', 'begin' => '2027-01-01', 'end' => '2029-12-31'],
            ['type' => 'A', 'begin' => '2030-01-01', 'end' => '2031-06-30'],
            ['type' => 'P', 'begin' => '2033-03-01', 'end' => '9999-12-31'],
        ];

        self::assertFalse($this->history->isEntryYear($periods, [], 2026));
        self::assertTrue($this->history->isEntryYear($periods, [], 2027));
        self::assertFalse($this->history->isEntryYear($periods, [], 2028));
        // Wechsel Jugend → Aktiv ist kein Eintrittsjahr
        self::assertFalse($this->history->isEntryYear($periods, [], 2030));
        // Austritt im Jahr: am 31.12. keine Mitgliedsart
        self::assertFalse($this->history->isEntryYear($periods, [], 2031));
        // Wiedereintritt nach einer Lücke
        self::assertTrue($this->history->isEntryYear($periods, [], 2033));
        // in einer gemeinsamen Rolle am 31.12. des Vorjahres: schon Mitglied
        self::assertFalse($this->history->isEntryYear($periods, [['begin' => '2026-06-01', 'end' => '9999-12-31']], 2027));
    }

    public function testYearStateWithFeesBeforeEntryReportsNoEarlierMembership(): void
    {
        $periods = [['type' => 'A', 'begin' => '2027-01-01', 'end' => '9999-12-31']];

        $before = $this->history->yearStateWithFees($periods, [], [], 2026);
        self::assertSame('', $before['value']);
        self::assertFalse($before['memberBefore']);
        self::assertFalse($before['entry']);

        $entry = $this->history->yearStateWithFees($periods, [], [], 2027);
        self::assertSame('A', $entry['value']);
        self::assertFalse($entry['memberBefore']);
        self::assertTrue($entry['entry']);
    }

    public function testMembershipSinceStartsAtLastClubEntry(): void
    {
        $periods = [
            ['type' => 'J', 'begin' => '2020-01-01', 'end' => '2024-12-31'],
            ['type' => 'A', 'begin' => '2025-01-01', 'end' => '9999-12-31'],
        ];
        // Beitritt aus der Jugend: „Mitglied“ beginnt neu
        $common = [
            ['begin' => '2020-01-01', 'end' => '2024-12-31'],
            ['begin' => '2025-01-01', 'end' => '9999-12-31'],
        ];

        self::assertSame('2025-01-01', $this->history->membershipSince($periods, $common, '2026-12-31'));
        self::assertSame('2020-01-01', $this->history->membershipSince($periods, $common, '2023-12-31'));
        // ohne gemeinsame Rollen zählt die ununterbrochene Mitgliedschaft in den Mitgliedsarten
        self::assertSame('2020-01-01', $this->history->membershipSince($periods, [], '2026-12-31'));
        self::assertNull($this->history->membershipSince($periods, $common, '2019-12-31'));
    }

    public function testBlockedOneTimeFeesWithinCurrentMembership(): void
    {
        $history = new YearHistory(new MembershipTypeConfig([
            'types'           => ['A' => ['name' => 'Aktiv', 'color' => '#cfe2ff', 'roles' => ['Aktiv']]],
            'commonRoles'     => ['Mitglied'],
            'oneTimeFeeRoles' => ['A' => [['Erstbesatz', 'Erstbesatz 1JJ'], 'Schlüssel']],
        ]));
        $periods = [['type' => 'A', 'begin' => '2026-01-01', 'end' => '9999-12-31']];
        $common = [['begin' => '2026-01-01', 'end' => '9999-12-31']];
        $feePeriods = [['role' => 'Erstbesatz 1JJ', 'begin' => '2026-01-01', 'end' => '2026-12-31']];

        // im Jahr selbst bleibt die gesetzte Rolle frei, die übrige Gruppe ist gesperrt
        self::assertSame(['Erstbesatz'], $history->blockedOneTimeFees($periods, $common, $feePeriods, 2026));
        self::assertSame(['Erstbesatz'], $history->yearStateWithFees($periods, $common, $feePeriods, 2026)['blocked']);
        // in späteren Jahren derselben Mitgliedschaft die ganze Gruppe
        self::assertSame(['Erstbesatz', 'Erstbesatz 1JJ'], $history->blockedOneTimeFees($periods, $common, $feePeriods, 2027));

        // nach Austritt und Wiedereintritt wieder frei
        $periods = [
            ['type' => 'A', 'begin' => '2026-01-01', 'end' => '2027-12-31'],
            ['type' => 'A', 'begin' => '2030-01-01', 'end' => '9999-12-31'],
        ];
        $common = [
            ['begin' => '2026-01-01', 'end' => '2027-12-31'],
            ['begin' => '2030-01-01', 'end' => '9999-12-31'],
        ];
        self::assertSame([], $history->blockedOneTimeFees($periods, $common, $feePeriods, 2030));
        // vor dem Eintritt zählt nur das Jahr selbst
        self::assertSame([], $history->blockedOneTimeFees([], [], $feePeriods, 2029));
    }

    public function testFirstYearAcrossUsers(): void
    {
        $byUser = [
            'u1' => [['type' => 'A', 'begin' => '2005-04-01', 'end' => '9999-12-31']],
            'u2' => [['type' => 'J', 'begin' => '1998-01-01', 'end' => '2001-12-31'], ['type' => 'A', 'begin' => '2002-01-01', 'end' => '9999-12-31']],
            'u3' => [],
        ];

        self::assertSame(1998, $this->history->firstYear($byUser));
        self::assertNull($this->history->firstYear(['u3' => []]));
    }

    public function testContinuousSinceJoinsAdjacentPeriods(): void
    {
        $periods = [
            ['begin' => '2010-01-01', 'end' => '2012-12-31'],
            ['begin' => '2014-01-01', 'end' => '2016-12-31'],
            ['begin' => '2017-01-01', 'end' => '2019-06-30'],
            ['begin' => '2019-03-01', 'end' => '9999-12-31'],
        ];

        self::assertSame('2014-01-01', $this->history->continuousSince($periods, '2026-10-31'));
        self::assertSame('2010-01-01', $this->history->continuousSince($periods, '2011-05-01'));
        self::assertNull($this->history->continuousSince($periods, '2013-06-01'));
        self::assertNull($this->history->continuousSince([], '2026-10-31'));
    }

    public function testContinuousSinceIsNullAfterEnd(): void
    {
        $periods = [['begin' => '2010-01-01', 'end' => '2020-12-31']];

        self::assertNull($this->history->continuousSince($periods, '2026-10-31'));
        self::assertSame('2010-01-01', $this->history->continuousSince($periods, '2020-12-31'));
    }
}
