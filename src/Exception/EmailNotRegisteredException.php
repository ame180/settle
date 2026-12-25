<?php

declare(strict_types=1);

namespace App\Exception;

class EmailNotRegisteredException extends \DomainException
{
    public function __construct(string $email)
    {
        parent::__construct(sprintf('No registered user with email "%s" exists. Use app:user:create to create or claim the account.', $email));
    }
}
