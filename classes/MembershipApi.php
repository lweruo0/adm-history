<?php
namespace AdmHistory;

use InvalidArgumentException;
use RuntimeException;

/**
 * Programmierschnittstelle für den Schnellwechsel (quick_change.php) und andere Plugins auf
 * demselben Server (z. B. eine eigene REST-API): setzt Mitgliedsart und optionale Beitragsrollen
 * (Zusatzbeiträge) einer Person ab dem 1. Januar eines Jahres in einem Aufruf.
 *
 * Zwei Wege: change() mit den Rollennamen der Zusatzbeiträge (genau diese gelten danach im Jahr) oder
 * changeWithOptions() mit den Schlüsseln aus „options“ (nur diese Zusatzbeiträge werden verwaltet;
 * im Eintrittsjahr kommen die „entryRoles“ der Mitgliedsart dazu).
 *
 * Aufruf aus einem anderen Plugin: nach system/common.php die Datei autoload.php dieses Plugins
 * einbinden und MembershipApi::fromContext(AdmidioContext::fromGlobals())->change(...) aufrufen.
 * Authentifizierung und Zugriffsschutz (wer darf die Schnittstelle nutzen?) sind Sache des
 * Aufrufers; er setzt vorher den angemeldeten Benutzer als $gCurrentUser. Diese Klasse prüft die
 * fachlichen Regeln und nutzt MembershipChanger für die eigentlichen Änderungen, der die Rechte
 * dieses Benutzers an den betroffenen Rollen prüft und Änderungsprotokoll und Benachrichtigungen
 * von Admidio erhält.
 */
final class MembershipApi
{
    public function __construct(
        private readonly MembershipTypeConfig $config,
        private readonly HistoryLoader $loader,
        private readonly YearHistory $history,
        private readonly MembershipChanger $changer,
    ) {
    }

    /**
     * Baut die Schnittstelle aus einem bestehenden Admidio-Kontext und der Konfigurationsdatei auf.
     * @param string|null $configFile Konfigurationsdatei; null = MembershipTypeConfig::defaultFile()
     */
    public static function fromContext(AdmidioContext $context, ?string $configFile = null): self
    {
        $config = MembershipTypeConfig::fromFile($configFile ?? MembershipTypeConfig::defaultFile());
        $loader = new HistoryLoader(new MembershipRepository($context), $config);
        $history = new YearHistory($config);

        return new self($config, $loader, $history, new MembershipChanger($context, $config, $loader, $history));
    }

    /**
     * Setzt die Mitgliedsart einer Person ab dem 1. Januar des Jahres (nur aktuelles Jahr oder
     * Folgejahr, wie beim Wechsel über die Oberfläche) und sorgt danach dafür, dass genau die
     * genannten optionalen Beitragsrollen für das Jahr gelten: fehlende werden ergänzt, nicht
     * genannte entfernt (außer einer Probezeit, die schon in einem früheren Jahr begonnen hat). Ohne Mitgliedsart (art = '') darf $fee nur leer sein.
     *
     * @param string   $userUuid Person, UUID
     * @param int      $year     Jahr, ab dessen 1. Januar die Änderung gilt (aktuelles Jahr oder Folgejahr)
     * @param string   $art      Kürzel oder Name der neuen Mitgliedsart (Groß-/Kleinschreibung egal), '' = kein Mitglied
     * @param string[] $fee      gewünschte optionale Beitragsrollen für das Jahr (konfigurierter Name, Groß-/Kleinschreibung egal)
     * @return array{type:string, fees:string[], operations:int} Kürzel ('' = kein Mitglied) und Beitragsrollen nach der
     *                                                            Änderung, Anzahl der ausgeführten Datenbankoperationen
     * @throws RuntimeException bei unbekannter Person, unbekannter Mitgliedsart oder Beitragsrolle, nicht vorgesehenem
     *                          Wechsel, unzulässigem Jahr oder fehlenden Rechten
     */
    public function change(string $userUuid, int $year, string $art, array $fee = []): array
    {
        $this->assertEditableYear($year);
        $user = $this->loadUserOrFail($userUuid);

        $type = $this->resolveType($art);
        if ($type === null && $fee !== []) {
            throw new RuntimeException('Ohne Mitgliedsart können keine Zusatzbeiträge gesetzt werden.');
        }
        $desired = $type === null ? [] : $this->resolveFeeNames($fee);

        $operations = $this->changer->change($user, $year, $type);
        $user = $this->loader->loadUser($userUuid) ?? $user;

        foreach ($this->feeDiff($user, $year, $desired) as $step) {
            $operations += $step($user);
            $user = $this->loader->loadUser($userUuid) ?? $user;
        }

        return [
            'type'       => $type->key ?? '',
            'fees'       => $this->history->rolesInYear($user['feePeriods'], $year),
            'operations' => $operations,
        ];
    }

