<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\EffectiveMailConfigStatus;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailRecipientLookupInterface;
use App\Contracts\Notifications\MailRecipientProfile;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailSendResult;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Identity\Infrastructure\Security\FacilityAccessVoter;
use App\Notifications\Domain\Mail\HostDnsResolverInterface;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Domain\Mail\SecretSanitizer;
use App\Notifications\Infrastructure\Mail\BrevoApiMailSender;
use App\Notifications\Infrastructure\Mail\HtmlEmailSanitizer;
use App\Notifications\Infrastructure\Mail\MicrosoftGraphMailSender;
use App\Notifications\Infrastructure\Mail\NotificationEmailBridge;
use App\Notifications\Infrastructure\Mail\OAuth2AccessTokenFetcher;
use App\Notifications\Infrastructure\Mail\ResendApiMailSender;
use App\Notifications\Infrastructure\Mail\SmtpMailSender;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\StartPagePreference;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidationInput;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalValidator;
use App\ShiftPlanning\Domain\PublishedScheduleEmailContentBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class Phase29ASecurityUnitTest extends TestCase
{
    public function testS101NotificationEmailBridgeNeutralizesHealthDataInExternalEmails(): void
    {
        $recipientUserId = UserId::fromString('019c29a0-0000-7000-8000-000000000001');
        $facilityId = FacilityId::fromString('019c29a0-0000-7000-8000-000000000010');

        /** @var list<OutboundEmailMessage> $captured */
        $captured = [];

        $recipientLookup = new readonly class($facilityId) implements MailRecipientLookupInterface {
            public function __construct(private FacilityId $facilityId)
            {
            }

            public function findByUserId(UserId $userId): MailRecipientProfile
            {
                return new MailRecipientProfile(
                    email: 'leitung@kita-real.de',
                    displayName: 'Lisa Leitung',
                    facilityId: $this->facilityId,
                    carrierId: null,
                    isActive: true,
                    preferences: UserMailPreferences::defaults(),
                );
            }
        };

        $facilityDirectory = $this->createStub(FacilityDirectoryInterface::class);
        $carrierDirectory = $this->createStub(CarrierDirectoryInterface::class);

        $outboundMailer = new class($captured) implements OutboundMailerPortInterface {
            /** @param list<OutboundEmailMessage> $captured */
            public function __construct(private array &$captured)
            {
            }

            public function isTriggerEnabledForScope(?FacilityId $facilityId, ?CarrierId $carrierId, MailTriggerType $trigger, bool $isSystemLevelMail = false): bool
            {
                return true;
            }

            public function resolveEffectiveStatus(
                ?FacilityId $facilityId,
                ?CarrierId $carrierId,
                bool $isSystemLevelMail = false,
            ): EffectiveMailConfigStatus {
                return new EffectiveMailConfigStatus(
                    enabled: true,
                    effectiveScope: MailScopeType::Facility,
                    driver: MailDriverType::Smtp,
                    fromEmail: 'noreply@kita-real.de',
                    triggers: MailTriggerSettings::allDisabled(),
                    globalFallbackAllowed: false,
                    sourceLabel: 'Einrichtung',
                );
            }

            public function sendForScope(
                ?FacilityId $facilityId,
                ?CarrierId $carrierId,
                ?MailTriggerType $trigger,
                OutboundEmailMessage $message,
                bool $isSystemLevelMail = false,
                MailOutboxPriority $priority = MailOutboxPriority::Normal,
            ): MailSendResult {
                $this->captured[] = $message;

                return MailSendResult::ok(MailScopeType::Facility);
            }
        };

        $bridge = new NotificationEmailBridge(
            recipientLookup: $recipientLookup,
            facilityDirectory: $facilityDirectory,
            carrierDirectory: $carrierDirectory,
            outboundMailer: $outboundMailer,
            requestStack: new RequestStack(),
            logger: new NullLogger(),
        );

        // 1. SickReportSubmitted must NEVER leak employee name, sick code, or date range in external email
        $sentSick = $bridge->deliverForItem(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::SickReportSubmitted,
            title: 'Krankmeldung eingegangen: Erika Muster (15.06.2026)',
            body: 'Erika Muster hat sich fuer 15.06.2026 krankgemeldet (Krank (Attest) [KA]).',
            actionUrl: '/facilities/'.$facilityId->toString().'/requests?tab=approvals',
        ));
        self::assertTrue($sentSick);

        // 2. SickCertificateRequested must NEVER leak AU, KO->KA, or certificate note in external email
        $sentAu = $bridge->deliverForItem(new NotificationDispatchItem(
            recipientUserId: $recipientUserId,
            facilityId: $facilityId,
            type: NotificationType::SickCertificateRequested,
            title: 'Aerztliches Attest (AU) angefordert (15.06.2026)',
            body: 'Leitung bittet um aerztliches Attest (AU). Umstellung KO auf KA. Hinweis: Bitte bis Freitag einreichen.',
            actionUrl: '/facilities/'.$facilityId->toString().'/requests',
        ));
        self::assertTrue($sentAu);

        self::assertCount(2, $captured);

        foreach ($captured as $email) {
            $combined = $email->subject."\n".$email->textBody."\n".($email->htmlBody ?? '');
            self::assertStringNotContainsString('Erika Muster', $combined);
            self::assertStringNotContainsString('Krank', $combined);
            self::assertStringNotContainsString('[KA]', $combined);
            self::assertStringNotContainsString('KO', $combined);
            self::assertStringNotContainsString('Attest', $combined);
            self::assertStringNotContainsString('(AU)', $combined);
            self::assertStringNotContainsString('15.06.2026', $combined);
            self::assertStringNotContainsString('Bitte bis Freitag', $combined);
            self::assertStringContainsString('Portal', $combined);
        }

        self::assertSame('[Dienstplan] Neue Meldung in Ihrer Einrichtung', $captured[0]->subject);
        self::assertSame('[Dienstplan] Neuer Hinweis zu einer Meldung', $captured[1]->subject);
    }

    public function testS101PublishedScheduleEmailMasksOwnHealthCodesWhilePreservingOwnVacation(): void
    {
        $areaId = AreaId::fromString('019c29a0-0000-7000-8000-000000000020');
        $facilityId = FacilityId::fromString('019c29a0-0000-7000-8000-000000000010');
        $ownId = StaffId::fromString('019c29a0-0000-7000-8000-000000000031');
        $colleagueId = StaffId::fromString('019c29a0-0000-7000-8000-000000000032');

        $own = $this->makeStaff($ownId, 'Erika Eigene', $areaId);
        $colleague = $this->makeStaff($colleagueId, 'Berta Kollegin', $areaId);

        $builder = new PublishedScheduleEmailContentBuilder();
        $result = $builder->build(
            scope: SchedulePublishEmailScope::OwnArea,
            facilityName: 'Kita Sonnenschein',
            isoWeek: new IsoWeek(2026, 20),
            recipient: $own,
            allStaffMembers: [$own, $colleague],
            areas: [new FacilityAreaSummary($areaId, $facilityId, 'Krippe', 1)],
            rowsByStaffId: [
                $ownId->toString() => new EmployeeWeekRecord($ownId, [
                    1 => new DayEntryRecord(1, null, null, 'KA'),
                    2 => new DayEntryRecord(2, null, null, 'KK'),
                    3 => new DayEntryRecord(3, null, null, 'Mutterschutz'),
                    4 => new DayEntryRecord(4, null, null, 'U'),
                    5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
                $colleagueId->toString() => new EmployeeWeekRecord($colleagueId, [
                    1 => new DayEntryRecord(1, null, null, 'KO'),
                    2 => new DayEntryRecord(2, null, null, 'Urlaub'),
                ]),
            ],
            facilityDayNotices: [],
            publishNote: null,
            publisherName: 'Leitung',
        );

        $combined = $result->textBody."\n".$result->htmlBody;
        self::assertStringNotContainsString('Mutterschutz', $combined);
        self::assertStringNotContainsString('KA', $combined);
        self::assertStringNotContainsString('KK', $combined);
        self::assertStringNotContainsString('KO', $combined);
        self::assertStringNotContainsString('Urlaub', $combined);
        self::assertStringContainsString('Abwesend', $combined);
        // Own non-sensitive vacation token remains visible to recipient
        self::assertStringContainsString('Donnerstag', $combined);
        self::assertMatchesRegularExpression('/Donnerstag.*\|.*U|Donnerstag.*U/s', $result->textBody);
    }

    public function testS102AndS103ValidatorAndAbsenceCatalogPreventSickOracleAndSideChannel(): void
    {
        $catalog = new AbsenceCodeCatalog();
        foreach (['U', 'Urlaub', 'AZV', 'RT', 'BU', 'Frei', 'Fortbildung', 'Schule', 'K', 'KA', 'KO', 'KK', 'Mutterschutz'] as $absence) {
            self::assertTrue($catalog->isAbsenceNoteForColleagueMasking($absence), sprintf('Expected "%s" to be masked uniformly.', $absence));
        }
        foreach (['Team-Meeting', 'Dienstberatung', 'MPA', 'Schluessel'] as $workInfo) {
            self::assertFalse($catalog->isAbsenceNoteForColleagueMasking($workInfo), sprintf('Expected work info "%s" to stay unmasked.', $workInfo));
        }

        $validator = new ShiftChangeProposalValidator($catalog);
        $ma1 = StaffId::fromString('019c29a0-0000-7000-8000-000000000041');
        $ma2 = StaffId::fromString('019c29a0-0000-7000-8000-000000000042');

        // Vacation and sick leave are treated identically (zero sick-leave oracle)
        $validator->validate(new ShiftChangeProposalValidationInput(
            type: ShiftChangeProposalType::SickCoverage,
            workDate: new \DateTimeImmutable('2026-06-08', new \DateTimeZone('UTC')),
            initiatorStaffId: $ma1,
            partnerStaffId: $ma2,
            initiatorBlock1: new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(16, 0)),
            partnerExistingDayNote: 'U',
            submittedByPlannerOrManager: false,
        ));

        try {
            $validator->validate(new ShiftChangeProposalValidationInput(
                type: ShiftChangeProposalType::SickCoverage,
                workDate: new \DateTimeImmutable('2026-06-08', new \DateTimeZone('UTC')),
                initiatorStaffId: $ma1,
                partnerStaffId: $ma2,
                initiatorBlock1: new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(16, 0)),
                partnerExistingDayNote: null,
                submittedByPlannerOrManager: false,
            ));
            self::fail('Expected validation exception when colleague has no absence.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringNotContainsString('Krankheit', $exception->getMessage());
            self::assertStringContainsString('Abwesenheitseintrag', $exception->getMessage());
        }
    }

    public function testS104SsrfHostIpPortAllowlistDnsRebindingRedirectsAndSanitizedErrors(): void
    {
        $validator = new MailConfigurationValidator();

        // Private, loopback, link-local, CGNAT, multicast, IPv6-mapped IPv4 must all be rejected
        foreach ([
            '127.0.0.1',
            '10.0.0.1',
            '172.16.0.1',
            '192.168.1.10',
            '169.254.169.254',
            '100.64.0.1',
            '0.0.0.0',
            '224.0.0.1',
            '::1',
            '::',
            'fc00::1',
            'fd12::1',
            'fe80::1',
            '::ffff:127.0.0.1',
            '::ffff:169.254.169.254',
            '::ffff:10.0.0.5',
        ] as $blockedIp) {
            self::assertFalse($validator->isPublicIp($blockedIp), sprintf('IP %s must be blocked.', $blockedIp));
            self::assertFalse($validator->isSafePublicHost($blockedIp), sprintf('Host %s must be blocked.', $blockedIp));
        }

        self::assertTrue($validator->isPublicIp('93.184.216.34'));
        self::assertTrue($validator->isPublicIp('2606:2800:220:1:248:1893:25c8:1946'));
        self::assertFalse($validator->isSafePublicHost('localhost'));
        self::assertFalse($validator->isSafePublicHost('mail.localhost'));
        self::assertFalse($validator->isSafePublicHost('redis.internal'));
        self::assertFalse($validator->isSafePublicHost('printer.local'));

        // SMTP port allowlist
        foreach ([25, 465, 587, 2525] as $allowedPort) {
            self::assertTrue($validator->isAllowedSmtpPort($allowedPort));
        }
        foreach ([1, 22, 80, 443, 3306, 6379, 8080, 9200] as $blockedPort) {
            self::assertFalse($validator->isAllowedSmtpPort($blockedPort), sprintf('Port %d must be rejected.', $blockedPort));
        }

        // DNS rebinding / mixed public+private resolution / empty resolution must fail closed
        $rebindingResolver = new class implements HostDnsResolverInterface {
            public function resolveIps(string $host): array
            {
                return match ($host) {
                    'rebind.example.org' => ['93.184.216.34', '10.0.0.5'],
                    'empty.example.org' => [],
                    'ipv6local.example.org' => ['::ffff:127.0.0.1'],
                    default => ['93.184.216.34'],
                };
            }
        };

        foreach (['rebind.example.org', 'empty.example.org', 'ipv6local.example.org'] as $badHost) {
            try {
                $validator->assertHostResolvesToPublicIpsOnly($badHost, $rebindingResolver);
                self::fail(sprintf('Expected SSRF DNS rejection for %s.', $badHost));
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // SmtpMailSender rejects non-allowlisted port and DNS-rebinding host before connecting
        $smtpSender = new SmtpMailSender(
            tokenFetcher: new OAuth2AccessTokenFetcher(new MockHttpClient(), $validator, new SecretSanitizer(), $rebindingResolver),
            htmlSanitizer: new HtmlEmailSanitizer(),
            sanitizer: new SecretSanitizer(),
            validator: $validator,
            dnsResolver: $rebindingResolver,
            logger: new NullLogger(),
        );
        $message = new OutboundEmailMessage('a@example.org', 'A', 'Subj', 'Body');

        try {
            $smtpSender->send(
                new MailConfigurationSnapshot(
                    scopeType: MailScopeType::GlobalFallback,
                    scopeTargetId: null,
                    isActive: true,
                    globalFallbackAllowed: false,
                    driver: MailDriverType::Smtp,
                    fromEmail: 'from@example.org',
                    fromName: 'From',
                    replyToEmail: null,
                    settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 3306, smtpEncryption: 'tls'),
                    triggers: MailTriggerSettings::allDisabled(),
                ),
                MailSecretCredentials::empty(),
                $message,
            );
            self::fail('Expected non-allowlisted SMTP port 3306 to be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('SMTP-Port', $exception->getMessage());
        }

        try {
            $smtpSender->send(
                new MailConfigurationSnapshot(
                    scopeType: MailScopeType::GlobalFallback,
                    scopeTargetId: null,
                    isActive: true,
                    globalFallbackAllowed: false,
                    driver: MailDriverType::Smtp,
                    fromEmail: 'from@example.org',
                    fromName: 'From',
                    replyToEmail: null,
                    settings: new MailTransportSettings(smtpHost: 'rebind.example.org', smtpPort: 587, smtpEncryption: 'tls'),
                    triggers: MailTriggerSettings::allDisabled(),
                ),
                MailSecretCredentials::empty(),
                $message,
            );
            self::fail('Expected DNS-rebinding SMTP host to be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('nicht oeffentliche IP-Adresse', $exception->getMessage());
        }

        // OAuth2AccessTokenFetcher enforces max_redirects=0 and sanitizes low-level socket errors
        /** @var list<array<string, mixed>> $capturedOptions */
        $capturedOptions = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
            $capturedOptions[] = $options;

            if (count($capturedOptions) === 1) {
                return new MockResponse('{"access_token":"tok-123"}', ['http_code' => 200]);
            }

            throw new TransportException('Connection refused to 10.20.30.40:443 (errno 111)');
        });
        $fetcher = new OAuth2AccessTokenFetcher($httpClient, $validator, new SecretSanitizer(), $rebindingResolver, new NullLogger());

        self::assertSame('tok-123', $fetcher->fetchAccessToken('https://login.example.org/token', 'cid', 'csec', null, 'scope'));
        self::assertSame(0, $capturedOptions[0]['max_redirects'] ?? null);

        try {
            $fetcher->fetchAccessToken('https://login.example.org/token', 'cid', 'csec', null, 'scope');
            self::fail('Expected sanitized transport error.');
        } catch (\RuntimeException $exception) {
            self::assertStringNotContainsString('Connection refused', $exception->getMessage());
            self::assertStringNotContainsString('10.20.30.40', $exception->getMessage());
            self::assertStringNotContainsString('errno 111', $exception->getMessage());
        }

        // Brevo, Resend & Graph also pass max_redirects=0
        $apiOptions = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$apiOptions): MockResponse {
            $apiOptions[] = $options;

            return new MockResponse('{"access_token":"graph-tok","id":"ok"}', ['http_code' => 200]);
        });
        $brevo = new BrevoApiMailSender($apiClient, new HtmlEmailSanitizer(), new SecretSanitizer());
        $brevo->send(
            new MailConfigurationSnapshot(MailScopeType::GlobalFallback, null, true, false, MailDriverType::BrevoApi, 'f@example.org', 'F', null, new MailTransportSettings(), MailTriggerSettings::allDisabled()),
            new MailSecretCredentials(apiKey: 'brevo-key'),
            $message,
        );
        $resend = new ResendApiMailSender($apiClient, new HtmlEmailSanitizer(), new SecretSanitizer());
        $resend->send(
            new MailConfigurationSnapshot(MailScopeType::GlobalFallback, null, true, false, MailDriverType::ResendApi, 'f@example.org', 'F', null, new MailTransportSettings(), MailTriggerSettings::allDisabled()),
            new MailSecretCredentials(apiKey: 'resend-key'),
            $message,
        );
        $graph = new MicrosoftGraphMailSender(
            $apiClient,
            new OAuth2AccessTokenFetcher($apiClient, $validator, new SecretSanitizer(), $rebindingResolver),
            new HtmlEmailSanitizer(),
            new SecretSanitizer(),
        );
        $graph->send(
            new MailConfigurationSnapshot(MailScopeType::GlobalFallback, null, true, false, MailDriverType::MicrosoftGraph, 'f@example.org', 'F', null, new MailTransportSettings(oauthTenantId: 'tenant-1', oauthClientId: 'cid'), MailTriggerSettings::allDisabled()),
            new MailSecretCredentials(oauthClientSecret: 'sec'),
            $message,
        );
        self::assertCount(4, $apiOptions);
        foreach ($apiOptions as $opts) {
            self::assertSame(0, $opts['max_redirects'] ?? null);
        }
    }

    public function testS105AndS108AreaRestrictedPlanerCannotExportOrViewOutOfAreaPlanningMetrics(): void
    {
        self::assertFalse(DelegationCeiling::isDelegatableForRole(UserRole::Planer, Permission::FacilityExportData));
        self::assertFalse(DelegationCeiling::isAllowedForRole(UserRole::Planer, Permission::FacilityExportData));

        $facilityId = FacilityId::fromString('019c29a0-0000-7000-8000-000000000010');
        $areaA = AreaId::fromString('019c29a0-0000-7000-8000-000000000021');
        $areaB = AreaId::fromString('019c29a0-0000-7000-8000-000000000022');

        // Even if an actor somehow holds FacilityExportData, FacilityAccessVoter denies area-restricted Planer
        $restrictedPlaner = $this->makeActor(
            role: UserRole::Planer,
            facilityId: $facilityId,
            allowedAreaIds: [$areaA],
            permissions: [Permission::FacilityView, Permission::StaffViewPlanningData, Permission::ScheduleEdit, Permission::FacilityExportData],
        );

        $voter = new FacilityAccessVoter();
        $token = new class($restrictedPlaner) extends AbstractToken {
            public function __construct(UserInterface $user)
            {
                parent::__construct($user->getRoles());
                $this->setUser($user);
            }
        };
        $subject = FacilityAccessSubject::forFacility($facilityId);

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote($token, $subject, [Permission::FacilityExportData->value]),
        );

        // S1-08: ScheduleViewPolicy::canViewPlanningMetrics() respects allowedAreaIds for Planer
        $policy = new ScheduleViewPolicy();
        $staffInA = $this->makeStaff(StaffId::fromString('019c29a0-0000-7000-8000-000000000051'), 'In Area A', $areaA);
        $staffInB = $this->makeStaff(StaffId::fromString('019c29a0-0000-7000-8000-000000000052'), 'In Area B', $areaB);
        $staffUnassigned = $this->makeStaff(StaffId::fromString('019c29a0-0000-7000-8000-000000000053'), 'Unassigned', null);

        self::assertTrue($policy->canViewPlanningMetrics($restrictedPlaner, false, $staffInA));
        self::assertFalse($policy->canViewPlanningMetrics($restrictedPlaner, false, $staffInB));
        self::assertFalse($policy->canViewPlanningMetrics($restrictedPlaner, false, $staffUnassigned));
        self::assertTrue($policy->canViewPlanningMetrics($restrictedPlaner, true, $staffInB));
    }

    public function testS112FrameworkTrustedHeadersExcludesXForwardedHostAndEnvWarnsAgainstRemoteAddr(): void
    {
        $rootDir = dirname(__DIR__, 3);
        $frameworkYaml = (string) file_get_contents($rootDir.'/config/packages/framework.yaml');
        $dotenv = (string) file_get_contents($rootDir.'/.env');

        self::assertStringNotContainsString('x-forwarded-host', strtolower($frameworkYaml));
        self::assertStringContainsString('x-forwarded-for', strtolower($frameworkYaml));
        self::assertStringContainsString('x-forwarded-proto', strtolower($frameworkYaml));
        self::assertStringContainsString('NEVER set REMOTE_ADDR', $dotenv);
    }

    private function makeStaff(StaffId $id, string $name, ?AreaId $areaId): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );
    }

    /**
     * @param list<AreaId>     $allowedAreaIds
     * @param list<Permission> $permissions
     */
    private function makeActor(
        UserRole $role,
        FacilityId $facilityId,
        array $allowedAreaIds,
        array $permissions,
    ): AuthenticatedActorInterface&UserInterface {
        return new readonly class($role, $facilityId, $allowedAreaIds, $permissions) implements AuthenticatedActorInterface, UserInterface {
            /**
             * @param list<AreaId>     $allowedAreaIds
             * @param list<Permission> $permissions
             */
            public function __construct(
                private UserRole $role,
                private FacilityId $facilityId,
                private array $allowedAreaIds,
                private array $permissions,
            ) {
            }

            public function getRoles(): array
            {
                return [$this->role->value];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'unit-actor@example.test';
            }

            public function getActorUserId(): UserId
            {
                return UserId::fromString('019c29a0-0000-7000-8000-000000000099');
            }

            public function getEmail(): string
            {
                return 'unit-actor@example.test';
            }

            public function getDisplayName(): string
            {
                return 'Unit Actor';
            }

            public function getPrimaryRole(): UserRole
            {
                return $this->role;
            }

            public function highestRole(): UserRole
            {
                return $this->role;
            }

            public function getFacilityId(): FacilityId
            {
                return $this->facilityId;
            }

            public function carrierId(): ?CarrierId
            {
                return null;
            }

            public function getLinkedStaffId(): ?StaffId
            {
                return null;
            }

            public function getAllowedAreaIds(): array
            {
                return $this->allowedAreaIds;
            }

            public function effectivePermissions(): array
            {
                return $this->permissions;
            }

            public function hasEffectivePermission(Permission $permission): bool
            {
                return in_array($permission, $this->permissions, true);
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isSuperAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin;
            }

            public function isSystemAdmin(): bool
            {
                return $this->role === UserRole::SuperAdmin || $this->role === UserRole::Admin;
            }

            public function getPreferredStartPage(): StartPagePreference
            {
                return StartPagePreference::FacilityDashboard;
            }

            public function getPreferredWorkLocation(): WorkLocation
            {
                return WorkLocation::OnSite;
            }

            public function isKioskRemoteToggleAllowed(): bool
            {
                return false;
            }
        };
    }
}
