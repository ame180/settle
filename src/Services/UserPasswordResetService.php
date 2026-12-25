<?php

declare(strict_types=1);

namespace App\Services;

use App\Entity\User;
use App\Exception\EmailNotRegisteredException;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class UserPasswordResetService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * @throws EmailNotRegisteredException when no registered user has the email
     */
    public function findRegisteredUser(string $email): User
    {
        $user = $this->userRepository->findOneBy(['email' => mb_strtolower(trim($email))]);
        if (null === $user || !$user->isRegistered()) {
            throw new EmailNotRegisteredException(trim($email));
        }

        return $user;
    }

    public function reset(User $user, string $plainPassword): void
    {
        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $this->entityManager->flush();
    }
}
