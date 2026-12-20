<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\SharedKernel\Domain\Security\ExportPasswordPolicy;
use App\SharedKernel\Domain\Security\ExportPasswordSource;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use PHPUnit\Framework\TestCase;

final class ExportPasswordPolicyTest extends TestCase
{
    public function testValidatePasswordRejectsPasswordsShorterThanTwelveCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mindestens 12 Zeichen');

        ExportPasswordPolicy::validatePassword('short-11-ch');
    }

    public function testValidatePasswordRejectsMismatchedConfirmation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stimmen nicht ueberein');

        ExportPasswordPolicy::validatePassword('SuperSicheresPasswort12!', 'AnderesPasswort12!');
    }

    public function testValidatePasswordTrimsAndAcceptsValidPassword(): void
    {
        self::assertSame(
            'CarrierMasterPass2026!',
            ExportPasswordPolicy::validatePassword('  CarrierMasterPass2026!  ', 'CarrierMasterPass2026!'),
        );
    }

    public function testFullFacilityResolvesOneTimeOverFacilityOverCarrier(): void
    {
        $oneTime = ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::FullFacility,
            oneTimePassword: 'OneTimeExportPass2026!',
            oneTimePasswordConfirmation: 'OneTimeExportPass2026!',
            facilityPassword: 'FacilityOverride2026!',
            carrierPassword: 'CarrierDefault2026!',
        );
        self::assertSame('OneTimeExportPass2026!', $oneTime->password);
        self::assertSame(ExportPasswordSource::OneTime, $oneTime->source);

        $facility = ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::FullFacility,
            oneTimePassword: '',
            oneTimePasswordConfirmation: '',
            facilityPassword: 'FacilityOverride2026!',
            carrierPassword: 'CarrierDefault2026!',
        );
        self::assertSame('FacilityOverride2026!', $facility->password);
        self::assertSame(ExportPasswordSource::FacilityOverride, $facility->source);

        $carrier = ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::AnnualSummaries,
            oneTimePassword: null,
            oneTimePasswordConfirmation: null,
            facilityPassword: null,
            carrierPassword: 'CarrierDefault2026!',
        );
        self::assertSame('CarrierDefault2026!', $carrier->password);
        self::assertSame(ExportPasswordSource::CarrierDefault, $carrier->source);
    }

    public function testFullFacilityFailsClosedWhenNoPasswordIsAvailable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(ExportPasswordPolicy::FAIL_CLOSED_MESSAGE);

        ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::FullFacility,
            oneTimePassword: null,
            oneTimePasswordConfirmation: null,
            facilityPassword: null,
            carrierPassword: null,
        );
    }

    public function testSingleEmployeeNeverFallsBackToFacilityOrCarrierMasterPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(ExportPasswordPolicy::SINGLE_EMPLOYEE_REQUIRED_MESSAGE);

        ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::SingleEmployee,
            oneTimePassword: '',
            oneTimePasswordConfirmation: '',
            facilityPassword: 'FacilityOverride2026!',
            carrierPassword: 'CarrierDefault2026!',
        );
    }

    public function testSingleEmployeeAcceptsValidOneTimePassword(): void
    {
        $resolved = ExportPasswordPolicy::resolveForExport(
            mode: FacilityExportMode::SingleEmployee,
            oneTimePassword: 'DsgvoEinmalPasswort2026!',
            oneTimePasswordConfirmation: 'DsgvoEinmalPasswort2026!',
            facilityPassword: 'FacilityOverride2026!',
            carrierPassword: 'CarrierDefault2026!',
        );

        self::assertSame('DsgvoEinmalPasswort2026!', $resolved->password);
        self::assertSame(ExportPasswordSource::OneTime, $resolved->source);
    }

    public function testStatusBadgeLabelReflectsHierarchy(): void
    {
        self::assertSame('Eigenes Einrichtungs-Passwort aktiv', ExportPasswordPolicy::statusBadgeLabel(true, true));
        self::assertSame('Eigenes Einrichtungs-Passwort aktiv', ExportPasswordPolicy::statusBadgeLabel(true, false));
        self::assertSame('Traeger-Standard-Passwort aktiv', ExportPasswordPolicy::statusBadgeLabel(false, true));
        self::assertSame('Kein Standard-Passwort hinterlegt', ExportPasswordPolicy::statusBadgeLabel(false, false));
    }
}
