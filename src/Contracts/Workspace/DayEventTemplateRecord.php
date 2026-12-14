<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class DayEventTemplateRecord
{
    public const string CODE_SPRINGEN = 'springen';
    public const string CODE_MPA = 'mpa';
    public const string CODE_HOMEOFFICE = 'homeoffice';
    public const string CODE_ELTERNGESPRAECH = 'elterngespraech';
    public const string CODE_ETAGENBESPRECHUNG = 'etagenbesprechung';
    public const string CODE_DIENSTBERATUNG = 'dienstberatung';
    public const string CODE_JOUR_FIXE = 'jour_fixe';
    public const string CODE_INDIVIDUELLE_NOTIZ = 'individuelle_notiz';

    /** @var list<array{defaultId: string, code: string, name: string, countsInGroupCoverage: bool, requiresTargetArea: bool, allowEmployeeSelfEntry: bool, supportsPrivateNote: bool, sortOrder: int}> */
    private const array DEFAULT_DEFINITIONS = [
        [
            'defaultId' => '01950000-0000-7000-8100-000000000001',
            'code' => self::CODE_SPRINGEN,
            'name' => 'Aushelfen / Springen',
            'countsInGroupCoverage' => true,
            'requiresTargetArea' => true,
            'allowEmployeeSelfEntry' => true,
            'supportsPrivateNote' => false,
            'sortOrder' => 10,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000002',
            'code' => self::CODE_MPA,
            'name' => 'MPA (Mittelbare paed. Arbeit)',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => false,
            'sortOrder' => 20,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000003',
            'code' => self::CODE_HOMEOFFICE,
            'name' => 'Homeoffice',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => false,
            'sortOrder' => 30,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000004',
            'code' => self::CODE_ELTERNGESPRAECH,
            'name' => 'Elterngespraech',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => true,
            'supportsPrivateNote' => true,
            'sortOrder' => 40,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000005',
            'code' => self::CODE_ETAGENBESPRECHUNG,
            'name' => 'Etagenbesprechung',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => false,
            'sortOrder' => 50,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000006',
            'code' => self::CODE_DIENSTBERATUNG,
            'name' => 'Dienstberatung',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => false,
            'sortOrder' => 60,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000007',
            'code' => self::CODE_JOUR_FIXE,
            'name' => 'Jour-Fixe',
            'countsInGroupCoverage' => false,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => false,
            'sortOrder' => 70,
        ],
        [
            'defaultId' => '01950000-0000-7000-8100-000000000008',
            'code' => self::CODE_INDIVIDUELLE_NOTIZ,
            'name' => 'Individuelle Notiz',
            'countsInGroupCoverage' => true,
            'requiresTargetArea' => false,
            'allowEmployeeSelfEntry' => false,
            'supportsPrivateNote' => true,
            'sortOrder' => 80,
        ],
    ];

    public string $id;
    public string $code;
    public string $name;

    public function __construct(
        string $id,
        string $code,
        string $name,
        public bool $countsInGroupCoverage,
        public bool $requiresTargetArea = false,
        public bool $allowEmployeeSelfEntry = false,
        public bool $supportsPrivateNote = false,
        public int $sortOrder = 0,
        public bool $isActive = true,
    ) {
        $trimmedId = trim($id);
        $trimmedCode = strtolower(trim($code));
        $trimmedName = trim($name);

        if ($trimmedId === '') {
            throw new \InvalidArgumentException('Day event template id must not be empty.');
        }

        if ($trimmedCode === '') {
            throw new \InvalidArgumentException('Day event template code must not be empty.');
        }

        if ($trimmedName === '') {
            throw new \InvalidArgumentException('Day event template name must not be empty.');
        }

        $this->id = $trimmedId;
        $this->code = $trimmedCode;
        $this->name = $trimmedName;
    }

    /**
     * @param callable(): string $idFactory
     *
     * @return list<self>
     */
    public static function defaultTemplates(callable $idFactory): array
    {
        $templates = [];
        foreach (self::DEFAULT_DEFINITIONS as $definition) {
            $templates[] = new self(
                id: $idFactory(),
                code: $definition['code'],
                name: $definition['name'],
                countsInGroupCoverage: $definition['countsInGroupCoverage'],
                requiresTargetArea: $definition['requiresTargetArea'],
                allowEmployeeSelfEntry: $definition['allowEmployeeSelfEntry'],
                supportsPrivateNote: $definition['supportsPrivateNote'],
                sortOrder: $definition['sortOrder'],
                isActive: true,
            );
        }

        return $templates;
    }

    /**
     * Deterministic default templates for read-only fallback when a workspace has not stored templates yet.
     *
     * @return list<self>
     */
    public static function deterministicDefaults(): array
    {
        $templates = [];
        foreach (self::DEFAULT_DEFINITIONS as $definition) {
            $templates[] = new self(
                id: $definition['defaultId'],
                code: $definition['code'],
                name: $definition['name'],
                countsInGroupCoverage: $definition['countsInGroupCoverage'],
                requiresTargetArea: $definition['requiresTargetArea'],
                allowEmployeeSelfEntry: $definition['allowEmployeeSelfEntry'],
                supportsPrivateNote: $definition['supportsPrivateNote'],
                sortOrder: $definition['sortOrder'],
                isActive: true,
            );
        }

        return $templates;
    }

    /**
     * @return array<string, mixed>
     */
    public function toViewArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'countsInGroupCoverage' => $this->countsInGroupCoverage,
            'requiresTargetArea' => $this->requiresTargetArea,
            'allowEmployeeSelfEntry' => $this->allowEmployeeSelfEntry,
            'supportsPrivateNote' => $this->supportsPrivateNote,
            'sortOrder' => $this->sortOrder,
            'isActive' => $this->isActive,
        ];
    }
}
