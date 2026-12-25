<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\EmailChangeTokenPolicy;
use App\Identity\Domain\LastSuperAdminProtectionException;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class IdentityDomainHardeningTest extends TestCase
{
    public function testEmailChangeTokenPolicyEnforcesFormatTtlAndTimingSafeMatching(): void
    {
        $policy = new EmailChangeTokenPolicy();
        $raw = $policy->generateRawToken();

        self::assertSame(EmailChangeTokenPolicy::RAW_TOKEN_HEX_LENGTH, strlen($raw));
        self::assertTrue($policy->isValidRawTokenFormat($raw));
        self::assertTrue($policy->isValidRawTokenFormat('  '.$raw.'  '));
        self::assertFalse($policy->isValidRawTokenFormat(strtoupper($raw)));
        self::assertFalse($policy->isValidRawTokenFormat(substr($raw, 0, 63)));
        self::assertFalse($policy->isValidRawTokenFormat($raw.'a'));
        self::assertFalse($policy->isValidRawTokenFormat(str_repeat('g', 64)));

        $hash = $policy->hashToken($raw);
        self::assertSame(64, strlen($hash));
        self::assertSame($hash, $policy->hashToken('  '.$raw."\n"));
        self::assertTrue($policy->hashesMatch($hash, hash('sha256', $raw)));
        self::assertFalse($policy->hashesMatch($hash, hash('sha256', str_repeat('0', 64))));

        $now = new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC'));
        $expiresAt = $policy->calculateExpiresAt($now);
        self::assertSame('2026-06-16 10:00:00', $expiresAt->format('Y-m-d H:i:s'));
        self::assertFalse($policy->isExpired($expiresAt, $expiresAt->modify('-1 second')));
        self::assertTrue($policy->isExpired($expiresAt, $expiresAt));
        self::assertTrue($policy->isExpired($expiresAt, $expiresAt->modify('+1 second')));
    }

    public function testSecurityAuditActionProvidesLabelsAndEesActionSubset(): void
    {
        $values = [];
        foreach (SecurityAuditAction::cases() as $action) {
            $values[] = $action->value;
            $label = $action->label();
            self::assertNotSame('', trim($label));
        }

        self::assertCount(count(array_unique($values)), $values);

        $eesValues = SecurityAuditAction::eesActionValues();
        self::assertCount(5, $eesValues);
        self::assertContains(SecurityAuditAction::TimesheetSigned->value, $eesValues);
        self::assertContains(SecurityAuditAction::TimesheetModifiedAfterSignature->value, $eesValues);
        self::assertContains(SecurityAuditAction::FacilityEesVisibilityUpdated->value, $eesValues);
    }

    public function testUserManagementPolicyHandlesInactiveActorsEmailChangesAndRegionalScopes(): void
    {
        $carrierId = CarrierId::fromString('019c0000-0000-7000-8000-000000000001');
        $otherCarrierId = CarrierId::fromString('019c0000-0000-7000-8000-000000000002');
        $fac1 = new FacilitySummary(FacilityId::fromString('019c0000-0000-7000-8000-000000000011'), 'Kita A', 'kita', 2026, carrierId: $carrierId);
        $fac2 = new FacilitySummary(FacilityId::fromString('019c0000-0000-7000-8000-000000000012'), 'Kita B', 'kita', 2026, carrierId: $carrierId);
        $standaloneFac = new FacilitySummary(FacilityId::fromString('019c0000-0000-7000-8000-000000000013'), 'Kita Frei', 'kita', 2026, carrierId: null);

        $inactiveSuperAdmin = $this->makeUser('019c0000-0000-7000-8000-000000000101', UserRole::SuperAdmin, isActive: false);
        $superAdmin = $this->makeUser('019c0000-0000-7000-8000-000000000102', UserRole::SuperAdmin);
        $admin = $this->makeUser('019c0000-0000-7000-8000-000000000103', UserRole::Admin);
        $carrier = $this->makeUser('019c0000-0000-7000-8000-000000000104', UserRole::Carrier, carrierId: $carrierId);
        $regional = $this->makeUser('019c0000-0000-7000-8000-000000000105', UserRole::RegionalLead, carrierId: $carrierId);
        $otherRegional = $this->makeUser('019c0000-0000-7000-8000-000000000106', UserRole::RegionalLead, carrierId: $otherCarrierId);
        $leitung = $this->makeUser('019c0000-0000-7000-8000-000000000107', UserRole::Leitung, facilityId: $fac1->id);
        $mitarbeiter = $this->makeUser('019c0000-0000-7000-8000-000000000108', UserRole::Mitarbeiter, facilityId: $fac1->id);
        $mitarbeiterFac2 = $this->makeUser('019c0000-0000-7000-8000-000000000109', UserRole::Mitarbeiter, facilityId: $fac2->id);
        $mitarbeiterStandalone = $this->makeUser('019c0000-0000-7000-8000-000000000110', UserRole::Mitarbeiter, facilityId: $standaloneFac->id);

        $scopeLookup = new readonly class($regional->getId(), $fac1->id) implements RegionalLeadScopeLookupInterface {
            public function __construct(
                private UserId $regionalId,
                private FacilityId $assignedFacId,
            ) {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return $userId->equals($this->regionalId) ? [$this->assignedFacId] : [];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $userId->equals($this->regionalId) && $facilityId->equals($this->assignedFacId);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };

        $policy = new UserManagementPolicy($scopeLookup);
        $policyNoScope = new UserManagementPolicy(null);

        self::assertSame([], $policy->creatableRolesFor($inactiveSuperAdmin));
        self::assertFalse($policy->canManageTargetRole($inactiveSuperAdmin, UserRole::Mitarbeiter));
        self::assertFalse($policy->canManageTargetRole($admin, UserRole::Admin));
        self::assertFalse($policy->canManageTargetRole($admin, UserRole::SuperAdmin));
        self::assertTrue($policy->canManageTargetRole($admin, UserRole::Carrier));
        self::assertTrue($policy->canManageTargetRole($carrier, UserRole::RegionalLead));
        self::assertFalse($policy->canManageTargetRole($regional, UserRole::RegionalLead));
        self::assertFalse($policy->canManageUser($mitarbeiter, $mitarbeiter, $fac1));

        // Carrier managing regional & standalone facilities
        self::assertTrue($policy->canManageUser($carrier, $regional));
        self::assertFalse($policy->canManageUser($carrier, $otherRegional));
        self::assertFalse($policy->canManageUser($carrier, $mitarbeiter, null));
        self::assertFalse($policy->canManageUser($carrier, $mitarbeiterStandalone, $standaloneFac));

        // RegionalLead managing assigned vs unassigned vs missing lookup
        self::assertTrue($policy->canManageUser($regional, $mitarbeiter, $fac1));
        self::assertFalse($policy->canManageUser($regional, $mitarbeiterFac2, $fac2));
        self::assertFalse($policy->canManageUser($regional, $mitarbeiter, null));
        self::assertFalse($policyNoScope->canManageUser($regional, $mitarbeiter, $fac1));

        // Email change rules
        self::assertFalse($policy->canChangeUserEmail($carrier, $mitarbeiter, $fac1));
        self::assertTrue($policy->canChangeUserEmail($superAdmin, $mitarbeiter, $fac1));

        $anonymized = $this->makeUser('019c0000-0000-7000-8000-000000000111', UserRole::Mitarbeiter, facilityId: $fac1->id);
        $anonymized->anonymizeForRetention('anon@example.invalid', 'Anonymisiert', 'unusable', new \DateTimeImmutable('2026-06-01 00:00:00', new \DateTimeZone('UTC')));
        self::assertFalse($policy->canChangeUserEmail($superAdmin, $anonymized, $fac1));

        // Delegatable permissions grantable by actor
        self::assertSame([], $policy->delegatablePermissionsGrantableByActor($mitarbeiter, UserRole::Mitarbeiter));
        self::assertNotEmpty($policy->delegatablePermissionsGrantableByActor($superAdmin, UserRole::Carrier));
        self::assertSame([], $policy->delegatablePermissionsGrantableByActor($carrier, UserRole::Carrier));

        // Scope ownership failures for RegionalLead, Carrier, Leitung
        try {
            $policy->assertCanCreateUser($carrier, UserRole::RegionalLead, $otherCarrierId, null);
            self::fail('Expected PrivilegeEscalationException for carrier managing foreign regional lead.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanCreateUser($carrier, UserRole::Mitarbeiter, null, $standaloneFac);
            self::fail('Expected PrivilegeEscalationException for carrier managing standalone facility.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanCreateUser($regional, UserRole::Mitarbeiter, null, $fac2);
            self::fail('Expected PrivilegeEscalationException for regional lead managing unassigned facility.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanCreateUser($leitung, UserRole::Mitarbeiter, null, $fac2);
            self::fail('Expected PrivilegeEscalationException for leitung managing foreign facility.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        // Permission group checks
        $group = new PermissionGroupEntity('019c0000-0000-7000-8000-000000000201', 'grp_plan', 'Planer Gruppe', null, UserRole::Planer, [Permission::ScheduleViewPublic]);
        try {
            $policy->assertCanAssignPermissionGroup($carrier, UserRole::Planer, $group);
            self::fail('Expected PrivilegeEscalationException for non-admin assigning permission group.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanAssignPermissionGroup($superAdmin, UserRole::Mitarbeiter, $group);
            self::fail('Expected InvalidArgumentException for target role mismatch.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // Anonymized & self & last SuperAdmin guards
        try {
            $policy->assertCanModifyUser($superAdmin, $anonymized, $fac1, UserRole::Mitarbeiter, null, $fac1, [], null, 2);
            self::fail('Expected InvalidArgumentException when modifying anonymized user.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanToggleActive($superAdmin, $anonymized, $fac1, true, 2);
            self::fail('Expected InvalidArgumentException when toggling anonymized user.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanToggleActive($superAdmin, $superAdmin, null, false, 2);
            self::fail('Expected InvalidArgumentException when deactivating self.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $otherSuperAdmin = $this->makeUser('019c0000-0000-7000-8000-000000000199', UserRole::SuperAdmin);
        try {
            $policy->assertCanModifyUser($superAdmin, $otherSuperAdmin, null, UserRole::Admin, null, null, [], null, 1);
            self::fail('Expected LastSuperAdminProtectionException on role downgrade.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanToggleActive($superAdmin, $otherSuperAdmin, null, false, 1);
            self::fail('Expected LastSuperAdminProtectionException on deactivation.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanDeleteUser($superAdmin, $superAdmin, null, 2);
            self::fail('Expected InvalidArgumentException on self-delete.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanDeleteUser($superAdmin, $otherSuperAdmin, null, 1);
            self::fail('Expected LastSuperAdminProtectionException on deleting last active SuperAdmin.');
        } catch (LastSuperAdminProtectionException) {
            self::addToAssertionCount(1);
        }
    }

    private function makeUser(
        string $id,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        bool $isActive = true,
    ): UserEntity {
        return new UserEntity(
            id: UserId::fromString($id),
            email: sprintf('%s@example.test', substr($id, -4)),
            displayName: 'User '.$role->value,
            passwordHash: 'hashed-password',
            role: $role,
            facilityId: $facilityId,
            carrierId: $carrierId,
            isActive: $isActive,
        );
    }
}
