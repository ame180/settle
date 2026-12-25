<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\EmailNotRegisteredException;
use App\Services\UserPasswordResetService;
use App\Validator\Constraints\Password;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(
    name: 'app:user:reset-password',
    description: 'Sets a new temporary password for an existing User',
)]
final class UserResetPasswordCommand extends Command
{
    public function __construct(
        private readonly UserPasswordResetService $userPasswordResetService,
        private readonly ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'User email');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = trim((string) $input->getArgument('email'));

        if ('' === $email) {
            $io->error('Email cannot be empty');

            return Command::FAILURE;
        }

        try {
            $user = $this->userPasswordResetService->findRegisteredUser($email);
        } catch (EmailNotRegisteredException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $password = (string) $io->askHidden('New temporary password');

        $violations = $this->validator->validate($password, new Password());
        if ($violations->count() > 0) {
            $io->error('Invalid password: '.$violations->get(0)->getMessage());

            return Command::FAILURE;
        }

        $this->userPasswordResetService->reset($user, $password);

        $io->success(sprintf('Password reset successfully for %s', $email));

        return Command::SUCCESS;
    }
}
