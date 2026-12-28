<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\SharedKernel\Domain\FacilityId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\Response;

final class RegionalLeadAndHierarchyWorkflowTest extends DatabaseWebTestCase
{
    public function testFacilityScopingIsolationAndCarrierGlobalDenial(): void
    {
        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');

        $facA = $this->createFacility('Kita Nord A', FacilityType::Kita, 2026, $carrier1->getId());
        $facB = $this->createFacility('Hort Nord B', FacilityType::Hort, 2026, $carrier1->getId());
        $facC = $this->createFacility('Kita Nord C (Unassigned)', FacilityType::Kita, 2026, $carrier1->getId());
        $facD = $this->createFacility('Kita Sued D (Foreign)', FacilityType::Kita, 2026, $carrier2->getId());

        $regionalLead = $this->createUser(
            email: 'regional-nord@example.test',
            displayName: 'Regionalleitung Nord',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier1->getId(),
            regionalFacilityIds: [$facA->getId(), $facB->getId()],
        );

        $this->client->loginUser($regionalLead);

        // /facilities shows ONLY assigned facilities A & B (never C or D)
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        $indexHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kita Nord A', $indexHtml);
        self::assertStringContainsString('Hort Nord B', $indexHtml);
        self::assertStringNotContainsString('Kita Nord C (Unassigned)', $indexHtml);
        self::assertStringNotContainsString('Kita Sued D (Foreign)', $indexHtml);
        // Zero carrier-global buttons on /facilities
        self::assertStringNotContainsString('/carriers/'.$carrier1->getIdString(), $indexHtml);

        // Assigned facilities A & B: full operational & management access (200 OK)
        foreach ([$facA, $facB] as $assigned) {
            $id = $assigned->getIdString();
            $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
            self::assertResponseIsSuccessful();

            // Sidebar switcher shows ONLY A & B
            $dashHtml = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('Kita Nord A', $dashHtml);
            self::assertStringContainsString('Hort Nord B', $dashHtml);
            self::assertStringNotContainsString('Kita Nord C (Unassigned)', $dashHtml);
            self::assertStringNotContainsString('Kita Sued D (Foreign)', $dashHtml);

            $this->client->request('GET', sprintf('/facilities/%s/settings', $id));
            self::assertResponseIsSuccessful();
            $this->client->request('GET', sprintf('/facilities/%s/staff', $id));
            self::assertResponseIsSuccessful();
            $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $id));
            self::assertResponseIsSuccessful();
            $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $id));
            self::assertResponseIsSuccessful();
        }

        // Unassigned facility C (same carrier!) and facility D (foreign carrier) -> strict 403
        foreach ([$facC, $facD] as $forbidden) {
            $id = $forbidden->getIdString();
            $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $this->client->request('GET', sprintf('/facilities/%s/settings', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $this->client->request('GET', sprintf('/facilities/%s/staff', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $this->client->request('GET', sprintf('/accounts?facility=%s', $id));
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        // Carrier-global endpoints -> strict 403
        $c1 = $carrier1->getIdString();
        $this->client->request('GET', '/carriers');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', sprintf('/carriers/%s/terminology', $c1));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', sprintf('/carriers/%s/mail-settings', $c1));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', sprintf('/carriers/%s/export-password', $c1));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', sprintf('/carriers/%s/schedule-codes', $c1));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCompleteAccountCreationHierarchyAndOnboarding(): void
    {
        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');

        $facA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrier1->getId());
        $facB = $this->createFacility('Kita Beta', FacilityType::Kita, 2026, $carrier1->getId());
        $facC = $this->createFacility('Kita Gamma (Unassigned)', FacilityType::Kita, 2026, $carrier1->getId());
        $facForeign = $this->createFacility('Kita Fremd', FacilityType::Kita, 2026, $carrier2->getId());

        $carrierUser = $this->createUser(
            email: 'carrier1@example.test',
            displayName: 'Traeger Eins Admin',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
        );
        $userInC = $this->createUser(
            email: 'ma-gamma@example.test',
            displayName: 'Mitarbeiter Gamma',
            plainPassword: 'StaffPass123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facC->getId(),
        );

        // 1. ROLE_CARRIER creates ROLE_REGIONAL_LEAD (A & B), ROLE_LEITUNG, ROLE_PLANER, ROLE_MITARBEITER
        $this->client->loginUser($carrierUser);
        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $csrfCreate = (string) $crawler->filter('form[action="/accounts/create"] input[name="_token"]')->first()->attr('value');

        // Carrier submits RegionalLead with tampered foreign carrier_id -> hard-locked to own carrier1, succeeds for A & B
        $this->client->request('POST', '/accounts/create', [
            '_token' => $csrfCreate,
            'email' => 'rl-ab@example.test',
            'display_name' => 'Regionalleitung AB',
            'password' => 'RegionalPass123!',
            'role' => UserRole::RegionalLead->value,
            'carrier_id' => $carrier2->getIdString(), // tampered! must be ignored and locked to carrier1
            'regional_facility_ids' => [$facA->getIdString(), $facB->getIdString()],
        ]);
        self::assertResponseRedirects('/accounts');

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $createdRl = $userRepo->findByEmail('rl-ab@example.test');
        self::assertNotNull($createdRl);
        self::assertSame(UserRole::RegionalLead, $createdRl->highestRole());
        self::assertSame($carrier1->getIdString(), $createdRl->getCarrierIdString());

        /** @var RegionalLeadScopeLookupInterface $scopeLookup */
        $scopeLookup = static::getContainer()->get(RegionalLeadScopeLookupInterface::class);
        $assignedIds = array_map(static fn (FacilityId $id): string => $id->toString(), $scopeLookup->findAssignedFacilityIds($createdRl->getId()));
        self::assertEqualsCanonicalizing([$facA->getIdString(), $facB->getIdString()], $assignedIds);

        // Carrier sees its own RegionalLead on /accounts
        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $accountsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Regionalleitung AB', $accountsHtml);
        self::assertStringContainsString('Kita Alpha', $accountsHtml);
        self::assertStringContainsString('Kita Beta', $accountsHtml);

        // Cross-carrier facility assignment by Carrier -> rejected with 403
        $csrfCreate = (string) $crawler->filter('form[action="/accounts/create"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/accounts/create', [
            '_token' => $csrfCreate,
            'email' => 'rl-cross@example.test',
            'display_name' => 'Regional Cross',
            'password' => 'RegionalPass123!',
            'role' => UserRole::RegionalLead->value,
            'regional_facility_ids' => [$facA->getIdString(), $facForeign->getIdString()],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($userRepo->findByEmail('rl-cross@example.test'));

        // Empty regional facility assignment -> rejected with flash error, user not created
        $this->client->request('POST', '/accounts/create', [
            '_token' => $csrfCreate,
            'email' => 'rl-empty@example.test',
            'display_name' => 'Regional Empty',
            'password' => 'RegionalPass123!',
            'role' => UserRole::RegionalLead->value,
            'regional_facility_ids' => [],
        ]);
        self::assertResponseRedirects('/accounts');
        self::assertNull($userRepo->findByEmail('rl-empty@example.test'));

        // 2. ROLE_REGIONAL_LEAD creates ROLE_LEITUNG, ROLE_PLANER, ROLE_MITARBEITER in Facility A + /staff/new onboarding
        $this->entityManager->clear();
        $reloadedRl = $userRepo->findByEmail('rl-ab@example.test');
        self::assertNotNull($reloadedRl);
        $this->client->loginUser($reloadedRl);

        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $rlAccountsHtml = (string) $this->client->getResponse()->getContent();
        // Cannot see ROLE_CARRIER or Facility C users
        self::assertStringNotContainsString('carrier1@example.test', $rlAccountsHtml);
        self::assertStringNotContainsString('ma-gamma@example.test', $rlAccountsHtml);

        $roleValues = $crawler->filter('#user-role option')->each(
            static fn ($node): string => (string) $node->attr('value'),
        );
        self::assertSame(
            [UserRole::Leitung->value, UserRole::Planer->value, UserRole::Mitarbeiter->value],
            $roleValues,
        );

        $rlCsrf = (string) $crawler->filter('form[action="/accounts/create"] input[name="_token"]')->first()->attr('value');

        foreach (
            [
                ['email' => 'leitung-a@example.test', 'name' => 'Leitung A', 'role' => UserRole::Leitung->value],
                ['email' => 'planer-a@example.test', 'name' => 'Planer A', 'role' => UserRole::Planer->value],
                ['email' => 'ma-a@example.test', 'name' => 'Mitarbeiter A', 'role' => UserRole::Mitarbeiter->value],
            ] as $spec
        ) {
            $this->client->request('POST', '/accounts/create', [
                '_token' => $rlCsrf,
                'email' => $spec['email'],
                'display_name' => $spec['name'],
                'password' => 'AccountPass123!',
                'role' => $spec['role'],
                'facility_id' => $facA->getIdString(),
            ]);
            self::assertResponseRedirects(sprintf('/accounts?facility=%s', $facA->getIdString()));
            $created = $userRepo->findByEmail($spec['email']);
            self::assertNotNull($created);
            self::assertSame($spec['role'], $created->highestRole()->value);
        }

        // RegionalLead uses /facilities/{A}/staff/new combined onboarding to create linked Mitarbeiter
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $staffCrawler->filter('[data-wizard-account-panel]'));
        $staffForm = $staffCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Clara Onboarding',
            'short_name' => 'Clara O.',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'create_account' => '1',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => 'Clara Onboarding',
            'account_email_mode' => 'real',
            'account_email' => 'clara.onboarding@example.test',
            'account_password' => 'OnboardingPass123!',
        ]);
        $this->client->submit($staffForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facA->getIdString()));
        $onboardedUser = $userRepo->findByEmail('clara.onboarding@example.test');
        self::assertNotNull($onboardedUser);
        self::assertNotNull($onboardedUser->getLinkedStaffId());

        // RegionalLead gets 403 attempting to create ROLE_REGIONAL_LEAD, ROLE_CARRIER, ROLE_ADMIN, or user in unassigned Facility C
        foreach ([UserRole::RegionalLead->value, UserRole::Carrier->value, UserRole::Admin->value] as $forbiddenRole) {
            $this->client->request('POST', '/accounts/create', [
                '_token' => $rlCsrf,
                'email' => 'esc-'.$forbiddenRole.'@example.test',
                'display_name' => 'Escalation',
                'password' => 'EscalationPass123!',
                'role' => $forbiddenRole,
                'carrier_id' => $carrier1->getIdString(),
                'regional_facility_ids' => [$facA->getIdString()],
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        $this->client->request('POST', '/accounts/create', [
            '_token' => $rlCsrf,
            'email' => 'unassigned-c@example.test',
            'display_name' => 'Unassigned C',
            'password' => 'UnassignedPass123!',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facC->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // RegionalLead gets 403 attempting to edit Carrier user or Facility C user
        $this->client->request('GET', sprintf('/accounts/%s/edit', $carrierUser->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('GET', sprintf('/accounts/%s/edit', $userInC->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. ROLE_LEITUNG remains strictly limited to Planer/Mitarbeiter in own facility
        $leitungA = $userRepo->findByEmail('leitung-a@example.test');
        self::assertNotNull($leitungA);
        $this->client->loginUser($leitungA);
        $lCrawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $lRoles = $lCrawler->filter('#user-role option')->each(
            static fn ($node): string => (string) $node->attr('value'),
        );
        self::assertSame([UserRole::Planer->value, UserRole::Mitarbeiter->value], $lRoles);
        $lCsrf = (string) $lCrawler->filter('form[action="/accounts/create"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/accounts/create', [
            '_token' => $lCsrf,
            'email' => 'leitung-esc@example.test',
            'display_name' => 'Escalated RL',
            'password' => 'EscalationPass123!',
            'role' => UserRole::RegionalLead->value,
            'carrier_id' => $carrier1->getIdString(),
            'regional_facility_ids' => [$facA->getIdString()],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testDelegatableFacilityMailSettingsForRegionalLead(): void
    {
        $carrier = $this->createCarrier('Traeger Mail');
        $facA = $this->createFacility('Kita Mail A', FacilityType::Kita, 2026, $carrier->getId());
        $facC = $this->createFacility('Kita Mail C (Unassigned)', FacilityType::Kita, 2026, $carrier->getId());

        $carrierUser = $this->createUser(
            email: 'carrier-mail@example.test',
            displayName: 'Traeger Mail',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $regionalLead = $this->createUser(
            email: 'rl-mail@example.test',
            displayName: 'Regionalleitung Mail',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facA->getId()],
        );

        // 1. Default OFF: 403 on /facilities/{A}/mail-settings and NO mail-settings link in sidebar
        $this->client->loginUser($regionalLead);
        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(
            sprintf('/facilities/%s/mail-settings', $facA->getIdString()),
            (string) $this->client->getResponse()->getContent(),
        );
        $this->client->request('GET', sprintf('/facilities/%s/mail-settings', $facA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Carrier delegates Permission::FacilityManageMailSettings via /accounts/{id}/edit
        $this->client->loginUser($carrierUser);
        $crawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $regionalLead->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $regionalLead->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Regionalleitung Mail (Delegiert)',
            'role' => UserRole::RegionalLead->value,
            'regional_facility_ids' => [$facA->getIdString()],
            'delegated_permissions' => [Permission::FacilityManageMailSettings->value],
        ]);
        self::assertResponseRedirects('/accounts');

        // 3. Reload RegionalLead -> now sees sidebar link and gets 200 OK on Facility A, STILL 403 on Facility C!
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedRl = $userRepo->findById($regionalLead->getId());
        self::assertNotNull($reloadedRl);
        $this->client->loginUser($reloadedRl);

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            sprintf('/facilities/%s/mail-settings', $facA->getIdString()),
            (string) $this->client->getResponse()->getContent(),
        );

        $this->client->request('GET', sprintf('/facilities/%s/mail-settings', $facA->getIdString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/mail-settings', $facC->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testLockedCarrierOnFacilityCreateAndRegionalLeadAutoAssignment(): void
    {
        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');
        $existingFac = $this->createFacility('Kita Alt', FacilityType::Kita, 2026, $carrier1->getId());

        $carrierNoCreate = $this->createUser(
            email: 'carrier-nocreate@example.test',
            displayName: 'Traeger Ohne Anlage',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
        );
        $carrierWithCreate = $this->createUser(
            email: 'carrier-create@example.test',
            displayName: 'Traeger Mit Anlage',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
            delegatedPermissions: [Permission::FacilityCreate],
        );
        $regionalLead = $this->createUser(
            email: 'rl-create@example.test',
            displayName: 'Regionalleitung Anlage',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier1->getId(),
            regionalFacilityIds: [$existingFac->getId()],
        );
        $admin = $this->createUser(
            email: 'admin-create@example.test',
            displayName: 'System Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );

        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        /** @var RegionalLeadScopeLookupInterface $scopeLookup */
        $scopeLookup = static::getContainer()->get(RegionalLeadScopeLookupInterface::class);

        // 1. Default Carrier without FacilityCreate -> 403
        $this->client->loginUser($carrierNoCreate);
        $this->client->request('GET', '/facilities/new');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Carrier WITH FacilityCreate: sees own carrier locked (no <select name="carrier_id">), cannot forge foreign or empty carrier_id
        $this->client->loginUser($carrierWithCreate);
        $crawler = $this->client->request('GET', '/facilities/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('select[name="carrier_id"]'));
        self::assertSelectorTextContains('body', 'Traeger Eins');
        self::assertSelectorTextContains('body', 'Fest zugeordnet');

        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        // Forging foreign carrier_id -> 403
        $this->client->request('POST', '/facilities/new', [
            '_token' => $token,
            'name' => 'Forged Foreign Kita',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'carrier_id' => $carrier2->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Forging empty carrier_id -> still locked to own carrier1 (never standalone!)
        $this->client->request('POST', '/facilities/new', [
            '_token' => $token,
            'name' => 'Carrier Locked Kita',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'carrier_id' => '',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful(); // redirects cleanly to dashboard when FacilityManageSettings is not delegated!

        $createdByCarrier = null;
        foreach ($facilityRepo->findAllOrdered() as $fac) {
            if ($fac->getName() === 'Carrier Locked Kita') {
                $createdByCarrier = $fac;
                break;
            }
        }
        self::assertNotNull($createdByCarrier);
        self::assertSame($carrier1->getIdString(), $createdByCarrier->getCarrierIdString());

        // 3. ROLE_REGIONAL_LEAD: sees locked carrier, forging foreign -> 403, valid submit auto-assigns new facility & immediately accessible!
        $this->client->loginUser($regionalLead);
        $rlCrawler = $this->client->request('GET', '/facilities/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $rlCrawler->filter('select[name="carrier_id"]'));
        self::assertSelectorTextContains('body', 'Traeger Eins');

        $rlToken = (string) $rlCrawler->filter('input[name="_token"]')->first()->attr('value');

        // Forging foreign carrier_id -> 403
        $this->client->request('POST', '/facilities/new', [
            '_token' => $rlToken,
            'name' => 'RL Forged Foreign',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'carrier_id' => $carrier2->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Normal submit (with empty carrier_id attempt too) -> locked to carrier1 AND auto-assigned to RegionalLead!
        $this->client->request('POST', '/facilities/new', [
            '_token' => $rlToken,
            'name' => 'Kita Regional Neu',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'carrier_id' => '',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful(); // 200 OK on /facilities/{newId}/settings immediately!
        self::assertSelectorTextContains('h1', 'Kita Regional Neu');

        $createdByRl = null;
        foreach ($facilityRepo->findAllOrdered() as $fac) {
            if ($fac->getName() === 'Kita Regional Neu') {
                $createdByRl = $fac;
                break;
            }
        }
        self::assertNotNull($createdByRl);
        self::assertSame($carrier1->getIdString(), $createdByRl->getCarrierIdString());
        self::assertTrue($scopeLookup->isFacilityAssigned($regionalLead->getId(), $createdByRl->getId()));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditEntries = $auditRepo->findLatest(20, 'facility.created');
        $foundFacilityAudit = false;
        foreach ($auditEntries as $entry) {
            if ($entry->getAction() === 'facility.created' && $entry->getTargetId() === $createdByRl->getIdString()) {
                $foundFacilityAudit = true;
                self::assertTrue((bool) ($entry->getMetadata()['auto_assigned_regional_lead'] ?? false));
                break;
            }
        }
        self::assertTrue($foundFacilityAudit, 'Expected facility.created audit entry with auto_assigned_regional_lead=true.');

        // 4. ROLE_ADMIN still has free carrier select (including standalone)
        $this->loginUserWithMfa($admin);
        $adminCrawler = $this->client->request('GET', '/facilities/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $adminCrawler->filter('select[name="carrier_id"]'));
        $adminForm = $adminCrawler->selectButton('Einrichtung anlegen')->form([
            'name' => 'Kita Admin Frei',
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'carrier_id' => '',
        ]);
        $this->client->submit($adminForm);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $createdByAdmin = null;
        foreach ($facilityRepo->findAllOrdered() as $fac) {
            if ($fac->getName() === 'Kita Admin Frei') {
                $createdByAdmin = $fac;
                break;
            }
        }
        self::assertNotNull($createdByAdmin);
        self::assertNull($createdByAdmin->getCarrierIdString());
    }

    public function testRegionalLeadDeletionAndRetentionCleanupPivotRows(): void
    {
        $carrier = $this->createCarrier('Traeger Cleanup');
        $facA = $this->createFacility('Kita Cleanup A', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Kita Cleanup B', FacilityType::Kita, 2026, $carrier->getId());

        $rlRetention = $this->createUser(
            email: 'rl-retention@example.test',
            displayName: 'RL Retention',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facA->getId(), $facB->getId()],
        );

        /** @var RegionalLeadScopeLookupInterface $scopeLookup */
        $scopeLookup = static::getContainer()->get(RegionalLeadScopeLookupInterface::class);
        self::assertCount(2, $scopeLookup->findAssignedFacilityIds($rlRetention->getId()));

        // Schedule retention deletion in the past and run retention handler
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2036-06-01 12:00:00', new \DateTimeZone('UTC')));

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedRl = $userRepo->findById($rlRetention->getId());
        self::assertNotNull($managedRl);
        $managedRl->deactivateWithLifecycle(
            now: new \DateTimeImmutable('2026-01-01 12:00:00', new \DateTimeZone('UTC')),
            reason: 'Austritt',
            scheduledDeletionAt: new \DateTimeImmutable('2036-01-01', new \DateTimeZone('UTC')),
        );
        $userRepo->save($managedRl);

        /** @var ProcessAccountRetentionHandler $retentionHandler */
        $retentionHandler = static::getContainer()->get(ProcessAccountRetentionHandler::class);
        $result = $retentionHandler->handle(new ProcessAccountRetentionCommand(
            dryRun: false,
            source: 'test_retention',
        ));
        self::assertSame(1, $result->anonymizedCount);

        $this->entityManager->clear();
        self::assertSame([], $scopeLookup->findAssignedFacilityIds($rlRetention->getId()));
    }
}
