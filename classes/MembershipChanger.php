<?php
namespace AdmHistory;

use Admidio\Roles\Entity\Membership;
use Admidio\Roles\Entity\Role;
use Admidio\Users\Entity\User;
use RuntimeException;
use Throwable;

/**
 * Führt einen Wechsel der Mitgliedsart über die Admidio-Entities aus.
 *
 * Der Wechsel gilt ab dem 1. Januar des gewählten Jahres und umfasst die Rollen der Mitgliedsart,
 * die gemeinsamen Rollen und die Beitragsrollen (Pflicht-Beitragsrollen werden begonnen, nicht
 * mehr passende Beitragsrollen beendet). Welche Mitgliedschaften dafür
 * angelegt, gekürzt oder gelöscht werden, berechnet MembershipChangePlanner; diese Klasse prüft
 * die Rechte des angemeldeten Benutzers an allen betroffenen Rollen und schreibt die Änderungen
 * in einer Transaktion über die Membership-Entity, damit Änderungsprotokoll und Benachrichtigungen
 * von Admidio erhalten bleiben.
 *
 * Gilt der Wechsel als Vereinsbeitritt („entryFromTypes“ in mitgliedsarten.php, z. B. aus der
 * Jugend), beginnen die gemeinsamen Rollen neu am Stichtag und das Beitrittsdatum im Profilfeld
 * „entryDateField“ wird über die User-Entity auf den Stichtag gesetzt.
 */
final class MembershipChanger
{
    public function __construct(
        private readonly AdmidioContext $context,
        private readonly MembershipTypeConfig $config,
        private readonly HistoryLoader $loader,
        private readonly YearHistory $history,
        private readonly MembershipChangePlanner $planner = new MembershipChangePlanner(),
    ) {
    }

    /**
     * Setzt die Mitgliedsart einer Person ab dem 1. Januar des Jahres. Erlaubt sind nur die in
     * mitgliedsarten.php („transitions“) vorgesehenen Wechsel, ausgehend von der Mitgliedsart am
     * 31.12. des Jahres (das ist der in der Auswahl angezeigte Wert).
     *
     * @param array<string, mixed> $user    Person aus HistoryLoader::loadUser()
     * @param int                  $year    Jahr, ab dessen 1. Januar der Wechsel gilt
     * @param MembershipType|null  $newType neue Mitgliedsart oder null für „kein Mitglied“
     * @return int Anzahl der ausgeführten Datenbankoperationen einschließlich des Beitrittsdatums (0 = nichts zu ändern)
     * @throws RuntimeException bei nicht vorgesehenem Wechsel, fehlenden Rechten oder Fehlern beim Speichern
     */
    public function change(array $user, int $year, ?MembershipType $newType): int
    {
        $effectiveDate = sprintf('%04d-01-01', $year);

        $currentKey = $this->history->yearState($user['periods'], $year)['value'];
        $newKey = $newType === null ? '' : $newType->key;
        if (!$this->config->isTransitionAllowed($currentKey, $newKey)) {
            $currentType = $this->config->getType($currentKey);
            throw new RuntimeException(
                'Der Wechsel von „' . ($currentType?->label() ?? 'kein Mitglied') . '“ auf „' . ($newType?->label() ?? 'kein Mitglied')
                . '“ ist nicht vorgesehen (siehe „transitions“ in mitgliedsarten.php).'
            );
        }

        if ($newType === null) {
            // Austritt: alle konfigurierten Rollen enden, auch gemeinsame und Beitragsrollen
            $stopRoleIds = $this->loader->getAllRoleIds();
            $targetRoleIds = [];
        } else {
            // Rollen der neuen Mitgliedsart, gemeinsame Rollen und Pflicht-Beitragsrollen beginnen;
            // optionale Beitragsrollen der neuen Mitgliedsart, einmalige Beitragsrollen (aller
            // Mitgliedsarten), Eintrittsgebühren und Probezeit bleiben, wie sie sind (sie haben ein
            // festes Ende); alle übrigen Mitgliedsart- und Beitragsrollen enden
            $targetRoleIds = $this->loader->getRoleIds(array_merge($newType->roleNames, $this->config->getCommonRoles(), $newType->mandatoryFeeRoles));
            // einmalige Beitragsrollen werden nicht ins Wechseljahr übernommen, sie enden am Vortag
            $keepRoleIds = array_merge(
                $targetRoleIds,
                array_diff(
                    $this->loader->getRoleIds(array_merge(
                        $newType->optionalFeeRoles,
                        $this->config->getOneTimeFeeRoleNames(),
                        $this->config->getEntryFeeRoles()
                    )),
                    $this->loader->getOneTimeFeeRoleIds()
                ),
                // die Probezeit läuft über das Wechseljahr hinaus bis zu ihrem Ende weiter
                $this->loader->getRoleIds($this->config->getProbationRoles())
            );
            $stopRoleIds = array_values(array_diff(
                array_merge($this->loader->getTypeRoleIds(), $this->loader->getFeeRoleIds()),
                $keepRoleIds
            ));
        }

        // Vereinsbeitritt (z. B. aus der Jugend): gemeinsame Rollen beginnen neu, Beitrittsdatum wird gesetzt
        $isClubEntry = $this->config->isClubEntry($currentKey, $newKey);
        $restartRoleIds = $isClubEntry ? $this->loader->getCommonRoleIds() : [];
        $entryDate = $isClubEntry && $this->config->getEntryDateField() !== '' ? $effectiveDate : null;

        $existing = $this->withoutUntouchedOneTimeFees($user['memberships'], $targetRoleIds, $effectiveDate);
        $operations = $this->planner->plan($existing, $stopRoleIds, $targetRoleIds, $effectiveDate, null, $restartRoleIds);

        return $this->apply($user, $operations, $entryDate);
    }

