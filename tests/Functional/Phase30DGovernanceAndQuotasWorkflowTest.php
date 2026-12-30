<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\Response;

final class Phase30DGovernanceAndQuotasWorkflowTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'TestPassword30D!';

    public function testGovernanceDeduplicationReadOnlyAndForgedPostImmunity(): void
    {
        $carrier = $this->createCarrier('Traeger 30D');
        $facility = $this->createFacility('Kita 30D', FacilityType::Kita, 2027, $carrier->getId());

        $leitung = $this->createUser('leitung30d@example.test', 'Leitung 30D', self::PASSWORD, UserRole::Leitung, facilityId: $facility->getId());
        $rlAssigned = $this->createUser('rl30d@example.test', 'RL 30D', self::PASSWORD, UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facility->getId()]);
        $carrierUser = $this->createUser('carrier30d@example.test', 'Traeger 30D User', self::PASSWORD, UserRole::Carrier, carrierId: $carrier->getId());

        // Assigned RegionalLead enables lead approval via /facilities/{id}/settings#freigabekette
        $this->loginUserWithMfa($rlAssigned);
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Freigabekette', (string) $this->client->getResponse()->getContent());

        $rlSettings = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $rlSettings->filter('#facility-lead-approval-form'));
        $laToken = (string) $rlSettings->filter('#facility-lead-approval-form input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facility->getIdString()), [
            '_token' => $laToken,
            'redirect_to' => 'settings',
            'lead_approval_required' => '1',
            'approver_user_ids' => [$rlAssigned->getIdString(), $carrierUser->getIdString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facility->getIdString()));

        // No duplicate standalone Freigabekette nav item in sidebar
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('.sidebar-nav a[href$="/lead-approval-settings"]')->count());

        // ROLE_LEITUNG sees strictly read-only Freigabekette & cannot alter it even via forged POST fields on /settings
        $this->client->loginUser($leitung);
        $leadSettings = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $leadSettings->filter('#facility-lead-approval-form'));
        self::assertStringContainsString('Regionalbuero', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Kontingent-Regeln verwalten', (string) $this->client->getResponse()->getContent());

        $settingsToken = (string) $leadSettings->filter('#facility-settings-form input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/settings', $facility->getIdString()), [
            '_token' => $settingsToken,
            'name' => 'Kita 30D Aktualisiert',
            'planning_year' => '2027',
            'lead_approval_required' => '0',
            'approver_user_ids' => [],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloaded = $facilityRepo->findById($facility->getId());
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isLeadApprovalRequired(), 'Forged settings POST by ROLE_LEITUNG must preserve lead_approval_required.');

        // Dedicated POST route remains strictly 403 Forbidden for ROLE_LEITUNG
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facility->getIdString()), [
            '_token' => 'ignored',
            'lead_approval_required' => '0',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Non-delegated ROLE_CARRIER redirected to Freigabekette-only view on /settings#freigabekette
        $this->client->loginUser($carrierUser);
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $facility->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facility->getIdString()));
        $carrierView = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $carrierView->filter('#facility-settings-form'));
        self::assertCount(1, $carrierView->filter('#facility-lead-approval-form'));
    }

    public function testThreeTierQuotaCrudDiscoverabilityLinksAndCalendarDayJson(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $carrier = $this->createCarrier('Traeger Quotas 30D');
        $facility = $this->createFacility('Kita Quotas 30D', FacilityType::Kita, 2027, $carrier->getId());
        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaX = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Bereich X'));
        $areaY = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Bereich Y'));

        $staffX = new StaffMemberRecord(
            StaffId::fromString('01950000-0000-7000-8000-00000030d001'),
            'Anna Nord',
            'P-30D-1',
            $areaX->getId(),
            false,
            5,
            39.0,
            30.0,
            0.0,
            0,
            2.0,
            2.0,
            0,
            true,
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaX->getId(), $facility->getId(), 'Bereich X', 0),
                new FacilityAreaSummary($areaY->getId(), $facility->getId(), 'Bereich Y', 1),
            ],
            staffMembers: [$staffX],
            weeks: [],
        ));

        $leitung = $this->createUser('lead-q30d@example.test', 'Leitung Quotas', self::PASSWORD, UserRole::Leitung, facilityId: $facility->getId());
        $this->client->loginUser($leitung);

        // Annual calendar header contains prominent link to ?tab=quotas
        $calCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=calendar&year=2027', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Kontingent-Regeln verwalten', (string) $this->client->getResponse()->getContent());
        self::assertGreaterThanOrEqual(1, $calCrawler->filter(sprintf('a[href*="/facilities/%s/requests?tab=quotas"]', $facility->getIdString()))->count());

        // Open ?tab=quotas and verify 3-tier form controls & zero inline style attributes
        $quotasCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=quotas', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', (string) $this->client->getResponse()->getContent());
        self::assertSame(4, $quotasCrawler->filter('[data-quota-tier-radio]')->count());
        $token = (string) $quotasCrawler->filter('form[action$="/quotas/save"] input[name="_token"]')->attr('value');

        // 1) Tier 1 Global
        $this->client->request('POST', sprintf('/facilities/%s/requests/quotas/save', $facility->getIdString()), [
            '_token' => $token,
            'name' => 'Haus-Limit',
            'rule_scope' => QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY,
            'max_per_facility' => '4',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/requests?tab=quotas', $facility->getIdString()));

        // 2) Tier 2 General Per-Area
        $this->client->request('POST', sprintf('/facilities/%s/requests/quotas/save', $facility->getIdString()), [
            '_token' => $token,
            'name' => 'Bereichs-Standard',
            'rule_scope' => QuotaRuleDefinition::SCOPE_GENERAL_AREA,
            'max_per_area' => '2',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/requests?tab=quotas', $facility->getIdString()));

        // 3) Tier 3 Specific Area X October
        $this->client->request('POST', sprintf('/facilities/%s/requests/quotas/save', $facility->getIdString()), [
            '_token' => $token,
            'name' => 'Bereich X Oktober',
            'rule_scope' => QuotaRuleDefinition::SCOPE_AREA_SPECIFIC,
            'target_area_id' => $areaX->getIdString(),
            'start_date' => '2027-10-01',
            'end_date' => '2027-10-31',
            'max_per_area' => '1',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/requests?tab=quotas', $facility->getIdString()));

        $this->entityManager->clear();
        $rules = $this->entityManager->getRepository(AbsenceQuotaRuleEntity::class)->findBy(['facilityId' => $facility->getIdString()]);
        self::assertCount(3, $rules);

        // Verify /requests/calendar/day JSON returns 3-tier labels on 2027-10-15 for Bereich X
        $this->client->request('GET', sprintf(
            '/facilities/%s/requests/calendar/day?date=2027-10-15&areaId=%s',
            $facility->getIdString(),
            $areaX->getIdString(),
        ));
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $ruleStatus = $payload['ruleStatus'] ?? null;
        self::assertIsArray($ruleStatus);
        self::assertSame(1, $ruleStatus['areaMaxAllowed']);
        self::assertSame(4, $ruleStatus['facilityMaxAllowed']);
        self::assertTrue($ruleStatus['isAreaSpecificOverride']);
        self::assertSame('Bereich X Oktober', $ruleStatus['areaRuleName']);
        self::assertSame('Haus-Limit', $ruleStatus['facilityRuleName']);
    }
}
