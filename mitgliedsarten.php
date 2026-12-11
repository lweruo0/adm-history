<?php
/**
 * Konfiguration der Mitgliedsarten für das Plugin „Mitglieder-Historie“.
 *
 * Jede Mitgliedsart hat ein Kürzel (Schlüssel des Arrays, wird in den Jahresspalten angezeigt),
 * einen Namen, eine Hintergrundfarbe und die Admidio-Rollen, die zu ihr gehören. Eine Person hat
 * die Mitgliedsart in einem Jahr, wenn sie in diesem Jahr in mindestens einer der Rollen war.
 *
 * Beim Wechsel über die Auswahl (aktuelles Jahr und Folgejahr) gilt ab dem 1. Januar des
 * gewählten Jahres:
 *   - alle Rollen der neuen Mitgliedsart werden begonnen (falls noch nicht aktiv),
 *   - alle Rollen der übrigen Mitgliedsarten werden am 31. Dezember des Vorjahres beendet,
 *   - die gemeinsamen Rollen (commonRoles) bleiben bzw. werden begonnen; bei „kein Mitglied“
 *     werden sie ebenfalls beendet,
 *   - die Pflicht-Beitragsrollen (mandatoryFeeRoles) der neuen Mitgliedsart werden begonnen,
 *     optionale Beitragsrollen (optionalFeeRoles) der neuen Mitgliedsart bleiben, alle übrigen
 *     Beitragsrollen werden beendet,
 *   - einmalige Beitragsrollen (oneTimeFeeRoles), Eintrittsgebühren (entryFeeRoles) und
 *     Probezeit (probationRoles) bleiben bestehen,
 *   - gilt der Wechsel als Vereinsbeitritt (entryFromTypes, z. B. aus der Jugend), beginnen die
 *     gemeinsamen Rollen neu am Stichtag und das Beitrittsdatum (Profilfeld entryDateField) wird
 *     auf den Stichtag gesetzt.
 *
 * Die Reihenfolge der Mitgliedsarten bestimmt die Reihenfolge in der Auswahl und in der Legende.
 * Eine Mitgliedsart kann mehrere Rollen umfassen, z. B. 'roles' => ['Aktiv', 'Bootsbeitrag'].
 * Jede Rolle darf nur zu einer Mitgliedsart gehören.
 */

