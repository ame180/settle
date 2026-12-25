<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\ActivityType;
use App\Enum\ExpenseCategory;

readonly class ActivityItem
{
    /**
     * @param ?bool $settled whether the pair was even at this item or any later one; null without a contact filter
     */
    public function __construct(
        public ActivityType $type,
        public int $id,
        public \DateTimeImmutable $occurredOn,
        public string $currency,
        public string $amount,
        public string $value,
        public ?string $title,
        public ?string $description,
        public PersonRef $payee,
        public ?PersonRef $payer,
        public ?ExpenseCategory $category,
        public bool $recurring = false,
        public ?bool $settled = null,
    ) {
    }
}
