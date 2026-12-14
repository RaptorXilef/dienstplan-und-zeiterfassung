<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class LoginFlowTest extends DatabaseWebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/facilities');

        self::assertResponseRedirects('/login');
    }

    public function testValidCredentialsLogInAndRedirectToDashboardForSingleFacilityUser(): void
    {
        $facility = $this->createFacility('Kita Testheim');
        $this->createUser(
            email: 'leitung-login@example.test',
            displayName: 'Test Leitung',
            plainPassword: 'StrongPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm('leitung-login@example.test', 'StrongPassword123!');

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Heute in Kita Testheim');
    }

    public function testInvalidCredentialsAreRejected(): void
    {
        $facility = $this->createFacility('Kita Testheim');
        $this->createUser(
            email: 'leitung-badpw@example.test',
            displayName: 'Test Leitung',
            plainPassword: 'StrongPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm('leitung-badpw@example.test', 'WrongPassword999!');

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-error', 'Ungueltige Anmeldedaten');
    }

    public function testInactiveUserIsRejectedAtLogin(): void
    {
        $facility = $this->createFacility('Kita Testheim');
        $this->createUser(
            email: 'inactive-user@example.test',
            displayName: 'Deaktivierter Account',
            plainPassword: 'StrongPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            isActive: false,
        );

        $this->submitLoginForm('inactive-user@example.test', 'StrongPassword123!');

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-error', 'deaktiviert');
    }

    public function testLogoutInvalidatesSession(): void
    {
        $facility = $this->createFacility('Kita Testheim');
        $this->createUser(
            email: 'logout-user@example.test',
            displayName: 'Logout User',
            plainPassword: 'StrongPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->submitLoginForm('logout-user@example.test', 'StrongPassword123!');
        $this->client->followRedirect();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $logoutForm = $crawler->selectButton('Abmelden')->form();
        $this->client->submit($logoutForm);
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/login');
    }

    public function testCreateAdminCliCommandCreatesGlobalAdminSafely(): void
    {
        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $command = $application->find('app:user:create-admin');
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--email' => 'cli-admin@example.test',
            '--name' => 'CLI Admin',
            '--password' => 'VerySecureAdminPass1!',
        ], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode);

        /** @var UserRepositoryInterface $userRepository */
        $userRepository = static::getContainer()->get(UserRepositoryInterface::class);
        $created = $userRepository->findByEmail('cli-admin@example.test');

        self::assertNotNull($created);
        self::assertTrue($created->isSystemAdmin());
        self::assertNull($created->getFacilityId());
        self::assertTrue($created->isActive());

        // Missing password in non-interactive mode must fail
        $failExit = $tester->execute([
            '--email' => 'cli-admin-nopw@example.test',
            '--name' => 'No Pass',
        ], ['interactive' => false]);
        self::assertSame(Command::FAILURE, $failExit);
    }
}
