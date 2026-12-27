<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SystemSecuritySettingsEntity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineSystemSecuritySettingsRepository implements SystemSecuritySettingsRepositoryInterface, ResetInterface
{
    private ?int $cachedRequestObjectId = null;
    private bool $loaded = false;
    private ?SystemSecuritySettingsEntity $cached = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function get(): SystemSecuritySettingsEntity
    {
        $cacheActive = $this->isRequestCacheActive();
        if ($cacheActive && $this->loaded) {
            return $this->cached ?? new SystemSecuritySettingsEntity();
        }

        $existing = $this->entityManager->find(
            SystemSecuritySettingsEntity::class,
            SystemSecuritySettingsEntity::SINGLETON_ID,
        );

        if ($cacheActive) {
            $this->cached = $existing;
            $this->loaded = true;
        }

        return $existing ?? new SystemSecuritySettingsEntity();
    }

    public function save(SystemSecuritySettingsEntity $settings): void
    {
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
        $this->reset();
    }

    public function reset(): void
    {
        $this->cachedRequestObjectId = null;
        $this->loaded = false;
        $this->cached = null;
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    private function isRequestCacheActive(): bool
    {
        if ($this->requestStack === null) {
            return true;
        }

        $request = $this->requestStack->getCurrentRequest();
        $requestObjectId = $request !== null ? spl_object_id($request) : null;
        if ($requestObjectId !== $this->cachedRequestObjectId) {
            $this->reset();
            $this->cachedRequestObjectId = $requestObjectId;
        }

        return $requestObjectId !== null;
    }
}
