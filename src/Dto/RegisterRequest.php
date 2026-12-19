<?php

declare(strict_types=1);

namespace App\Dto;

use App\Validator\Constraints\Password;
use Symfony\Component\Validator\Constraints as Assert;

readonly class RegisterRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Email(normalizer: 'trim')]
        #[Assert\Length(max: 180, normalizer: 'trim')]
        public string $email,

        #[Password]
        public string $password,

        #[Assert\Length(max: 64, normalizer: 'trim')]
        public ?string $name = null,
    ) {
    }
}
