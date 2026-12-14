<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageFacilityTypes;

use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class CreateFacilityTypeHandler
{
    public function __construct(
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
        private IdGeneratorInterface $idGenerator,
    ) {
    }

    public function handle(CreateFacilityTypeCommand $command): FacilityTypeEntity
    {
        $this->facilityTypeRepository->ensureDefaultsSeeded();

        $rawCode = $command->code !== null && trim($command->code) !== ''
            ? FacilityTypeEntity::normalizeCode($command->code)
            : FacilityTypeEntity::generateCodeFromName($command->name);

        if ($this->facilityTypeRepository->findByCode($rawCode) !== null) {
            throw new \InvalidArgumentException(sprintf('Ein Einrichtungstyp mit dem Code "%s" existiert bereits.', $rawCode));
        }

        $sortOrder = $command->sortOrder;
        if ($sortOrder <= 0) {
            $maxSort = 0;
            foreach ($this->facilityTypeRepository->findAllOrdered() as $existing) {
                if ($existing->getSortOrder() > $maxSort) {
                    $maxSort = $existing->getSortOrder();
                }
            }
            $sortOrder = $maxSort + 1;
        }

        $entity = new FacilityTypeEntity(
            id: $this->idGenerator->generateUuidV7(),
            code: $rawCode,
            name: $command->name,
            sortOrder: $sortOrder,
            isDefault: false,
        );

        $this->facilityTypeRepository->save($entity);

        return $entity;
    }
}
