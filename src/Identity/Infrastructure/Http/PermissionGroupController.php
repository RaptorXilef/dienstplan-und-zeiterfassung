<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupCommand;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupHandler;
use App\Identity\Application\ManagePermissionGroups\DeletePermissionGroupCommand;
use App\Identity\Application\ManagePermissionGroups\DeletePermissionGroupHandler;
use App\Identity\Application\ManagePermissionGroups\PermissionGroupNotFoundException;
use App\Identity\Application\ManagePermissionGroups\UpdatePermissionGroupCommand;
use App\Identity\Application\ManagePermissionGroups\UpdatePermissionGroupHandler;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\RoleAllowedPermissionsPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PermissionGroupController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly PermissionGroupRepositoryInterface $permissionGroupRepository,
        private readonly CreatePermissionGroupHandler $createHandler,
        private readonly UpdatePermissionGroupHandler $updateHandler,
        private readonly DeletePermissionGroupHandler $deleteHandler,
        private readonly RoleAllowedPermissionsPolicy $roleAllowedPermissionsPolicy = new RoleAllowedPermissionsPolicy(),
    ) {
    }

    #[Route('/admin/permission-groups', name: 'app_admin_permission_groups_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemManagePermissionGroups->value);

        $groups = $this->permissionGroupRepository->findAllOrdered();
        $allowedByRole = [];
        foreach (UserRole::cases() as $role) {
            $allowedByRole[$role->value] = $this->roleAllowedPermissionsPolicy->allowedForRole($role);
        }

        $allowedRoleValuesByPermission = [];
        foreach (Permission::cases() as $permission) {
            $allowedRoleValuesByPermission[$permission->value] = array_map(
                static fn (UserRole $role): string => $role->value,
                $this->roleAllowedPermissionsPolicy->allowedRolesForPermission($permission),
            );
        }

        return $this->render('identity/permission_groups.html.twig', [
            'groups' => $groups,
            'roles' => UserRole::cases(),
            'allPermissions' => Permission::cases(),
            'allowedByRole' => $allowedByRole,
            'allowedRoleValuesByPermission' => $allowedRoleValuesByPermission,
        ]);
    }

    #[Route('/admin/permission-groups/create', name: 'app_admin_permission_groups_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemManagePermissionGroups->value);
        $this->assertValidCsrfToken('permission_group_create', $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $targetRole = UserRole::tryFrom($request->request->getString('target_role'));
        if ($targetRole === null) {
            $this->addFlash('error', 'Ungueltige Zielrolle ausgewaehlt.');

            return $this->redirectToRoute('app_admin_permission_groups_index');
        }

        try {
            $this->createHandler->handle(new CreatePermissionGroupCommand(
                actor: $actor,
                code: $request->request->getString('code'),
                name: $request->request->getString('name'),
                description: $request->request->getString('description'),
                targetRole: $targetRole,
                permissions: $this->parsePermissions($request->request->all('permissions')),
            ));

            $this->addFlash('success', 'Berechtigungsgruppe wurde angelegt.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_permission_groups_index');
    }

    #[Route('/admin/permission-groups/{id}/update', name: 'app_admin_permission_groups_update', methods: ['POST'])]
    public function update(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemManagePermissionGroups->value);
        $this->assertValidCsrfToken('permission_group_update_'.$id, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->updateHandler->handle(new UpdatePermissionGroupCommand(
                actor: $actor,
                groupId: $id,
                name: $request->request->getString('name'),
                description: $request->request->getString('description'),
                permissions: $this->parsePermissions($request->request->all('permissions')),
            ));

            $this->addFlash('success', 'Berechtigungsgruppe wurde aktualisiert.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (PermissionGroupNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_permission_groups_index');
    }

    #[Route('/admin/permission-groups/{id}/delete', name: 'app_admin_permission_groups_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemManagePermissionGroups->value);
        $this->assertValidCsrfToken('permission_group_delete_'.$id, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->deleteHandler->handle(new DeletePermissionGroupCommand(
                actor: $actor,
                groupId: $id,
            ));

            $this->addFlash('success', 'Berechtigungsgruppe wurde geloescht.');
        } catch (PrivilegeEscalationException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (PermissionGroupNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_permission_groups_index');
    }

    /**
     * @param array<array-key, mixed> $rawPermissions
     *
     * @return list<Permission>
     */
    private function parsePermissions(array $rawPermissions): array
    {
        $permissions = [];
        foreach ($rawPermissions as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }

            $permission = Permission::tryFrom(trim($raw));
            if ($permission === null) {
                throw new BadRequestHttpException(sprintf('Unbekannte Berechtigung "%s".', $raw));
            }

            $permissions[$permission->value] = $permission;
        }

        return array_values($permissions);
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
