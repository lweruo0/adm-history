<?php
namespace AdmHistory;

/**
 * Reine Rechenlogik: Welche Mitgliedsarten hatte eine Person in einem Kalenderjahr?
 *
 * Grundlage sind die Mitgliedschaftszeiträume einer Person, jeweils mit dem Kürzel der
 * Mitgliedsart, Beginn und Ende (Y-m-d, offen = 9999-12-31). Die Klasse kennt kein Admidio
 * und ist vollständig durch Unit-Tests abgedeckt.
 *
 * Zeitraum je Eintrag: ['type' => 'A', 'begin' => '2020-01-01', 'end' => '9999-12-31']
 */
final class YearHistory
{
    public const OPEN_END = '9999-12-31';

    public function __construct(private readonly MembershipTypeConfig $config)
    {
    }

    /**
     * Alle Mitgliedsarten, in denen die Person im Jahr mindestens einen Tag war, sortiert nach
     * dem Beginn der jeweiligen Mitgliedschaft (bei gleichem Beginn nach Konfigurationsreihenfolge),
     * ohne Doppelte.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods
     * @return string[] Kürzel
     */
    public function typesInYear(array $periods, int $year): array
    {
        $yearStart = $year . '-01-01';
        $yearEnd = $year . '-12-31';

        $hits = [];
        foreach ($periods as $period) {
            if ($period['begin'] <= $yearEnd && $period['end'] >= $yearStart) {
                $type = $period['type'];
                $begin = max($period['begin'], $yearStart);
                if (!isset($hits[$type]) || $begin < $hits[$type]) {
                    $hits[$type] = $begin;
                }
            }
        }

        return $this->sortKeys($hits);
    }

    /**
     * Mitgliedsarten, die an einem Tag aktiv sind, in Konfigurationsreihenfolge (normalerweise
     * höchstens eine; mehrere bedeuten inkonsistente Daten).
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods
     * @return string[] Kürzel
     */
    public function typesAtDate(array $periods, string $date): array
    {
        $hits = [];
        foreach ($periods as $period) {
            if ($period['begin'] <= $date && $period['end'] >= $date) {
                $hits[$period['type']] = $date;
            }
        }

        return $this->sortKeys($hits);
    }

    /**
     * War die Person im Jahr mindestens einen Tag in einem der Zeiträume (z. B. der gemeinsamen Rollen)?
     *
     * @param array<int, array{begin:string, end:string}> $periods
     */
    public function hasPeriodInYear(array $periods, int $year): bool
    {
        $yearStart = $year . '-01-01';
        $yearEnd = $year . '-12-31';
        foreach ($periods as $period) {
            if ($period['begin'] <= $yearEnd && $period['end'] >= $yearStart) {
                return true;
            }
        }

        return false;
    }

    /**
     * Begrenzt einen Zeitraum auf das Kalenderjahr seines Beginns: Beitragsrollen mit
     * Beitragszeitraum „einmalig“ gelten nur im Jahr, in dem die Mitgliedschaft beginnt, auch wenn
     * sie in Admidio offen weiterläuft.
     *
     * @template T of array{begin:string, end:string}
     * @param T $period
     * @return T
     */
    public static function limitToBeginYear(array $period): array
    {
        $yearEnd = substr($period['begin'], 0, 4) . '-12-31';
        if ($period['end'] > $yearEnd) {
            $period['end'] = $yearEnd;
        }

        return $period;
    }

    /**
     * Rollen (z. B. optionale Beitragsrollen), in denen die Person im Jahr mindestens einen Tag war,
     * in der Reihenfolge des Beginns, ohne Doppelte.
     *
     * @param array<int, array{role:string, begin:string, end:string}> $periods
     * @return string[] Rollennamen
     */
    public function rolesInYear(array $periods, int $year): array
    {
        $yearStart = $year . '-01-01';
        $yearEnd = $year . '-12-31';

        $hits = [];
        foreach ($periods as $period) {
            if ($period['begin'] <= $yearEnd && $period['end'] >= $yearStart) {
                $begin = max($period['begin'], $yearStart);
                if (!isset($hits[$period['role']]) || $begin < $hits[$period['role']]) {
                    $hits[$period['role']] = $begin;
                }
            }
        }
        uasort($hits, static fn(string $a, string $b): int => $a <=> $b);

        return array_keys($hits);
    }

    /**
     * Ist die Person am Stichtag Mitglied, d. h. in einer Rolle einer Mitgliedsart oder in einer
     * gemeinsamen Rolle? Grundlage des Filters „Aktive/Ehemalige Kontakte“.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     * @param string                                                   $date          Stichtag (Y-m-d)
     */
    public function isMemberAtDate(array $periods, array $commonPeriods, string $date): bool
    {
        foreach (array_merge($periods, $commonPeriods) as $period) {
            if ($period['begin'] <= $date && $period['end'] >= $date) {
                return true;
            }
        }

        return false;
    }

