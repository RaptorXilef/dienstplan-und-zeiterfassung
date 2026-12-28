<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Persistence;

use App\Contracts\Security\DatabaseFieldEncryptorInterface;
use App\Contracts\Security\EncryptedField;
use App\Contracts\Security\SecretEncryptorInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;

#[AsDoctrineListener(event: Events::postLoad)]
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class DoctrineEncryptedFieldListener
{
    /**
     * @var array<class-string, list<\ReflectionProperty>>
     */
    private array $propertyCache = [];

    /**
     * @var list<array{entity: object, property: \ReflectionProperty, plaintext: string}>
     */
    private array $pendingRestore = [];

    public function __construct(
        private readonly DatabaseFieldEncryptorInterface $fieldEncryptor,
        private readonly SecretEncryptorInterface $secretEncryptor,
    ) {
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        $entity = $args->getObject();
        $entityManager = $args->getObjectManager();
        $properties = $this->encryptedPropertiesFor($entityManager, $entity);
        if ($properties === []) {
            return;
        }

        $uow = $entityManager->getUnitOfWork();
        $oid = spl_object_id($entity);

        foreach ($properties as $property) {
            if (!$property->isInitialized($entity)) {
                continue;
            }

            $rawValue = $property->getValue($entity);
            if (!is_string($rawValue) || $rawValue === '') {
                continue;
            }

            $plaintext = $this->fieldEncryptor->decryptString($rawValue);
            $property->setValue($entity, $plaintext);
            $uow->setOriginalEntityProperty($oid, $property->getName(), $plaintext);
        }
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $uow = $entityManager->getUnitOfWork();
        $this->pendingRestore = [];

        try {
            foreach ($uow->getScheduledEntityInsertions() as $entity) {
                $properties = $this->encryptedPropertiesFor($entityManager, $entity);
                if ($properties === []) {
                    continue;
                }

                $changed = false;
                foreach ($properties as $property) {
                    if (!$property->isInitialized($entity)) {
                        continue;
                    }

                    $value = $property->getValue($entity);
                    if (!is_string($value) || $value === '') {
                        continue;
                    }

                    $ciphertext = $this->secretEncryptor->encrypt($value);
                    if ($ciphertext === $value) {
                        continue;
                    }

                    $this->pendingRestore[] = [
                        'entity' => $entity,
                        'property' => $property,
                        'plaintext' => $value,
                    ];
                    $property->setValue($entity, $ciphertext);
                    $changed = true;
                }

                if ($changed) {
                    $uow->recomputeSingleEntityChangeSet($entityManager->getClassMetadata($entity::class), $entity);
                }
            }

            foreach ($uow->getScheduledEntityUpdates() as $entity) {
                $properties = $this->encryptedPropertiesFor($entityManager, $entity);
                if ($properties === []) {
                    continue;
                }

                $changeSet = $uow->getEntityChangeSet($entity);
                $changed = false;
                foreach ($properties as $property) {
                    if (!array_key_exists($property->getName(), $changeSet)) {
                        continue;
                    }

                    if (!$property->isInitialized($entity)) {
                        continue;
                    }

                    $value = $property->getValue($entity);
                    if (!is_string($value) || $value === '') {
                        continue;
                    }

                    $ciphertext = $this->secretEncryptor->encrypt($value);
                    if ($ciphertext === $value) {
                        continue;
                    }

                    $this->pendingRestore[] = [
                        'entity' => $entity,
                        'property' => $property,
                        'plaintext' => $value,
                    ];
                    $property->setValue($entity, $ciphertext);
                    $changed = true;
                }

                if ($changed) {
                    $uow->recomputeSingleEntityChangeSet($entityManager->getClassMetadata($entity::class), $entity);
                }
            }
        } catch (\Throwable $exception) {
            $this->restorePlaintexts($uow);

            throw $exception;
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->restorePlaintexts($args->getObjectManager()->getUnitOfWork());
    }

    public function onClear(): void
    {
        $this->pendingRestore = [];
    }

    private function restorePlaintexts(UnitOfWork $uow): void
    {
        if ($this->pendingRestore === []) {
            return;
        }

        $items = $this->pendingRestore;
        $this->pendingRestore = [];

        foreach ($items as $item) {
            $entity = $item['entity'];
            $property = $item['property'];
            $plaintext = $item['plaintext'];

            $property->setValue($entity, $plaintext);
            $uow->setOriginalEntityProperty(spl_object_id($entity), $property->getName(), $plaintext);
        }
    }

    /**
     * @return list<\ReflectionProperty>
     */
    private function encryptedPropertiesFor(EntityManagerInterface $entityManager, object $entity): array
    {
        $realClassName = $entityManager->getClassMetadata($entity::class)->getName();
        if (isset($this->propertyCache[$realClassName])) {
            return $this->propertyCache[$realClassName];
        }

        $reflectionClass = new \ReflectionClass($realClassName);
        $encryptedProperties = [];
        foreach ($reflectionClass->getProperties() as $property) {
            if ($property->getAttributes(EncryptedField::class) !== []) {
                $encryptedProperties[] = $property;
            }
        }

        $this->propertyCache[$realClassName] = $encryptedProperties;

        return $encryptedProperties;
    }
}
