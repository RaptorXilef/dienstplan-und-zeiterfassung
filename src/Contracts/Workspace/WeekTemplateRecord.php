<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class WeekTemplateRecord
{
    public string $id;
    public string $name;
    public string $description;

    /**
     * @var list<EmployeeWeekRecord>
     */
    public array $rows;

    /**
     * @param list<EmployeeWeekRecord> $rows
     */
    public function __construct(
        string $id,
        string $name,
        string $description = '',
        array $rows = [],
    ) {
        $trimmedId = trim($id);
        if ($trimmedId === '' || strlen($trimmedId) > 36) {
            throw new \InvalidArgumentException('Vorlagen-ID muss zwischen 1 und 36 Zeichen lang sein.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || mb_strlen($trimmedName) > 120) {
            throw new \InvalidArgumentException('Vorlagenname muss zwischen 1 und 120 Zeichen lang sein.');
        }

        $trimmedDescription = trim($description);
        if (mb_strlen($trimmedDescription) > 500) {
            throw new \InvalidArgumentException('Beschreibung darf maximal 500 Zeichen lang sein.');
        }

        $this->id = $trimmedId;
        $this->name = $trimmedName;
        $this->description = $trimmedDescription;
        $this->rows = $rows;
    }
}
