<?php
namespace AdmHistory;

use InvalidArgumentException;

/**
 * Liest und prüft die Konfiguration der Mitgliedsarten (mitgliedsarten.php).
 *
 * Liefert die Mitgliedsarten in konfigurierter Reihenfolge (mit ihren Pflicht-, optionalen und
 * einmaligen Beitragsrollen), die Eintrittsgebühren, die Probezeit-Rollen, die gemeinsamen Rollen, die erlaubten Wechsel und die Standardanzahl der
 * angezeigten Jahre. Die Konfiguration wird beim Laden vollständig geprüft,
 * damit Tippfehler sofort als Fehlermeldung erscheinen und nicht als leere Spalten.
 */
final class MembershipTypeConfig
{
    /** @var array<string, MembershipType> Kürzel => Mitgliedsart */
    private array $types = [];

    /** @var string[] */
    private array $commonRoles;

    private int $historyYears;

    /**
     * Erlaubte Wechsel: Ausgangs-Kürzel ('' = kein Mitglied) => Ziel-Kürzel ('' = Austritt);
     * null = keine Einschränkung (Schlüssel „transitions“ fehlt)
     * @var array<string, string[]>|null
     */
    private ?array $transitions = null;

    /**
     * Zeilen der Übersichtskacheln (overview.php): Beschriftung und Rollen, deren Personen
     * gezählt werden
     * @var array<int, array{label:string, roles:string[]}>
     */
    private array $overviewRows = [];

    /**
     * Zwei Zeilen der Übersichtskacheln (Beschriftungen aus „overviewRoles“), deren Personen am
     * Stichtag verglichen werden (Button „Differenz“); null = kein Vergleich
     * @var array{0:string, 1:string}|null
     */
    private ?array $overviewDifference = null;

    /**
     * Kürzel, deren Wechsel zu einer anderen Mitgliedsart als Vereinsbeitritt gilt ('' = Eintritt
     * ohne vorherige Mitgliedsart): die gemeinsamen Rollen beginnen dann neu am Stichtag und das
     * Beitrittsdatum wird gesetzt
     * @var string[]
     */
    private array $entryFromTypes = [];

    /** Interner Name des Profilfelds für das Beitrittsdatum; '' = kein Feld */
    private string $entryDateField = '';

    /**
     * Beitragsrollen, die beim Vereinseintritt fällig werden (z. B. Bearbeitungsgebühr): im
     * Schnellwechsel bei jeder Mitgliedsart als Zusatzbeitrag angeboten, aber nur im Eintrittsjahr
     * @var string[]
     */
    private array $entryFeeRoles = [];

    /**
     * Beitragsrollen, die beim Vereinseintritt für zwei Jahre gelten (z. B. Probezeit): im
     * Schnellwechsel bei jeder Mitgliedsart angeboten, aber nur im Eintrittsjahr; sie enden am
     * 31. Dezember des Folgejahres
     * @var string[]
     */
    private array $probationRoles = [];

    /**
     * Einmalige Beitragsrollen je Mitgliedsart (z. B. Erstbesatz): je Mitgliedschaft seit dem
     * letzten Vereinseintritt nur einmal setzbar, gelten ein Jahr (bis 31. Dezember). Jede Gruppe
     * ist exklusiv: aus einer Gruppe darf während der Mitgliedschaft nur eine Rolle gesetzt werden.
     * @var array<string, array<int, string[]>> Kürzel => Gruppen von Rollennamen
     */
    private array $oneTimeFeeGroups = [];

    /**
     * Optionen: kurze Schlüssel für optionale Beitragsrollen (Zusatzbeiträge), mit denen andere
     * Programme (z. B. WordPress über WpUserSync) Zusatzbeiträge wählen, ohne Rollennamen zu kennen.
     * Eine Option gilt für die genannten Mitgliedsarten; aus einer Gruppe ist je Jahr nur eine wählbar.
     * @var array<string, array{role:string, types:string[], group:string}> Schlüssel => Option
     */
    private array $options = [];

    /**
     * Eintrittsrollen je Mitgliedsart: Beitragsrollen, die MembershipApi::changeWithOptions() im
     * Eintrittsjahr (am 31.12. des Vorjahres kein Mitglied) zusätzlich setzt
     * @var array<string, string[]> Kürzel => Rollennamen
     */
    private array $entryRoles = [];

