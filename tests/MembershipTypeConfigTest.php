<?php
namespace AdmHistory\Tests;

use AdmHistory\MembershipTypeConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests für das Lesen und Prüfen der Konfiguration der Mitgliedsarten.
 */
final class MembershipTypeConfigTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function validConfig(): array
    {
        return [
            'types' => [
                'A' => ['name' => 'Aktiv',  'color' => '#cfe2ff', 'roles' => ['Aktiv', 'Bootsbeitrag']],
                'J' => ['name' => 'Jugend', 'color' => 'green',   'roles' => 'Jugend'],
            ],
            'commonRoles'  => ['Mitglied'],
            'historyYears' => 10,
        ];
    }

    public function testReadsTypesInConfiguredOrder(): void
    {
        $config = new MembershipTypeConfig(self::validConfig());

        self::assertSame(['A', 'J'], array_keys($config->getTypes()));
        $aktiv = $config->getType('A');
        $jugend = $config->getType('J');
        self::assertNotNull($aktiv);
        self::assertNotNull($jugend);
        self::assertSame('Aktiv', $aktiv->name);
        self::assertSame(['Aktiv', 'Bootsbeitrag'], $aktiv->roleNames);
        self::assertSame('#cfe2ff', $aktiv->color);
        self::assertSame(['Jugend'], $jugend->roleNames);
        self::assertSame('A (Aktiv)', $aktiv->label());
        self::assertNull($config->getType('X'));
        self::assertSame(0, $config->getPosition('A'));
        self::assertSame(1, $config->getPosition('J'));
        self::assertSame(PHP_INT_MAX, $config->getPosition('X'));
    }

    public function testRoleListsAndLookup(): void
    {
        $config = new MembershipTypeConfig(self::validConfig());

        self::assertSame(['Aktiv', 'Bootsbeitrag', 'Jugend'], $config->getTypeRoleNames());
        self::assertSame(['Mitglied'], $config->getCommonRoles());
        self::assertSame(['Aktiv', 'Bootsbeitrag', 'Jugend', 'Mitglied'], $config->getAllRoleNames());
        self::assertSame('A', $config->getTypeKeyForRole('bootsbeitrag'));
        self::assertNull($config->getTypeKeyForRole('Mitglied'));
        self::assertSame(10, $config->getHistoryYears());
    }

    public function testDefaultsWithoutOptionalKeys(): void
    {
        $config = new MembershipTypeConfig(['types' => ['P' => ['name' => 'Passiv', 'color' => '#eee', 'roles' => ['Passiv']]]]);

        self::assertSame([], $config->getCommonRoles());
        self::assertSame(15, $config->getHistoryYears());
        self::assertSame([], $config->getOverviewRows());
        self::assertSame([], $config->getOverviewRoleNames());
    }

    public function testOverviewRolesAcceptRoleNamesAndLabelledRoleGroups(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'overviewRoles' => [
                'Mitglied',
                ' Aktiv ',
                'Nachwuchs' => 'Jugend',
                'Aktiv + Jugend' => ['Aktiv', 'Jugend', 'Aktiv'],
            ],
        ]));

        self::assertSame([
            ['label' => 'Mitglied',       'roles' => ['Mitglied']],
            ['label' => 'Aktiv',          'roles' => ['Aktiv']],
            ['label' => 'Nachwuchs',      'roles' => ['Jugend']],
            ['label' => 'Aktiv + Jugend', 'roles' => ['Aktiv', 'Jugend']],
        ], $config->getOverviewRows());
        self::assertSame(['Mitglied', 'Aktiv', 'Jugend'], $config->getOverviewRoleNames());
        self::assertNull($config->getOverviewDifference());
    }

    public function testOverviewDifferenceNamesTwoOverviewRows(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'overviewRoles'      => ['Mitglied', 'Summe' => ['Aktiv', 'Jugend']],
            'overviewDifference' => [' summe ', 'MITGLIED'],
        ]));

        self::assertSame(['Summe', 'Mitglied'], $config->getOverviewDifference());

        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'overviewRoles'      => ['Mitglied', 'Aktiv'],
            'overviewDifference' => [],
        ]));
        self::assertNull($config->getOverviewDifference());
    }

    public function testShippedConfigurationFileIsValid(): void
    {
        $config = MembershipTypeConfig::fromFile(dirname(__DIR__) . '/mitgliedsarten.php');

        self::assertSame(['A', 'E', 'F', 'J', 'P'], array_keys($config->getTypes()));
        self::assertSame(['Mitglied'], $config->getCommonRoles());
        self::assertTrue($config->isTransitionAllowed('J', 'A'));
        self::assertTrue($config->isTransitionAllowed('A', ''));
        self::assertFalse($config->isTransitionAllowed('A', 'J'));
        self::assertContains('Mitglied', $config->getOverviewRoleNames());
        self::assertNotSame([], $config->getOverviewRows());
        self::assertSame(['Summe', 'Mitglied'], $config->getOverviewDifference());
        self::assertTrue($config->isClubEntry('J', 'A'));
        self::assertFalse($config->isClubEntry('P', 'A'));
        self::assertNotSame('', $config->getEntryDateField());
    }

    public function testFeeRolesPerTypeAndInAllRoleNames(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'mandatoryFeeRoles' => ['A' => 'Aktivbeitrag', 'J' => ['Jugendbeitrag']],
            'optionalFeeRoles'  => ['A' => ['Bootsgeld', 'Erstbesatz'], 'J' => ['Bootsgeld']],
        ]));

        $aktiv = $config->getType('A');
        $jugend = $config->getType('J');
        self::assertNotNull($aktiv);
        self::assertNotNull($jugend);
        self::assertSame(['Aktivbeitrag'], $aktiv->mandatoryFeeRoles);
        self::assertSame(['Bootsgeld', 'Erstbesatz'], $aktiv->optionalFeeRoles);
        self::assertSame(['Jugendbeitrag'], $jugend->mandatoryFeeRoles);
        self::assertSame(['Bootsgeld'], $jugend->optionalFeeRoles);
        self::assertSame(['Aktivbeitrag', 'Bootsgeld', 'Erstbesatz', 'Jugendbeitrag'], $config->getAllFeeRoleNames());
        self::assertSame(['Bootsgeld', 'Erstbesatz'], $config->getOptionalFeeRoleNames());
        self::assertSame(
            ['Aktiv', 'Bootsbeitrag', 'Jugend', 'Mitglied', 'Aktivbeitrag', 'Bootsgeld', 'Erstbesatz', 'Jugendbeitrag'],
            $config->getAllRoleNames()
        );
        // Beitragsrollen gehören zu keiner Mitgliedsart (keine Kürzel in den Jahresspalten)
        self::assertNull($config->getTypeKeyForRole('Aktivbeitrag'));
    }

    public function testEntryFeeRolesCountAsOptionalFeesOfAllTypes(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'mandatoryFeeRoles' => ['A' => 'Aktivbeitrag'],
            'optionalFeeRoles'  => ['A' => ['Erstbesatz']],
            'entryFeeRoles'     => 'Bearbeitungsgebühr',
        ]));

        self::assertSame(['Bearbeitungsgebühr'], $config->getEntryFeeRoles());
        self::assertSame(['Erstbesatz', 'Bearbeitungsgebühr'], $config->getOptionalFeeRoleNames());
        self::assertSame(['Aktivbeitrag', 'Erstbesatz', 'Bearbeitungsgebühr'], $config->getAllFeeRoleNames());
        // keiner Mitgliedsart zugeordnet; angeboten wird sie im Schnellwechsel nur im Eintrittsjahr
        $aktiv = $config->getType('A');
        self::assertNotNull($aktiv);
        self::assertSame(['Erstbesatz'], $aktiv->optionalFeeRoles);
    }

    public function testOneTimeFeeGroupsAndProbationRoles(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'mandatoryFeeRoles' => ['A' => 'Aktivbeitrag'],
            'oneTimeFeeRoles'   => ['A' => [['Erstbesatz', 'Erstbesatz 1JJ'], 'Schlüssel'], 'J' => 'Schlüssel'],
            'entryFeeRoles'     => 'Bearbeitungsgebühr',
            'probationRoles'    => ['Probezeit'],
        ]));

        $aktiv = $config->getType('A');
        $jugend = $config->getType('J');
        self::assertNotNull($aktiv);
        self::assertNotNull($jugend);
        self::assertSame([['Erstbesatz', 'Erstbesatz 1JJ'], ['Schlüssel']], $aktiv->oneTimeFeeGroups);
        self::assertSame([['Schlüssel']], $jugend->oneTimeFeeGroups);
        self::assertSame([], $aktiv->optionalFeeRoles);
        self::assertSame(['Erstbesatz', 'Erstbesatz 1JJ', 'Schlüssel'], $config->getOneTimeFeeRoleNames());
        self::assertSame(['Erstbesatz', 'Erstbesatz 1JJ'], $config->getOneTimeFeeGroup('erstbesatz 1jj'));
        self::assertSame(['Schlüssel'], $config->getOneTimeFeeGroup('Schlüssel'));
        self::assertSame([], $config->getOneTimeFeeGroup('Aktivbeitrag'));
        self::assertSame(['Probezeit'], $config->getProbationRoles());
        self::assertSame(
            ['Erstbesatz', 'Erstbesatz 1JJ', 'Schlüssel', 'Bearbeitungsgebühr', 'Probezeit'],
            $config->getOptionalFeeRoleNames()
        );
        self::assertSame(
            ['Aktivbeitrag', 'Erstbesatz', 'Erstbesatz 1JJ', 'Schlüssel', 'Bearbeitungsgebühr', 'Probezeit'],
            $config->getAllFeeRoleNames()
        );
    }

    public function testFeeRolesDefaultToEmpty(): void
    {
        $config = new MembershipTypeConfig(self::validConfig());

        $aktiv = $config->getType('A');
        self::assertNotNull($aktiv);
        self::assertSame([], $aktiv->mandatoryFeeRoles);
        self::assertSame([], $aktiv->optionalFeeRoles);
        self::assertSame([], $config->getAllFeeRoleNames());
        self::assertSame([], $config->getOptionalFeeRoleNames());
        self::assertSame([], $config->getEntryFeeRoles());
        self::assertSame([], $config->getProbationRoles());
        self::assertSame([], $config->getOneTimeFeeRoleNames());
        self::assertSame([], $aktiv->oneTimeFeeGroups);
    }

    public function testWithoutTransitionsEveryChangeIsAllowed(): void
    {
        $config = new MembershipTypeConfig(self::validConfig());

        self::assertSame(['', 'J'], $config->getAllowedTargets('A'));
        self::assertSame(['A', 'J'], $config->getAllowedTargets(''));
        self::assertTrue($config->isTransitionAllowed('A', ''));
        self::assertTrue($config->isTransitionAllowed('', 'J'));
        self::assertSame(['' => ['A', 'J'], 'A' => ['', 'J'], 'J' => ['', 'A']], $config->getAllTransitions());
    }

    public function testTransitionsRestrictTargetsAndKeepConfiguredOrder(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['transitions' => [
            ''  => 'J',            // einzelnes Ziel als Text
            'J' => ['', 'A', 'J'], // eigenes Kürzel wird ignoriert
            'A' => '*',            // alle Ziele
        ]]));

        self::assertSame(['J'], $config->getAllowedTargets(''));
        self::assertSame(['', 'A'], $config->getAllowedTargets('J'));
        self::assertSame(['', 'J'], $config->getAllowedTargets('A'));
        self::assertTrue($config->isTransitionAllowed('J', 'J'));
        self::assertTrue($config->isTransitionAllowed('J', ''));
        self::assertFalse($config->isTransitionAllowed('', 'A'));
    }

    public function testClubEntryFromConfiguredTypes(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), [
            'entryFromTypes' => ['J', ' J ', ''],
            'entryDateField' => ' BEITRITTSDATUM ',
        ]));

        self::assertSame(['J', ''], $config->getEntryFromTypes());
        self::assertSame('BEITRITTSDATUM', $config->getEntryDateField());
        self::assertTrue($config->isClubEntry('J', 'A'));
        self::assertTrue($config->isClubEntry('', 'A'));
        self::assertFalse($config->isClubEntry('J', ''), 'Austritt ist kein Beitritt');
        self::assertFalse($config->isClubEntry('J', 'J'), 'Beibehalten ist kein Beitritt');
        self::assertFalse($config->isClubEntry('A', 'J'));

        // einzelnes Kürzel als Text
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['entryFromTypes' => 'J']));
        self::assertSame(['J'], $config->getEntryFromTypes());
        self::assertSame('', $config->getEntryDateField());
    }

    public function testEntryHintNamesCommonRolesAndEntryDate(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['entryDateField' => 'BEITRITTSDATUM']));
        self::assertSame('Die Rolle „Mitglied“ beginnt neu am {date}, das Beitrittsdatum wird auf {date} gesetzt.', $config->getEntryHint());

        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['commonRoles' => ['Mitglied', 'Verein']]));
        self::assertSame('Die Rollen „Mitglied“, „Verein“ beginnen neu am {date}.', $config->getEntryHint());

        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['commonRoles' => []]));
        self::assertSame('', $config->getEntryHint());
    }

    public function testWithoutEntryConfigurationNoChangeIsClubEntry(): void
    {
        $config = new MembershipTypeConfig(self::validConfig());

        self::assertSame([], $config->getEntryFromTypes());
        self::assertSame('', $config->getEntryDateField());
        self::assertFalse($config->isClubEntry('J', 'A'));
        self::assertFalse($config->isClubEntry('', 'A'));
    }

    public function testUnlistedSourceAllowsNoChangeWhenTransitionsConfigured(): void
    {
        $config = new MembershipTypeConfig(array_merge(self::validConfig(), ['transitions' => ['J' => ['A']]]));

        self::assertSame([], $config->getAllowedTargets('A'));
        self::assertSame([], $config->getAllowedTargets(''));
        self::assertTrue($config->isTransitionAllowed('A', 'A'));
        self::assertFalse($config->isTransitionAllowed('A', ''));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidConfigs(): array
    {
        $base = self::validConfig();

        return [
            'keine Mitgliedsarten' => [['types' => []], '„types“'],
            'leeres Kürzel'        => [['types' => ['' => ['name' => 'X', 'color' => 'red', 'roles' => ['X']]]], 'Kürzel'],
            'zu langes Kürzel'     => [['types' => ['ABCD' => ['name' => 'X', 'color' => 'red', 'roles' => ['X']]]], 'Kürzel'],
            'ohne Name'            => [['types' => ['A' => ['color' => 'red', 'roles' => ['X']]]], 'keinen Namen'],
            'ungültige Farbe'      => [['types' => ['A' => ['name' => 'X', 'color' => '#zzz', 'roles' => ['X']]]], 'Farbe'],
            'ohne Rollen'          => [['types' => ['A' => ['name' => 'X', 'color' => 'red', 'roles' => []]]], 'keine Rollen'],
            'leere Rolle'          => [['types' => ['A' => ['name' => 'X', 'color' => 'red', 'roles' => ['']]]], 'nicht-leere Texte'],
            'Rolle doppelt'        => [['types' => [
                'A' => ['name' => 'X', 'color' => 'red', 'roles' => ['Aktiv']],
                'B' => ['name' => 'Y', 'color' => 'red', 'roles' => ['aktiv']],
            ]], 'mehreren Mitgliedsarten'],
            'gemeinsame Rolle doppelt' => [array_merge($base, ['commonRoles' => ['Aktiv']]), 'gemeinsame Rolle'],
            'historyYears negativ'     => [array_merge($base, ['historyYears' => -1]), 'historyYears'],
            'historyYears kein int'    => [array_merge($base, ['historyYears' => '10']), 'historyYears'],
            'Beitragsrolle ist Mitgliedsart-Rolle' => [array_merge($base, ['mandatoryFeeRoles' => ['J' => ['bootsbeitrag']]]), 'Beitragsrolle „bootsbeitrag“'],
            'Beitragsrolle ist gemeinsame Rolle'   => [array_merge($base, ['optionalFeeRoles' => ['A' => 'Mitglied']]), 'Beitragsrolle „Mitglied“'],
            'Beitragsrolle unbekanntes Kürzel'     => [array_merge($base, ['optionalFeeRoles' => ['X' => ['Bootsgeld']]]), 'unbekannte Kürzel „X“'],
            'Beitragsrolle Pflicht und optional'   => [array_merge($base, [
                'mandatoryFeeRoles' => ['A' => ['Bootsgeld']],
                'optionalFeeRoles'  => ['A' => ['bootsgeld']],
            ]), 'zugleich Pflicht und optional'],
            'Eintrittsgebühr ist gemeinsame Rolle' => [array_merge($base, ['entryFeeRoles' => ['mitglied']]), 'Eintrittsgebühr „mitglied“'],
            'Eintrittsgebühr ist auch optional'    => [array_merge($base, [
                'optionalFeeRoles' => ['A' => ['Bearbeitungsgebühr']],
                'entryFeeRoles'    => ['Bearbeitungsgebühr'],
            ]), 'zugleich in „mandatoryFeeRoles“, „optionalFeeRoles“'],
            'Eintrittsgebühren kein Array'         => [array_merge($base, ['entryFeeRoles' => 5]), '„entryFeeRoles“'],
            'Einmalig unbekanntes Kürzel'          => [array_merge($base, ['oneTimeFeeRoles' => ['X' => ['Erstbesatz']]]), 'unbekannte Kürzel „X“'],
            'Einmalig kein Array'                  => [array_merge($base, ['oneTimeFeeRoles' => 'Erstbesatz']), '„oneTimeFeeRoles“'],
            'Einmalig leere Gruppe'                => [array_merge($base, ['oneTimeFeeRoles' => ['A' => [[]]]]), 'leere Gruppe'],
            'Einmalig doppelt'                     => [array_merge($base, ['oneTimeFeeRoles' => ['A' => [['Erstbesatz'], 'erstbesatz']]]), 'mehrfach'],
            'Einmalig ist Rolle einer Mitgliedsart' => [array_merge($base, ['oneTimeFeeRoles' => ['A' => ['Jugend']]]), 'Beitragsrolle „Jugend“'],
            'Einmalig ist auch optional'           => [array_merge($base, [
                'optionalFeeRoles' => ['J' => ['Erstbesatz']],
                'oneTimeFeeRoles'  => ['A' => ['Erstbesatz']],
            ]), 'einmalige Beitragsrolle „Erstbesatz“'],
            'Eintrittsgebühr ist auch einmalig'    => [array_merge($base, [
                'oneTimeFeeRoles' => ['A' => ['Bearbeitungsgebühr']],
                'entryFeeRoles'   => ['Bearbeitungsgebühr'],
            ]), '„oneTimeFeeRoles“'],
            'Probezeit ist gemeinsame Rolle'       => [array_merge($base, ['probationRoles' => ['Mitglied']]), 'Probezeit-Rolle „Mitglied“'],
            'Probezeit ist auch Eintrittsgebühr'   => [array_merge($base, ['entryFeeRoles' => ['Probezeit'], 'probationRoles' => ['Probezeit']]), 'Probezeit-Rolle „Probezeit“'],
            'Probezeit kein Array'                 => [array_merge($base, ['probationRoles' => 5]), '„probationRoles“'],
            'Beitragsrollen kein Array'            => [array_merge($base, ['mandatoryFeeRoles' => 'Aktivbeitrag']), '„mandatoryFeeRoles“'],
            'transitions kein Array'   => [array_merge($base, ['transitions' => 'A']), '„transitions“'],
            'transitions unbekannter Ausgang' => [array_merge($base, ['transitions' => ['X' => ['A']]]), 'unbekannte Kürzel „X“'],
            'transitions unbekanntes Ziel'    => [array_merge($base, ['transitions' => ['A' => ['X']]]), 'unbekannte Kürzel „X“'],
            'transitions Ziel kein Text'      => [array_merge($base, ['transitions' => ['A' => [1]]]), 'müssen Kürzel sein'],
            'overviewRoles kein Array'        => [array_merge($base, ['overviewRoles' => 'Mitglied']), '„overviewRoles“'],
            'overviewRoles leerer Rollenname' => [array_merge($base, ['overviewRoles' => ['']]), 'Rollenname'],
            'overviewRoles leere Beschriftung' => [array_merge($base, ['overviewRoles' => [' ' => ['Aktiv']]]), 'leere Beschriftung'],
            'overviewRoles ohne Rolle'        => [array_merge($base, ['overviewRoles' => ['Alle' => []]]), 'nennt keine Rolle'],
            'overviewRoles Beschriftung doppelt' => [array_merge($base, ['overviewRoles' => ['Aktiv', 'aktiv' => ['Jugend']]]), 'mehrfach'],
            'overviewDifference kein Array'      => [array_merge($base, ['overviewRoles' => ['Aktiv', 'Mitglied'], 'overviewDifference' => 'Aktiv']), '„overviewDifference“'],
            'overviewDifference nur eine Zeile'  => [array_merge($base, ['overviewRoles' => ['Aktiv', 'Mitglied'], 'overviewDifference' => ['Aktiv']]), 'zwei Beschriftungen'],
            'overviewDifference unbekannte Zeile' => [array_merge($base, ['overviewRoles' => ['Aktiv', 'Mitglied'], 'overviewDifference' => ['Aktiv', 'Summe']]), 'nennt „Summe“'],
            'overviewDifference Zeile doppelt'   => [array_merge($base, ['overviewRoles' => ['Aktiv', 'Mitglied'], 'overviewDifference' => ['Aktiv', 'aktiv']]), 'zwei verschiedene Zeilen'],
            'entryFromTypes kein Array'          => [array_merge($base, ['entryFromTypes' => 1]), '„entryFromTypes“'],
            'entryFromTypes unbekanntes Kürzel'  => [array_merge($base, ['entryFromTypes' => ['X']]), 'unbekannte Kürzel „X“'],
            'entryFromTypes Kürzel kein Text'    => [array_merge($base, ['entryFromTypes' => [1]]), 'Kürzel'],
            'entryDateField kein Text'           => [array_merge($base, ['entryDateField' => ['BEITRITTSDATUM']]), '„entryDateField“'],
        ];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidConfigs')]
    public function testRejectsInvalidConfiguration(array $config, string $expectedMessagePart): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessagePart);

        new MembershipTypeConfig(array_replace(['commonRoles' => []], $config));
    }

    /** @return array<string, mixed> Konfiguration mit Optionen und Eintrittsrollen */
    private static function optionConfig(): array
    {
        return [
            'types' => [
                'A' => ['name' => 'Aktiv',  'color' => 'blue',  'roles' => ['Aktiv']],
                'F' => ['name' => 'Förder', 'color' => 'red',   'roles' => ['Förder']],
                'J' => ['name' => 'Jugend', 'color' => 'green', 'roles' => ['Jugend']],
            ],
            'commonRoles'      => ['Mitglied'],
            'optionalFeeRoles' => [
                'A' => ['Bootsbeitrag'],
                'F' => ['Förderbeitrag 12€', 'Förderbeitrag 50€', 'Erstbesatz unbezahlt'],
                'J' => ['2.Angel', 'Erstbesatz unbezahlt'],
            ],
            'oneTimeFeeRoles' => ['A' => [['Erstbesatz', 'Erstbesatz 1JJ']]],
            'entryFeeRoles'   => ['Bearbeitungsgebühr'],
            'probationRoles'  => ['Probezeit'],
            'options'         => [
                'boot'         => ['role' => 'bootsbeitrag', 'types' => ['A']],
                'zweite_angel' => ['role' => '2.Angel', 'types' => 'J'],
                'foerder_12'   => ['role' => 'Förderbeitrag 12€', 'types' => ['F'], 'group' => 'foerder'],
                'foerder_50'   => ['role' => 'Förderbeitrag 50€', 'types' => ['F'], 'group' => 'foerder'],
            ],
            'entryRoles' => [
                'A' => ['Bearbeitungsgebühr', 'erstbesatz', 'Probezeit'],
                'J' => ['Bearbeitungsgebühr', 'Erstbesatz unbezahlt'],
            ],
        ];
    }

    public function testReadsOptionsAndEntryRoles(): void
    {
        $config = new MembershipTypeConfig(self::optionConfig());

        self::assertSame(['boot', 'zweite_angel', 'foerder_12', 'foerder_50'], array_keys($config->getOptions()));
        self::assertSame('Bootsbeitrag', $config->getOptions()['boot']['role']);
        self::assertSame(['J'], $config->getOptions()['zweite_angel']['types']);
        self::assertSame(['foerder_12', 'foerder_50'], $config->getOptionKeysForType('F'));
        self::assertSame([], $config->getOptionKeysForType('X'));
        self::assertSame(['Bootsbeitrag', '2.Angel', 'Förderbeitrag 12€', 'Förderbeitrag 50€'], $config->getOptionRoleNames());
        self::assertSame(['Bearbeitungsgebühr', 'Erstbesatz', 'Probezeit'], $config->getEntryRoles('A'));
        self::assertSame([], $config->getEntryRoles('F'));
    }

    public function testResolvesOptionRolesAndBack(): void
    {
        $config = new MembershipTypeConfig(self::optionConfig());

        self::assertSame(['Förderbeitrag 50€'], $config->getOptionRoles('F', [' FOERDER_50 ', 'foerder_50']));
        self::assertSame([], $config->getOptionRoles('A', []));
        self::assertSame(['zweite_angel'], $config->getOptionKeysForRoles('J', ['2.angel', 'Erstbesatz unbezahlt']));
        self::assertSame([], $config->getOptionKeysForRoles('A', ['2.Angel']));
    }

    /** @return array<string, array{0:string, 1:string[], 2:string}> */
    public static function invalidOptionChoices(): array
    {
        return [
            'unbekannt'        => ['A', ['segeln'], 'Unbekannte Option „segeln“'],
            'falsche Art'      => ['A', ['zweite_angel'], 'nicht vorgesehen'],
            'gleiche Gruppe'   => ['F', ['foerder_12', 'foerder_50'], 'schließen sich aus'],
        ];
    }

    /** @param string[] $keys */
    #[DataProvider('invalidOptionChoices')]
    public function testRejectsInvalidOptionChoice(string $type, array $keys, string $expectedMessagePart): void
    {
        $config = new MembershipTypeConfig(self::optionConfig());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessagePart);

        $config->getOptionRoles($type, $keys);
    }

    /** @return array<string, array{0:array<string, mixed>, 1:string}> */
    public static function invalidOptionConfigs(): array
    {
        $base = self::optionConfig();

        return [
            'options kein Array'      => [array_merge($base, ['options' => 'boot']), '„options“'],
            'Schlüssel ungültig'      => [array_merge($base, ['options' => ['Boot' => ['role' => 'Bootsbeitrag', 'types' => ['A']]]]), 'Schlüssel nur aus'],
            'Option kein Array'       => [array_merge($base, ['options' => ['boot' => 'Bootsbeitrag']]), 'muss ein Array sein'],
            'Option ohne Rolle'       => [array_merge($base, ['options' => ['boot' => ['types' => ['A']]]]), 'keine Rolle'],
            'Option ohne Art'         => [array_merge($base, ['options' => ['boot' => ['role' => 'Bootsbeitrag', 'types' => []]]]), 'keine Mitgliedsart'],
            'Option unbekannte Art'   => [array_merge($base, ['options' => ['boot' => ['role' => 'Bootsbeitrag', 'types' => ['X']]]]), 'unbekannte Kürzel „X“'],
            'Option keine Zusatzrolle' => [array_merge($base, ['options' => ['boot' => ['role' => 'Bootsbeitrag', 'types' => ['J']]]]), 'keine optionale Beitragsrolle von „J“'],
            'Rolle in zwei Optionen'  => [array_merge($base, ['options' => [
                'boot'  => ['role' => 'Bootsbeitrag', 'types' => ['A']],
                'boot2' => ['role' => 'Bootsbeitrag', 'types' => ['A']],
            ]]), 'mehreren Optionen'],
            'Gruppe kein Text'        => [array_merge($base, ['options' => ['boot' => ['role' => 'Bootsbeitrag', 'types' => ['A'], 'group' => 1]]]), '„group“'],
            'entryRoles kein Array'   => [array_merge($base, ['entryRoles' => 'A']), '„entryRoles“'],
            'entryRoles unbekannte Art' => [array_merge($base, ['entryRoles' => ['X' => ['Probezeit']]]), 'unbekannte Kürzel „X“'],
            'entryRoles fremde Rolle' => [array_merge($base, ['entryRoles' => ['J' => ['Erstbesatz']]]), '„Erstbesatz“ ist weder'],
        ];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidOptionConfigs')]
    public function testRejectsInvalidOptionConfiguration(array $config, string $expectedMessagePart): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessagePart);

        new MembershipTypeConfig($config);
    }

    public function testExampleConfigurationIsValid(): void
    {
        $config = MembershipTypeConfig::fromFile(dirname(__DIR__) . '/mitgliedsarten.php');

        self::assertSame(['Bootsbeitrag'], $config->getOptionRoles('A', ['boot']));
        self::assertSame(['Bearbeitungsgebühr', 'Erstbesatz', 'Probezeit'], $config->getEntryRoles('A'));
    }

    public function testFromFileRequiresExistingFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fehlt');

        MembershipTypeConfig::fromFile(__DIR__ . '/gibt_es_nicht.php');
    }
}