    /**
     * Fügt einer Person ab dem 1. Januar des Jahres einen Zusatzbeitrag (optionale Beitragsrolle)
     * hinzu. Erlaubt sind nur optionale Beitragsrollen der Mitgliedsart, die die Person am 31.12.
     * des Jahres hat, deren einmalige Beitragsrollen („oneTimeFeeRoles“), wenn aus ihrer Gruppe
     * seit dem letzten Vereinseintritt noch keine gesetzt war, sowie die Eintrittsgebühren
     * („entryFeeRoles“) und Probezeit-Rollen („probationRoles“), wenn das Jahr ihr Eintrittsjahr ist.
     * Einmalige Beitragsrollen und Rollen mit Beitragszeitraum „einmalig“ enden am 31. Dezember
     * desselben Jahres, Probezeit-Rollen am 31. Dezember des Folgejahres, alle anderen laufen offen
     * weiter.
     *
     * @param array<string, mixed> $user     Person aus HistoryLoader::loadUser()
     * @param int                  $year     Jahr, ab dessen 1. Januar der Beitrag gilt
     * @param string               $roleName konfigurierter Name der optionalen Beitragsrolle
     * @return int Anzahl der ausgeführten Datenbankoperationen (0 = bereits vorhanden)
     * @throws RuntimeException bei unpassender Rolle, fehlenden Rechten oder Fehlern beim Speichern
     */
    public function addFee(array $user, int $year, string $roleName): int
    {
        $effectiveDate = sprintf('%04d-01-01', $year);

        $currentKey = $this->history->yearState($user['periods'], $year)['value'];
        $currentType = $this->config->getType($currentKey);
        if ($currentType === null) {
            throw new RuntimeException('Ohne Mitgliedsart im Jahr ' . $year . ' kann kein Zusatzbeitrag hinzugefügt werden.');
        }
        $maxEnd = null;
        $configuredName = $this->matchRoleName($roleName, $currentType->optionalFeeRoles);
        if ($configuredName === null) {
            $configuredName = $this->matchRoleName($roleName, array_merge(...$currentType->oneTimeFeeGroups));
            if ($configuredName !== null) {
                $blocked = $this->history->blockedOneTimeFees($user['periods'], $user['commonPeriods'], $user['feePeriods'], $year);
                if (in_array($configuredName, $blocked, true)) {
                    throw new RuntimeException('„' . $configuredName . '“ ist je Mitgliedschaft nur einmal möglich; aus „'
                        . implode('“, „', $this->config->getOneTimeFeeGroup($configuredName)) . '“ war schon eine Rolle gesetzt.');
                }
                $maxEnd = sprintf('%04d-12-31', $year);
            }
        }
        if ($configuredName === null) {
            $configuredName = $this->matchRoleName($roleName, $this->config->getEntryFeeRoles());
            if ($configuredName === null) {
                $configuredName = $this->matchRoleName($roleName, $this->config->getProbationRoles());
                $maxEnd = $configuredName === null ? null : sprintf('%04d-12-31', $year + 1);
            }
            if ($configuredName !== null && !$this->history->isEntryYear($user['periods'], $user['commonPeriods'], $year)) {
                throw new RuntimeException('„' . $configuredName . '“ ist nur im Eintrittsjahr möglich; ' . $year . ' ist nicht das Eintrittsjahr.');
            }
        }
        if ($configuredName === null) {
            throw new RuntimeException('„' . $roleName . '“ ist kein Zusatzbeitrag der Mitgliedsart „' . $currentType->label() . '“.');
        }

        $role = $this->feeRole($configuredName);
        if ($maxEnd === null && $role->isOneTimeFee()) {
            $maxEnd = sprintf('%04d-12-31', $year);
        }

        $operations = $this->planner->plan($user['memberships'], [], [$role->id], $effectiveDate, $maxEnd);

        return $this->apply($user, $operations);
    }

