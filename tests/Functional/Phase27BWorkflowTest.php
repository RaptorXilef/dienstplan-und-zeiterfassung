<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Infrastructure\Persistence\Entity\SupportTagEntity;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\Uid\Uuid;

final class Phase27BWorkflowTest extends DatabaseWebTestCase
{
    public function testZeroDialogsInsideTableCellsAcrossAllTwigTemplates(): void
    {
        $templatesDir = dirname(__DIR__, 2).'/templates';
        self::assertDirectoryExists($templatesDir);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($templatesDir, \FilesystemIterator::SKIP_DOTS),
        );

        $violations = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            self::assertIsString($content);

            if (preg_match_all('/<dialog\b[^>]*>/is', $content, $matches, \PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $prefix = substr($content, 0, $match[1]);
                $tdOpen = (int) preg_match_all('/<td\b/i', $prefix);
                $tdClose = (int) preg_match_all('/<\/td\s*>/i', $prefix);
                $tbodyOpen = (int) preg_match_all('/<tbody\b/i', $prefix);
                $tbodyClose = (int) preg_match_all('/<\/tbody\s*>/i', $prefix);

                if ($tdOpen > $tdClose || $tbodyOpen > $tbodyClose) {
                    $line = substr_count($prefix, "\n") + 1;
                    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($templatesDir) + 1));
                    $violations[] = sprintf('%s:%d', $relative, $line);
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'No <dialog> element may be rendered inside <td> or <tbody> across templates/.',
        );
    }

    public function testTeamTimeTrackingOverviewRendersResponsiveTableWithDataLabels(): void
    {
        $carrier = $this->createCarrier('Traeger 27B Responsive');
        $facility = $this->createFacility('Kita 27B Responsive', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Sterne'));

        /** @var CreateStaffMemberHandler $staffHandler */
        $staffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $staffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Nora Mobil',
            areaId: $area->getId(),
        ));

        $leitung = $this->createUser(
            email: 'leitung-27b-overview@example.test',
            displayName: 'Leitung 27B',
            plainPassword: 'Password27B!123',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $tzBerlin = new \DateTimeZone('Europe/Berlin');
        $workDate = new \DateTimeImmutable('2026-04-14 00:00:00', $tzBerlin);
        $record = new TimeRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            workDate: $workDate,
        );
        $record->applyRetroactiveEdit(
            newSegments: [new TimeInterval(
                new \DateTimeImmutable('2026-04-14 08:00:00', $tzBerlin),
                new \DateTimeImmutable('2026-04-14 16:30:00', $tzBerlin),
            )],
            newBreaks: [],
            calculation: new TrackedWorkTimeResult(
                grossMinutes: new Minutes(510),
                stampedBreakMinutes: new Minutes(30),
                statutoryBreakMinutes: new Minutes(30),
                effectiveBreakMinutes: new Minutes(30),
                statutoryBreakTopUpMinutes: new Minutes(0),
                netMinutes: new Minutes(480),
            ),
            now: new \DateTimeImmutable('2026-04-14 17:00:00', new \DateTimeZone('UTC')),
        );
        /** @var TimeRecordRepositoryInterface $timeRepo */
        $timeRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $timeRepo->save($record);

        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/time-tracking/overview?year=2026&m=4&status=all', $facility->getIdString()),
        );
        self::assertResponseIsSuccessful();

        $table = $crawler->filter('table.data-table.responsive-table');
        self::assertCount(1, $table);

        $expectedLabels = [
            'Mitarbeiter/in',
            'Datum',
            'Plan',
            'Abgerechnetes Ist',
            'Physische Anwesenheit',
            'Pause / Karenz',
            'Netto',
            'Spontane Mehrzeit / Grund',
            'Vier-Augen-Status',
            'Aktionen',
        ];

        $cells = $table->filter('tbody tr')->first()->filter('td');
        self::assertCount(count($expectedLabels), $cells);

        $actualLabels = [];
        foreach ($cells as $cell) {
            self::assertInstanceOf(\DOMElement::class, $cell);
            $label = trim($cell->getAttribute('data-label'));
            self::assertNotSame('', $label);
            $actualLabels[] = $label;
        }

        self::assertSame($expectedLabels, $actualLabels);
        self::assertSame(0, $crawler->filterXPath('//table//td//dialog')->count());
    }

    public function testAllEightAuditedPagesUseSharedExternalDialogsWithZeroTableCellDialogs(): void
    {
        $carrier = $this->createCarrier('Traeger 27B Dialoge');
        $facility = $this->createFacility('Kita 27B Dialoge', FacilityType::Kita, 2026, $carrier->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Mond'));

        /** @var CreateStaffMemberHandler $staffHandler */
        $staffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $staffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Klara Dialog',
            areaId: $area->getId(),
        ));

        $superAdmin = $this->createUser(
            email: 'super-27b@example.test',
            displayName: 'Superadmin 27B',
            plainPassword: 'SuperPassword27B!',
            role: UserRole::SuperAdmin,
        );
        $secondSuperAdmin = $this->createUser(
            email: 'super2-27b@example.test',
            displayName: 'Zweiter Superadmin 27B',
            plainPassword: 'SuperPassword27B!',
            role: UserRole::SuperAdmin,
        );
        $regularUser = $this->createUser(
            email: 'leitung-27b@example.test',
            displayName: 'Leitung Regular 27B',
            plainPassword: 'LeitungPassword27B!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->enrollTotpForUser($regularUser);

        // Seed carrier + facility schedule codes
        /** @var ScheduleCodeTemplateRepositoryInterface $codeRepo */
        $codeRepo = static::getContainer()->get(ScheduleCodeTemplateRepositoryInterface::class);
        $carrierCode = new ScheduleCodeTemplateEntity(
            id: Uuid::v7()->toRfc4122(),
            carrierId: $carrier->getId(),
            facilityId: null,
            code: 'TR27',
            fullName: 'Traeger Fortbildung',
            effect: ScheduleCodeEffect::PartialPaidAbsence,
            counter: ScheduleCodeCounter::None,
            counterDelta: 1.0,
            absenceFraction: 0.5,
            isSensitive: true,
            textColorHex: '#1d4ed8',
            badgeBackgroundHex: '#dbeafe',
            aliases: ['Fortb'],
            sortOrder: 15,
            isActive: true,
            requestableOnAbsenceHub: true,
            showInAnnualSummary: true,
        );
        $codeRepo->save($carrierCode);

        $facilityCode = new ScheduleCodeTemplateEntity(
            id: Uuid::v7()->toRfc4122(),
            carrierId: null,
            facilityId: $facility->getId(),
            code: 'FA27',
            fullName: 'Hausinterner Termin',
            effect: ScheduleCodeEffect::HintOnly,
            counter: ScheduleCodeCounter::None,
            counterDelta: 1.0,
            absenceFraction: 1.0,
            isSensitive: false,
            textColorHex: null,
            badgeBackgroundHex: null,
            aliases: [],
            sortOrder: 0,
            isActive: true,
            requestableOnAbsenceHub: false,
            showInAnnualSummary: false,
        );
        $codeRepo->save($facilityCode);

        // Seed a passkey for superAdmin
        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeyId = Uuid::v7()->toRfc4122();
        $passkeyRepo->save(new UserPasskeyEntity(
            id: $passkeyId,
            userId: $superAdmin->getId(),
            credentialId: base64_encode('cred-27b-1'),
            publicKeyCredentialSourceJson: '{}',
            label: 'YubiKey 27B',
            signCount: 1,
        ));

        // Seed a support tag
        /** @var SupportTagRepositoryInterface $tagRepo */
        $tagRepo = static::getContainer()->get(SupportTagRepositoryInterface::class);
        $tagId = Uuid::v7()->toRfc4122();
        $tagRepo->save(new SupportTagEntity(
            id: $tagId,
            name: 'UI-Check',
            slug: 'ui-check',
            createdAt: new \DateTimeImmutable('2026-04-01 10:00:00', new \DateTimeZone('UTC')),
        ));

        $this->loginUserWithMfa($superAdmin);

        // 1. schedule_codes_carrier.html.twig
        $carrierCodesCrawler = $this->client->request('GET', sprintf('/carriers/%s/schedule-codes', $carrier->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $carrierCodesCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $carrierCodesCrawler->filter('dialog#edit-carrier-code-dialog'));
        self::assertCount(1, $carrierCodesCrawler->filter('dialog#delete-carrier-code-dialog'));
        $carrierEditBtn = $carrierCodesCrawler->filter('button[data-row-dialog-target="edit-carrier-code-dialog"]');
        self::assertCount(1, $carrierEditBtn);
        self::assertSame('TR27', $carrierEditBtn->attr('data-row-field-code'));
        self::assertSame('0.5', $carrierEditBtn->attr('data-row-field-factor'));
        self::assertSame('1', $carrierEditBtn->attr('data-row-field-is_sensitive'));
        self::assertSame('1', $carrierEditBtn->attr('data-row-field-use_custom_text_color'));
        self::assertSame('1', $carrierEditBtn->attr('data-row-details-open'));
        self::assertNotSame('', (string) $carrierEditBtn->attr('data-row-csrf'));

        // 2. schedule_codes_facility.html.twig
        $facilityCodesCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings/schedule-codes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $facilityCodesCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $facilityCodesCrawler->filter('dialog#edit-facility-code-dialog'));
        self::assertCount(1, $facilityCodesCrawler->filter('dialog#delete-facility-code-dialog'));
        $facilityEditBtn = $facilityCodesCrawler->filter('button[data-row-dialog-target="edit-facility-code-dialog"]');
        self::assertCount(1, $facilityEditBtn);
        self::assertSame('FA27', $facilityEditBtn->attr('data-row-field-code'));
        self::assertSame('0', $facilityEditBtn->attr('data-row-field-use_custom_text_color'));
        self::assertSame('0', $facilityEditBtn->attr('data-row-details-open'));
        self::assertNotSame('', (string) $facilityEditBtn->attr('data-row-csrf'));

        // 3. staff/index.html.twig
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $staffCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $staffCrawler->filter('dialog#deactivate-staff-dialog'));
        self::assertCount(1, $staffCrawler->filter('dialog#delete-staff-dialog'));
        $staffDeleteBtn = $staffCrawler->filter(sprintf(
            'button[data-row-dialog-target="delete-staff-dialog"][data-row-action$="/staff/%s/delete"]',
            $staff->id->toString(),
        ));
        self::assertCount(1, $staffDeleteBtn);
        self::assertSame('Klara Dialog', $staffDeleteBtn->attr('data-row-text-name'));
        self::assertNotSame('', (string) $staffDeleteBtn->attr('data-row-csrf'));

        // 4. identity/users.html.twig (including retention section toggle for SuperAdmin vs regular user)
        $usersCrawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $usersCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $usersCrawler->filter('dialog#deactivate-user-dialog'));
        self::assertCount(1, $usersCrawler->filter('dialog#reset-mfa-dialog'));
        self::assertCount(1, $usersCrawler->filter('dialog#delete-user-dialog'));
        $superDeactivateBtn = $usersCrawler->filter(sprintf(
            'button[data-row-dialog-target="deactivate-user-dialog"][data-row-action="/accounts/%s/toggle-active"]',
            $secondSuperAdmin->getIdString(),
        ));
        self::assertCount(1, $superDeactivateBtn);
        self::assertSame('0', $superDeactivateBtn->attr('data-row-section-retention'));
        $regularDeactivateBtn = $usersCrawler->filter(sprintf(
            'button[data-row-dialog-target="deactivate-user-dialog"][data-row-action="/accounts/%s/toggle-active"]',
            $regularUser->getIdString(),
        ));
        self::assertCount(1, $regularDeactivateBtn);
        self::assertSame('1', $regularDeactivateBtn->attr('data-row-section-retention'));
        self::assertNotSame('', (string) $regularDeactivateBtn->attr('data-row-csrf'));

        // 5. facility/types.html.twig
        $typesCrawler = $this->client->request('GET', '/admin/facility-types');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $typesCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $typesCrawler->filter('dialog#delete-facility-type-dialog'));
        self::assertGreaterThanOrEqual(1, $typesCrawler->filter('button[data-row-dialog-target="delete-facility-type-dialog"]')->count());

        // 6. facility/terminology_admin.html.twig
        $termCrawler = $this->client->request('GET', '/admin/terminology');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $termCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $termCrawler->filter('dialog#edit-preset-dialog'));
        self::assertCount(1, $termCrawler->filter('dialog#delete-preset-dialog'));
        self::assertCount(1, $termCrawler->filter('dialog#delete-term-dialog'));
        $presetEditBtn = $termCrawler->filter('button[data-row-dialog-target="edit-preset-dialog"]')->first();
        self::assertCount(1, $presetEditBtn);
        self::assertNotSame('', (string) $presetEditBtn->attr('data-row-field-org_singular'));
        self::assertNotSame('', (string) $presetEditBtn->attr('data-row-csrf'));

        // 7. identity/security.html.twig
        $securityCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $securityCrawler->filterXPath('//table//td//dialog')->count());
        self::assertCount(1, $securityCrawler->filter('dialog#delete-passkey-dialog'));
        $passkeyBtn = $securityCrawler->filter(sprintf(
            'button[data-row-dialog-target="delete-passkey-dialog"][data-row-action="/account/security/passkeys/%s/delete"]',
            $passkeyId,
        ));
        self::assertCount(1, $passkeyBtn);
        self::assertSame('YubiKey 27B', $passkeyBtn->attr('data-row-text-label'));
        self::assertNotSame('', (string) $passkeyBtn->attr('data-row-csrf'));

        // 8. support/admin_index.html.twig
        $supportCrawler = $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $supportCrawler->filter('.support-tag-manage-row dialog')->count());
        self::assertCount(1, $supportCrawler->filter('dialog#delete-support-tag-dialog'));
        $tagDeleteBtn = $supportCrawler->filter(sprintf(
            'button[data-row-dialog-target="delete-support-tag-dialog"][data-row-action="/admin/support/tags/%s/delete"]',
            $tagId,
        ));
        self::assertCount(1, $tagDeleteBtn);
        self::assertSame('UI-Check', $tagDeleteBtn->attr('data-row-text-name'));
        self::assertSame('0', $tagDeleteBtn->attr('data-row-text-count'));
        self::assertNotSame('', (string) $tagDeleteBtn->attr('data-row-csrf'));
    }

    private function enableTimeTracking(FacilityId $facilityId): void
    {
        /** @var FacilityRepositoryInterface $repo */
        $repo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facility = $repo->findById($facilityId);
        self::assertNotNull($facility);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $repo->save($facility);
    }
}
