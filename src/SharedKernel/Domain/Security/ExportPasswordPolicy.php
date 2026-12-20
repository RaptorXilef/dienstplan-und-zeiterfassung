<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

final readonly class ExportPasswordPolicy
{
    public const int MIN_LENGTH = 12;

    public const string FAIL_CLOSED_MESSAGE = 'Kein Export-Passwort hinterlegt. Bitte beim Traeger/in der Einrichtung festlegen oder ein Einmal-Passwort (mind. 12 Zeichen) eingeben.';

    public const string SINGLE_EMPLOYEE_REQUIRED_MESSAGE = 'Fuer den Einzelmitarbeiter-Export (DSGVO Art. 15/20) muss zwingend ein eigenes Einmal-Passwort (mind. 12 Zeichen) vergeben werden. Traeger- und Einrichtungs-Passwoerter werden dafuer aus Sicherheitsgruenden niemals verwendet.';

    public static function validatePassword(string $rawPassword, ?string $rawConfirmation = null): string
    {
        $trimmed = trim($rawPassword);
        if ($trimmed === '' || mb_strlen($trimmed) < self::MIN_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Das Export-Passwort muss mindestens %d Zeichen lang sein.', self::MIN_LENGTH));
        }

        if ($rawConfirmation !== null) {
            $trimmedConfirmation = trim($rawConfirmation);
            if ($trimmed !== $trimmedConfirmation) {
                throw new \InvalidArgumentException('Export-Passwort und Passwort-Bestaetigung stimmen nicht ueberein.');
            }
        }

        return $trimmed;
    }

    public static function resolveForExport(
        FacilityExportMode $mode,
        ?string $oneTimePassword = null,
        ?string $oneTimePasswordConfirmation = null,
        ?string $facilityPassword = null,
        ?string $carrierPassword = null,
    ): ExportPasswordResolution {
        $trimmedOneTime = $oneTimePassword !== null ? trim($oneTimePassword) : '';

        if ($mode->requiresOneTimePassword()) {
            if ($trimmedOneTime === '') {
                throw new \InvalidArgumentException(self::SINGLE_EMPLOYEE_REQUIRED_MESSAGE);
            }

            $validated = self::validatePassword($trimmedOneTime, $oneTimePasswordConfirmation ?? '');

            return new ExportPasswordResolution(
                password: $validated,
                source: ExportPasswordSource::OneTime,
            );
        }

        if ($trimmedOneTime !== '') {
            $validated = self::validatePassword($trimmedOneTime, $oneTimePasswordConfirmation ?? '');

            return new ExportPasswordResolution(
                password: $validated,
                source: ExportPasswordSource::OneTime,
            );
        }

        if ($facilityPassword !== null && trim($facilityPassword) !== '') {
            return new ExportPasswordResolution(
                password: self::validatePassword($facilityPassword),
                source: ExportPasswordSource::FacilityOverride,
            );
        }

        if ($carrierPassword !== null && trim($carrierPassword) !== '') {
            return new ExportPasswordResolution(
                password: self::validatePassword($carrierPassword),
                source: ExportPasswordSource::CarrierDefault,
            );
        }

        throw new \InvalidArgumentException(self::FAIL_CLOSED_MESSAGE);
    }

    public static function statusBadgeLabel(bool $hasFacilityPassword, bool $hasCarrierPassword): string
    {
        if ($hasFacilityPassword) {
            return 'Eigenes Einrichtungs-Passwort aktiv';
        }

        if ($hasCarrierPassword) {
            return 'Traeger-Standard-Passwort aktiv';
        }

        return 'Kein Standard-Passwort hinterlegt';
    }
}
