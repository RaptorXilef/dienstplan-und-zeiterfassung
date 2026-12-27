<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Infrastructure\Persistence\DoctrineSystemSecuritySettingsRepository;
use App\Identity\Infrastructure\Persistence\Entity\SystemSecuritySettingsEntity;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Service\ResetInterface;

final class DoctrineSystemSecuritySettingsRepositoryTest extends TestCase
{
    public function testMemoizesExistingSingletonInvalidatesOnSaveAndResets(): void
    {
        $initial = new SystemSecuritySettingsEntity(allowUserTotpOverride: true);
        $updated = new SystemSecuritySettingsEntity(allowUserTotpOverride: false);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(3))
            ->method('find')
            ->with(SystemSecuritySettingsEntity::class, SystemSecuritySettingsEntity::SINGLETON_ID)
            ->willReturnOnConsecutiveCalls($initial, $updated, $updated);
        $entityManager->expects(self::once())->method('persist')->with($updated);
        $entityManager->expects(self::once())->method('flush');

        $repository = new DoctrineSystemSecuritySettingsRepository($entityManager);

        // Repeated reads within the same request execute find() only once.
        self::assertSame($initial, $repository->get());
        self::assertSame($initial, $repository->get());

        // Saving invalidates cache immediately (read-after-write sees fresh data).
        $repository->save($updated);
        self::assertSame($updated, $repository->get());
        self::assertSame($updated, $repository->get());

        // ResetInterface::reset() clears memoized state.
        $this->invokeResetInterface($repository);
        self::assertSame($updated, $repository->get());
    }

    private function invokeResetInterface(ResetInterface $service): void
    {
        $service->reset();
    }

    public function testMemoizesNullSingletonWithoutRequeryingAndReturnsFreshDefaults(): void
    {
        $persisted = new SystemSecuritySettingsEntity(allowUserTotpOverride: false);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(2))
            ->method('find')
            ->with(SystemSecuritySettingsEntity::class, SystemSecuritySettingsEntity::SINGLETON_ID)
            ->willReturnOnConsecutiveCalls(null, $persisted);

        $repository = new DoctrineSystemSecuritySettingsRepository($entityManager);

        $firstDefault = $repository->get();
        $secondDefault = $repository->get();

        // Both calls return fresh unmanaged default entities while hitting DB only once.
        self::assertNotSame($firstDefault, $secondDefault);
        self::assertTrue($firstDefault->isAllowUserTotpOverride());
        self::assertTrue($secondDefault->isAllowUserTotpOverride());

        // Doctrine onClear invalidates the cached null miss.
        $repository->onClear();
        self::assertSame($persisted, $repository->get());
    }
}