    /**
     * @param array<string, mixed> $config Inhalt von mitgliedsarten.php
     * @throws InvalidArgumentException bei ungültiger Konfiguration
     */
    public function __construct(array $config)
    {
        $types = $config['types'] ?? null;
        if (!is_array($types) || $types === []) {
            throw new InvalidArgumentException('Konfiguration: „types“ muss mindestens eine Mitgliedsart enthalten.');
        }

        $seenRoles = [];
        $typeData = [];
        foreach ($types as $key => $type) {
            $key = trim((string) $key);
            if ($key === '' || mb_strlen($key) > 3) {
                throw new InvalidArgumentException('Konfiguration: Kürzel „' . $key . '“ muss ein bis drei Zeichen lang sein.');
            }
            if (!is_array($type)) {
                throw new InvalidArgumentException('Konfiguration: Mitgliedsart „' . $key . '“ muss ein Array sein.');
            }
            $name = trim((string) ($type['name'] ?? ''));
            if ($name === '') {
                throw new InvalidArgumentException('Konfiguration: Mitgliedsart „' . $key . '“ hat keinen Namen.');
            }
            $color = trim((string) ($type['color'] ?? ''));
            if (preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]+|rgba?\([0-9.,\s%]+\)|hsla?\([0-9.,\s%]+\))$/', $color) !== 1) {
                throw new InvalidArgumentException('Konfiguration: Mitgliedsart „' . $key . '“ hat keine gültige Farbe (z. B. #cfe2ff).');
            }
            $roles = self::roleList($type['roles'] ?? null, 'Mitgliedsart „' . $key . '“');
            if ($roles === []) {
                throw new InvalidArgumentException('Konfiguration: Mitgliedsart „' . $key . '“ hat keine Rollen.');
            }
            foreach ($roles as $role) {
                $lower = mb_strtolower($role);
                if (isset($seenRoles[$lower])) {
                    throw new InvalidArgumentException('Konfiguration: Rolle „' . $role . '“ ist mehreren Mitgliedsarten zugeordnet.');
                }
                $seenRoles[$lower] = $key;
            }
            $typeData[$key] = ['name' => $name, 'color' => $color, 'roles' => $roles];
        }

        $this->commonRoles = self::roleList($config['commonRoles'] ?? [], '„commonRoles“');
        foreach ($this->commonRoles as $role) {
            if (isset($seenRoles[mb_strtolower($role)])) {
                throw new InvalidArgumentException('Konfiguration: gemeinsame Rolle „' . $role . '“ ist zugleich einer Mitgliedsart zugeordnet.');
            }
            $seenRoles[mb_strtolower($role)] = '';
        }

        // Beitragsrollen je Mitgliedsart; sie dürfen weder Rollen einer Mitgliedsart noch gemeinsame Rollen sein
        $mandatory = self::feeRoleMap($config['mandatoryFeeRoles'] ?? [], '„mandatoryFeeRoles“', array_keys($typeData), $seenRoles);
        $optional = self::feeRoleMap($config['optionalFeeRoles'] ?? [], '„optionalFeeRoles“', array_keys($typeData), $seenRoles);
        foreach ($typeData as $key => $data) {
            $both = array_intersect(
                array_map(mb_strtolower(...), $mandatory[$key] ?? []),
                array_map(mb_strtolower(...), $optional[$key] ?? [])
            );
            if ($both !== []) {
                throw new InvalidArgumentException('Konfiguration: Beitragsrolle „' . reset($both) . '“ ist für „' . $key . '“ zugleich Pflicht und optional.');
            }
        }

        // Einmalige Beitragsrollen je Mitgliedsart (Gruppen); sie dürfen keine Pflicht- oder
        // optionale Beitragsrolle sein, auch nicht bei einer anderen Mitgliedsart
        $this->oneTimeFeeGroups = self::feeGroupMap($config['oneTimeFeeRoles'] ?? [], '„oneTimeFeeRoles“', array_keys($typeData), $seenRoles);
        $otherFeeRoles = array_map(mb_strtolower(...), array_merge(...array_values($mandatory), ...array_values($optional)));
        foreach ($this->getOneTimeFeeRoleNames() as $role) {
            if (in_array(mb_strtolower($role), $otherFeeRoles, true)) {
                throw new InvalidArgumentException('Konfiguration: einmalige Beitragsrolle „' . $role . '“ steht zugleich in „mandatoryFeeRoles“ oder „optionalFeeRoles“.');
            }
        }
        foreach ($typeData as $key => $data) {
            $this->types[$key] = new MembershipType(
                $key,
                $data['name'],
                $data['color'],
                $data['roles'],
                $mandatory[$key] ?? [],
                $optional[$key] ?? [],
                $this->oneTimeFeeGroups[$key] ?? [],
            );
        }

        // Eintrittsgebühren gelten für alle Mitgliedsarten; sie dürfen nicht zugleich Rolle einer
        // Mitgliedsart, gemeinsame Rolle oder Pflicht- bzw. optionale Beitragsrolle sein
        $this->entryFeeRoles = self::roleList($config['entryFeeRoles'] ?? [], '„entryFeeRoles“');
        $this->probationRoles = self::roleList($config['probationRoles'] ?? [], '„probationRoles“');
        $otherFeeRoles = array_merge($otherFeeRoles, array_map(mb_strtolower(...), $this->getOneTimeFeeRoleNames()));
        foreach ($this->entryFeeRoles as $role) {
            if (isset($seenRoles[mb_strtolower($role)])) {
                throw new InvalidArgumentException('Konfiguration: Eintrittsgebühr „' . $role . '“ ist zugleich Rolle einer Mitgliedsart oder gemeinsame Rolle.');
            }
            if (in_array(mb_strtolower($role), $otherFeeRoles, true)) {
                throw new InvalidArgumentException('Konfiguration: Eintrittsgebühr „' . $role . '“ steht zugleich in „mandatoryFeeRoles“, „optionalFeeRoles“ oder „oneTimeFeeRoles“.');
            }
        }
        $otherFeeRoles = array_merge($otherFeeRoles, array_map(mb_strtolower(...), $this->entryFeeRoles));
        foreach ($this->probationRoles as $role) {
            if (isset($seenRoles[mb_strtolower($role)])) {
                throw new InvalidArgumentException('Konfiguration: Probezeit-Rolle „' . $role . '“ ist zugleich Rolle einer Mitgliedsart oder gemeinsame Rolle.');
            }
            if (in_array(mb_strtolower($role), $otherFeeRoles, true)) {
                throw new InvalidArgumentException('Konfiguration: Probezeit-Rolle „' . $role . '“ steht zugleich in einer anderen Liste von Beitragsrollen.');
            }
        }

        $this->options = $this->optionMap($config['options'] ?? []);
        $this->entryRoles = $this->entryRoleMap($config['entryRoles'] ?? []);

        $historyYears = $config['historyYears'] ?? 15;
        if (!is_int($historyYears) || $historyYears < 0) {
            throw new InvalidArgumentException('Konfiguration: „historyYears“ muss eine ganze Zahl ≥ 0 sein.');
        }
        $this->historyYears = $historyYears;

        if (array_key_exists('transitions', $config)) {
            $this->transitions = $this->transitionList($config['transitions']);
        }

        $this->overviewRows = self::overviewRowList($config['overviewRoles'] ?? []);
        $this->overviewDifference = self::overviewDifferencePair($config['overviewDifference'] ?? null, $this->overviewRows);
        $this->entryFromTypes = $this->typeKeyList($config['entryFromTypes'] ?? [], '„entryFromTypes“');

        $entryDateField = $config['entryDateField'] ?? '';
        if (!is_string($entryDateField)) {
            throw new InvalidArgumentException('Konfiguration: „entryDateField“ muss der interne Name eines Profilfelds sein.');
        }
        $this->entryDateField = trim($entryDateField);
    }

    /**
     * Prüft „options“: Schlüssel (Kleinbuchstaben, Ziffern, „_“) => ['role' => optionale Beitragsrolle,
     * 'types' => Kürzel, 'group' => optionale Gruppe]. Die Rolle muss bei jeder genannten Mitgliedsart
     * in „optionalFeeRoles“ stehen und darf je Mitgliedsart nur zu einer Option gehören.
     *
     * @return array<string, array{role:string, types:string[], group:string}>
     * @throws InvalidArgumentException
     */
    private function optionMap(mixed $map): array
    {
        if (!is_array($map)) {
            throw new InvalidArgumentException('Konfiguration: „options“ muss ein Array sein.');
        }
        $result = [];
        $seen = [];
        foreach ($map as $key => $option) {
            $key = (string) $key;
            if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
                throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ – Schlüssel nur aus Kleinbuchstaben, Ziffern und „_“, beginnend mit einem Buchstaben.');
            }
            if (!is_array($option)) {
                throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ muss ein Array sein.');
            }
            $role = trim((string) ($option['role'] ?? ''));
            if ($role === '') {
                throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ hat keine Rolle („role“).');
            }
            $types = array_values(array_filter(
                $this->typeKeyList($option['types'] ?? [], 'Option „' . $key . '“'),
                static fn(string $type): bool => $type !== ''
            ));
            if ($types === []) {
                throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ nennt keine Mitgliedsart („types“).');
            }
            $configured = null;
            foreach ($types as $type) {
                $match = self::findName($role, $this->types[$type]->optionalFeeRoles);
                if ($match === null) {
                    throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ – „' . $role . '“ ist keine optionale Beitragsrolle von „' . $type . '“.');
                }
                $configured = $match;
                $seenKey = $type . '|' . mb_strtolower($match);
                if (isset($seen[$seenKey])) {
                    throw new InvalidArgumentException('Konfiguration: „' . $match . '“ gehört für „' . $type . '“ zu mehreren Optionen.');
                }
                $seen[$seenKey] = true;
            }
            $group = $option['group'] ?? '';
            if (!is_string($group)) {
                throw new InvalidArgumentException('Konfiguration: Option „' . $key . '“ – „group“ muss ein Text sein.');
            }
            $result[$key] = ['role' => (string) $configured, 'types' => $types, 'group' => trim($group)];
        }

        return $result;
    }

    /**
     * Prüft „entryRoles“: Kürzel => Beitragsrollen, die beim Eintritt gesetzt werden. Erlaubt sind
     * Eintrittsgebühren, Probezeit-Rollen sowie einmalige und optionale Beitragsrollen der Mitgliedsart.
     *
     * @return array<string, string[]> Kürzel => Rollennamen in konfigurierter Schreibweise
     * @throws InvalidArgumentException
     */
    private function entryRoleMap(mixed $map): array
    {
        if (!is_array($map)) {
            throw new InvalidArgumentException('Konfiguration: „entryRoles“ muss ein Array sein.');
        }
        $result = [];
        foreach ($map as $key => $roles) {
            $key = trim((string) $key);
            $type = $this->types[$key] ?? null;
            if ($type === null) {
                throw new InvalidArgumentException('Konfiguration: „entryRoles“ nennt das unbekannte Kürzel „' . $key . '“.');
            }
            $allowed = array_merge(
                $this->entryFeeRoles,
                $this->probationRoles,
                $type->optionalFeeRoles,
                ...($type->oneTimeFeeGroups === [] ? [[]] : $type->oneTimeFeeGroups)
            );
            $names = [];
            foreach (self::roleList($roles, '„entryRoles“ für „' . $key . '“') as $role) {
                $match = self::findName($role, $allowed);
                if ($match === null) {
                    throw new InvalidArgumentException('Konfiguration: „entryRoles“ für „' . $key . '“ – „' . $role
                        . '“ ist weder Eintrittsgebühr, Probezeit noch einmalige oder optionale Beitragsrolle dieser Mitgliedsart.');
                }
                $names[] = $match;
            }
            $result[$key] = $names;
        }

        return $result;
    }

    /**
     * Sucht einen Namen ohne Beachtung der Groß-/Kleinschreibung in einer Liste.
     * @param string[] $candidates
     * @return string|null Name in der Schreibweise der Liste oder null
     */
    private static function findName(string $name, array $candidates): ?string
    {
        $wanted = mb_strtolower(trim($name));
        foreach ($candidates as $candidate) {
            if (mb_strtolower($candidate) === $wanted) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Prüft eine Liste von Kürzeln ('' = kein Mitglied erlaubt), ohne Doppelte.
     *
     * @return string[]
     * @throws InvalidArgumentException
     */
    private function typeKeyList(mixed $keys, string $context): array
    {
        if (is_string($keys)) {
            $keys = [$keys];
        }
        if (!is_array($keys)) {
            throw new InvalidArgumentException('Konfiguration: ' . $context . ' muss ein Array von Kürzeln sein.');
        }
        $result = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Konfiguration: ' . $context . ' muss Kürzel enthalten.');
            }
            $key = trim($key);
            if ($key !== '' && !isset($this->types[$key])) {
                throw new InvalidArgumentException('Konfiguration: ' . $context . ' nennt das unbekannte Kürzel „' . $key . '“.');
            }
            $result[] = $key;
        }

        return array_values(array_unique($result));
    }

    /**
     * Prüft „overviewRoles“: Liste von Rollennamen (Beschriftung = Rollenname) oder Beschriftung =>
     * Rolle bzw. Liste von Rollen (Personen in mindestens einer der Rollen werden einmal gezählt).
     *
     * @return array<int, array{label:string, roles:string[]}>
     * @throws InvalidArgumentException
     */
    private static function overviewRowList(mixed $rows): array
    {
        if (!is_array($rows)) {
            throw new InvalidArgumentException('Konfiguration: „overviewRoles“ muss ein Array sein.');
        }
        $result = [];
        $seenLabels = [];
        foreach ($rows as $key => $roles) {
            if (is_int($key)) {
                if (!is_string($roles) || trim($roles) === '') {
                    throw new InvalidArgumentException('Konfiguration: Einträge von „overviewRoles“ ohne Beschriftung müssen ein Rollenname sein.');
                }
                $label = trim($roles);
                $roles = [$label];
            } else {
                $label = trim($key);
                if ($label === '') {
                    throw new InvalidArgumentException('Konfiguration: „overviewRoles“ enthält eine leere Beschriftung.');
                }
                $roles = self::roleList($roles, '„overviewRoles“ für „' . $label . '“');
                if ($roles === []) {
                    throw new InvalidArgumentException('Konfiguration: „overviewRoles“ für „' . $label . '“ nennt keine Rolle.');
                }
            }
            if (isset($seenLabels[mb_strtolower($label)])) {
                throw new InvalidArgumentException('Konfiguration: Beschriftung „' . $label . '“ kommt in „overviewRoles“ mehrfach vor.');
            }
            $seenLabels[mb_strtolower($label)] = true;
            $result[] = ['label' => $label, 'roles' => $roles];
        }

        return $result;
    }

    /**
     * Prüft „overviewDifference“: zwei verschiedene Beschriftungen aus „overviewRoles“ (ohne
     * Beachtung der Groß-/Kleinschreibung); leer oder fehlend = kein Vergleich.
     *
     * @param array<int, array{label:string, roles:string[]}> $rows Zeilen aus „overviewRoles“
     * @return array{0:string, 1:string}|null Beschriftungen in der Schreibweise von „overviewRoles“
     * @throws InvalidArgumentException
     */
    private static function overviewDifferencePair(mixed $pair, array $rows): ?array
    {
        if ($pair === null || $pair === []) {
            return null;
        }
        if (!is_array($pair) || count($pair) !== 2 || array_keys($pair) !== [0, 1]) {
            throw new InvalidArgumentException('Konfiguration: „overviewDifference“ muss zwei Beschriftungen aus „overviewRoles“ nennen.');
        }
        $labels = [];
        foreach ($pair as $label) {
            if (!is_string($label) || trim($label) === '') {
                throw new InvalidArgumentException('Konfiguration: „overviewDifference“ muss zwei Beschriftungen aus „overviewRoles“ nennen.');
            }
            $found = null;
            foreach ($rows as $row) {
                if (mb_strtolower($row['label']) === mb_strtolower(trim($label))) {
                    $found = $row['label'];
                }
            }
            if ($found === null) {
                throw new InvalidArgumentException('Konfiguration: „overviewDifference“ nennt „' . trim($label) . '“, das in „overviewRoles“ nicht vorkommt.');
            }
            $labels[] = $found;
        }
        if ($labels[0] === $labels[1]) {
            throw new InvalidArgumentException('Konfiguration: „overviewDifference“ muss zwei verschiedene Zeilen nennen.');
        }

        return [$labels[0], $labels[1]];
    }

    /**
     * Prüft „transitions“: Ausgangs-Kürzel ('' = kein Mitglied) => Ziel-Kürzel oder Liste von
     * Ziel-Kürzeln ('' = Austritt); '*' steht für alle Ziele. Das Ausgangs-Kürzel selbst wird als
     * Ziel ignoriert (Beibehalten ist immer erlaubt).
     *
     * @return array<string, string[]>
     * @throws InvalidArgumentException
     */
    private function transitionList(mixed $transitions): array
    {
        if (!is_array($transitions)) {
            throw new InvalidArgumentException('Konfiguration: „transitions“ muss ein Array sein.');
        }
        $allKeys = array_merge([''], array_keys($this->types));

        $result = [];
        foreach ($transitions as $from => $targets) {
            $from = trim((string) $from);
            if (!in_array($from, $allKeys, true)) {
                throw new InvalidArgumentException('Konfiguration: „transitions“ nennt das unbekannte Kürzel „' . $from . '“.');
            }
            if (is_string($targets)) {
                $targets = [$targets];
            }
            if (!is_array($targets)) {
                throw new InvalidArgumentException('Konfiguration: Ziele des Wechsels von „' . $from . '“ müssen ein Array sein.');
            }
            $allowed = [];
            foreach ($targets as $target) {
                if (!is_string($target)) {
                    throw new InvalidArgumentException('Konfiguration: Ziele des Wechsels von „' . $from . '“ müssen Kürzel sein.');
                }
                $target = trim($target);
                if ($target === '*') {
                    $allowed = $allKeys;
                    break;
                }
                if (!in_array($target, $allKeys, true)) {
                    throw new InvalidArgumentException('Konfiguration: Wechsel von „' . $from . '“ nennt das unbekannte Kürzel „' . $target . '“.');
                }
                $allowed[] = $target;
            }
            $result[$from] = array_values(array_filter(
                array_unique($allowed),
                static fn(string $key): bool => $key !== $from
            ));
        }

        return $result;
    }

    /**
     * Liefert den Pfad der zu verwendenden Konfigurationsdatei: adm_my_files/adm-history/config.php,
     * falls vorhanden (bleibt bei Plugin-Updates unberührt), sonst die mitgelieferte
     * mitgliedsarten.php im Plugin-Ordner.
     */
    public static function defaultFile(): string
    {
        if (defined('ADMIDIO_PATH') && defined('FOLDER_DATA')) {
            $dataFile = ADMIDIO_PATH . FOLDER_DATA . '/adm-history/config.php';
            if (is_file($dataFile)) {
                return $dataFile;
            }
        }
        return dirname(__DIR__) . '/mitgliedsarten.php';
    }

    /**
     * Lädt die Konfigurationsdatei und erzeugt daraus die Konfiguration.
     * @throws InvalidArgumentException wenn die Datei fehlt oder kein Array liefert
     */
    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new InvalidArgumentException('Konfigurationsdatei ' . basename($file) . ' fehlt.');
        }
        $config = require $file;
        if (!is_array($config)) {
            throw new InvalidArgumentException('Konfigurationsdatei ' . basename($file) . ' muss ein Array zurückgeben.');
        }

        return new self($config);
    }

    /** @return array<string, MembershipType> Kürzel => Mitgliedsart, in konfigurierter Reihenfolge */
    public function getTypes(): array
    {
        return $this->types;
    }

    /** Mitgliedsart zu einem Kürzel oder null, wenn es nicht konfiguriert ist. */
    public function getType(string $key): ?MembershipType
    {
        return $this->types[$key] ?? null;
    }

    /** Position des Kürzels in der konfigurierten Reihenfolge (für Sortierungen). */
    public function getPosition(string $key): int
    {
        $position = array_search($key, array_keys($this->types), true);

        return $position === false ? PHP_INT_MAX : $position;
    }

    /** @return string[] Rollen, in denen jedes Mitglied unabhängig von der Mitgliedsart ist */
    public function getCommonRoles(): array
    {
        return $this->commonRoles;
    }

    /** @return string[] Alle Rollennamen der Mitgliedsarten (ohne gemeinsame Rollen) */
    public function getTypeRoleNames(): array
    {
        $names = [];
        foreach ($this->types as $type) {
            foreach ($type->roleNames as $roleName) {
                $names[] = $roleName;
            }
        }

        return $names;
    }

    /**
     * @return string[] Alle Beitragsrollen (Pflicht, optional, einmalig, Eintrittsgebühren und Probezeit) aller
     *                  Mitgliedsarten, ohne Doppelte
     */
    public function getAllFeeRoleNames(): array
    {
        $names = [];
        foreach ($this->types as $type) {
            $names = array_merge($names, $type->mandatoryFeeRoles, $type->optionalFeeRoles);
        }

        return array_values(array_unique(array_merge($names, $this->getOptionalFeeRoleNames())));
    }

    /**
     * @return string[] Alle optionalen Beitragsrollen (Zusatzbeiträge) aller Mitgliedsarten einschließlich
     *                  der einmaligen Beitragsrollen, der Eintrittsgebühren und der Probezeit, ohne Doppelte
     */
    public function getOptionalFeeRoleNames(): array
    {
        $names = [];
        foreach ($this->types as $type) {
            $names = array_merge($names, $type->optionalFeeRoles);
        }

        return array_values(array_unique(array_merge($names, $this->getOneTimeFeeRoleNames(), $this->entryFeeRoles, $this->probationRoles)));
    }

    /** @return string[] Alle einmaligen Beitragsrollen aller Mitgliedsarten („oneTimeFeeRoles“), ohne Doppelte */
    public function getOneTimeFeeRoleNames(): array
    {
        $names = [];
        foreach ($this->oneTimeFeeGroups as $groups) {
            foreach ($groups as $group) {
                $names = array_merge($names, $group);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Exklusive Gruppe einer einmaligen Beitragsrolle: alle Rollen, von denen während einer
     * Mitgliedschaft nur eine gesetzt sein darf (bei einer einzelnen Rolle nur sie selbst).
     * Steht die Rolle bei mehreren Mitgliedsarten, zählen die Gruppen zusammen.
     *
     * @return string[] Rollennamen; leer, wenn die Rolle keine einmalige Beitragsrolle ist
     */
    public function getOneTimeFeeGroup(string $roleName): array
    {
        $wanted = mb_strtolower($roleName);
        $names = [];
        foreach ($this->oneTimeFeeGroups as $groups) {
            foreach ($groups as $group) {
                if (in_array($wanted, array_map(mb_strtolower(...), $group), true)) {
                    $names = array_merge($names, $group);
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return string[] Probezeit-Rollen: nur im Eintrittsjahr setzbar, gelten bis 31.12. des Folgejahres */
    public function getProbationRoles(): array
    {
        return $this->probationRoles;
    }

    /** @return string[] Eintrittsgebühren: Zusatzbeiträge aller Mitgliedsarten, die nur im Eintrittsjahr angeboten werden */
    public function getEntryFeeRoles(): array
    {
        return $this->entryFeeRoles;
    }

    /** @return string[] Alle Rollennamen inklusive der gemeinsamen Rollen und Beitragsrollen */
    public function getAllRoleNames(): array
    {
        return array_values(array_unique(array_merge($this->getTypeRoleNames(), $this->commonRoles, $this->getAllFeeRoleNames())));
    }

    /** Kürzel der Mitgliedsart, zu der eine Rolle gehört, oder null für gemeinsame/unbekannte Rollen. */
    public function getTypeKeyForRole(string $roleName): ?string
    {
        $wanted = mb_strtolower($roleName);
        foreach ($this->types as $key => $type) {
            foreach ($type->roleNames as $name) {
                if (mb_strtolower($name) === $wanted) {
                    return $key;
                }
            }
        }

        return null;
    }

    /** Standardanzahl der angezeigten Jahre vor dem aktuellen Jahr (0 = alle). */
    public function getHistoryYears(): int
    {
        return $this->historyYears;
    }

    /**
     * Zeilen der Übersichtskacheln in konfigurierter Reihenfolge; leer, wenn „overviewRoles“ fehlt.
     * @return array<int, array{label:string, roles:string[]}>
     */
    public function getOverviewRows(): array
    {
        return $this->overviewRows;
    }

    /**
     * Beschriftungen der beiden Kachelzeilen für den Button „Differenz“; null, wenn
     * „overviewDifference“ fehlt oder leer ist.
     * @return array{0:string, 1:string}|null
     */
    public function getOverviewDifference(): ?array
    {
        return $this->overviewDifference;
    }

    /** @return string[] Alle Rollen der Übersichtskacheln, ohne Doppelte */
    public function getOverviewRoleNames(): array
    {
        $names = [];
        foreach ($this->overviewRows as $row) {
            $names = array_merge($names, $row['roles']);
        }

        return array_values(array_unique($names));
    }

    /**
     * Erlaubte Ziele eines Wechsels ab einer Mitgliedsart, ohne die Ausgangsart selbst, in
     * Konfigurationsreihenfolge ('' = kein Mitglied zuerst). Ohne „transitions“ sind alle Ziele
     * erlaubt; mit „transitions“ ist von einem nicht genannten Ausgangs-Kürzel kein Wechsel möglich.
     *
     * @param string $from Kürzel der bisherigen Mitgliedsart oder '' (kein Mitglied)
     * @return string[] Kürzel, '' = Austritt
     */
    public function getAllowedTargets(string $from): array
    {
        $allKeys = array_merge([''], array_keys($this->types));
        $allowed = $this->transitions === null ? $allKeys : ($this->transitions[$from] ?? []);

        return array_values(array_filter(
            $allKeys,
            static fn(string $key): bool => $key !== $from && in_array($key, $allowed, true)
        ));
    }

    /** Ist der Wechsel von $from nach $to erlaubt? Beibehalten ($from === $to) ist immer erlaubt. */
    public function isTransitionAllowed(string $from, string $to): bool
    {
        return $from === $to || in_array($to, $this->getAllowedTargets($from), true);
    }

    /** @return array<string, array{role:string, types:string[], group:string}> Optionen („options“) */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** @return string[] Schlüssel der Optionen, die für die Mitgliedsart wählbar sind */
    public function getOptionKeysForType(string $typeKey): array
    {
        return array_keys(array_filter(
            $this->options,
            static fn(array $option): bool => in_array($typeKey, $option['types'], true)
        ));
    }

    /**
     * Löst gewählte Optionen einer Mitgliedsart in Rollennamen auf.
     *
     * @param string[] $keys Schlüssel der Optionen (Groß-/Kleinschreibung egal, Doppelte werden ignoriert)
     * @return string[] Rollennamen in konfigurierter Schreibweise
     * @throws InvalidArgumentException bei unbekannter, für die Mitgliedsart nicht vorgesehener Option
     *                                  oder zwei Optionen derselben Gruppe
     */
    public function getOptionRoles(string $typeKey, array $keys): array
    {
        $roles = [];
        $groups = [];
        foreach (array_unique(array_map(static fn($key): string => mb_strtolower(trim((string) $key)), $keys)) as $key) {
            $option = $this->options[$key] ?? null;
            if ($option === null) {
                throw new InvalidArgumentException('Unbekannte Option „' . $key . '“.');
            }
            if (!in_array($typeKey, $option['types'], true)) {
                throw new InvalidArgumentException('Option „' . $key . '“ ist für die Mitgliedsart „' . $typeKey . '“ nicht vorgesehen.');
            }
            if ($option['group'] !== '') {
                if (isset($groups[$option['group']])) {
                    throw new InvalidArgumentException('Optionen „' . $groups[$option['group']] . '“ und „' . $key . '“ schließen sich aus.');
                }
                $groups[$option['group']] = $key;
            }
            $roles[] = $option['role'];
        }

        return $roles;
    }

    /**
     * Schlüssel der Optionen einer Mitgliedsart, deren Rollen in der Liste vorkommen (Umkehrung von
     * getOptionRoles(), z. B. für den Stand eines Jahres).
     *
     * @param string[] $roleNames
     * @return string[]
     */
    public function getOptionKeysForRoles(string $typeKey, array $roleNames): array
    {
        $lower = array_map(mb_strtolower(...), $roleNames);

        return array_values(array_filter(
            $this->getOptionKeysForType($typeKey),
            fn(string $key): bool => in_array(mb_strtolower($this->options[$key]['role']), $lower, true)
        ));
    }

    /** @return string[] Rollennamen aller Optionen, ohne Doppelte */
    public function getOptionRoleNames(): array
    {
        return array_values(array_unique(array_column($this->options, 'role')));
    }

    /** @return string[] Eintrittsrollen der Mitgliedsart („entryRoles“), leer wenn keine konfiguriert sind */
    public function getEntryRoles(string $typeKey): array
    {
        return $this->entryRoles[$typeKey] ?? [];
    }

    /** @return string[] Kürzel, deren Wechsel zu einer anderen Mitgliedsart als Vereinsbeitritt gilt ('' = Eintritt) */
    public function getEntryFromTypes(): array
    {
        return $this->entryFromTypes;
    }

    /** Interner Name des Profilfelds für das Beitrittsdatum oder '' (kein Feld konfiguriert). */
    public function getEntryDateField(): string
    {
        return $this->entryDateField;
    }

    /**
     * Gilt der Wechsel von $from nach $to als Vereinsbeitritt (siehe „entryFromTypes“)? Ein Austritt
     * ($to === '') oder ein Beibehalten ist nie ein Beitritt.
     */
    public function isClubEntry(string $from, string $to): bool
    {
        return $to !== '' && $from !== $to && in_array($from, $this->entryFromTypes, true);
    }

    /**
     * Text für die Rückfrage bei einem Wechsel, der als Vereinsbeitritt gilt; „{date}“ ersetzt das
     * JavaScript durch den Stichtag. Leer, wenn weder gemeinsame Rollen noch ein Feld für das
     * Beitrittsdatum konfiguriert sind.
     */
    public function getEntryHint(): string
    {
        $parts = [];
        if ($this->commonRoles !== []) {
            $parts[] = count($this->commonRoles) === 1
                ? 'die Rolle „' . $this->commonRoles[0] . '“ beginnt neu am {date}'
                : 'die Rollen „' . implode('“, „', $this->commonRoles) . '“ beginnen neu am {date}';
        }
        if ($this->entryDateField !== '') {
            $parts[] = 'das Beitrittsdatum wird auf {date} gesetzt';
        }

        return $parts === [] ? '' : ucfirst(implode(', ', $parts)) . '.';
    }

    /**
     * Erlaubte Ziele je Ausgangs-Kürzel (für das JavaScript der Auswahl).
     * @return array<string, string[]>
     */
    public function getAllTransitions(): array
    {
        $map = [];
        foreach (array_merge([''], array_keys($this->types)) as $from) {
            $map[$from] = $this->getAllowedTargets($from);
        }

        return $map;
    }

    /**
     * Prüft eine Zuordnung Kürzel => Beitragsrollen (Rolle oder Liste von Rollen).
     *
     * @param string[]              $typeKeys      bekannte Kürzel
     * @param array<string, string> $reservedRoles Rollen (kleingeschrieben), die keine Beitragsrollen sein dürfen
     * @return array<string, string[]> Kürzel => Rollennamen
     * @throws InvalidArgumentException
     */
    private static function feeRoleMap(mixed $map, string $context, array $typeKeys, array $reservedRoles): array
    {
        if (!is_array($map)) {
            throw new InvalidArgumentException('Konfiguration: ' . $context . ' muss ein Array sein.');
        }
        $result = [];
        foreach ($map as $key => $roles) {
            $key = trim((string) $key);
            if (!in_array($key, $typeKeys, true)) {
                throw new InvalidArgumentException('Konfiguration: ' . $context . ' nennt das unbekannte Kürzel „' . $key . '“.');
            }
            $roles = self::roleList($roles, $context . ' für „' . $key . '“');
            foreach ($roles as $role) {
                if (isset($reservedRoles[mb_strtolower($role)])) {
                    throw new InvalidArgumentException('Konfiguration: Beitragsrolle „' . $role . '“ ist zugleich Rolle einer Mitgliedsart oder gemeinsame Rolle.');
                }
            }
            $result[$key] = $roles;
        }

        return $result;
    }

    /**
     * Prüft eine Zuordnung Kürzel => Liste von Beitragsrollen, in der ein Eintrag eine Rolle oder eine
     * Liste von Rollen (exklusive Gruppe) ist. Eine Rolle darf je Mitgliedsart nur in einer Gruppe stehen.
     *
     * @param string[]              $typeKeys      bekannte Kürzel
     * @param array<string, string> $reservedRoles Rollen (kleingeschrieben), die keine Beitragsrollen sein dürfen
     * @return array<string, array<int, string[]>> Kürzel => Gruppen von Rollennamen
     * @throws InvalidArgumentException
     */
    private static function feeGroupMap(mixed $map, string $context, array $typeKeys, array $reservedRoles): array
    {
        if (!is_array($map)) {
            throw new InvalidArgumentException('Konfiguration: ' . $context . ' muss ein Array sein.');
        }
        $result = [];
        foreach ($map as $key => $entries) {
            $key = trim((string) $key);
            if (!in_array($key, $typeKeys, true)) {
                throw new InvalidArgumentException('Konfiguration: ' . $context . ' nennt das unbekannte Kürzel „' . $key . '“.');
            }
            if (is_string($entries)) {
                $entries = [$entries];
            }
            if (!is_array($entries)) {
                throw new InvalidArgumentException('Konfiguration: ' . $context . ' für „' . $key . '“ muss ein Array sein.');
            }
            $groups = [];
            $seen = [];
            foreach ($entries as $entry) {
                $group = self::roleList($entry, $context . ' für „' . $key . '“');
                if ($group === []) {
                    throw new InvalidArgumentException('Konfiguration: ' . $context . ' für „' . $key . '“ enthält eine leere Gruppe.');
                }
                foreach ($group as $role) {
                    $lower = mb_strtolower($role);
                    if (isset($reservedRoles[$lower])) {
                        throw new InvalidArgumentException('Konfiguration: Beitragsrolle „' . $role . '“ ist zugleich Rolle einer Mitgliedsart oder gemeinsame Rolle.');
                    }
                    if (isset($seen[$lower])) {
                        throw new InvalidArgumentException('Konfiguration: ' . $context . ' für „' . $key . '“ nennt „' . $role . '“ mehrfach.');
                    }
                    $seen[$lower] = true;
                }
                $groups[] = $group;
            }
            $result[$key] = $groups;
        }

        return $result;
    }

    /**
     * @return string[] bereinigte, eindeutige Rollennamen
     * @throws InvalidArgumentException
     */
    private static function roleList(mixed $roles, string $context): array
    {
        if (is_string($roles)) {
            $roles = [$roles];
        }
        if (!is_array($roles)) {
            throw new InvalidArgumentException('Konfiguration: Rollen von ' . $context . ' müssen ein Array sein.');
        }
        $names = [];
        foreach ($roles as $role) {
            if (!is_string($role) || trim($role) === '') {
                throw new InvalidArgumentException('Konfiguration: Rollen von ' . $context . ' müssen nicht-leere Texte sein.');
            }
            $names[] = trim($role);
        }

        return array_values(array_unique($names));
    }
}
