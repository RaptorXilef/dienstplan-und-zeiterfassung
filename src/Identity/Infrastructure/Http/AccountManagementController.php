<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveCommand;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveHandler;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
        private readonly CreateUserHandler $createUserHandler,
        private readonly ToggleUserActiveHandler $toggleUserActiveHandler,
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

        if ($actor->isSystemAdmin()) {
            $facilities = $this->facilityDirectory->findAllSummaries();
            $users = $selectedFacilityId !== null
                ? $this->userRepository->findByFacilityId($selectedFacilityId)
                : $this->userRepository->findAllOrdered();
            $availableRoles = UserRole::cases();
            $areas = $selectedFacilityId !== null
                ? $this->facilityDirectory->findAreasByFacilityId($selectedFacilityId)
                : [];
        } else {
            $actorFacilityId = $actor->getFacilityId();
            if ($actorFacilityId === null) {
                throw new AccessDeniedHttpException('Kein Zugriff auf die Benutzerverwaltung.');
            }

            $targetFacilityId = $selectedFacilityId ?? $actorFacilityId;
            $this->denyAccessUnlessGranted(Permission::USER_MANAGE, FacilityAccessSubject::forFacility($targetFacilityId));

            $selectedFacilityId = $actorFacilityId;
            $summary = $this->facilityDirectory->findSummaryById($actorFacilityId);
            $facilities = $summary !== null ? [$summary] : [];
            $users = $this->userRepository->findByFacilityId($actorFacilityId);
            $availableRoles = UserRole::facilityScopedCases();
            $areas = $this->facilityDirectory->findAreasByFacilityId($actorFacilityId);
        }

        $facilityNamesById = [];
        foreach ($facilities as $facility) {
            $facilityNamesById[$facility->id->toString()] = $facility->name;
        }

        return $this->render('identity/users.html.twig', [
            'actor' => $actor,
            'users' => $users,
            'facilities' => $facilities,
            'facilityNamesById' => $facilityNamesById,
            'selectedFacilityId' => $selectedFacilityId?->toString(),
            'availableRoles' => $availableRoles,
            'areas' => $areas,
        ]);
    }

    #[Route('/accounts/create', name: 'app_identity_users_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $this->assertValidCsrfToken('identity_user_create', $request->request->getString('_token'));

        $role = UserRole::tryFrom($request->request->getString('role'));
        if ($role === null) {
            $this->addFlash('error', 'Ungueltige Rolle ausgewaehlt.');

            return $this->redirectToRoute('app_identity_users_index');
        }

        $rawFacilityId = trim($request->request->getString('facility_id'));
        $targetFacilityId = $rawFacilityId !== '' ? $this->parseFacilityId($rawFacilityId) : null;

        if ($role === UserRole::Admin) {
            if (!$actor->isSystemAdmin()) {
                throw new AccessDeniedHttpException('Nur System-Admins duerfen System-Admin-Konten anlegen.');
            }
            $targetFacilityId = null;
        } else {
            if ($targetFacilityId === null) {
                $targetFacilityId = $actor->getFacilityId();
            }

            if ($targetFacilityId === null) {
                $this->addFlash('error', 'Fuer einrichtungsbezogene Rollen muss eine Einrichtung gewaehlt werden.');

                return $this->redirectToRoute('app_identity_users_index');
            }

            $this->denyAccessUnlessGranted(Permission::USER_MANAGE, FacilityAccessSubject::forFacility($targetFacilityId));
        }

        $linkedStaffId = null;
        $rawLinkedStaffId = trim($request->request->getString('linked_staff_id'));
        if ($rawLinkedStaffId !== '') {
            try {
                $linkedStaffId = StaffId::fromString($rawLinkedStaffId);
            } catch (\InvalidArgumentException) {
                $this->addFlash('error', 'Ungueltige Mitarbeiter-ID (UUID erwartet).');

                return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
            }
        }

        $allowedAreaIds = [];
        foreach ($request->request->all('allowed_area_ids') as $rawAreaId) {
            if (is_string($rawAreaId) && trim($rawAreaId) !== '') {
                try {
                    $allowedAreaIds[] = AreaId::fromString($rawAreaId);
                } catch (\InvalidArgumentException) {
                    $this->addFlash('error', 'Ungueltige Bereichs-ID.');

                    return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
                }
            }
        }

        try {
            $this->createUserHandler->handle(new CreateUserCommand(
                email: $request->request->getString('email'),
                displayName: $request->request->getString('display_name'),
                plainPassword: $request->request->getString('password'),
                role: $role,
                facilityId: $targetFacilityId,
                linkedStaffId: $linkedStaffId,
                allowedAreaIds: $allowedAreaIds,
            ));

            $this->addFlash('success', 'Benutzerkonto wurde angelegt.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    #[Route('/accounts/{id}/toggle-active', name: 'app_identity_users_toggle_active', methods: ['POST'])]
    public function toggleActive(string $id, Request $request): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $targetUserId = $this->parseUserId($id);
        $this->assertValidCsrfToken('identity_user_toggle_'.$targetUserId->toString(), $request->request->getString('_token'));

        $targetUser = $this->userRepository->findById($targetUserId);
        if ($targetUser === null) {
            throw new NotFoundHttpException('Benutzerkonto wurde nicht gefunden.');
        }

        $targetFacilityId = $targetUser->getFacilityId();
        if ($targetFacilityId === null) {
            if (!$actor->isSystemAdmin()) {
                throw new AccessDeniedHttpException('Nur System-Admins duerfen System-Admin-Konten verwalten.');
            }
        } else {
            $this->denyAccessUnlessGranted(Permission::USER_MANAGE, FacilityAccessSubject::forFacility($targetFacilityId));
        }

        $desiredActive = $request->request->getString('active') === '1';

        try {
            $this->toggleUserActiveHandler->handle(new ToggleUserActiveCommand(
                targetUserId: $targetUserId,
                actingUserId: $actor->getActorUserId(),
                active: $desiredActive,
            ));

            $this->addFlash('success', $desiredActive ? 'Benutzerkonto wurde aktiviert.' : 'Benutzerkonto wurde deaktiviert.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_identity_users_index', $targetFacilityId !== null ? ['facility' => $targetFacilityId->toString()] : []);
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function parseUserId(string $id): UserId
    {
        try {
            return UserId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Benutzer-ID.');
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
