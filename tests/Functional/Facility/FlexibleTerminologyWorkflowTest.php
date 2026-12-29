<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\TerminologyCatalogInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageTerminology\ManageTerminologyCatalogHandler;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Twig\Environment;

final class FlexibleTerminologyWorkflowTest extends DatabaseWebTestCase
{
    public function testSuperAdminCatalogCrudAndStrictRoleIsolation(): void
    {
        $superAdmin = $this->createUser(
            email: 'superadmin-term@example.test',
            displayName: 'Superadmin Term',
            plainPassword: 'SuperTermPassword123!',
            role: UserRole::SuperAdmin,
        );
        $admin = $this->createUser(
            email: 'admin-term@example.test',
            displayName: 'Admin Term',
            plainPassword: 'AdminTermPassword123!',
            role: UserRole::Admin,
        );
        $carrier = $this->createCarrier('Traeger Term RBAC');
        $facility = $this->createFacility('Kita Term RBAC', FacilityType::Kita, 2026, $carrier->getId());
        $carrierUser = $this->createUser(
            email: 'carrier-term@example.test',
            displayName: 'Carrier Term',
            plainPassword: 'CarrierTermPassword123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $leitung = $this->createUser(
            email: 'leitung-term@example.test',
            displayName: 'Leitung Term',
            plainPassword: 'LeitungTermPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'employee-term@example.test',
            displayName: 'Mitarbeiter Term',
            plainPassword: 'EmployeeTermPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1. Non-SuperAdmins get 403 on /admin/terminology and see NO sidebar link to it
        foreach ([$admin, $carrierUser, $leitung, $employee] as $nonSuperAdmin) {
            $this->loginUserWithMfa($nonSuperAdmin);

            $this->client->request('GET', '/admin/terminology');
            self::assertResponseStatusCodeSame(403, sprintf('Role %s must get 403 on /admin/terminology.', $nonSuperAdmin->highestRole()->value));

            $navUrl = $nonSuperAdmin->highestRole() === UserRole::Admin || $nonSuperAdmin->highestRole() === UserRole::Carrier
                ? '/facilities'
                : sprintf('/facilities/%s/dashboard', $facility->getIdString());
            $this->client->request('GET', $navUrl);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('/admin/terminology', (string) $this->client->getResponse()->getContent());
        }

        // 2. SuperAdmin sees sidebar link, loads catalog, creates custom preset & terms
        $this->loginUserWithMfa($superAdmin);
        $crawler = $this->client->request('GET', '/admin/terminology');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Begriffs-Katalog', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Kita / Soziales', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Heizwerk', (string) $this->client->getResponse()->getContent());

        // Create custom preset "Energie & Waerme"
        $presetForm = $crawler->selectButton('Vorlage anlegen')->form([
            'label' => 'Energie & Waerme',
            'org_singular' => 'Energiebetrieb',
            'org_plural' => 'Energiebetriebe',
            'region_singular' => 'Versorgungsbezirk',
            'region_plural' => 'Versorgungsbezirke',
            'unit_singular' => 'Heizwerk',
            'unit_plural' => 'Heizwerke',
            'sort_order' => '45',
        ]);
        $this->client->submit($presetForm);
        self::assertResponseRedirects('/admin/terminology');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Energie &amp; Waerme', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Energiebetrieb / Energiebetriebe', (string) $this->client->getResponse()->getContent());

        // Add custom term for Level 3: Kraftwerk / Kraftwerke
        $termForm = $crawler->selectButton('Begriff hinzufuegen')->form([
            'level' => '3',
            'singular' => 'Kraftwerk',
            'plural' => 'Kraftwerke',
            'sort_order' => '95',
        ]);
        $this->client->submit($termForm);
        self::assertResponseRedirects('/admin/terminology');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kraftwerk', (string) $this->client->getResponse()->getContent());

        // Verify protected system default preset and protected default term CANNOT be deleted
        /** @var TerminologyCatalogInterface $catalog */
        $catalog = static::getContainer()->get(TerminologyCatalogInterface::class);
        $defaultPreset = $catalog->findPresetByCode('kita_soziales');
        self::assertNotNull($defaultPreset);
        self::assertTrue($defaultPreset->isSystemDefault);

        /** @var ManageTerminologyCatalogHandler $catalogHandler */
        $catalogHandler = static::getContainer()->get(ManageTerminologyCatalogHandler::class);
        try {
            $catalogHandler->deletePreset($defaultPreset->id, $superAdmin);
            self::fail('Expected DomainException when deleting protected system default preset.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('geschuetzt', $exception->getMessage());
        }

        $termsByLevel = $catalog->listTermsByLevel();
        $protectedTerm = $termsByLevel[1][0];
        self::assertTrue($protectedTerm->isProtected);
        try {
            $catalogHandler->deleteTerm($protectedTerm->id, $superAdmin);
            self::fail('Expected DomainException when deleting protected default term.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('geschuetzte', $exception->getMessage());
        }

        $customPreset = $catalog->findPresetByCode('energie_waerme');
        self::assertNotNull($customPreset);

        // Delete custom preset via its shared row-dialog trigger -> succeeds
        $deleteTrigger = $crawler->filter(sprintf(
            'button[data-row-dialog-target="delete-preset-dialog"][data-row-action="/admin/terminology/presets/%s/delete"]',
            $customPreset->id,
        ));
        self::assertCount(1, $deleteTrigger);
        $deleteAction = (string) $deleteTrigger->attr('data-row-action');
        $deleteCsrf = (string) $deleteTrigger->attr('data-row-csrf');
        self::assertNotSame('', $deleteCsrf);
        $this->client->request('POST', $deleteAction, ['_token' => $deleteCsrf]);
        self::assertResponseRedirects('/admin/terminology');
        $this->client->followRedirect();
        self::assertNull($catalog->findPresetByCode('energie_waerme'));
    }

    public function testPerOrganizationCreateRetroactiveRenameAndPdfRollout(): void
    {
        $admin = $this->createUser(
            email: 'admin-rollout@example.test',
            displayName: 'Admin Rollout',
            plainPassword: 'AdminRolloutPassword123!',
            role: UserRole::Admin,
        );
        $this->loginUserWithMfa($admin);

        // 1. Create carrier with custom 3-level terminology via /carriers
        $crawler = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Traeger anlegen')->form([
            'name' => 'Waermewerke Nord GmbH',
            'term_org_singular' => 'Unternehmen',
            'term_org_plural' => 'Unternehmen',
            'term_region_singular' => 'Bezirk',
            'term_region_plural' => 'Bezirke',
            'term_unit_singular' => 'Heizwerk',
            'term_unit_plural' => 'Heizwerke',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/carriers');
        $this->client->followRedirect();

        /** @var CarrierRepositoryInterface $carrierRepo */
        $carrierRepo = static::getContainer()->get(CarrierRepositoryInterface::class);
        $carriers = $carrierRepo->findAllOrdered();
        self::assertCount(1, $carriers);
        $carrier = $carriers[0];
        self::assertSame('Unternehmen / Bezirk / Heizwerk', $carrier->getTerminology()->summaryLabel());

        // Create a facility under this carrier + area + staff + week schedule notice
        $facility = $this->createFacility('Heizwerk Nord', FacilityType::Kita, 2026, $carrier->getId());
        $standaloneFacility = $this->createFacility('Kita Eigenstaendig', FacilityType::Kita, 2026, null);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Kesselhaus'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Max Techniker',
            shortName: 'MT',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $week2 = (new WeekScheduleRecord(
            weekNumber: 2,
            facilityDayNotices: [1 => 'Wartungstag'],
            employeeRows: [
                new EmployeeWeekRecord($staff->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 0, 15, 30)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-04 10:00:00', new \DateTimeZone('UTC')));
        $workspaceRepo->save($snapshot->withWeeks([$week2]));

        $leitung = $this->createUser(
            email: 'leitung-heizwerk@example.test',
            displayName: 'Leitung Heizwerk',
            plainPassword: 'LeitungHeizwerkPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        // 2. Verify /facilities renders Unternehmen + Heizwerk for custom carrier, while standalone keeps Eigenstaendig + Einrichtung oeffnen
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        $facilitiesHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Unternehmen: Waermewerke Nord GmbH', $facilitiesHtml);
        self::assertStringContainsString('Heizwerk oeffnen', $facilitiesHtml);
        self::assertStringContainsString('Einrichtung oeffnen', $facilitiesHtml);

        // 3. Verify facility settings, sidebar, and weekly schedule show Heizwerk
        $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $settingsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Leitung &amp; Heizwerk', $settingsHtml);
        self::assertStringContainsString('Heizwerk-Konten', $settingsHtml);
        self::assertStringContainsString('Aktiv: Heizwerk', $settingsHtml);
        self::assertStringContainsString('Heizwerk-Einstellungen', $settingsHtml);
        self::assertStringContainsString('Name (Heizwerk)', $settingsHtml);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/2', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $scheduleHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Heizwerk-Info', $scheduleHtml);

        // 4. Verify Dompdf PDF template HTML & actual PDF download reflect Unternehmen & Heizwerk
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $normalView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $leitung,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            requestedDetailLevel: 3,
        ));
        $pdfHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $normalView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('Heizwerk: Heizwerk Nord', $pdfHtml);
        self::assertStringContainsString('Unternehmen: Waermewerke Nord GmbH', $pdfHtml);
        self::assertStringContainsString('Heizwerk-Hinweise:', $pdfHtml);

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=normal', $facility->getIdString()),
        );
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 5. Retroactively rename terminology from Unternehmen/Heizwerk -> Firma/Filiale via dedicated terminology page
        $editCrawler = $this->client->request('GET', sprintf('/carriers/%s/terminology', $carrier->getIdString()));
        self::assertResponseIsSuccessful();
        $editFormNode = $editCrawler->filter(sprintf('form[action="/carriers/%s/terminology"]', $carrier->getIdString()));
        self::assertCount(1, $editFormNode);
        $editForm = $editFormNode->form();
        $editForm['term_org_singular'] = 'Firma';
        $editForm['term_org_plural'] = 'Firmen';
        $editForm['term_region_singular'] = 'Region';
        $editForm['term_region_plural'] = 'Regionen';
        $editForm['term_unit_singular'] = 'Filiale';
        $editForm['term_unit_plural'] = 'Filialen';
        $this->client->submit($editForm);
        self::assertResponseRedirects(sprintf('/carriers/%s/terminology', $carrier->getIdString()));

        // 6. Verify ALL existing URLs keep working immediately and reflect Firma / Filiale
        $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $renamedSettingsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Leitung &amp; Filiale', $renamedSettingsHtml);
        self::assertStringContainsString('Filiale-Konten', $renamedSettingsHtml);
        self::assertStringContainsString('Filiale-Einstellungen', $renamedSettingsHtml);
        self::assertStringNotContainsString('Heizwerk-Konten', $renamedSettingsHtml);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/2', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Filiale-Info', (string) $this->client->getResponse()->getContent());

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=normal', $facility->getIdString()),
        );
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        $renamedPdfHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $normalView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('Filiale: Heizwerk Nord', $renamedPdfHtml);
        self::assertStringContainsString('Firma: Waermewerke Nord GmbH', $renamedPdfHtml);
        self::assertStringContainsString('Filiale-Hinweise:', $renamedPdfHtml);

        // 7. Standalone facility without carrier still keeps exact default terminology
        $this->client->request('GET', sprintf('/facilities/%s/settings', $standaloneFacility->getIdString()));
        self::assertResponseIsSuccessful();
        $standaloneHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Leitung &amp; Einrichtung', $standaloneHtml);
        self::assertStringContainsString('Einrichtungs-Konten', $standaloneHtml);
        self::assertStringContainsString('Name der Einrichtung', $standaloneHtml);
    }

