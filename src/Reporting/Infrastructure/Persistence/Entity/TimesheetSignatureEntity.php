<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'timesheet_signatures')]
#[ORM\Index(name: 'idx_ts_sig_lookup', columns: ['facility_id', 'staff_id', 'year', 'month', 'superseded_at'])]
#[ORM\Index(name: 'idx_ts_sig_facility_month', columns: ['facility_id', 'year', 'month'])]
class TimesheetSignatureEntity
{
    public const string DEFAULT_TIMEZONE = 'Europe/Berlin';
    public const string CURRENT_SNAPSHOT_VERSION = 'v1';

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'year', type: Types::INTEGER)]
    private int $year;

    #[ORM\Column(name: 'month', type: Types::INTEGER)]
    private int $month;

    #[ORM\Column(name: 'signer_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $signerUserId;

    #[ORM\Column(name: 'signer_name_snapshot', type: Types::STRING, length: 160)]
    private string $signerNameSnapshot;

    #[ORM\Column(name: 'signed_at_utc', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $signedAtUtc;

    #[ORM\Column(name: 'signed_timezone', type: Types::STRING, length: 64, options: ['default' => self::DEFAULT_TIMEZONE])]
    private string $signedTimezone;

    #[ORM\Column(name: 'snapshot_version', type: Types::STRING, length: 16, options: ['default' => self::CURRENT_SNAPSHOT_VERSION])]
    private string $snapshotVersion;

    #[ORM\Column(name: 'snapshot_hash_sha256', type: Types::STRING, length: 64)]
    private string $snapshotHashSha256;

    #[ORM\Column(name: 'snapshot_payload_encrypted', type: Types::TEXT)]
    #[EncryptedField]
    private string $snapshotPayloadEncrypted;

    #[ORM\Column(name: 'confirmation_text', type: Types::STRING, length: 255)]
    private string $confirmationText;

    #[ORM\Column(name: 'signature_mode', type: Types::STRING, length: 24, enumType: TimesheetSignatureMode::class)]
    private TimesheetSignatureMode $signatureMode;

    #[ORM\Column(name: 'signature_typed_name', type: Types::STRING, length: 160, nullable: true)]
    private ?string $signatureTypedName;

    #[ORM\Column(name: 'signature_image_filename', type: Types::STRING, length: 120, nullable: true)]
    private ?string $signatureImageFilename;

    #[ORM\Column(name: 'revision', type: Types::INTEGER, options: ['default' => 1])]
    private int $revision;

    #[ORM\Column(name: 'superseded_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $supersededAt = null;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        ?UserId $signerUserId,
        string $signerNameSnapshot,
        \DateTimeImmutable $signedAtUtc,
        string $signedTimezone,
        string $snapshotVersion,
        string $snapshotHashSha256,
        string $snapshotPayloadJson,
        string $confirmationText,
        TimesheetSignatureMode $signatureMode,
        ?string $signatureTypedName = null,
        ?string $signatureImageFilename = null,
        int $revision = 1,
    ) {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Monat %d.', $month));
        }

        if (preg_match('/^[a-f0-9]{64}$/', $snapshotHashSha256) !== 1) {
            throw new \InvalidArgumentException('Snapshot-Hash muss ein 64-stelliger SHA-256-Hex-Wert sein.');
        }

        if ($revision < 1) {
            throw new \InvalidArgumentException('Revisionsnummer muss >= 1 sein.');
        }

        $trimmedSignerName = trim($signerNameSnapshot);
        if ($trimmedSignerName === '') {
            throw new \InvalidArgumentException('Name des Unterzeichners darf nicht leer sein.');
        }

        $trimmedConfirmation = trim($confirmationText);
        if ($trimmedConfirmation === '') {
            throw new \InvalidArgumentException('Bestaetigungstext darf nicht leer sein.');
        }

        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->staffId = $staffId->toString();
        $this->year = $year;
        $this->month = $month;
        $this->signerUserId = $signerUserId?->toString();
        $this->signerNameSnapshot = mb_substr($trimmedSignerName, 0, 160);
        $this->signedAtUtc = $signedAtUtc->setTimezone(new \DateTimeZone('UTC'));
        $this->signedTimezone = trim($signedTimezone) !== '' ? mb_substr(trim($signedTimezone), 0, 64) : self::DEFAULT_TIMEZONE;
        $this->snapshotVersion = trim($snapshotVersion) !== '' ? mb_substr(trim($snapshotVersion), 0, 16) : self::CURRENT_SNAPSHOT_VERSION;
        $this->snapshotHashSha256 = $snapshotHashSha256;
        $this->snapshotPayloadEncrypted = $snapshotPayloadJson;
        $this->confirmationText = mb_substr($trimmedConfirmation, 0, 255);
        $this->signatureMode = $signatureMode;
        $trimmedTyped = $signatureTypedName !== null ? trim($signatureTypedName) : null;
        $this->signatureTypedName = ($trimmedTyped !== null && $trimmedTyped !== '') ? mb_substr($trimmedTyped, 0, 160) : null;
        $trimmedImg = $signatureImageFilename !== null ? trim($signatureImageFilename) : null;
        $this->signatureImageFilename = ($trimmedImg !== null && $trimmedImg !== '') ? mb_substr($trimmedImg, 0, 120) : null;
        $this->revision = $revision;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->facilityId);
    }

    public function getFacilityIdString(): string
    {
        return $this->facilityId;
    }

    public function getStaffId(): StaffId
    {
        return StaffId::fromString($this->staffId);
    }

    public function getStaffIdString(): string
    {
        return $this->staffId;
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function getMonth(): int
    {
        return $this->month;
    }

    public function getSignerUserId(): ?UserId
    {
        return $this->signerUserId !== null ? UserId::fromString($this->signerUserId) : null;
    }

    public function getSignerUserIdString(): ?string
    {
        return $this->signerUserId;
    }

    public function getSignerNameSnapshot(): string
    {
        return $this->signerNameSnapshot;
    }

    public function getSignedAtUtc(): \DateTimeImmutable
    {
        return $this->signedAtUtc;
    }

    public function getSignedAtLocal(): \DateTimeImmutable
    {
        try {
            $tz = new \DateTimeZone($this->signedTimezone);
        } catch (\Throwable) {
            $tz = new \DateTimeZone(self::DEFAULT_TIMEZONE);
        }

        return $this->signedAtUtc->setTimezone($tz);
    }

    public function getSignedTimezone(): string
    {
        return $this->signedTimezone;
    }

    public function getSnapshotVersion(): string
    {
        return $this->snapshotVersion;
    }

    public function getSnapshotHashSha256(): string
    {
        return $this->snapshotHashSha256;
    }

    public function getShortHash(): string
    {
        return substr($this->snapshotHashSha256, 0, 12);
    }

    public function getSnapshotPayloadJson(): string
    {
        return $this->snapshotPayloadEncrypted;
    }

    public function getConfirmationText(): string
    {
        return $this->confirmationText;
    }

    public function getSignatureMode(): TimesheetSignatureMode
    {
        return $this->signatureMode;
    }

    public function getSignatureTypedName(): ?string
    {
        return $this->signatureTypedName;
    }

    public function getSignatureImageFilename(): ?string
    {
        return $this->signatureImageFilename;
    }

    public function hasSignatureImage(): bool
    {
        return $this->signatureImageFilename !== null && $this->signatureImageFilename !== '';
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getSupersededAt(): ?\DateTimeImmutable
    {
        return $this->supersededAt;
    }

    public function isSuperseded(): bool
    {
        return $this->supersededAt !== null;
    }

    public function markSuperseded(\DateTimeImmutable $supersededAt): void
    {
        if ($this->supersededAt !== null) {
            return;
        }

        $this->supersededAt = $supersededAt->setTimezone(new \DateTimeZone('UTC'));
    }
}
