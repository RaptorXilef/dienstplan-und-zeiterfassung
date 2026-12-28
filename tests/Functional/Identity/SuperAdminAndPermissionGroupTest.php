<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

final class SuperAdminAndPermissionGroupTest extends DatabaseWebTestCase
{
    public function testCreateSuperAdminCliCommandCreatesSuperAdminAndLogsAuditEntry(): void
    {
        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $command = $application->find('app:user:create-superadmin');
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--email' => 'cli-superadmin@example.test',
            '--name' => 'CLI Superadmin',
            '--password' => 'UltraSecureSuperPass1!',
        ], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $created = $userRepo->findByEmail('cli-superadmin@example.test');

        self::assertNotNull($created);
        self::assertTrue($created->isSuperAdmin());
        self::assertTrue($created->isSystemAdmin());
        self::assertNull($created->getFacilityId());
        self::assertNull($created->carrierId());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::CliSuperAdminCreated->value);
        self::assertCount(1, $entries);
        self::assertSame($created->getIdString(), $entries[0]->getTargetId());
    }

    public function testSuperAdminPermissionGroupCrudAuditLogAndAdminBlocked(): void
    {
        $superAdmin = $this->createUser(
            email: 'super@example.test',
            displayName: 'Primary Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $admin = $this->createUser(
            email: 'normal-admin@example.test',
            displayName: 'Normal Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );

        // 1. ROLE_ADMIN gets 403 on /admin/permission-groups and /admin/audit-log
        $this->loginUserWithMfa($admin);

        $this->client->request('GET', '/admin/permission-groups');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', '/admin/permission-groups/create');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', '/admin/audit-log');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. ROLE_ADMIN gets 403 when trying to edit, deactivate, or delete ROLE_SUPER_ADMIN
        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Geschuetzt');

        $this->client->request('GET', sprintf('/accounts/%s/edit', $superAdmin->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/accounts/%s/edit', $superAdmin->getIdString()), [
            'display_name' => 'Hacked Superadmin',
            'role' => UserRole::Mitarbeiter->value,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/accounts/%s/toggle-active', $superAdmin->getIdString()), [
            'active' => '0',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/accounts/%s/delete', $superAdmin->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. ROLE_SUPER_ADMIN can create, update, and delete custom permission groups & view audit log
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/permission-groups');
        self::assertResponseIsSuccessful();

        $createToken = (string) $crawler->filter('form[action="/admin/permission-groups/create"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/permission-groups/create', [
            '_token' => $createToken,
            'code' => 'carrier_extended',
            'name' => 'Traeger Erweitert',
            'description' => 'Traeger mit Bearbeitungsrechten',
            'target_role' => UserRole::Carrier->value,
            'permissions' => [
                Permission::FacilityView->value,
                Permission::ScheduleViewPublic->value,
                Permission::ScheduleViewSensitive->value,
                Permission::ScheduleEdit->value,
            ],
        ]);
        self::assertResponseRedirects('/admin/permission-groups');

        $this->entityManager->clear();
        /** @var PermissionGroupRepositoryInterface $groupRepo */
        $groupRepo = static::getContainer()->get(PermissionGroupRepositoryInterface::class);
        $group = $groupRepo->findByCode('carrier_extended');
        self::assertNotNull($group);
        self::assertSame('Traeger Erweitert', $group->getName());
        self::assertTrue($group->hasPermission(Permission::ScheduleEdit));

        // Update group
        $crawler = $this->client->request('GET', '/admin/permission-groups');
        self::assertResponseIsSuccessful();
        $updateAction = sprintf('/admin/permission-groups/%s/update', $group->getId());
        $updateToken = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $updateAction))->attr('value');

        $this->client->request('POST', $updateAction, [
            '_token' => $updateToken,
            'name' => 'Traeger Erweitert V2',
            'description' => 'Aktualisiert',
            'permissions' => [
                Permission::FacilityView->value,
                Permission::ScheduleViewPublic->value,
            ],
        ]);
        self::assertResponseRedirects('/admin/permission-groups');

        $this->entityManager->clear();
        $updatedGroup = $groupRepo->findByCode('carrier_extended');
        self::assertNotNull($updatedGroup);
        self::assertSame('Traeger Erweitert V2', $updatedGroup->getName());
        self::assertFalse($updatedGroup->hasPermission(Permission::ScheduleEdit));

        // Delete custom group
        $crawler = $this->client->request('GET', '/admin/permission-groups');
        $deleteAction = sprintf('/admin/permission-groups/%s/delete', $group->getId());
        $deleteToken = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $deleteAction))->attr('value');

        $this->client->request('POST', $deleteAction, [
            '_token' => $deleteToken,
        ]);
        self::assertResponseRedirects('/admin/permission-groups');

        $this->entityManager->clear();
        self::assertNull($groupRepo->findByCode('carrier_extended'));

        // Audit log shows all three permission group events
        $this->client->request('GET', '/admin/audit-log');
        self::assertResponseIsSuccessful();
        $auditBody = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(SecurityAuditAction::PermissionGroupCreated->value, $auditBody);
        self::assertStringContainsString(SecurityAuditAction::PermissionGroupUpdated->value, $auditBody);
        self::assertStringContainsString(SecurityAuditAction::PermissionGroupDeleted->value, $auditBody);
    }

    public function testLastSuperAdminGuardEnforcedOverHttpAndSecondSuperAdminCanBeManaged(): void
    {
        $super1 = $this->createUser(
            email: 'last-super@example.test',
            displayName: 'Last Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );

        $this->loginUserWithMfa($super1);

        // Attempting to demote the sole active SuperAdmin over HTTP must be blocked with clear flash error
        $crawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $super1->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $super1->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Last Superadmin',
            'role' => UserRole::Admin->value,
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $super1->getIdString()));

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-error', 'letzte aktive Superadmin');

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedSuper1 = $userRepo->findById($super1->getId());
        self::assertNotNull($reloadedSuper1);
        self::assertTrue($reloadedSuper1->isSuperAdmin());

        // Creating a second SuperAdmin succeeds, and then SuperAdmin 1 CAN deactivate & delete SuperAdmin 2
        $super2 = $this->createUser(
            email: 'second-super@example.test',
            displayName: 'Second Superadmin',
            plainPassword: 'SuperPassword456!',
            role: UserRole::SuperAdmin,
        );

        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();

        $toggleAction = sprintf('/accounts/%s/toggle-active', $super2->getIdString());
        $toggleToken = (string) $crawler->filter(sprintf(
            'button[data-row-dialog-target="deactivate-user-dialog"][data-row-action="%s"]',
            $toggleAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $toggleToken);
        $this->client->request('POST', $toggleAction, [
            '_token' => $toggleToken,
            'active' => '0',
        ]);
        self::assertResponseRedirects('/accounts');

        /** @var UserRepositoryInterface $userRepoAfterToggle */
        $userRepoAfterToggle = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedSuper2 = $userRepoAfterToggle->findById($super2->getId());
        self::assertNotNull($reloadedSuper2);
        self::assertFalse($reloadedSuper2->isActive());

        // Delete deactivated SuperAdmin 2
        $crawler = $this->client->request('GET', '/accounts');
        $deleteAction = sprintf('/accounts/%s/delete', $super2->getIdString());
        $deleteToken = (string) $crawler->filter(sprintf(
            'button[data-row-dialog-target="delete-user-dialog"][data-row-action="%s"]',
            $deleteAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $deleteToken);
        $this->client->request('POST', $deleteAction, [
            '_token' => $deleteToken,
        ]);
        self::assertResponseRedirects('/accounts');

        /** @var UserRepositoryInterface $userRepoAfterDelete */
        $userRepoAfterDelete = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertNull($userRepoAfterDelete->findById($super2->getId()));
    }
}
