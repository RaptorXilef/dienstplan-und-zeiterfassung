<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Identity\StaffHomeFacilityInfo;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\DatabaseFieldEncryptorInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineStaffHomeFacilityLookup implements StaffHomeFacilityLookupInterface, ResetInterface
{
    /**
     * @var array<string, StaffHomeFacilityInfo|null>
     */
    private array $cache = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly ?DatabaseFieldEncryptorInterface $fieldEncryptor = null,
    ) {
    }

    public function findByStaffId(StaffId $staffId): ?StaffHomeFacilityInfo
    {
        $key = $staffId->toString();
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $row = $this->connection->fetchAssociative(
            'SELECT sm.facility_id, sm.extended_profile_json, f.carrier_id '
            .'FROM staff_members sm '
            .'LEFT JOIN facility f ON f.id = sm.facility_id '
            .'WHERE sm.staff_id = :staffId '
            .'ORDER BY sm.planning_year DESC '
            .'LIMIT 1',
            ['staffId' => $key],
        );

        if (!is_array($row) || !is_string($row['facility_id'] ?? null)) {
            $this->cache[$key] = null;

            return null;
        }

        $carrierIdRaw = $row['carrier_id'] ?? null;
        $carrierId = is_string($carrierIdRaw) && $carrierIdRaw !== ''
            ? CarrierId::fromString($carrierIdRaw)
            : null;

        $isScheduledInRoster = true;
        $extendedRaw = $row['extended_profile_json'] ?? null;
        if (is_string($extendedRaw) && $extendedRaw !== '') {
            try {
                $decrypted = $this->fieldEncryptor !== null
                    ? $this->fieldEncryptor->decryptNullableString($extendedRaw)
                    : $extendedRaw;
                if (is_string($decrypted) && $decrypted !== '') {
                    $decoded = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded) && array_key_exists('is_scheduled_in_roster', $decoded) && is_bool($decoded['is_scheduled_in_roster'])) {
                        $isScheduledInRoster = $decoded['is_scheduled_in_roster'];
                    }
                }
            } catch (\Throwable) {
                $isScheduledInRoster = true;
            }
        }

        $info = new StaffHomeFacilityInfo(
            facilityId: FacilityId::fromString($row['facility_id']),
            carrierId: $carrierId,
            isScheduledInRoster: $isScheduledInRoster,
        );

        $this->cache[$key] = $info;

        return $info;
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }
}
