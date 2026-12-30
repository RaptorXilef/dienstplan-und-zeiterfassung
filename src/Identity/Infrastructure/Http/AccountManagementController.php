<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\DeleteUser\DeleteUserCommand;
use App\Identity\Application\DeleteUser\DeleteUserHandler;
use App\Identity\Application\Mfa\ResetUserMfaCommand;
use App\Identity\Application\Mfa\ResetUserMfaHandler;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\PromoteUser\PromoteUserCommand;
use App\Identity\Application\PromoteUser\PromoteUserHandler;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveCommand;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveHandler;
use App\Identity\Application\UpdateUser\UpdateUserCommand;
use App\Identity\Application\UpdateUser\UpdateUserHandler;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\LastSuperAdminProtectionException;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AccountManagementController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly UserRepositoryInterface $userRepository,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CarrierDirectoryInterface $carrierDirectory,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly PermissionGroupRepositoryInterface $permissionGroupRepository,
        private readonly CreateUserHandler $createUserHandler,
        private readonly UpdateUserHandler $updateUserHandler,
        private readonly ToggleUserActiveHandler $toggleUserActiveHandler,
        private readonly DeleteUserHandler $deleteUserHandler,
        private readonly ResetUserMfaHandler $resetUserMfaHandler,
        private readonly PromoteUserHandler $promoteUserHandler,
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly AvatarStorageService $avatarStorage,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly ClockInterface $clock,
        private readonly UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private readonly MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
        private readonly AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
        private readonly ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    #[Route('/accounts', name: 'app_identity_users_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $requestedFacilityParam = $request->query->get('facility');
        $selectedFacilityId = null;

        if (is_string($requestedFacilityParam) && trim($requestedFacilityParam) !== '') {
            $selectedFacilityId = $this->parseFacilityId($requestedFacilityParam);
        }

        $carriers = [];
        $carrierNamesById = [];
        /** @var array<string, CarrierSummary> $carriersById */
        $carriersById = [];
        foreach ($this->carrierDirectory->findAllSummaries() as $carrier) {
            $carrierNamesById[$carrier->id->toString()] = $carrier->name;
            $carriersById[$carrier->id->toString()] = $carrier;
            if ($actor->isSystemAdmin()) {
                $carriers[] = $carrier;
            }
        }

        if ($actor->isSystemAdmin()) {
            $facilities = $this->facilityDirectory->findAllSummaries();
            $users = $selectedFacilityId !== null
                ? $this->userRepository->findByFacilityId($selectedFacilityId)
                : $this->userRepository->findAllOrdered();
            $areas = $selectedFacilityId !== null
                ? $this->facilityDirectory->findAreasByFacilityId($selectedFacilityId)
                : [];
        } elseif ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null) {
                throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung.');
            }

            $facilities = $this->facilityDirectory->findSummariesByCarrierId($actorCarrierId);
            $facilityIds = array_map(static fn (FacilitySummary $summary): FacilityId => $summary->id, $facilities);

            if ($selectedFacilityId !== null) {
                $selectedSummary = $this->facilityDirectory->findSummaryById($selectedFacilityId);
                if ($selectedSummary === null || $selectedSummary->carrierId === null || !$selectedSummary->carrierId->equals($actorCarrierId)) {
                    throw new AccessDeniedHttpException('Kein Zugriff auf Benutzerkonten dieser Einrichtung.');
                }

                $this->denyAccessUnlessGranted(
                    Permission::AccountManageFacilityUsers->value,
                    FacilityAccessSubject::fromSummary($selectedSummary),
                );
                $users = $this->userRepository->findByFacilityId($selectedFacilityId);
                $areas = $this->facilityDirectory->findAreasByFacilityId($selectedFacilityId);
            } else {
                $facilityUsers = $this->userRepository->findByFacilityIds($facilityIds);
                $regionalLeadUsers = array_values(array_filter(
                    $this->userRepository->findByCarrierId($actorCarrierId),
                    static fn (UserEntity $user): bool => $user->highestRole() === UserRole::RegionalLead,
                ));
                $merged = [];
                foreach ([...$regionalLeadUsers, ...$facilityUsers] as $user) {
                    $merged[$user->getIdString()] = $user;
                }
                $users = array_values($merged);
                usort(
                    $users,
                    static fn (UserEntity $a, UserEntity $b): int => strcasecmp($a->getDisplayName(), $b->getDisplayName()),
                );
                $areas = [];
            }
        } elseif ($actor->highestRole() === UserRole::RegionalLead) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null || $this->regionalLeadScopeLookup === null) {
                throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung.');
            }

            $assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId());
            if ($assignedIds === []) {
                throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung (keine zugewiesenen Einrichtungen).');
            }

            /** @var array<string, true> $assignedMap */
            $assignedMap = [];
            foreach ($assignedIds as $assignedId) {
                $assignedMap[$assignedId->toString()] = true;
            }

            $facilities = array_values(array_filter(
                $this->facilityDirectory->findSummariesByCarrierId($actorCarrierId),
                static fn (FacilitySummary $summary): bool => isset($assignedMap[$summary->id->toString()]),
            ));
            $facilityIds = array_map(static fn (FacilitySummary $summary): FacilityId => $summary->id, $facilities);

            if ($selectedFacilityId !== null) {
                $selectedSummary = null;
                foreach ($facilities as $facility) {
                    if ($facility->id->equals($selectedFacilityId)) {
                        $selectedSummary = $facility;
                        break;
                    }
                }
                if ($selectedSummary === null) {
                    throw new AccessDeniedHttpException('Kein Zugriff auf Benutzerkonten dieser Einrichtung.');
                }

                $this->denyAccessUnlessGranted(
                    Permission::AccountManageFacilityUsers->value,
                    FacilityAccessSubject::fromSummary($selectedSummary),
                );
                $users = $this->userRepository->findByFacilityId($selectedFacilityId);
                $areas = $this->facilityDirectory->findAreasByFacilityId($selectedFacilityId);
            } else {
                $users = $this->userRepository->findByFacilityIds($facilityIds);
                $areas = [];
            }
        } else {
            $actorFacilityId = $actor->getFacilityId();
            if ($actorFacilityId === null) {
                throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung.');
            }

            $targetFacilityId = $selectedFacilityId ?? $actorFacilityId;
            $targetSummary = $this->facilityDirectory->findSummaryById($targetFacilityId);
            $this->denyAccessUnlessGranted(
                Permission::AccountManageFacilityUsers->value,
                FacilityAccessSubject::forFacility($targetFacilityId, $targetSummary?->carrierId),
            );

            $selectedFacilityId = $actorFacilityId;
            $summary = $this->facilityDirectory->findSummaryById($actorFacilityId);
            $facilities = $summary !== null ? [$summary] : [];
            $users = $this->userRepository->findByFacilityId($actorFacilityId);
            $areas = $this->facilityDirectory->findAreasByFacilityId($actorFacilityId);
        }

        $availableRoles = $this->userManagementPolicy->creatableRolesFor($actor);
        if ($availableRoles === []) {
            throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung.');
        }

        $facilitiesById = [];
        $facilityNamesById = [];
        foreach ($facilities as $facility) {
            $facilitiesById[$facility->id->toString()] = $facility;
            $facilityNamesById[$facility->id->toString()] = $facility->name;
        }

        $now = $this->clock->now();
        $manageableUserIds = [];
        $resettableMfaUserIds = [];
        $mfaStatusByUserId = [];
        $lifecycleStatusByUserId = [];
        $effectivelyActiveByUserId = [];
        foreach ($users as $user) {
            $userFacilityId = $user->getFacilityId();
            $userFacility = $userFacilityId !== null
                ? ($facilitiesById[$userFacilityId->toString()] ?? $this->facilityDirectory->findSummaryById($userFacilityId))
                : null;
            $manageableUserIds[$user->getIdString()] = $this->userManagementPolicy->canManageUser($actor, $user, $userFacility);
            $resettableMfaUserIds[$user->getIdString()] = $this->mfaEnforcementPolicy->canResetTargetUserMfa(
                $actor,
                $user->getId(),
                $user->highestRole(),
            );
            $passkeyCount = $this->passkeyRepository->countByUserId($user->getId());
            $mfaStatusByUserId[$user->getIdString()] = [
                'totpEnabled' => $user->isTotpEnabled(),
                'passkeyCount' => $passkeyCount,
                'hasAnyMfa' => $user->isTotpEnabled() || $passkeyCount > 0,
                'isMandatory' => $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole()),
            ];
            $lifecycleStatusByUserId[$user->getIdString()] = $this->lifecyclePolicy->describeStatus(
                isActive: $user->isActive(),
                deactivatedAt: $user->getDeactivatedAt(),
                accessEndDate: $user->getAccessEndDate(),
                scheduledDeletionAt: $user->getScheduledDeletionAt(),
                anonymizedAt: $user->getAnonymizedAt(),
                now: $now,
            );
            $effectivelyActiveByUserId[$user->getIdString()] = $user->isEffectivelyActive($now);
        }

        $regionalLeadUserIds = [];
        foreach ($users as $user) {
            if ($user->highestRole() === UserRole::RegionalLead) {
                $regionalLeadUserIds[] = $user->getId();
            }
        }

        /** @var array<string, list<string>> $regionalFacilityIdsByUserId */
        $regionalFacilityIdsByUserId = [];
        /** @var array<string, list<string>> $regionalFacilityNamesByUserId */
        $regionalFacilityNamesByUserId = [];
        if ($regionalLeadUserIds !== [] && $this->regionalLeadScopeLookup !== null) {
            $grouped = $this->regionalLeadScopeLookup->findAssignedFacilityIdsByUserIds($regionalLeadUserIds);
            foreach ($grouped as $userIdString => $assignedFacilityIds) {
                $idList = [];
                $nameList = [];
                foreach ($assignedFacilityIds as $assignedFacilityId) {
                    $fidStr = $assignedFacilityId->toString();
                    $idList[] = $fidStr;
                    $name = $fidStr;
                    if (isset($facilityNamesById[$fidStr])) {
                        $name = $facilityNamesById[$fidStr];
                    } else {
                        $summary = $this->facilityDirectory->findSummaryById($assignedFacilityId);
                        if ($summary !== null) {
                            $name = $summary->name;
                        }
                    }
                    $nameList[] = $name;
                }
                sort($nameList, SORT_NATURAL | SORT_FLAG_CASE);
                $regionalFacilityIdsByUserId[$userIdString] = $idList;
                $regionalFacilityNamesByUserId[$userIdString] = $nameList;
            }
        }

        $permissionGroups = $actor->isSystemAdmin()
            ? $this->permissionGroupRepository->findAllOrdered()
            : [];

        $areasByFacilityId = $this->collectAreasByFacilityId($facilities);
        $staffByFacilityId = $this->collectStaffByFacilityId($facilities);
        $selectedFacilitySummary = $selectedFacilityId !== null
            ? ($facilitiesById[$selectedFacilityId->toString()] ?? $this->facilityDirectory->findSummaryById($selectedFacilityId))
            : null;
        $actorCarrierSummary = $actor->carrierId() !== null
            ? ($carriersById[$actor->carrierId()->toString()] ?? null)
            : null;

        return $this->render('identity/users.html.twig', [
            'actor' => $actor,
            'actorCarrierSummary' => $actorCarrierSummary,
            'users' => $users,
            'manageableUserIds' => $manageableUserIds,
            'resettableMfaUserIds' => $resettableMfaUserIds,
            'mfaStatusByUserId' => $mfaStatusByUserId,
            'lifecycleStatusByUserId' => $lifecycleStatusByUserId,
            'effectivelyActiveByUserId' => $effectivelyActiveByUserId,
            'todayIso' => $now->format('Y-m-d'),
            'facilities' => $facilities,
            'facilityNamesById' => $facilityNamesById,
            'regionalFacilityIdsByUserId' => $regionalFacilityIdsByUserId,
            'regionalFacilityNamesByUserId' => $regionalFacilityNamesByUserId,
            'carriers' => $carriers,
            'carriersById' => $carriersById,
            'carrierNamesById' => $carrierNamesById,
            'selectedFacilityId' => $selectedFacilityId?->toString(),
            'selectedFacilitySummary' => $selectedFacilitySummary,
            'availableRoles' => $availableRoles,
            'areas' => $areas,
            'areasByFacilityId' => $areasByFacilityId,
            'staffByFacilityId' => $staffByFacilityId,
            'permissionGroups' => $permissionGroups,
            'leitungDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Leitung),
            'planerDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Planer),
            'carrierDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Carrier),
            'regionalLeadDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::RegionalLead),
        ]);
    }

    #[Route('/accounts/create', name: 'app_identity_users_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();

        $role = UserRole::tryFrom($request->request->getString('role'));
        if ($role === null) {
            $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));
            $this->addFlash('error', 'Ungueltige Rolle ausgewaehlt.');

            return $this->redirectToRoute('app_identity_users_index');
        }

        if (!$this->userManagementPolicy->canManageTargetRole($actor, $role)) {
            throw new AccessDeniedHttpException(sprintf('Keine Berechtigung zum Anlegen von Konten mit Rolle "%s".', $role->label()));
        }

        $rawFacilityId = trim($request->request->getString('facility_id'));
        $targetFacilityId = $rawFacilityId !== '' ? $this->parseFacilityId($rawFacilityId) : null;
        $rawCarrierId = trim($request->request->getString('carrier_id'));
        $targetCarrierId = $rawCarrierId !== '' ? $this->parseCarrierId($rawCarrierId) : null;
        /** @var list<FacilityId> $regionalFacilityIds */
        $regionalFacilityIds = [];

        if ($role->isGlobal()) {
            $targetFacilityId = null;
            $targetCarrierId = null;
        } elseif ($role->isCarrierScoped()) {
            $targetFacilityId = null;
            if ($targetCarrierId === null) {
                $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));
                $this->addFlash('error', 'Fuer die Rolle Traeger muss ein Traeger ausgewaehlt werden.');

                return $this->redirectToRoute('app_identity_users_index');
            }
        } elseif ($role->isRegionalScoped()) {
            $targetFacilityId = null;
            if ($actor->highestRole() === UserRole::Carrier) {
                // Hard-lock carrier_id to actor's own carrier regardless of submitted form value
                $targetCarrierId = $actor->carrierId();
            }

            if ($targetCarrierId === null) {
                $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));
                $this->addFlash('error', 'Fuer die Rolle Regionalleitung muss ein Traeger ausgewaehlt werden.');

                return $this->redirectToRoute('app_identity_users_index');
            }

            $regionalFacilityIds = $this->parseRegionalFacilityIds($request->request->all('regional_facility_ids'));
        } else {
            $targetCarrierId = null;
            if ($targetFacilityId === null && $actor->getFacilityId() !== null) {
                $targetFacilityId = $actor->getFacilityId();
            }

            if ($targetFacilityId === null) {
                $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));
                $this->addFlash('error', 'Fuer einrichtungsbezogene Rollen muss eine Einrichtung gewaehlt werden.');

                return $this->redirectToRoute('app_identity_users_index');
            }

            $facilitySummary = $this->facilityDirectory->findSummaryById($targetFacilityId);
            $requiredPermission = $role === UserRole::Leitung
                ? Permission::AccountManageLeitung->value
                : Permission::AccountManageFacilityUsers->value;

            $this->denyAccessUnlessGranted(
                $requiredPermission,
                FacilityAccessSubject::forFacility($targetFacilityId, $facilitySummary?->carrierId),
            );
        }

        $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));

        $linkedStaffId = $this->parseOptionalStaffId($request->request->getString('linked_staff_id'));
        $allowedAreaIds = $this->parseAreaIds($request->request->all('allowed_area_ids'));
        $delegatedPermissions = $this->parsePermissions($request->request->all('delegated_permissions'));
        $rawGroupId = trim($request->request->getString('permission_group_id'));
        $permissionGroupId = $rawGroupId !== '' ? $rawGroupId : null;
        $rawEmailMode = trim($request->request->getString('email_mode'));
        $isFictionalEmail = $rawEmailMode !== ''
            ? $rawEmailMode === 'fictional'
            : $request->request->getBoolean('is_fictional_email', false);

        try {
            $this->createUserHandler->handle(new CreateUserCommand(
                email: $request->request->getString('email'),
                displayName: $request->request->getString('display_name'),
                plainPassword: $request->request->getString('password'),
                role: $role,
                facilityId: $targetFacilityId,
                linkedStaffId: $linkedStaffId,
                allowedAreaIds: $allowedAreaIds,
                carrierId: $targetCarrierId,
                permissionGroupId: $permissionGroupId,
                delegatedPermissions: $delegatedPermissions,
                actor: $actor,
                isFictionalEmail: $isFictionalEmail,
                regionalFacilityIds: $regionalFacilityIds,
            ));

            $this->addFlash('success', 'Benutzerkonto wurde angelegt.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    #[Route('/accounts/{id}/edit', name: 'app_identity_users_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);
        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacility = $targetUser->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($targetUser->getFacilityId())
            : null;

        if (!$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zur Bearbeitung dieses Benutzerkontos.');
        }

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('identity_user_edit_'.$targetUserId->toString(), $request->request->getString('_token'));

            $newRole = UserRole::tryFrom($request->request->getString('role'));
            if ($newRole === null) {
                $this->addFlash('error', 'Ungueltige Rolle ausgewaehlt.');

                return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
            }

            $rawFacilityId = trim($request->request->getString('facility_id'));
            $facilityId = $rawFacilityId !== '' ? $this->parseFacilityId($rawFacilityId) : null;
            $rawCarrierId = trim($request->request->getString('carrier_id'));
            $carrierId = $rawCarrierId !== '' ? $this->parseCarrierId($rawCarrierId) : null;

            if ($newRole->isFacilityScoped() && $facilityId === null) {
                $facilityId = $targetUser->getFacilityId() ?? $actor->getFacilityId();
            }

            /** @var list<FacilityId> $regionalFacilityIds */
            $regionalFacilityIds = [];
            if ($newRole->isRegionalScoped()) {
                if ($actor->highestRole() === UserRole::Carrier) {
                    $carrierId = $actor->carrierId();
                }
                $regionalFacilityIds = $this->parseRegionalFacilityIds($request->request->all('regional_facility_ids'));
            }

            $linkedStaffId = $this->parseOptionalStaffId($request->request->getString('linked_staff_id'));
            $allowedAreaIds = $this->parseAreaIds($request->request->all('allowed_area_ids'));
            $delegatedPermissions = $this->parsePermissions($request->request->all('delegated_permissions'));
            $rawGroupId = trim($request->request->getString('permission_group_id'));
            $permissionGroupId = $rawGroupId !== '' ? $rawGroupId : null;
            $newPassword = $request->request->getString('password');
            $submittedEmail = $request->request->has('email') ? trim($request->request->getString('email')) : null;
            $isFictionalEmail = null;
            if ($request->request->has('email_mode')) {
                $isFictionalEmail = trim($request->request->getString('email_mode')) === 'fictional';
            } elseif ($request->request->has('is_fictional_email')) {
                $isFictionalEmail = $request->request->getBoolean('is_fictional_email', false);
            }
            $updateLifecycle = $request->request->has('lifecycle_submitted')
                || $request->request->has('access_end_date')
                || $request->request->has('scheduled_deletion_at')
                || $request->request->has('retention_years')
                || $request->request->has('deactivation_reason');

            try {
                $accessEndDate = $updateLifecycle
                    ? $this->parseOptionalIsoDate($request->request->getString('access_end_date'), 'Austritts-/Enddatum')
                    : null;
                $scheduledDeletionAt = $updateLifecycle
                    ? $this->parseOptionalIsoDate($request->request->getString('scheduled_deletion_at'), 'Loeschdatum')
                    : null;
                $retentionYears = $updateLifecycle
                    ? $this->parseOptionalRetentionYears($request->request->getString('retention_years'))
                    : null;
                $deactivationReason = $updateLifecycle
                    ? $request->request->getString('deactivation_reason')
                    : null;

                $updated = $this->updateUserHandler->handle(new UpdateUserCommand(
                    targetUserId: $targetUserId,
                    actor: $actor,
                    displayName: $request->request->getString('display_name'),
                    role: $newRole,
                    facilityId: $newRole->isFacilityScoped() ? $facilityId : null,
                    carrierId: ($newRole->isCarrierScoped() || $newRole->isRegionalScoped()) ? $carrierId : null,
                    linkedStaffId: $linkedStaffId,
                    allowedAreaIds: $newRole === UserRole::Planer ? $allowedAreaIds : [],
                    permissionGroupId: $actor->isSystemAdmin() ? $permissionGroupId : $targetUser->getPermissionGroupIdString(),
                    delegatedPermissions: $delegatedPermissions,
                    newPlainPassword: $newPassword !== '' ? $newPassword : null,
                    email: $submittedEmail !== '' ? $submittedEmail : null,
                    updateLifecycle: $updateLifecycle,
                    accessEndDate: $accessEndDate,
                    scheduledDeletionAt: $scheduledDeletionAt,
                    retentionYears: $retentionYears,
                    deactivationReason: $deactivationReason,
                    isFictionalEmail: $isFictionalEmail,
                    regionalFacilityIds: $newRole->isRegionalScoped() ? $regionalFacilityIds : [],
                ));

                $this->addFlash('success', 'Benutzerkonto wurde aktualisiert.');

                return $this->redirectToRoute(
                    'app_identity_users_index',
                    $updated->getFacilityIdString() !== null ? ['facility' => $updated->getFacilityIdString()] : [],
                );
            } catch (PrivilegeEscalationException $exception) {
                throw new AccessDeniedHttpException($exception->getMessage(), $exception);
            } catch (LastSuperAdminProtectionException|\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
            }
        }

        $facilities = $this->facilitiesForActor($actor);
        $areas = $targetUser->getFacilityId() !== null
            ? $this->facilityDirectory->findAreasByFacilityId($targetUser->getFacilityId())
            : [];
        $allCarriers = $this->carrierDirectory->findAllSummaries();
        /** @var array<string, CarrierSummary> $carriersById */
        $carriersById = [];
        foreach ($allCarriers as $carrier) {
            $carriersById[$carrier->id->toString()] = $carrier;
        }

        $now = $this->clock->now();
        $lifecycleStatus = $this->lifecyclePolicy->describeStatus(
            isActive: $targetUser->isActive(),
            deactivatedAt: $targetUser->getDeactivatedAt(),
            accessEndDate: $targetUser->getAccessEndDate(),
            scheduledDeletionAt: $targetUser->getScheduledDeletionAt(),
            anonymizedAt: $targetUser->getAnonymizedAt(),
            now: $now,
        );

        $targetRegionalFacilityIds = $targetUser->highestRole() === UserRole::RegionalLead && $this->regionalLeadScopeLookup !== null
            ? array_map(
                static fn (FacilityId $fid): string => $fid->toString(),
                $this->regionalLeadScopeLookup->findAssignedFacilityIds($targetUser->getId()),
            )
            : [];
        $actorCarrierSummary = $actor->carrierId() !== null
            ? ($carriersById[$actor->carrierId()->toString()] ?? null)
            : null;
        $targetCurrentCarrierId = $targetFacility->carrierId ?? $targetUser->carrierId();
        $promotableTargetRoles = $this->promoteUserHandler->promotableTargetRolesFor($actor, $targetUser, $targetFacility);
        $promoteFacilities = $targetCurrentCarrierId !== null
            ? array_values(array_filter(
                $facilities,
                static fn (FacilitySummary $candidate): bool => $candidate->carrierId !== null && $candidate->carrierId->equals($targetCurrentCarrierId),
            ))
            : $facilities;

        return $this->render('identity/user_edit.html.twig', [
            'actor' => $actor,
            'actorCarrierSummary' => $actorCarrierSummary,
            'targetUser' => $targetUser,
            'targetRegionalFacilityIds' => $targetRegionalFacilityIds,
            'targetCurrentCarrierId' => $targetCurrentCarrierId?->toString(),
            'promotableTargetRoles' => $promotableTargetRoles,
            'promoteFacilities' => $promoteFacilities,
            'canChangeEmail' => $this->userManagementPolicy->canChangeUserEmail($actor, $targetUser, $targetFacility),
            'lifecycleStatus' => $lifecycleStatus,
            'targetUserEffectivelyActive' => $targetUser->isEffectivelyActive($now),
            'todayIso' => $now->format('Y-m-d'),
            'targetUserHasAvatar' => $targetUser->hasAvatar() && $this->avatarStorage->resolvePath($targetUser->getAvatarFilename()) !== null,
            'facilities' => $facilities,
            'carriers' => $actor->isSystemAdmin() ? $allCarriers : [],
            'carriersById' => $carriersById,
            'areas' => $areas,
            'areasByFacilityId' => $this->collectAreasByFacilityId($facilities),
            'staffByFacilityId' => $this->collectStaffByFacilityId($facilities),
            'availableRoles' => $this->userManagementPolicy->creatableRolesFor($actor),
            'permissionGroups' => $actor->isSystemAdmin() ? $this->permissionGroupRepository->findAllOrdered() : [],
            'leitungDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Leitung),
            'planerDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Planer),
            'carrierDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::Carrier),
            'regionalLeadDelegatablePermissions' => $this->userManagementPolicy->delegatablePermissionsGrantableByActor($actor, UserRole::RegionalLead),
        ]);
    }

    #[Route('/accounts/{id}/promote', name: 'app_identity_users_promote', methods: ['POST'])]
    public function promote(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacility = $targetUser->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($targetUser->getFacilityId())
            : null;

        if (
            !$actor->hasEffectivePermission(Permission::AccountManageLeitung)
            || !$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)
        ) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Aufstufen dieses Benutzerkontos.');
        }

        $this->assertValidCsrfToken('identity_user_promote_'.$targetUserId->toString(), $request->request->getString('_token'));

        $targetRole = UserRole::tryFrom($request->request->getString('target_role'));
        if ($targetRole === null) {
            $this->addFlash('error', 'Ungueltige Zielrolle ausgewaehlt.');

            return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
        }

        $rawFacilityId = trim($request->request->getString('target_facility_id'));
        $targetFacilityId = $rawFacilityId !== '' ? $this->parseFacilityId($rawFacilityId) : null;
        $rawCarrierId = trim($request->request->getString('target_carrier_id'));
        $targetCarrierId = $rawCarrierId !== '' ? $this->parseCarrierId($rawCarrierId) : null;
        $staffLinkMode = trim($request->request->getString('staff_link_mode', PromoteUserCommand::STAFF_LINK_KEEP));
        $regionalFacilityIds = $this->parseRegionalFacilityIds($request->request->all('regional_facility_ids'));

        try {
            $promoted = $this->promoteUserHandler->handle(new PromoteUserCommand(
                targetUserId: $targetUserId,
                actor: $actor,
                targetRole: $targetRole,
                targetFacilityId: $targetFacilityId,
                targetCarrierId: $targetCarrierId,
                staffLinkMode: $staffLinkMode !== '' ? $staffLinkMode : PromoteUserCommand::STAFF_LINK_KEEP,
                regionalFacilityIds: $regionalFacilityIds,
            ));

            $this->addFlash(
                'success',
                sprintf(
                    'Benutzerkonto "%s" wurde nahtlos auf "%s" aufgestuft. Anmeldung, MFA/Passkeys und historische Daten bleiben erhalten.',
                    $promoted->getDisplayName(),
                    $promoted->highestRole()->label(),
                ),
            );
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
    }

    #[Route('/accounts/{id}/toggle-active', name: 'app_identity_users_toggle_active', methods: ['POST'])]
    public function toggleActive(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacilityId = $targetUser->getFacilityId();
        $targetFacility = $targetFacilityId !== null
            ? $this->facilityDirectory->findSummaryById($targetFacilityId)
            : null;

        if (!$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten dieses Benutzerkontos.');
        }

        $this->assertValidCsrfToken('identity_user_toggle_'.$targetUserId->toString(), $request->request->getString('_token'));
        $desiredActive = $request->request->getString('active') === '1';

        try {
            $reason = trim($request->request->getString('reason'));
            $retentionYears = $this->parseOptionalRetentionYears($request->request->getString('retention_years'));
            $scheduledDeletionAt = $this->parseOptionalIsoDate($request->request->getString('scheduled_deletion_at'), 'Loeschdatum');
            $newAccessEndDate = $this->parseOptionalIsoDate($request->request->getString('new_access_end_date'), 'Austritts-/Enddatum');
            $clearAccessEndDate = $request->request->getBoolean('clear_access_end_date', false);

            $this->toggleUserActiveHandler->handle(new ToggleUserActiveCommand(
                targetUserId: $targetUserId,
                actor: $actor,
                active: $desiredActive,
                reason: $reason !== '' ? $reason : null,
                retentionYears: $retentionYears,
                scheduledDeletionAt: $scheduledDeletionAt,
                clearAccessEndDate: $clearAccessEndDate,
                newAccessEndDate: $newAccessEndDate,
            ));

            $this->addFlash('success', $desiredActive ? 'Benutzerkonto wurde reaktiviert.' : 'Benutzerkonto wurde deaktiviert.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (LastSuperAdminProtectionException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    #[Route('/accounts/{id}/delete', name: 'app_identity_users_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacilityId = $targetUser->getFacilityId();
        $targetFacility = $targetFacilityId !== null
            ? $this->facilityDirectory->findSummaryById($targetFacilityId)
            : null;

        if (!$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Loeschen dieses Benutzerkontos.');
        }

        $this->assertValidCsrfToken('identity_user_delete_'.$targetUserId->toString(), $request->request->getString('_token'));

        try {
            $this->deleteUserHandler->handle(new DeleteUserCommand(
                targetUserId: $targetUserId,
                actor: $actor,
            ));

            $this->addFlash('success', 'Benutzerkonto wurde geloescht.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (LastSuperAdminProtectionException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    #[Route('/accounts/{id}/reset-mfa', name: 'app_identity_users_reset_mfa', methods: ['POST'])]
    public function resetMfa(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        if (!$this->mfaEnforcementPolicy->canResetUserMfa($actor, $targetUser->highestRole())) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Zuruecksetzen der MFA fuer dieses Benutzerkonto.');
        }

        $this->assertValidCsrfToken('identity_user_reset_mfa_'.$targetUserId->toString(), $request->request->getString('_token'));

        try {
            $this->resetUserMfaHandler->handle(new ResetUserMfaCommand(
                targetUserId: $targetUserId,
                actor: $actor,
            ));

            $this->addFlash('success', sprintf('MFA fuer "%s" wurde zurueckgesetzt.', $targetUser->getDisplayName()));
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $targetFacilityId = $targetUser->getFacilityId();

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    #[Route('/accounts/{id}/avatar', name: 'app_identity_users_avatar_upload', methods: ['POST'])]
    public function uploadAvatar(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacilityId = $targetUser->getFacilityId();
        $targetFacility = $targetFacilityId !== null
            ? $this->facilityDirectory->findSummaryById($targetFacilityId)
            : null;

        if (!$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten dieses Benutzerkontos.');
        }

        $this->assertValidCsrfToken('identity_user_avatar_'.$targetUserId->toString(), $request->request->getString('_token'));

        $uploadedFile = $request->files->get('avatar');
        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Bitte waehlen Sie eine Bilddatei (JPEG, PNG, GIF, WebP, BMP, AVIF, ICO oder SVG) aus.');

            return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
        }

        try {
            $newFilename = $this->avatarStorage->store($targetUser->getId(), $uploadedFile, $targetUser->getAvatarFilename());
            $targetUser->setAvatarFilename($newFilename);
            $this->userRepository->save($targetUser);

            $this->auditLogger->record(
                actor: $actor,
                action: SecurityAuditAction::AvatarUpdated,
                targetType: 'user',
                targetId: $targetUser->getIdString(),
                metadata: ['source' => 'account_management'],
            );

            $this->addFlash('success', sprintf('Profilbild fuer "%s" wurde aktualisiert.', $targetUser->getDisplayName()));
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
    }

    #[Route('/accounts/{id}/avatar/delete', name: 'app_identity_users_avatar_delete', methods: ['POST'])]
    public function deleteAvatar(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacilityId = $targetUser->getFacilityId();
        $targetFacility = $targetFacilityId !== null
            ? $this->facilityDirectory->findSummaryById($targetFacilityId)
            : null;

        if (!$this->userManagementPolicy->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten dieses Benutzerkontos.');
        }

        $this->assertValidCsrfToken('identity_user_avatar_delete_'.$targetUserId->toString(), $request->request->getString('_token'));

        if ($targetUser->hasAvatar()) {
            $previousFilename = $targetUser->getAvatarFilename();
            $targetUser->setAvatarFilename(null);
            $this->userRepository->save($targetUser);
            $this->avatarStorage->delete($previousFilename);
            $this->avatarStorage->deleteAllForUser($targetUser->getId());

            $this->auditLogger->record(
                actor: $actor,
                action: SecurityAuditAction::AvatarDeleted,
                targetType: 'user',
                targetId: $targetUser->getIdString(),
                metadata: ['source' => 'account_management'],
            );

            $this->addFlash('success', sprintf('Profilbild fuer "%s" wurde entfernt.', $targetUser->getDisplayName()));
        }

        return $this->redirectToRoute('app_identity_users_edit', ['id' => $targetUserId->toString()]);
    }

    /**
     * @return list<FacilitySummary>
     */
    private function facilitiesForActor(AuthenticatedActorInterface $actor): array
    {
        if ($actor->isSystemAdmin()) {
            return $this->facilityDirectory->findAllSummaries();
        }

        if ($actor->highestRole() === UserRole::Carrier && $actor->carrierId() !== null) {
            return $this->facilityDirectory->findSummariesByCarrierId($actor->carrierId());
        }

        if ($actor->highestRole() === UserRole::RegionalLead && $actor->carrierId() !== null && $this->regionalLeadScopeLookup !== null) {
            $assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId());
            if ($assignedIds === []) {
                return [];
            }

            /** @var array<string, true> $assignedMap */
            $assignedMap = [];
            foreach ($assignedIds as $assignedId) {
                $assignedMap[$assignedId->toString()] = true;
            }

            return array_values(array_filter(
                $this->facilityDirectory->findSummariesByCarrierId($actor->carrierId()),
                static fn (FacilitySummary $summary): bool => isset($assignedMap[$summary->id->toString()]),
            ));
        }

        $facilityId = $actor->getFacilityId();
        if ($facilityId === null) {
            return [];
        }

        $summary = $this->facilityDirectory->findSummaryById($facilityId);

        return $summary !== null ? [$summary] : [];
    }

    /**
     * @param list<FacilitySummary> $facilities
     *
     * @return array<string, list<FacilityAreaSummary>>
     */
    private function collectAreasByFacilityId(array $facilities): array
    {
        $areasByFacilityId = [];
        foreach ($facilities as $facility) {
            $areasByFacilityId[$facility->id->toString()] = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        }

        return $areasByFacilityId;
    }

    /**
     * @param list<FacilitySummary> $facilities
     *
     * @return array<string, list<array{id: string, displayName: string, personnelNumber: ?string}>>
     */
    private function collectStaffByFacilityId(array $facilities): array
    {
        $staffByFacilityId = [];
        foreach ($facilities as $facility) {
            $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
            if ($snapshot === null) {
                $staffByFacilityId[$facility->id->toString()] = [];
                continue;
            }

            $items = [];
            foreach ($snapshot->staffMembers as $member) {
                $items[] = [
                    'id' => $member->id->toString(),
                    'displayName' => $member->displayName,
                    'personnelNumber' => $member->personnelNumber,
                ];
            }
            $staffByFacilityId[$facility->id->toString()] = $items;
        }

        return $staffByFacilityId;
    }

    private function parseOptionalStaffId(string $rawLinkedStaffId): ?StaffId
    {
        $trimmed = trim($rawLinkedStaffId);
        if ($trimmed === '') {
            return null;
        }

        try {
            return StaffId::fromString($trimmed);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException('Ungueltige Mitarbeiter-ID (UUID erwartet).', previous: $e);
        }
    }

    /**
     * @param array<array-key, mixed> $rawAreaIds
     *
     * @return list<AreaId>
     */
    private function parseAreaIds(array $rawAreaIds): array
    {
        $areaIds = [];
        foreach ($rawAreaIds as $rawAreaId) {
            if (is_string($rawAreaId) && trim($rawAreaId) !== '') {
                try {
                    $areaIds[] = AreaId::fromString($rawAreaId);
                } catch (\InvalidArgumentException $e) {
                    throw new BadRequestHttpException('Ungueltige Bereichs-ID.', previous: $e);
                }
            }
        }

        return $areaIds;
    }

    /**
     * @param array<array-key, mixed> $rawFacilityIds
     *
     * @return list<FacilityId>
     */
    private function parseRegionalFacilityIds(array $rawFacilityIds): array
    {
        $facilityIds = [];
        foreach ($rawFacilityIds as $rawFacilityId) {
            if (is_string($rawFacilityId) && trim($rawFacilityId) !== '') {
                try {
                    $facilityIds[] = FacilityId::fromString(trim($rawFacilityId));
                } catch (\InvalidArgumentException $e) {
                    throw new BadRequestHttpException('Ungueltige Einrichtungs-ID in Regionalzuordnung.', previous: $e);
                }
            }
        }

        return $facilityIds;
    }

    /**
     * @param array<array-key, mixed> $rawPermissions
     *
     * @return list<Permission>
     */
    private function parsePermissions(array $rawPermissions): array
    {
        $permissions = [];
        foreach ($rawPermissions as $rawPermission) {
            if (!is_string($rawPermission) || trim($rawPermission) === '') {
                continue;
            }

            $permission = Permission::tryFrom(trim($rawPermission));
            if ($permission === null) {
                throw new BadRequestHttpException(sprintf('Unbekannte Berechtigung "%s".', $rawPermission));
            }

            $permissions[$permission->value] = $permission;
        }

        return array_values($permissions);
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Traeger-ID.', previous: $e);
        }
    }

    private function parseUserId(string $id): UserId
    {
        try {
            return UserId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Benutzer-ID.', previous: $e);
        }
    }

    private function parseOptionalIsoDate(string $rawDate, string $fieldLabel): ?\DateTimeImmutable
    {
        $trimmed = trim($rawDate);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Datumsformat fuer %s (JJJJ-MM-TT erwartet).', $fieldLabel));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Kalenderdatum fuer %s.', $fieldLabel));
        }

        return $parsed;
    }

    private function parseOptionalRetentionYears(string $rawYears): ?int
    {
        $trimmed = trim($rawYears);
        if ($trimmed === '') {
            return null;
        }

        if (!ctype_digit($trimmed)) {
            throw new \InvalidArgumentException('Die Aufbewahrungsdauer muss eine ganze Zahl in Jahren sein.');
        }

        return (int) $trimmed;
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
