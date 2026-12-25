<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class UserResetPasswordCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testResetsPasswordForExistingUser(): void
    {
        $user = $this->persistUser('forgot@example.com', 'old-password');

        $commandTester = $this->executeCommand('forgot@example.com', 'new-temporary-password');

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Password reset successfully for forgot@example.com', $commandTester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'forgot@example.com']);
        $this->assertNotNull($reloaded);
        $passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($passwordHasher->isPasswordValid($reloaded, 'new-temporary-password'));
        $this->assertFalse($passwordHasher->isPasswordValid($reloaded, 'old-password'));
        $this->assertSame($user->getId(), $reloaded->getId());
    }

    public function testNormalizesEmailToFindUser(): void
    {
        $this->persistUser('forgot@example.com', 'old-password');

        $commandTester = $this->executeCommand(' FORGOT@Example.com ', 'new-temporary-password');

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
    }

    public function testFailsForUnknownEmail(): void
    {
        $commandTester = $this->executeCommand('nobody@example.com', 'new-temporary-password');

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('No registered user with email "nobody@example.com" exists.', $commandTester->getDisplay());
        $this->assertStringNotContainsString('New temporary password', $commandTester->getDisplay());
    }

    public function testFailsForUnregisteredShadowUser(): void
    {
        $shadowUser = (new User())->setEmail('shadow@example.com');
        $this->entityManager->persist($shadowUser);
        $this->entityManager->flush();

        $commandTester = $this->executeCommand('shadow@example.com', 'new-temporary-password');

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('No registered user with email "shadow@example.com" exists.', $commandTester->getDisplay());
        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(User::class)->find($shadowUser->getId());
        $this->assertNotNull($reloaded);
        $this->assertNull($reloaded->getPassword());
    }

    /**
     * @dataProvider invalidPasswordProvider
     */
    public function testFailsForInvalidPassword(string $invalidPassword): void
    {
        $user = $this->persistUser('forgot@example.com', 'old-password');

        $commandTester = $this->executeCommand('forgot@example.com', $invalidPassword);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('Invalid password:', $commandTester->getDisplay());
        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($reloaded);
        $passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($passwordHasher->isPasswordValid($reloaded, 'old-password'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPasswordProvider(): iterable
    {
        yield 'too short' => [str_repeat('a', 7)];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'empty' => [''];
    }

    private function persistUser(string $email, string $plainPassword): User
    {
        $passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = (new User())->setEmail($email);
        $user->setPassword($passwordHasher->hashPassword($user, $plainPassword));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function executeCommand(string $email, string $password): CommandTester
    {
        $application = new Application(self::$kernel);
        $command = $application->find('app:user:reset-password');
        $commandTester = new CommandTester($command);
        $commandTester->setInputs([$password]);
        $commandTester->execute(['email' => $email]);

        return $commandTester;
    }
}