    public function testCarrierSelfServiceUpdateAndStrictCrossCarrierIsolation(): void
    {
        $carrierA = $this->createCarrier('Mandant Alpha');
        $carrierB = $this->createCarrier('Mandant Beta');
        $this->createFacility('Standort Alpha 1', FacilityType::Kita, 2026, $carrierA->getId());
        $this->createFacility('Standort Beta 1', FacilityType::Kita, 2026, $carrierB->getId());

        $carrierUserA = $this->createUser(
            email: 'carrier-a-term@example.test',
            displayName: 'Carrier Alpha',
            plainPassword: 'CarrierAlphaPassword123!',
            role: UserRole::Carrier,
            carrierId: $carrierA->getId(),
            delegatedPermissions: [Permission::FacilityManageSettings],
        );
        $this->loginUserWithMfa($carrierUserA);

        // Own terminology page -> 200 OK
        $ownUrl = sprintf('/carriers/%s/terminology', $carrierA->getIdString());
        $crawler = $this->client->request('GET', $ownUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('3-Ebenen-Terminologie anpassen', (string) $this->client->getResponse()->getContent());

        // Update OWN carrier terms -> 302 -> reflected immediately in sidebar & page
        $form = $crawler->selectButton('Bezeichnungen speichern')->form([
            'term_org_singular' => 'Verbund',
            'term_org_plural' => 'Verbuende',
            'term_region_singular' => 'Niederlassung',
            'term_region_plural' => 'Niederlassungen',
            'term_unit_singular' => 'Standort',
            'term_unit_plural' => 'Standorte',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects($ownUrl);

        $updatedCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $updatedHtml = (string) $this->client->getResponse()->getContent();
        self::assertSame('Verbund', trim($updatedCrawler->filter('nav.app-sidebar-nav [data-nav-group="carrier"] .app-nav-group-label')->text()));
        self::assertStringContainsString('Meine Standorte', $updatedHtml);
        self::assertStringContainsString('Verbund-E-Mail', $updatedHtml);
        self::assertStringContainsString('Verbund / Niederlassung / Standort', $updatedHtml);

        // Foreign carrier GET -> 403
        $foreignUrl = sprintf('/carriers/%s/terminology', $carrierB->getIdString());
        $this->client->request('GET', $foreignUrl);
        self::assertResponseStatusCodeSame(403);

        // Foreign carrier POST -> 403
        $this->client->request('POST', $foreignUrl, [
            '_token' => 'forged',
            'term_org_singular' => 'Hack',
        ]);
        self::assertResponseStatusCodeSame(403);
    }
}
