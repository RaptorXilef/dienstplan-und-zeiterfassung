<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Facility\Application\CreateFacility\CreateFacilityCommand;
use App\Facility\Application\CreateFacility\CreateFacilityHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class DatabaseWebTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    protected function createCarrier(string $name): CarrierEntity
    {
        /** @var CreateCarrierHandler $handler */
        $handler = static::getContainer()->get(CreateCarrierHandler::class);

        return $handler->handle(new CreateCarrierCommand($name));
    }

    protected function createFacility(
        string $name,
        FacilityType $type = FacilityType::Kita,
        int $planningYear = 2026,
        FacilityStorageMode $storageMode = FacilityStorageMode::Database,
        ?CarrierId $carrierId = null,
    ): FacilityEntity {
        /** @var CreateFacilityHandler $handler */
        $handler = static::getContainer()->get(CreateFacilityHandler::class);

        return $handler->handle(new CreateFacilityCommand(
            name: $name,
            type: $type,
            planningYear: $planningYear,
            storageMode: $storageMode,
            carrierId: $carrierId,
        ));
    }

    /**
     * @param list<AreaId>     $allowedAreaIds
     * @param list<Permission> $delegatedPermissions
     */
    protected function createUser(
        string $email,
        string $displayName,
        string $plainPassword,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?StaffId $linkedStaffId = null,
        array $allowedAreaIds = [],
        bool $isActive = true,
        ?CarrierId $carrierId = null,
        ?string $permissionGroupId = null,
        array $delegatedPermissions = [],
    ): UserEntity {
        /** @var CreateUserHandler $handler */
        $handler = static::getContainer()->get(CreateUserHandler::class);

        return $handler->handle(new CreateUserCommand(
            email: $email,
            displayName: $displayName,
            plainPassword: $plainPassword,
            role: $role,
            facilityId: $facilityId,
            linkedStaffId: $linkedStaffId,
            allowedAreaIds: $allowedAreaIds,
            isActive: $isActive,
            carrierId: $carrierId,
            permissionGroupId: $permissionGroupId,
            delegatedPermissions: $delegatedPermissions,
        ));
    }

    protected function submitLoginForm(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Anmelden')->form([
            '_username' => $email,
            '_password' => $password,
        ]);

        $this->client->submit($form);
    }
}