    /**
     * Entfernt einen Zusatzbeitrag (optionale Beitragsrolle) einer Person ab dem 1. Januar des
     * Jahres: eine vorher begonnene Mitgliedschaft endet am 31. Dezember des Vorjahres, eine erst
     * an oder nach dem Stichtag beginnende wird gelöscht.
     *
     * @param array<string, mixed> $user     Person aus HistoryLoader::loadUser()
     * @param int                  $year     Jahr, ab dessen 1. Januar der Beitrag entfällt
     * @param string               $roleName konfigurierter Name der optionalen Beitragsrolle
     * @return int Anzahl der ausgeführten Datenbankoperationen (0 = nichts zu entfernen)
     * @throws RuntimeException bei unbekannter Rolle, fehlenden Rechten oder Fehlern beim Speichern
     */
    public function removeFee(array $user, int $year, string $roleName): int
    {
        $effectiveDate = sprintf('%04d-01-01', $year);

        $configuredName = $this->matchRoleName($roleName, $this->config->getOptionalFeeRoleNames());
        if ($configuredName === null) {
            throw new RuntimeException('„' . $roleName . '“ ist kein konfigurierter Zusatzbeitrag.');
        }

        $role = $this->feeRole($configuredName);
        $operations = $this->planner->plan($user['memberships'], [$role->id], [], $effectiveDate);

        return $this->apply($user, $operations);
    }