return [
    'types' => [
        'A' => ['name' => 'Aktiv',  'color' => '#cfe2ff', 'roles' => ['Aktiv']],
        'E' => ['name' => 'Ehren',  'color' => '#fff3cd', 'roles' => ['Ehren']],
        'F' => ['name' => 'Förder', 'color' => '#e2d9f3', 'roles' => ['Förder']],
        'J' => ['name' => 'Jugend', 'color' => '#d1e7dd', 'roles' => ['Jugend']],
        'P' => ['name' => 'Passiv', 'color' => '#f8d7da', 'roles' => ['Passiv']],
    ],

    // Rollen, in denen jedes Mitglied unabhängig von der Mitgliedsart ist (übergeordnete Rolle).
    // Sie erhalten kein eigenes Kürzel; ein Jahr, in dem jemand nur in einer dieser Rollen war
    // (Mitgliedsart nicht ermittelbar), zeigt „?“. Beim Wechsel werden sie mitgeführt.
    'commonRoles' => ['Mitglied'],

    // Erlaubte Wechsel in der Auswahl: bisheriges Kürzel => erlaubte neue Kürzel.
    // '' steht für „kein Mitglied“ (als Schlüssel: Eintritt, als Ziel: Austritt), '*' für alle Ziele.
    // Beibehalten ist immer erlaubt. Wird der Schlüssel „transitions“ ganz weggelassen, ist jeder
    // Wechsel erlaubt; ein hier nicht genanntes bisheriges Kürzel erlaubt keinen Wechsel.
    'transitions' => [
        ''  => ['A', 'E', 'F', 'J', 'P'], // Eintritt
        'A' => ['P', '', 'F', 'E'],
        'E' => [''],
        'F' => ['A', 'P', ''],
        'J' => ['A', 'F', 'P', ''],
        'P' => ['A', 'F', '', 'E'],
    ],

    // Vereinsbeitritt: Wechselt jemand von einer dieser Mitgliedsarten zu einer anderen (nicht beim
    // Austritt), gilt das als Eintritt in den Verein. Die gemeinsamen Rollen (commonRoles) beginnen
    // dann neu am 1. Januar des gewählten Jahres, auch wenn die Person schon vorher darin war, und
    // das Beitrittsdatum wird auf diesen Tag gesetzt. '' steht für „kein Mitglied“ (Neueintritt).
    // Leer oder weggelassen: kein Wechsel gilt als Beitritt.
    'entryFromTypes' => ['J'],

    // Interner Name des Admidio-Profilfelds (Typ Datum) für das Beitrittsdatum; zu finden unter
    // Administration → Profilfelder, Feld „Interner Name“. Leer oder weggelassen: das Beitrittsdatum
    // wird nicht gesetzt.
    'entryDateField' => 'ACCESSION1',

    // Pflicht-Beitragsrollen je Mitgliedsart: beim Wechsel zu der Mitgliedsart werden sie ab dem
    // 1. Januar begonnen, beim Wechsel weg von ihr (oder beim Austritt) am 31. Dezember des
    // Vorjahres beendet. Mitgliedsarten ohne Pflicht-Beitragsrolle können weggelassen werden.
    'mandatoryFeeRoles' => [
        'A' => ['Aktivbeitrag'],
        'J' => ['Jugendbeitrag'],
        'P' => ['Passivbeitrag'],
        'E' => ['Ehrenbeitrag']
    ],

    // Optionale Beitragsrollen (Zusatzbeiträge) je Mitgliedsart: sie werden beim Wechsel nicht
    // begonnen, bleiben aber bestehen, solange sie zur neuen Mitgliedsart gehören; sonst enden sie
    // am 31. Dezember des Vorjahres. Für das aktuelle Jahr und das Folgejahr werden sie in der
    // Spalte „Zusatz“ angezeigt. Rollen mit Beitragszeitraum „einmalig“ (Rolleneinstellung in
    // Admidio) zählen nur im Jahr ihres Beginns und werden beim Wechsel nicht ins Folgejahr
    // übernommen. Eine Rolle darf bei mehreren Mitgliedsarten stehen.
    'optionalFeeRoles' => [
        'A' => ['Bootsbeitrag'],
        'F' => ['Förderbeitrag 100€', 'Förderbeitrag 50€', 'Förderbeitrag 25€', 'Förderbeitrag 20€', 'Förderbeitrag 12€', 'Erstbesatz unbezahlt'],
        'J' => ['2.Angel', 'Erstbesatz unbezahlt'],
        'P' => ['Erstbesatz unbezahlt'],
    ],

    // Einmalige Beitragsrollen je Mitgliedsart: je Mitgliedschaft seit dem letzten Vereinseintritt nur
    // einmal setzbar, gelten vom 1. Januar bis 31. Dezember des Jahres. Ein Eintrag ist eine Rolle oder
    // eine Liste von Rollen (exklusive Gruppe: aus ihr darf nur eine Rolle jemals gesetzt sein).
    // Beim Wechsel der Mitgliedsart bleiben sie bestehen. Mitgliedsarten ohne solche Rollen können fehlen.
    'oneTimeFeeRoles' => [
        'A' => [['Erstbesatz', 'Erstbesatz 1JJ', 'Erstbesatz 2JJ', 'Erstbesatz 3JJ', 'Erstbesatz 4JJ', 'Erstbesatz 5JJ']],
    ],

    // Eintrittsgebühren: Beitragsrollen, die beim Vereinseintritt fällig werden, unabhängig von der
    // Mitgliedsart. Der Schnellwechsel bietet sie bei jeder Mitgliedsart als Zusatzbeitrag an, aber
    // nur im Eintrittsjahr (Mitgliedsart am 31.12. des Jahres, am 31.12. des Vorjahres kein Mitglied).
    // Beim Wechsel der Mitgliedsart bleiben sie bestehen (einmalige wie bei „optionalFeeRoles“).
    // Sie dürfen nicht zugleich in „mandatoryFeeRoles“ oder „optionalFeeRoles“ stehen.
    'entryFeeRoles' => ['Bearbeitungsgebühr'],

    // Probezeit: wie Eintrittsgebühren nur im Eintrittsjahr angeboten, gilt aber bis 31. Dezember des
    // Folgejahres und läuft beim Wechsel der Mitgliedsart weiter.
    'probationRoles' => ['Probezeit'],

    // Optionen für andere Programme (z. B. den Mitgliedsantrag in WordPress über WpUserSync,
    // MembershipApi::changeWithOptions()): kurzer Schlüssel => optionale Beitragsrolle und die
    // Mitgliedsarten, für die sie wählbar ist. Die Rolle muss dort in „optionalFeeRoles“ stehen.
    // Optionen mit gleicher „group“ schließen sich aus (je Jahr nur eine). Schlüssel: Kleinbuchstaben,
    // Ziffern und „_“. Leer oder weggelassen: keine Optionen.
    'options' => [
        'boot'         => ['role' => 'Bootsbeitrag', 'types' => ['A']],
        'zweite_angel' => ['role' => '2.Angel', 'types' => ['J']],
        'foerder_12'   => ['role' => 'Förderbeitrag 12€', 'types' => ['F'], 'group' => 'foerder'],
        'foerder_20'   => ['role' => 'Förderbeitrag 20€', 'types' => ['F'], 'group' => 'foerder'],
        'foerder_25'   => ['role' => 'Förderbeitrag 25€', 'types' => ['F'], 'group' => 'foerder'],
        'foerder_50'   => ['role' => 'Förderbeitrag 50€', 'types' => ['F'], 'group' => 'foerder'],
        'foerder_100'  => ['role' => 'Förderbeitrag 100€', 'types' => ['F'], 'group' => 'foerder'],
    ],

    // Eintrittsrollen je Mitgliedsart: setzt MembershipApi::changeWithOptions() zusätzlich, wenn das
    // Jahr das Eintrittsjahr ist (am 31.12. des Vorjahres kein Mitglied; schließt die neue Mitgliedschaft
    // direkt an eine endende an, ist es kein Eintritt). Erlaubt sind Eintrittsgebühren, Probezeit sowie
    // einmalige und optionale Beitragsrollen der Mitgliedsart; ihr Ende ergibt sich wie beim Schnellwechsel.
    // Leer oder weggelassen: beim Eintritt werden keine Beitragsrollen gesetzt.
    'entryRoles' => [
        'A' => ['Bearbeitungsgebühr', 'Erstbesatz', 'Probezeit'],
        'J' => ['Bearbeitungsgebühr', 'Erstbesatz unbezahlt'],
        'P' => ['Bearbeitungsgebühr', 'Erstbesatz unbezahlt', 'Probezeit'],
        'F' => ['Erstbesatz unbezahlt'],
    ],

    // Kacheln auf der Admidio-Übersichtsseite (overview.php, Einbindung siehe README): je Zeile die
    // Anzahl der Personen, die am 1. Januar und am 31. Dezember des Vorjahres, des aktuellen Jahres
    // und des Folgejahres in der Rolle waren. Eintrag: Rollenname (Beschriftung = Rollenname) oder
    // Beschriftung => Rolle bzw. Liste von Rollen (Personen in mindestens einer der Rollen, jede
    // Person nur einmal gezählt). Leer oder weggelassen: die Kachel zeigt einen Hinweis.
    'overviewRoles' => [
        'Aktiv',
        'Aktivbeitrag',
        'Passiv',
        'Passivbeitrag',
        'Jugend',
        'Jugendbeitrag',
        'Ehren',
        'Ehrenbeitrag',
        'Förder',
        'Summe' => ['Aktiv', 'Passiv', 'Jugend', 'Ehren', 'Förder'],
        'Mitglied' => ['Mitglied', 'Jugend'],
        'Mitglied o. Jugend' => ['Mitglied'],
    ],

    // Button „Differenz“ unter der Tabelle jeder Kachel: zwei Beschriftungen aus „overviewRoles“.
    // Aufgelistet werden die Personen, die am 1. Januar oder am 31. Dezember nur in einer der beiden
    // Zeilen sind (z. B. in einer Mitgliedsart-Rolle, aber nicht in „Mitglied“, oder umgekehrt).
    // Leer oder weggelassen: kein Button.
    'overviewDifference' => ['Summe', 'Mitglied'],

    // Anzahl der Jahre vor dem aktuellen Jahr, die standardmäßig angezeigt werden (0 = alle).
    // In der Übersicht kann der Zeitraum jederzeit umgestellt werden.
    'historyYears' => 25,
];
