<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class StaffWizardAndSettingsUxTest extends DatabaseWebTestCase
{
    public function testStaffCreateWizardRendersAllFourStepsAndPersistsNewEmployee(): void
    {
        $facility = $this->createFacility('Kita Wizard Test', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-wizard@example.test',
            displayName: 'Leitung Wizard',
            plainPassword: 'WizardPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        // Guided wizard container, mode switcher & 4 steps
        self::assertCount(1, $crawler->filter('[data-staff-wizard]'));
        self::assertCount(1, $crawler->filter('[data-wizard-mode="guided"]'));
        self::assertCount(1, $crawler->filter('[data-wizard-mode="expert"]'));
        self::assertSelectorTextContains('[data-wizard-mode="guided"]', 'Gefuehrter Modus');
        self::assertSelectorTextContains('[data-wizard-mode="expert"]', 'Alle Felder');
        self::assertCount(4, $crawler->filter('[data-wizard-step]'));
        self::assertCount(4, $crawler->filter('[data-wizard-step-btn]'));
        self::assertCount(1, $crawler->filter('[data-wizard-summary]'));

        // 3-option daily working-time distribution & detached contract-phase question + model radios
        self::assertCount(3, $crawler->filter('input[type="radio"][name="default_distribution_mode"]'));
        self::assertGreaterThanOrEqual(2, $crawler->filter('input[data-wizard-q="contract-phases"]')->count());
        self::assertGreaterThanOrEqual(2, $crawler->filter('input[data-wizard-q="non-facility"]')->count());
        self::assertGreaterThanOrEqual(3, $crawler->filter('input[data-wizard-q="flextime"]')->count());
        self::assertGreaterThanOrEqual(2, $crawler->filter('input[data-wizard-q="remote-work"]')->count());
        self::assertGreaterThanOrEqual(2, $crawler->filter('input[data-wizard-q="kita-roles"]')->count());
        self::assertGreaterThanOrEqual(2, $crawler->filter('input[data-wizard-q="start-balances"]')->count());

        // Harmonized UX markers & unique info-tip IDs
        self::assertSelectorTextContains('body', 'Auswirkung:');
        self::assertGreaterThanOrEqual(1, $crawler->filter('details.settings-advanced')->count());
        self::assertUniqueInfoTips($crawler, 5);

        // Submit the form cleanly via the single server-rendered form
        $form = $crawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Mara Onboarding',
            'short_name' => 'Mara O.',
            'weekly_work_days' => '4',
            'weekly_hours' => '32.0',
            'annual_leave_days' => '24.0',
            'carryover_leave_days' => '2.0',
            'overtime_carryover_minutes' => '90',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $member = $snapshot->staffMembers[0];
        self::assertSame('Mara Onboarding', $member->displayName);
        self::assertSame('Mara O.', $member->shortName);
        self::assertSame(4, $member->weeklyWorkDays);
        self::assertSame(32.0, $member->weeklyHours);
        self::assertSame(24.0, $member->annualLeaveDays);
        self::assertSame(2.0, $member->carryoverLeaveDays);
        self::assertSame(90, $member->overtimeCarryoverMinutes);
    }

    public function testStaffEditUsesFourTabsAndPersistsUpdates(): void
    {
        $facility = $this->createFacility('Kita Edit Tabs', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-edit-tabs@example.test',
            displayName: 'Leitung Edit Tabs',
            plainPassword: 'EditTabsPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Timo Bestand',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));

        $this->client->loginUser($leitung);
        $editUrl = sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staff->id->toString());
        $crawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();

        // Tabbed edit container (4 tabs)
        self::assertCount(1, $crawler->filter('[data-staff-tabs]'));
        self::assertCount(1, $crawler->filter('[data-section-tabs="staff-edit"]'));
        self::assertCount(4, $crawler->filter('[data-staff-tabs] button[role="tab"]'));
        self::assertSelectorTextContains('[data-staff-tabs]', 'Stammdaten & Arbeitsschutz');
        self::assertSelectorTextContains('[data-staff-tabs]', 'Vertrag & Arbeitsmodell');
        self::assertSelectorTextContains('[data-staff-tabs]', 'Qualifikationen & Funktionen');
        self::assertSelectorTextContains('[data-staff-tabs]', 'Urlaub & Salden');
        self::assertGreaterThanOrEqual(2, $crawler->filter('details.settings-advanced')->count());
        self::assertUniqueInfoTips($crawler, 5);

        $form = $crawler->selectButton('Aenderungen speichern')->form([
            'display_name' => 'Timo Aktualisiert',
            'weekly_work_days' => '4',
            'weekly_hours' => '31.5',
            'annual_leave_days' => '24.0',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $updated = $snapshot->staffMembers[0];
        self::assertSame('Timo Aktualisiert', $updated->displayName);
        self::assertSame(4, $updated->weeklyWorkDays);
        self::assertSame(31.5, $updated->weeklyHours);
        self::assertSame(24.0, $updated->annualLeaveDays);
    }

    public function testHarmonizedSettingsPagesRenderPlainGermanEffectsAndUniqueInfoTips(): void
    {
        $facility = $this->createFacility('Kita Harmonized UX', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-harmonized@example.test',
            displayName: 'Leitung Harmonized',
            plainPassword: 'HarmonizedPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // 1. /account/security
        $securityCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Auswirkung:');
        self::assertGreaterThanOrEqual(1, $securityCrawler->filter('details.settings-advanced')->count());
        self::assertUniqueInfoTips($securityCrawler, 8);

        // 2. /facilities/{id}/automation
        $automationCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Auswirkung:');
        self::assertGreaterThanOrEqual(3, $automationCrawler->filter('details.settings-advanced')->count());
        self::assertUniqueInfoTips($automationCrawler, 10);

        // 3. /facilities/{id}/settings
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Auswirkung:');
        self::assertGreaterThanOrEqual(2, $settingsCrawler->filter('details.settings-advanced')->count());
        self::assertUniqueInfoTips($settingsCrawler, 15);
    }

    private static function assertUniqueInfoTips(Crawler $crawler, int $minCount): void
    {
        $panels = $crawler->filter('[data-info-tip-panel]');
        $count = $panels->count();
        self::assertGreaterThanOrEqual($minCount, $count, 'Expected harmonized (i) info-tip panels on the page.');

        $ids = [];
        foreach ($panels as $node) {
            self::assertInstanceOf(\DOMElement::class, $node);
            $id = $node->getAttribute('id');
            self::assertNotSame('', $id, 'Every info-tip panel must have a non-empty id.');
            self::assertArrayNotHasKey($id, $ids, sprintf('Duplicate info-tip id "%s" detected on page.', $id));
            $ids[$id] = true;
        }
    }
}
