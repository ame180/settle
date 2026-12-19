<?php

declare(strict_types=1);

namespace App\Dto;

use App\Validator\Constraints\Password;
use Symfony\Component\Validator\Constraints as Assert;

readonly class PasswordChangeRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $currentPassword,

        #[Password]
        public string $newPassword,
    ) {
    }
}
