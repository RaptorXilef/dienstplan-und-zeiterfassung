<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\StaffExtendedProfileCodec;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'staff_members')]
#[ORM\UniqueConstraint(name: 'uniq_staff_members_facility_year_staff', columns: ['facility_id', 'planning_year', 'staff_id'])]
#[ORM\Index(name: 'idx_staff_members_facility_year_sort', columns: ['facility_id', 'planning_year', 'sort_order'])]
#[ORM\Index(name: 'idx_staff_members_staff_year', columns: ['staff_id', 'planning_year'])]
class StaffMemberEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'staff_id', type: Types::STRING, length: 36)]
    private string $staffId;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    #[ORM\Column(name: 'display_name', type: Types::STRING, length: 160)]
    private string $displayName;

    #[ORM\Column(name: 'personnel_number', type: Types::STRING, length: 64, nullable: true)]
    private ?string $personnelNumber;

    #[ORM\Column(name: 'area_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $areaId;

    #[ORM\Column(name: 'is_minor', type: Types::BOOLEAN)]
    private bool $isMinor;

    #[ORM\Column(name: 'weekly_work_days', type: Types::SMALLINT)]
    private int $weeklyWorkDays;

    #[ORM\Column(name: 'weekly_hours', type: Types::FLOAT)]
    private float $weeklyHours;

    #[ORM\Column(name: 'annual_leave_days', type: Types::FLOAT)]
    private float $annualLeaveDays;

    #[ORM\Column(name: 'carryover_leave_days', type: Types::FLOAT)]
    private float $carryoverLeaveDays;

    #[ORM\Column(name: 'overtime_carryover_minutes', type: Types::INTEGER)]
    private int $overtimeCarryoverMinutes;

    #[ORM\Column(name: 'azv_days', type: Types::FLOAT)]
    private float $azvDays;

    #[ORM\Column(name: 'regeneration_days', type: Types::FLOAT)]
    private float $regenerationDays;

    #[ORM\Column(name: 'sort_order', type: Types::INTEGER)]
    private int $sortOrder;

    #[ORM\Column(name: 'is_active', type: Types::BOOLEAN)]
    private bool $isActive;

    #[ORM\Column(name: 'qualification', type: Types::STRING, length: 32, options: ['default' => 'fachkraft'])]
    private string $qualification = StaffQualification::Fachkraft->value;

    #[ORM\Column(name: 'is_key_holder', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $isKeyHolder = false;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'secondary_area_ids', type: Types::JSON)]
    private array $secondaryAreaIds = [];

    #[ORM\Column(name: 'short_name', type: Types::STRING, length: 32, nullable: true)]
    private ?string $shortName = null;

    #[ORM\Column(name: 'birth_date', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $birthDate = null;

    #[ORM\Column(name: 'entry_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $entryDate = null;

    #[ORM\Column(name: 'exit_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $exitDate = null;

    #[ORM\Column(name: 'counts_as_qualified_specialist', type: Types::BOOLEAN, nullable: true)]
    private ?bool $countsAsQualifiedSpecialist = null;

    #[ORM\Column(name: 'additional_leave_days', type: Types::FLOAT, options: ['default' => 0])]
    private float $additionalLeaveDays = 0.0;

    #[ORM\Column(name: 'extended_profile_json', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $extendedProfileJson = null;

    public function __construct(
        string $id,
        FacilityId $facilityId,
        int $planningYear,
        StaffMemberRecord $record,
    ) {
        $this->id = $id;
        $this->staffId = $record->id->toString();
        $this->facilityId = $facilityId->toString();
        $this->planningYear = $planningYear;
        $this->updateFromRecord($record);
    }

    public function getStaffIdString(): string
    {
        return $this->staffId;
    }

    public function updateFromRecord(StaffMemberRecord $record): void
    {
        $this->displayName = $record->displayName;
        $this->personnelNumber = $record->personnelNumber;
        $this->areaId = $record->areaId?->toString();
        $this->isMinor = $record->isMinor;
        $this->weeklyWorkDays = $record->weeklyWorkDays;
        $this->weeklyHours = $record->weeklyHours;
        $this->annualLeaveDays = $record->annualLeaveDays;
        $this->carryoverLeaveDays = $record->carryoverLeaveDays;
        $this->overtimeCarryoverMinutes = $record->overtimeCarryoverMinutes;
        $this->azvDays = $record->azvDays;
        $this->regenerationDays = $record->regenerationDays;
        $this->sortOrder = $record->sortOrder;
        $this->isActive = $record->isActive;
        $this->qualification = $record->qualification->value;
        $this->isKeyHolder = $record->isKeyHolder;
        $this->secondaryAreaIds = array_map(
            static fn (AreaId $areaId): string => $areaId->toString(),
            $record->secondaryAreaIds,
        );
        $this->shortName = $record->shortName;
        $this->birthDate = self::normalizeIsoDate($record->birthDate);
        $this->entryDate = self::toDateImmutable($record->entryDate);
        $this->exitDate = self::toDateImmutable($record->exitDate);
        $this->countsAsQualifiedSpecialist = $record->countsAsQualifiedSpecialist;
        $this->additionalLeaveDays = $record->additionalLeaveDays;
        $this->extendedProfileJson = StaffExtendedProfileCodec::hasExtendedProfileData($record)
            ? json_encode(StaffExtendedProfileCodec::encodeExtendedProfile($record), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : null;
    }

    public function toRecord(): StaffMemberRecord
    {
        $qualification = StaffQualification::tryFrom($this->qualification) ?? StaffQualification::Fachkraft;
        $secondaryAreaIds = array_map(
            AreaId::fromString(...),
            $this->secondaryAreaIds,
        );

        $decodedExtended = null;
        if ($this->extendedProfileJson !== null && $this->extendedProfileJson !== '') {
            $parsedExtended = json_decode($this->extendedProfileJson, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($parsedExtended)) {
                /** @var array<string, mixed> $decodedExtended */
                $decodedExtended = $parsedExtended;
            }
        }

        $extended = $decodedExtended !== null
            ? StaffExtendedProfileCodec::decodeExtendedProfile($decodedExtended)
            : [
                'educationStatus' => null,
                'educationSpecialization' => null,
                'contractEndDate' => null,
                'probationEndDate' => null,
                'contractPhases' => [],
                'nonFacilityDayRule' => null,
                'kitaRoles' => [],
                'inactivePeriods' => [],
                'qualifications' => [],
                'flextimeConfig' => FlextimeConfig::fixedSchedule(),
                'remoteWorkAllowed' => false,
                'defaultDistributionMode' => DailyDistributionMode::Even,
                'defaultFixedWeekdayHours' => [],
                'defaultFlexibleDailyHourPool' => [],
                'shiftTimeTemplates' => [],
                'isScheduledInRoster' => true,
            ];

        $birthDate = ($this->birthDate !== null && trim($this->birthDate) !== '')
            ? trim($this->birthDate)
            : null;

        return new StaffMemberRecord(
            id: StaffId::fromString($this->staffId),
            displayName: $this->displayName,
            personnelNumber: $this->personnelNumber,
            areaId: $this->areaId !== null ? AreaId::fromString($this->areaId) : null,
            isMinor: $this->isMinor,
            weeklyWorkDays: $this->weeklyWorkDays,
            weeklyHours: $this->weeklyHours,
            annualLeaveDays: $this->annualLeaveDays,
            carryoverLeaveDays: $this->carryoverLeaveDays,
            overtimeCarryoverMinutes: $this->overtimeCarryoverMinutes,
            azvDays: $this->azvDays,
            regenerationDays: $this->regenerationDays,
            sortOrder: $this->sortOrder,
            isActive: $this->isActive,
            qualification: $qualification,
            isKeyHolder: $this->isKeyHolder,
            secondaryAreaIds: $secondaryAreaIds,
            shortName: $this->shortName,
            birthDate: $birthDate,
            educationStatus: $extended['educationStatus'],
            educationSpecialization: $extended['educationSpecialization'],
            countsAsQualifiedSpecialist: $this->countsAsQualifiedSpecialist,
            entryDate: $this->entryDate?->format('Y-m-d'),
            exitDate: $this->exitDate?->format('Y-m-d'),
            contractEndDate: $extended['contractEndDate'],
            probationEndDate: $extended['probationEndDate'],
            additionalLeaveDays: $this->additionalLeaveDays,
            contractPhases: $extended['contractPhases'],
            nonFacilityDayRule: $extended['nonFacilityDayRule'],
            kitaRoles: $extended['kitaRoles'],
            inactivePeriods: $extended['inactivePeriods'],
            qualifications: $extended['qualifications'],
            flextimeConfig: $extended['flextimeConfig'],
            remoteWorkAllowed: $extended['remoteWorkAllowed'],
            defaultDistributionMode: $extended['defaultDistributionMode'],
            defaultFixedWeekdayHours: $extended['defaultFixedWeekdayHours'],
            shiftTimeTemplates: $extended['shiftTimeTemplates'],
            isScheduledInRoster: $extended['isScheduledInRoster'],
            defaultFlexibleDailyHourPool: $extended['defaultFlexibleDailyHourPool'],
        );
    }

    private static function normalizeIsoDate(?string $isoDate): ?string
    {
        $parsed = self::toDateImmutable($isoDate);

        return $parsed?->format('Y-m-d');
    }

    private static function toDateImmutable(?string $isoDate): ?\DateTimeImmutable
    {
        if ($isoDate === null) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);

        return $parsed !== false ? $parsed : null;
    }
}
