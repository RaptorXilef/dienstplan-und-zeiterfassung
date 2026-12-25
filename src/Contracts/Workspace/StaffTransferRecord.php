<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class StaffTransferRecord
{
    public const int MAX_NOTE_LENGTH = 255;

    public string $id;
    public string $carrierId;
    public string $sourceFacilityId;
    public string $sourceStaffId;
    public string $targetFacilityId;
    public string $targetStaffId;
    public string $effectiveDate;
    public ?string $linkedUserId;
    public ?\DateTimeImmutable $userRelinkedAt;
    public ?string $note;
    public string $createdByUserId;
    public \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        string $carrierId,
        string $sourceFacilityId,
        string $sourceStaffId,
        string $targetFacilityId,
        string $targetStaffId,
        string $effectiveDate,
        string $createdByUserId,
        \DateTimeImmutable $createdAt,
        ?string $linkedUserId = null,
        ?\DateTimeImmutable $userRelinkedAt = null,
        ?string $note = null,
    ) {
        $trimmedId = trim($id);
        $trimmedCarrierId = trim($carrierId);
        $trimmedSourceFacilityId = trim($sourceFacilityId);
        $trimmedSourceStaffId = trim($sourceStaffId);
        $trimmedTargetFacilityId = trim($targetFacilityId);
        $trimmedTargetStaffId = trim($targetStaffId);
        $trimmedEffectiveDate = trim($effectiveDate);
        $trimmedCreatedBy = trim($createdByUserId);

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Versetzungs-ID darf nicht leer sein.');
        }

        if ($trimmedCarrierId === '') {
            throw new \InvalidArgumentException('Traeger-ID darf fuer eine Versetzung nicht leer sein.');
        }

        if ($trimmedSourceFacilityId === '' || $trimmedTargetFacilityId === '') {
            throw new \InvalidArgumentException('Quell- und Ziel-Einrichtung muessen angegeben werden.');
        }

        if ($trimmedSourceFacilityId === $trimmedTargetFacilityId) {
            throw new \InvalidArgumentException('Quell- und Ziel-Einrichtung duerfen fuer eine Versetzung nicht identisch sein.');
        }

        if ($trimmedSourceStaffId === '' || $trimmedTargetStaffId === '') {
            throw new \InvalidArgumentException('Quell- und Ziel-Mitarbeiter-ID muessen angegeben werden.');
        }

        if (!self::isValidIsoDate($trimmedEffectiveDate)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Stichtag "%s" (erwartet JJJJ-MM-TT).', $trimmedEffectiveDate));
        }

        if ($trimmedCreatedBy === '') {
            throw new \InvalidArgumentException('Erstellender Benutzer muss dokumentiert sein.');
        }

        $trimmedLinkedUserId = $linkedUserId !== null ? trim($linkedUserId) : null;
        if ($trimmedLinkedUserId === '') {
            $trimmedLinkedUserId = null;
        }

        $trimmedNote = $note !== null ? trim($note) : null;
        if ($trimmedNote === '') {
            $trimmedNote = null;
        }
        if ($trimmedNote !== null && mb_strlen($trimmedNote) > self::MAX_NOTE_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Hinweis darf maximal %d Zeichen lang sein.', self::MAX_NOTE_LENGTH));
        }

        $utc = new \DateTimeZone('UTC');
        $this->id = $trimmedId;
        $this->carrierId = $trimmedCarrierId;
        $this->sourceFacilityId = $trimmedSourceFacilityId;
        $this->sourceStaffId = $trimmedSourceStaffId;
        $this->targetFacilityId = $trimmedTargetFacilityId;
        $this->targetStaffId = $trimmedTargetStaffId;
        $this->effectiveDate = $trimmedEffectiveDate;
        $this->linkedUserId = $trimmedLinkedUserId;
        $this->userRelinkedAt = $userRelinkedAt?->setTimezone($utc);
        $this->note = $trimmedNote;
        $this->createdByUserId = $trimmedCreatedBy;
        $this->createdAt = $createdAt->setTimezone($utc);
    }

    public function isUserRelinkPending(): bool
    {
        return $this->linkedUserId !== null && $this->userRelinkedAt === null;
    }

    public function effectiveDateGerman(): string
    {
        return (new \DateTimeImmutable($this->effectiveDate.' 00:00:00', new \DateTimeZone('UTC')))->format('d.m.Y');
    }

    public function withUserRelinked(\DateTimeImmutable $relinkedAt): self
    {
        return new self(
            id: $this->id,
            carrierId: $this->carrierId,
            sourceFacilityId: $this->sourceFacilityId,
            sourceStaffId: $this->sourceStaffId,
            targetFacilityId: $this->targetFacilityId,
            targetStaffId: $this->targetStaffId,
            effectiveDate: $this->effectiveDate,
            createdByUserId: $this->createdByUserId,
            createdAt: $this->createdAt,
            linkedUserId: $this->linkedUserId,
            userRelinkedAt: $relinkedAt,
            note: $this->note,
        );
    }

    public static function isValidIsoDate(string $dateIso): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateIso, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }
}