    /**
     * Beginn der ununterbrochenen Mitgliedschaft, die den Stichtag einschließt: Zeiträume, die sich
     * überschneiden oder direkt aneinander anschließen (Ende 31.12., Beginn 01.01.), gelten als eine
     * Mitgliedschaft. Grundlage der Spalte „Ununterbrochen seit“.
     *
     * @param array<int, array{begin:string, end:string}> $periods beliebige Zeiträume (z. B. einer Mitgliedsart)
     * @param string                                      $date    Stichtag (Y-m-d)
     * @return string|null Beginn (Y-m-d) oder null, wenn am Stichtag kein Zeitraum läuft
     */
    public function continuousSince(array $periods, string $date): ?string
    {
        usort($periods, static fn(array $a, array $b): int => $a['begin'] <=> $b['begin']);
        $begin = null;
        $end = null;
        foreach ($periods as $period) {
            if ($begin === null || $period['begin'] > self::nextDay($end)) {
                if ($begin !== null && $begin <= $date && $end >= $date) {
                    return $begin;
                }
                $begin = $period['begin'];
                $end = $period['end'];
            } elseif ($period['end'] > $end) {
                $end = $period['end'];
            }
        }

        return $begin !== null && $begin <= $date && $end >= $date ? $begin : null;
    }

    /**
     * Beginn der Mitgliedschaft seit dem letzten Vereinseintritt, die den Stichtag einschließt: der
     * späteste Beginn einer Mitgliedschaft in einer gemeinsamen Rolle, die am Stichtag läuft (ein
     * Vereinsbeitritt, z. B. aus der Jugend, beginnt die gemeinsamen Rollen neu). Ohne laufende
     * gemeinsame Rolle zählt die ununterbrochene Mitgliedschaft in den Mitgliedsarten.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     * @param string                                                   $date          Stichtag (Y-m-d)
     * @return string|null Beginn (Y-m-d) oder null, wenn die Person am Stichtag kein Mitglied ist
     */
    public function membershipSince(array $periods, array $commonPeriods, string $date): ?string
    {
        $since = null;
        foreach ($commonPeriods as $period) {
            if ($period['begin'] <= $date && $period['end'] >= $date && ($since === null || $period['begin'] > $since)) {
                $since = $period['begin'];
            }
        }

        return $since ?? $this->continuousSince($periods, $date);
    }

    /**
     * Einmalige Beitragsrollen („oneTimeFeeRoles“), die im Jahr nicht (mehr) gesetzt werden können:
     * eine Rolle ihrer exklusiven Gruppe war während der Mitgliedschaft seit dem letzten
     * Vereinseintritt schon gesetzt. Eine im Jahr selbst gesetzte Rolle bleibt frei (sie kann
     * wieder entfernt werden), sperrt aber die übrigen Rollen ihrer Gruppe.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     * @param array<int, array{role:string, begin:string, end:string}> $feePeriods    Zeiträume in den Beitragsrollen
     * @return string[] gesperrte Rollennamen in konfigurierter Schreibweise
     */
    public function blockedOneTimeFees(array $periods, array $commonPeriods, array $feePeriods, int $year): array
    {
        $yearStart = $year . '-01-01';
        $yearEnd = $year . '-12-31';
        // vor dem Eintritt (Person am Jahresende noch kein Mitglied) zählt nur das Jahr selbst
        $since = $this->membershipSince($periods, $commonPeriods, $yearEnd) ?? $yearStart;

        $blocked = [];
        foreach ($this->config->getOneTimeFeeRoleNames() as $roleName) {
            $group = array_map(mb_strtolower(...), $this->config->getOneTimeFeeGroup($roleName));
            foreach ($feePeriods as $period) {
                if ($period['end'] < $since || !in_array(mb_strtolower($period['role']), $group, true)) {
                    continue;
                }
                $sameRoleThisYear = mb_strtolower($period['role']) === mb_strtolower($roleName)
                    && $period['begin'] <= $yearEnd && $period['end'] >= $yearStart;
                if (!$sameRoleThisYear) {
                    $blocked[] = $roleName;
                    break;
                }
            }
        }

        return $blocked;
    }