    /**
     * Sucht einen Rollennamen aus dem Formular in einer Liste konfigurierter Namen. Der Wert kann
     * von Admidio HTML-kodiert worden sein (z. B. „>“), daher wird dekodiert und ohne Beachtung
     * der Groß-/Kleinschreibung verglichen.
     *
     * @param string[] $candidates
     * @return string|null der konfigurierte Name oder null
     */
    private function matchRoleName(string $roleName, array $candidates): ?string
    {
        $wanted = mb_strtolower(trim(html_entity_decode($roleName, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach ($candidates as $candidate) {
            if (mb_strtolower($candidate) === $wanted) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @throws RuntimeException wenn die Rolle nicht aufgelöst werden kann
     */
    private function feeRole(string $roleName): RoleRef
    {
        $role = $this->loader->getRoles()[$roleName] ?? null;
        if ($role === null) {
            throw new RuntimeException('Rolle „' . $roleName . '“ ist nicht konfiguriert.');
        }

        return $role;
    }

    /**
     * Prüft die Rechte an allen betroffenen Rollen und führt die Operationen in einer Transaktion aus;
     * dazu wird bei Bedarf das Beitrittsdatum im Profil gesetzt.
     *
     * @param array<string, mixed>             $user
     * @param array<int, array<string, mixed>> $operations
     * @param string|null                      $entryDate Beitrittsdatum (Y-m-d) für das Profilfeld „entryDateField“, null = nicht setzen
     * @return int Anzahl der ausgeführten Operationen (das Beitrittsdatum zählt als eine)
     * @throws RuntimeException
     */
    private function apply(array $user, array $operations, ?string $entryDate = null): int
    {
        if ($operations === [] && $entryDate === null) {
            return 0;
        }

        $this->assertAssignRights($this->affectedRoleIds($operations, $user['memberships']));
        $userEntity = $entryDate === null ? null : $this->entryDateUser((int) $user['usr_id']);

        $db = $this->context->db;
        $db->startTransaction();
        try {
            foreach ($operations as $operation) {
                $this->execute($operation, (int) $user['usr_id']);
            }
            if ($userEntity !== null) {
                // Y-m-d wird von der ProfileFields-Klasse neben dem Anzeigeformat von Admidio akzeptiert
                $userEntity->setValue($this->config->getEntryDateField(), $entryDate);
                $userEntity->save();
            }
            $db->endTransaction();
        } catch (Throwable $ex) {
            $db->rollback();
            throw new RuntimeException('Die Änderung konnte nicht gespeichert werden: ' . $ex->getMessage(), 0, $ex);
        }

        return count($operations) + ($userEntity === null ? 0 : 1);
    }

    /**
     * Lädt die Person als User-Entity für das Beitrittsdatum und prüft vorher, ob das konfigurierte
     * Profilfeld existiert, ein Datumsfeld ist und der angemeldete Benutzer das Profil bearbeiten darf.
     *
     * @throws RuntimeException
     */
    private function entryDateUser(int $usrId): User
    {
        $field = $this->config->getEntryDateField();
        $profileFields = $this->context->profileFields;
        if ((int) $profileFields->getProperty($field, 'usf_id') === 0) {
            throw new RuntimeException('Das Profilfeld „' . $field . '“ für das Beitrittsdatum existiert nicht (siehe „entryDateField“ in mitgliedsarten.php).');
        }
        if ($profileFields->getProperty($field, 'usf_type') !== 'DATE') {
            throw new RuntimeException('Das Profilfeld „' . $field . '“ für das Beitrittsdatum ist kein Datumsfeld.');
        }

        $userEntity = new User($this->context->db, $profileFields, $usrId);
        if (!$this->context->currentUser->hasRightEditProfile($userEntity)) {
            throw new RuntimeException('Keine Berechtigung, das Beitrittsdatum im Profil dieser Person zu ändern.');
        }

        return $userEntity;
    }

    /**
     * Lässt Mitgliedschaften in einmaligen Beitragsrollen, die erst an oder nach dem Stichtag
     * beginnen, unangetastet (der Beitrag gilt nur in seinem Jahr und wird weder beendet noch
     * gelöscht). Ausgenommen sind Rollen, die ab dem Stichtag gelten sollen, damit der Planer keine
     * doppelte Mitgliedschaft anlegt.
     *
     * @param array<int, array{mem_id:int, rol_id:int, begin:string, end:string}> $memberships
     * @param int[] $targetRoleIds
     * @return array<int, array{mem_id:int, rol_id:int, begin:string, end:string}>
     */
    private function withoutUntouchedOneTimeFees(array $memberships, array $targetRoleIds, string $effectiveDate): array
    {
        $oneTimeRoleIds = array_diff($this->loader->getOneTimeFeeRoleIds(), $targetRoleIds);
        if ($oneTimeRoleIds === []) {
            return $memberships;
        }

        return array_values(array_filter(
            $memberships,
            static fn(array $membership): bool =>
                !in_array($membership['rol_id'], $oneTimeRoleIds, true) || $membership['begin'] < $effectiveDate
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $operations
     * @param array<int, array{mem_id:int, rol_id:int, begin:string, end:string}> $memberships
     * @return int[] Rollen-IDs, an denen Mitgliedschaften geändert werden
     */
    private function affectedRoleIds(array $operations, array $memberships): array
    {
        $roleByMemId = [];
        foreach ($memberships as $membership) {
            $roleByMemId[$membership['mem_id']] = $membership['rol_id'];
        }

        $roleIds = [];
        foreach ($operations as $operation) {
            if ($operation['action'] === 'insert') {
                $roleIds[] = (int) $operation['rol_id'];
            } elseif (isset($roleByMemId[$operation['mem_id']])) {
                $roleIds[] = $roleByMemId[$operation['mem_id']];
            }
        }

        return array_values(array_unique($roleIds));
    }

    /**
     * Prüft über Admidio, ob der angemeldete Benutzer Mitglieder dieser Rollen zuordnen darf.
     * @param int[] $roleIds
     * @throws RuntimeException wenn das Recht an mindestens einer Rolle fehlt
     */
    private function assertAssignRights(array $roleIds): void
    {
        $denied = [];
        foreach ($roleIds as $roleId) {
            $role = new Role($this->context->db, $roleId);
            if (!$role->allowedToAssignMembers($this->context->currentUser)) {
                $denied[] = (string) $role->getValue('rol_name');
            }
        }
        if ($denied !== []) {
            throw new RuntimeException('Keine Berechtigung, Mitglieder der Rolle(n) „' . implode('“, „', $denied) . '“ zu ändern.');
        }
    }

    /**
     * Führt eine einzelne Operation des Planers über die Membership-Entity aus.
     * @param array<string, mixed> $operation
     */
    private function execute(array $operation, int $usrId): void
    {
        $db = $this->context->db;

        switch ($operation['action']) {
            case 'insert':
                $membership = new Membership($db);
                $membership->setValue('mem_rol_id', (int) $operation['rol_id']);
                $membership->setValue('mem_usr_id', $usrId);
                $membership->setValue('mem_begin', $operation['begin']);
                $membership->setValue('mem_end', $operation['end']);
                $membership->setValue('mem_leader', false);
                $membership->save();
                break;

            case 'update':
                $membership = new Membership($db, (int) $operation['mem_id']);
                $this->assertOwnMembership($membership, $usrId);
                $membership->setValue('mem_begin', $operation['begin']);
                $membership->setValue('mem_end', $operation['end']);
                $membership->save();
                break;

            case 'delete':
                $membership = new Membership($db, (int) $operation['mem_id']);
                $this->assertOwnMembership($membership, $usrId);
                $membership->delete();
                break;

            default:
                throw new RuntimeException('Unbekannte Operation „' . (string) $operation['action'] . '“.');
        }
    }

    /** Sicherheitsnetz: die geladene Mitgliedschaft muss zur bearbeiteten Person gehören. */
    private function assertOwnMembership(Membership $membership, int $usrId): void
    {
        if ((int) $membership->getValue('mem_usr_id') !== $usrId) {
            throw new RuntimeException('Mitgliedschaft gehört nicht zur ausgewählten Person.');
        }
    }
}
