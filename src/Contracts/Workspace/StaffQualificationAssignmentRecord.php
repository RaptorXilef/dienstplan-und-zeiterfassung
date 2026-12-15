<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\Contracts\Facility\CustomQualificationDefinition;

final readonly class StaffQualificationAssignmentRecord
{
    public string $code;
    public string $label;
    public ?string $specialization;

    public function __construct(
        string $code,
        string $label,
        ?string $specialization = null,
        public bool $countsAsQualifiedSpecialist = false,
    ) {
        $normalizedCode = CustomQualificationDefinition::normalizeCode($code);
        if ($normalizedCode === '') {
            throw new \InvalidArgumentException('Qualifikations-Code darf nicht leer sein.');
        }

        $trimmedLabel = trim($label);
        if ($trimmedLabel === '' || mb_strlen($trimmedLabel) > 120) {
            throw new \InvalidArgumentException('Bezeichnung einer Qualifikation muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $trimmedSpecialization = $specialization !== null ? trim($specialization) : null;
        if ($trimmedSpecialization === '') {
            $trimmedSpecialization = null;
        }
        if ($trimmedSpecialization !== null && mb_strlen($trimmedSpecialization) > 80) {
            throw new \InvalidArgumentException('Fachrichtung darf maximal 80 Zeichen lang sein.');
        }

        $this->code = $normalizedCode;
        $this->label = $trimmedLabel;
        $this->specialization = $trimmedSpecialization;
    }

    public static function fromEducationStatus(
        EducationStatus $status,
        ?string $specialization = null,
        ?bool $countsAsQualifiedSpecialist = null,
    ): self {
        return new self(
            code: $status->value,
            label: $status->label(),
            specialization: $specialization,
            countsAsQualifiedSpecialist: $countsAsQualifiedSpecialist ?? $status->defaultCountsAsQualifiedSpecialist(),
        );
    }

    public static function fromCustomDefinition(
        CustomQualificationDefinition $definition,
        ?string $specialization = null,
    ): self {
        return new self(
            code: $definition->code,
            label: $definition->name,
            specialization: $specialization,
            countsAsQualifiedSpecialist: $definition->defaultCountsAsQualifiedSpecialist,
        );
    }

    public function formattedLabel(): string
    {
        if ($this->specialization === null) {
            return $this->label;
        }

        return sprintf('%s (%s)', $this->label, $this->specialization);
    }
}