    /** Folgetag eines Datums (Y-m-d); das offene Ende 9999-12-31 bleibt unverändert. */
    private static function nextDay(string $date): string
    {
        if ($date >= '9999-12-31') {
            return $date;
        }

        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    /**
     * War die Person im Jahr mindestens einen Tag Mitglied, d. h. in einer Rolle einer Mitgliedsart
     * oder in einer gemeinsamen Rolle? Grundlage der Personenauswahl im Schnellwechsel.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     */
    public function isMemberInYear(array $periods, array $commonPeriods, int $year): bool
    {
        return $this->hasPeriodInYear($periods, $year) || $this->hasPeriodInYear($commonPeriods, $year);
    }

    /**
     * War die Person im Jahr Mitglied (gemeinsame Rolle, z. B. „Mitglied“), ohne dass sich eine
     * Mitgliedsart ermitteln lässt? Solche Jahre werden in der Tabelle mit „?“ gekennzeichnet.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     */
    public function isMemberWithoutType(array $periods, array $commonPeriods, int $year): bool
    {
        return $this->typesInYear($periods, $year) === [] && $this->hasPeriodInYear($commonPeriods, $year);
    }

    /**
     * Zustand eines Jahres für die Auswahl: Mitgliedsart am Jahresende (31.12.), alle weiteren
     * Mitgliedsarten, die im Jahr vorkamen (z. B. bei einem Wechsel innerhalb des Jahres oder
     * einem Austritt im Jahr), und ob die Person im Jahr Mitglied ohne ermittelbare Mitgliedsart war.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     * @return array{value:string, others:string[], unknown:bool} value = Kürzel am 31.12. oder '' (kein Mitglied)
     */
    public function yearState(array $periods, int $year, array $commonPeriods = []): array
    {
        $atEnd = $this->typesAtDate($periods, $year . '-12-31');
        $value = $atEnd[0] ?? '';
        $others = array_values(array_filter(
            $this->typesInYear($periods, $year),
            static fn(string $type): bool => $type !== $value
        ));

        return [
            'value'   => $value,
            'others'  => $others,
            'unknown' => $this->isMemberWithoutType($periods, $commonPeriods, $year),
        ];
    }

    /**
     * Zustand eines änderbaren Jahres wie yearState(), ergänzt um die optionalen Beitragsrollen
     * (Zusatzbeiträge) des Jahres, ob die Person am 31.12. des Vorjahres Mitglied war, ob das
     * Jahr ihr Eintrittsjahr ist (isEntryYear()) und welche einmaligen Beitragsrollen gesperrt sind
     * (blockedOneTimeFees()); Grundlage der Buttons im Schnellwechsel.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     * @param array<int, array{role:string, begin:string, end:string}> $feePeriods    Zeiträume in den Beitragsrollen
     * @return array{value:string, others:string[], unknown:bool, fees:string[], memberBefore:bool, entry:bool, blocked:string[]}
     */
    public function yearStateWithFees(array $periods, array $commonPeriods, array $feePeriods, int $year): array
    {
        return [
            ...$this->yearState($periods, $year, $commonPeriods),
            'fees'         => $this->rolesInYear($feePeriods, $year),
            'memberBefore' => $this->isMemberAtDate($periods, $commonPeriods, ($year - 1) . '-12-31'),
            'entry'        => $this->isEntryYear($periods, $commonPeriods, $year),
            'blocked'      => $this->blockedOneTimeFees($periods, $commonPeriods, $feePeriods, $year),
        ];
    }

    /**
     * Ist das Jahr das Eintrittsjahr der Person, d. h. hat sie am 31.12. des Jahres eine
     * Mitgliedsart und war am 31.12. des Vorjahres kein Mitglied (weder in einer Mitgliedsart
     * noch in einer gemeinsamen Rolle)? Nur dann werden die Eintrittsgebühren („entryFeeRoles“) und
     * die Probezeit-Rollen („probationRoles“) angeboten. Ein Wiedereintritt nach einer Lücke gilt ebenfalls als Eintritt.
     *
     * @param array<int, array{type:string, begin:string, end:string}> $periods       Zeiträume je Mitgliedsart
     * @param array<int, array{begin:string, end:string}>              $commonPeriods Zeiträume in den gemeinsamen Rollen
     */
    public function isEntryYear(array $periods, array $commonPeriods, int $year): bool
    {
        return $this->typesAtDate($periods, $year . '-12-31') !== []
            && !$this->isMemberAtDate($periods, $commonPeriods, ($year - 1) . '-12-31');
    }

    /**
     * Erstes Jahr, in dem irgendeine der übergebenen Personen in einem der Zeiträume war, oder null.
     *
     * @param array<array-key, array<int, array{begin:string, end:string}>> $periodsByUser
     */
    public function firstYear(array $periodsByUser): ?int
    {
        $first = null;
        foreach ($periodsByUser as $periods) {
            foreach ($periods as $period) {
                $year = (int) substr($period['begin'], 0, 4);
                if ($first === null || $year < $first) {
                    $first = $year;
                }
            }
        }

        return $first;
    }

    /**
     * @param array<string, string> $hits Kürzel => Sortierdatum
     * @return string[]
     */
    private function sortKeys(array $hits): array
    {
        uksort($hits, fn(string $a, string $b): int =>
            [$hits[$a], $this->config->getPosition($a)] <=> [$hits[$b], $this->config->getPosition($b)]);

        return array_keys($hits);
    }
}
