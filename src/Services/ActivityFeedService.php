<?php

declare(strict_types=1);

namespace App\Services;

use App\Dto\ActivityItem;
use App\Dto\ActivityQuery;
use App\Dto\PersonRef;
use App\Entity\Expense;
use App\Entity\Transfer;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Repository\ExpenseRepository;
use App\Repository\TransferRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

class ActivityFeedService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ExpenseRepository $expenseRepository,
        private readonly TransferRepository $transferRepository,
        private readonly UserDebtService $userDebtService,
        private readonly UserRepository $userRepository,
        private readonly PersonRefFactory $personRefFactory,
    ) {
    }

    /**
     * @return list<ActivityItem>
     */
    public function fetch(User $user, ActivityQuery $query): array
    {
        $counterpart = null;
        if (null !== $query->contactId) {
            $counterpart = $this->userRepository->find($query->contactId);
            if (null === $counterpart) {
                return [];
            }
        }

        $rows = null === $counterpart
            ? $this->fetchRows($user, $query)
            : $this->fetchRowsWithContact($user, $counterpart, $query);
        if ([] === $rows) {
            return [];
        }

        $expenseIds = [];
        $transferIds = [];
        foreach ($rows as $row) {
            if (ActivityType::Expense === $row['type']) {
                $expenseIds[] = $row['id'];

                continue;
            }

            $transferIds[] = $row['id'];
        }

        $expenses = $this->indexById($this->expenseRepository->findByIdsWithDebts($expenseIds));
        $transfers = $this->indexById($this->transferRepository->findByIdsWithParties($transferIds));
        $people = $this->personRefFactory->createMany($user, $this->collectParties($expenses, $transfers));

        $items = [];
        foreach ($rows as $row) {
            $item = ActivityType::Expense === $row['type']
                ? $this->buildExpenseItem($expenses[$row['id']] ?? null, $user, $counterpart, $people, $row['settled'])
                : $this->buildTransferItem($transfers[$row['id']] ?? null, $user, $people, $row['settled']);

            if (null === $item) {
                continue;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return list<array{type: ActivityType, id: int, settled: null}>
     */
    private function fetchRows(User $user, ActivityQuery $query): array
    {
        $sql = <<<SQL
            SELECT 'expense' AS item_type, e.id AS item_id, e.occurred_on AS occurred_on, e.created_at AS created_at
            FROM expense e
            WHERE e.payee_id = :userId OR EXISTS (SELECT 1 FROM debt d WHERE d.expense_id = e.id AND d.payer_id = :userId)
            UNION ALL
            SELECT 'transfer' AS item_type, t.id AS item_id, t.occurred_on AS occurred_on, t.created_at AS created_at
            FROM transfer t
            WHERE t.payer_id = :userId OR t.payee_id = :userId
            ORDER BY occurred_on DESC, created_at DESC, item_id DESC, item_type DESC
            LIMIT :limit OFFSET :offset
            SQL;

        $rows = $this->connection->executeQuery(
            $sql,
            ['userId' => $user->getId(), 'limit' => $query->limit, 'offset' => $query->offset],
            ['userId' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        )->fetchAllAssociative();

        return array_map(
            static fn (array $row): array => [
                'type' => ActivityType::from((string) $row['item_type']),
                'id' => (int) $row['item_id'],
                'settled' => null,
            ],
            $rows
        );
    }

    /**
     * Reads the pair's whole history, not just the page: what is settled depends on the running
     * balance since the first item.
     *
     * @return list<array{type: ActivityType, id: int, settled: bool}>
     */
    private function fetchRowsWithContact(User $user, User $contact, ActivityQuery $query): array
    {
        $sql = <<<SQL
            SELECT 'expense' AS item_type, e.id AS item_id, e.occurred_on AS occurred_on, e.created_at AS created_at,
                e.currency AS currency, SUM(CASE WHEN e.payee_id = :userId THEN d.amount ELSE -d.amount END) AS value
            FROM expense e
            JOIN debt d ON d.expense_id = e.id
            WHERE (e.payee_id = :userId AND d.payer_id = :contactId) OR (e.payee_id = :contactId AND d.payer_id = :userId)
            GROUP BY e.id, e.occurred_on, e.created_at, e.currency
            UNION ALL
            SELECT 'transfer' AS item_type, t.id AS item_id, t.occurred_on AS occurred_on, t.created_at AS created_at,
                t.currency AS currency, CASE WHEN t.payer_id = :userId THEN t.amount ELSE -t.amount END AS value
            FROM transfer t
            WHERE (t.payer_id = :userId AND t.payee_id = :contactId) OR (t.payer_id = :contactId AND t.payee_id = :userId)
            ORDER BY occurred_on DESC, created_at DESC, item_id DESC, item_type DESC
            SQL;

        /** @var list<array{item_type: string, item_id: int|string, currency: string, value: string}> $rows */
        $rows = $this->connection->executeQuery(
            $sql,
            ['userId' => $user->getId(), 'contactId' => $contact->getId()],
            ['userId' => ParameterType::INTEGER, 'contactId' => ParameterType::INTEGER],
        )->fetchAllAssociative();

        $openCount = $this->countOpenRows($rows);

        $items = [];
        foreach (array_slice($rows, $query->offset, $query->limit, true) as $index => $row) {
            $items[] = [
                'type' => ActivityType::from($row['item_type']),
                'id' => (int) $row['item_id'],
                'settled' => $index >= $openCount,
            ];
        }

        return $items;
    }

    /**
     * How many of the newest rows came after the pair was last even in every currency.
     *
     * @param list<array{currency: string, value: string, ...}> $rows newest first
     */
    private function countOpenRows(array $rows): int
    {
        $openCount = count($rows);
        $balances = [];
        foreach (array_reverse($rows, true) as $index => $row) {
            $balance = bcadd($balances[$row['currency']] ?? '0', $row['value'], 2);
            if (0 === bccomp($balance, '0', 2)) {
                unset($balances[$row['currency']]);
            } else {
                $balances[$row['currency']] = $balance;
            }

            if ([] === $balances) {
                $openCount = $index;
            }
        }

        return $openCount;
    }

    /**
     * @template T of Expense|Transfer
     *
     * @param list<T> $entities
     *
     * @return array<int, T>
     */
    private function indexById(array $entities): array
    {
        $indexed = [];
        foreach ($entities as $entity) {
            $indexed[(int) $entity->getId()] = $entity;
        }

        return $indexed;
    }

    /**
     * @param array<int, Expense>  $expenses
     * @param array<int, Transfer> $transfers
     *
     * @return list<User>
     */
    private function collectParties(array $expenses, array $transfers): array
    {
        $parties = [];
        foreach ($expenses as $expense) {
            $parties[] = $expense->getPayee();
        }

        foreach ($transfers as $transfer) {
            $parties[] = $transfer->getPayer();
            $parties[] = $transfer->getPayee();
        }

        return $parties;
    }

    /**
     * @param array<int, PersonRef> $people
     */
    private function buildExpenseItem(?Expense $expense, User $user, ?User $counterpart, array $people, ?bool $settled): ?ActivityItem
    {
        if (null === $expense) {
            return null;
        }

        $value = null === $counterpart
            ? $this->userDebtService->calculateExpenseBalanceForUser($expense, $user)
            : $this->userDebtService->calculateExpenseBalanceBetween($expense, $user, $counterpart);

        return new ActivityItem(
            type: ActivityType::Expense,
            id: (int) $expense->getId(),
            occurredOn: $expense->getOccurredOn(),
            currency: $expense->getCurrency(),
            amount: $expense->getAmount(),
            value: $value,
            title: $expense->getTitle(),
            description: $expense->getDescription(),
            payee: $people[(int) $expense->getPayee()->getId()],
            payer: null,
            category: $expense->getCategory(),
            recurring: null !== $expense->getSeries(),
            settled: $settled,
        );
    }

    /**
     * @param array<int, PersonRef> $people
     */
    private function buildTransferItem(?Transfer $transfer, User $user, array $people, ?bool $settled): ?ActivityItem
    {
        if (null === $transfer) {
            return null;
        }

        $amount = $transfer->getAmount();
        $value = $transfer->getPayer()->isSameAs($user)
            ? bcadd($amount, '0', 2)
            : bcsub('0', $amount, 2);

        return new ActivityItem(
            type: ActivityType::Transfer,
            id: (int) $transfer->getId(),
            occurredOn: $transfer->getOccurredOn(),
            currency: $transfer->getCurrency(),
            amount: $amount,
            value: $value,
            title: $transfer->getDescription(),
            description: null,
            payee: $people[(int) $transfer->getPayee()->getId()],
            payer: $people[(int) $transfer->getPayer()->getId()],
            category: null,
            settled: $settled,
        );
    }
}