    /**
     * Setzt die Mitgliedsart einer Person ab dem 1. Januar des Jahres (wie change()) und wählt die
     * Zusatzbeiträge über Optionen („options“ in der Konfiguration) statt über Rollennamen:
     *   - Verwaltet werden nur die Rollen der Optionen: gewählte werden ergänzt, nicht gewählte entfernt.
     *     $options = null behält die bisherigen Optionen, soweit sie zur neuen Mitgliedsart gehören.
     *   - Übrige Zusatzbeiträge des Jahres (z. B. Bearbeitungsgebühr, Erstbesatz) bleiben unverändert.
     *   - Ist das Jahr nach der Änderung das Eintrittsjahr (am 31.12. des Vorjahres kein Mitglied, siehe
     *     YearHistory::isEntryYear()), werden die „entryRoles“ der Mitgliedsart gesetzt. Ein Eintritt, der
     *     direkt an eine endende Mitgliedschaft anschließt (Austritt zum 31.12. aufgehoben), ist kein
     *     Eintritt. Ein wiederholter Aufruf ändert nichts mehr.
     *
     * @param string        $userUuid Person, UUID
     * @param int           $year     Jahr, ab dessen 1. Januar die Änderung gilt (aktuelles Jahr oder Folgejahr)
     * @param string        $art      Kürzel oder Name der neuen Mitgliedsart, '' = kein Mitglied
     * @param string[]|null $options  Schlüssel der gewählten Optionen; null = bisherige behalten
     * @return array{type:string, options:string[], fees:string[], entry:bool, operations:int} Kürzel, Optionen und
     *         Beitragsrollen im Jahr nach der Änderung, ob das Jahr das Eintrittsjahr ist, Anzahl der Datenbankoperationen
     * @throws RuntimeException bei unbekannter Person, Mitgliedsart oder Option, nicht vorgesehenem Wechsel oder
     *                          Zusatzbeitrag, unzulässigem Jahr oder fehlenden Rechten
     */
    public function changeWithOptions(string $userUuid, int $year, string $art, ?array $options = null): array
    {
        $this->assertEditableYear($year);
        $user = $this->loadUserOrFail($userUuid);

        $type = $this->resolveType($art);
        if ($type === null && $options !== null && $options !== []) {
            throw new RuntimeException('Ohne Mitgliedsart können keine Optionen gesetzt werden.');
        }
        // Optionen vor jeder Änderung prüfen, damit ein Tippfehler nichts halb ändert
        $chosen = null;
        if ($type !== null && $options !== null) {
            try {
                $chosen = $this->config->getOptionRoles($type->key, $options);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        $operations = $this->changer->change($user, $year, $type);
        $user = $this->loader->loadUser($userUuid) ?? $user;

        $entry = false;
        if ($type !== null) {
            $current = $this->history->rolesInYear($user['feePeriods'], $year);
            if ($chosen === null) {
                $chosen = $this->config->getOptionRoles($type->key, $this->config->getOptionKeysForRoles($type->key, $current));
            }
            $optionRoles = array_map(mb_strtolower(...), $this->config->getOptionRoleNames());
            $desired = array_merge(
                array_filter($current, static fn(string $roleName): bool => !in_array(mb_strtolower($roleName), $optionRoles, true)),
                $chosen
            );
            $entry = $this->history->isEntryYear($user['periods'], $user['commonPeriods'], $year);
            if ($entry) {
                $desired = array_merge($desired, $this->config->getEntryRoles($type->key));
            }
            $desired = $this->uniqueNames($desired);

            foreach ($this->feeDiff($user, $year, $desired) as $step) {
                $operations += $step($user);
                $user = $this->loader->loadUser($userUuid) ?? $user;
            }
        }

        $fees = $this->history->rolesInYear($user['feePeriods'], $year);

        return [
            'type'       => $type->key ?? '',
            'options'    => $type === null ? [] : $this->config->getOptionKeysForRoles($type->key, $fees),
            'fees'       => $fees,
            'entry'      => $entry,
            'operations' => $operations,
        ];
    }

    /**
     * @throws RuntimeException wenn das Jahr weder das aktuelle noch das Folgejahr ist
     */
    private function assertEditableYear(int $year): void
    {
        $currentYear = (int) date('Y');
        if ($year !== $currentYear && $year !== $currentYear + 1) {
            throw new RuntimeException('Änderungen sind nur für das aktuelle Jahr (' . $currentYear . ') und das Folgejahr möglich.');
        }
    }

    /**
     * @return array<string, mixed> Person aus HistoryLoader::loadUser()
     * @throws RuntimeException wenn die Person nicht gefunden wird
     */
    private function loadUserOrFail(string $userUuid): array
    {
        $user = $this->loader->loadUser($userUuid);
        if ($user === null) {
            throw new RuntimeException('Die Person „' . $userUuid . '“ wurde nicht gefunden.');
        }

        return $user;
    }

    /**
     * Entfernt Doppelte ohne Beachtung der Groß-/Kleinschreibung (erste Schreibweise bleibt).
     * @param string[] $names
     * @return string[]
     */
    private function uniqueNames(array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $result[mb_strtolower($name)] ??= $name;
        }

        return array_values($result);
    }

    /**
     * Vergleicht die aktuell geltenden optionalen Beitragsrollen des Jahres mit den gewünschten und
     * liefert je Unterschied eine Funktion, die removeFee()/addFee() mit dem jeweils neu geladenen
     * Benutzer aufruft. Eine Probezeit, die in einem früheren Jahr begonnen hat, wird nicht entfernt.
     *
     * @param array<string, mixed> $user    Person aus HistoryLoader::loadUser() (vor der Änderung)
     * @param string[]             $desired bereits aufgelöste, konfigurierte Beitragsrollennamen
     * @return array<int, callable(array<string, mixed>):int>
     */
    private function feeDiff(array $user, int $year, array $desired): array
    {
        $current = $this->history->rolesInYear($user['feePeriods'], $year);
        $desiredLower = array_map(mb_strtolower(...), $desired);
        $currentLower = array_map(mb_strtolower(...), $current);

        // Probezeit aus einem früheren Jahr (Eintrittsjahr) läuft bis zu ihrem Ende weiter, auch wenn
        // sie nicht genannt ist; entfernen lässt sie sich nur im Jahr ihres Beginns
        $carried = [];
        $probation = array_map(mb_strtolower(...), $this->config->getProbationRoles());
        foreach ($user['feePeriods'] as $period) {
            if (in_array(mb_strtolower($period['role']), $probation, true) && $period['begin'] < $year . '-01-01' && $period['end'] >= $year . '-01-01') {
                $carried[] = mb_strtolower($period['role']);
            }
        }

        $steps = [];
        foreach ($current as $roleName) {
            if (!in_array(mb_strtolower($roleName), $desiredLower, true) && !in_array(mb_strtolower($roleName), $carried, true)) {
                $steps[] = fn(array $user): int => $this->changer->removeFee($user, $year, $roleName);
            }
        }
        foreach ($desired as $roleName) {
            if (!in_array(mb_strtolower($roleName), $currentLower, true)) {
                $steps[] = fn(array $user): int => $this->changer->addFee($user, $year, $roleName);
            }
        }

        return $steps;
    }

    /**
     * Löst „art“ (Kürzel oder Name, Groß-/Kleinschreibung egal) in eine konfigurierte Mitgliedsart
     * auf; '' steht für „kein Mitglied“.
     * @throws RuntimeException wenn „art“ zu keiner konfigurierten Mitgliedsart passt
     */
    private function resolveType(string $art): ?MembershipType
    {
        $art = trim($art);
        if ($art === '') {
            return null;
        }
        $wanted = mb_strtolower($art);
        foreach ($this->config->getTypes() as $key => $type) {
            if (mb_strtolower($key) === $wanted || mb_strtolower($type->name) === $wanted) {
                return $type;
            }
        }

        throw new RuntimeException('Unbekannte Mitgliedsart „' . $art . '“.');
    }

    /**
     * Prüft die gewünschten Beitragsrollen gegen die konfigurierten optionalen Beitragsrollen
     * (Groß-/Kleinschreibung egal) und liefert sie in der konfigurierten Schreibweise, ohne Doppelte.
     * Ob eine Rolle zur neuen Mitgliedsart passt, prüft erst MembershipChanger::addFee().
     *
     * @param string[] $fee
     * @return string[]
     * @throws RuntimeException bei unbekannter Beitragsrolle
     */
    private function resolveFeeNames(array $fee): array
    {
        $known = $this->config->getOptionalFeeRoleNames();
        $resolved = [];
        foreach ($fee as $roleName) {
            $wanted = mb_strtolower(trim((string) $roleName));
            $match = null;
            foreach ($known as $candidate) {
                if (mb_strtolower($candidate) === $wanted) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                throw new RuntimeException('Unbekannte Beitragsrolle „' . $roleName . '“.');
            }
            $resolved[] = $match;
        }

        return array_values(array_unique($resolved));
    }
}
