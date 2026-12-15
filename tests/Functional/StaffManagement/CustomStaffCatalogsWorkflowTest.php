<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;

final class CustomStaffCatalogsWorkflowTest extends DatabaseWebTestCase
{
    public function testCustomMultiQualificationsAndCustomKitaRolesEndToEndAndSafeCatalogDeletion(): void
    {
        $today = new \DateTimeImmutable('today');
        $planningYear = (int) $today->format('Y');
        $expiringDate = $today->modify('+20 days');
        $expiringIso = $expiringDate->format('Y-m-d');
        $expiringGerman = $expiringDate->format('d.m.Y');

        $facility = $this->createFacility('Kita Katalog Test', FacilityType::Kita, $planningYear, FacilityStorageMode::Database);
        $leitung = $this->createUser(
            email: 'leitung-catalog@example.test',
            displayName: 'Leitung Katalog',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->loginUserWithMfa($leitung);
        $id = $facility->getIdString();

        // 1. Leitung adds custom qualification "Betriebsrat" (defaultCountsAsQualifiedSpecialist = false)
        //    and custom Kita additional role "Hygienebeauftragter" in facility settings.
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $id));
        self::assertResponseIsSuccessful();

        $qualForm = $settingsCrawler->selectButton('Qualifikation hinzufuegen')->form([
            'name' => 'Betriebsrat',
        ]);
        $this->client->submit($qualForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $id));

        $settingsCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#custom-staff-catalogs', 'Betriebsrat');

        $roleForm = $settingsCrawler->selectButton('Zusatzfunktion hinzufuegen')->form([
            'name' => 'Hygienebeauftragter',
        ]);
        $this->client->submit($roleForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $id));

        $settingsCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#custom-staff-catalogs', 'Hygienebeauftragter');

        // 2. Create employee with 3 qualifications (Facherzieher / Integration, Facherzieher / Sprache, Betriebsrat)
        //    and 2 Kita roles (Ersthelfer + Hygienebeauftragter expiring in 20 days).
        $newStaffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $id));
        self::assertResponseIsSuccessful();
        $staffCsrf = (string) $newStaffCrawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $id), [
            '_token' => $staffCsrf,
            'display_name' => 'Alex Mehrfach',
            'short_name' => 'A.M.',
            'personnel_number' => 'P-900',
            'area_id' => '',
            'qualifications' => [
                [
                    'code' => EducationStatus::Facherzieher->value,
                    'specialization' => 'Integration',
                ],
                [
                    'code' => EducationStatus::Facherzieher->value,
                    'specialization' => 'Sprache',
                ],
                [
                    'code' => 'betriebsrat',
                    'specialization' => '',
                ],
            ],
            'counts_as_qualified_specialist_present' => '1',
            'counts_as_qualified_specialist' => '1',
            'is_active' => '1',
            'weekly_work_days' => '5',
            'weekly_hours' => '38.0',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'kita_roles' => [
                [
                    'code' => KitaAdditionalRole::Ersthelfer->value,
                    'valid_until' => ($planningYear + 2).'-01-01',
                ],
                [
                    'code' => 'hygienebeauftragter',
                    'valid_until' => $expiringIso,
                ],
            ],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $id));

        // 3. Verify persistence in DB
        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), $planningYear);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $staff = $snapshot->staffMembers[0];

        self::assertCount(3, $staff->qualifications);
        self::assertSame('Facherzieher (Integration)', $staff->qualifications[0]->formattedLabel());
        self::assertSame('Facherzieher (Sprache)', $staff->qualifications[1]->formattedLabel());
        self::assertSame('Betriebsrat', $staff->qualifications[2]->formattedLabel());
        self::assertTrue($staff->effectiveCountsAsQualifiedSpecialist());

        self::assertCount(2, $staff->kitaRoles);
        self::assertSame('ersthelfer', $staff->kitaRoles[0]->roleCode);
        self::assertSame('hygienebeauftragter', $staff->kitaRoles[1]->roleCode);
        self::assertSame('Hygienebeauftragter', $staff->kitaRoles[1]->roleLabel);
        self::assertSame($expiringIso, $staff->kitaRoles[1]->validUntil);

        // 4. Verify staff list renders all 3 qualifications and both Kita roles
        $this->client->request('GET', sprintf('/facilities/%s/staff', $id));
        self::assertResponseIsSuccessful();
        $staffListHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Facherzieher (Integration)', $staffListHtml);
        self::assertStringContainsString('Facherzieher (Sprache)', $staffListHtml);
        self::assertStringContainsString('Betriebsrat', $staffListHtml);
        self::assertStringContainsString('Ersthelfer', $staffListHtml);
        self::assertStringContainsString('Hygienebeauftragter', $staffListHtml);

        // 5. Verify Dashboard shows expiry warning for the custom Kita role "Hygienebeauftragter"
        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
        self::assertResponseIsSuccessful();
        $dashboardHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Hygienebeauftragter', $dashboardHtml);
        self::assertStringContainsString($expiringGerman, $dashboardHtml);

        // 6. Safely remove "Betriebsrat" from facility catalog and verify existing employee & schedule stay 200 OK with preserved label!
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $id));
        self::assertResponseIsSuccessful();
        $deleteQualForm = $settingsCrawler->filter('#delete-custom-qual-betriebsrat form')->form();
        $this->client->submit($deleteQualForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $id));

        $this->client->request('GET', sprintf('/facilities/%s/staff', $id));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Betriebsrat', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $id, $staff->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Betriebsrat', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/schedule/%d/23', $id, $planningYear));
        self::assertResponseIsSuccessful();
    }
}
