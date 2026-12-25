<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Contact;
use App\Entity\Debt;
use App\Entity\Expense;
use App\Entity\Transfer;
use App\Entity\User;
use App\Enum\ExpenseCategory;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class ActivityApiControllerTest extends ApiTestCase
{
    public function testActivityNotLoggedIn(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/activity');

        $this->assertResponseStatusCodeSame(401);
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
    }

    public function testActivityStructure(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $payee = UserFactory::createUser();
        $debtor = UserFactory::createUser();
        $entityManager->persist($payee);
        $entityManager->persist($debtor);

        $expense = $this->createExpense($payee, $debtor, '100.00', '2026-02-02', 'Dinner', 'Friday dinner');
        $expense->setCategory(ExpenseCategory::FoodAndDrink);
        $this->createTransfer($debtor, $payee, '40.00', '2026-02-01', 'Partial repayment');

        $entityManager->flush();

        $client->loginUser($payee);
        $client->request('GET', '/api/activity');

        $this->assertJsonResponseIsSuccessful();
        $this->assertJsonStructure([
            0 => ['type', 'id', 'occurredOn', 'currency', 'amount', 'value', 'title', 'description', 'payee' => ['id', 'displayName', 'email'], 'payer', 'category'],
        ]);

        $response = $this->getJsonResponse();
        $this->assertCount(2, $response);

        $expenseItem = $response[0];
        $this->assertSame('expense', $expenseItem['type']);
        $this->assertSame('Dinner', $expenseItem['title']);
        $this->assertSame('Friday dinner', $expenseItem['description']);
        $this->assertSame('100.00', $expenseItem['amount']);
        $this->assertSame('PLN', $expenseItem['currency']);
        $this->assertSame($payee->getId(), $expenseItem['payee']['id']);
        $this->assertSame($payee->getEmail(), $expenseItem['payee']['email']);
        $this->assertNull($expenseItem['payer']);
        $this->assertSame('food_and_drink', $expenseItem['category']);
        $this->assertStringStartsWith('2026-02-02', $expenseItem['occurredOn']);

        $transferItem = $response[1];
        $this->assertSame('transfer', $transferItem['type']);
        $this->assertSame('Partial repayment', $transferItem['title']);
        $this->assertNull($transferItem['description']);
        $this->assertSame('40.00', $transferItem['amount']);
        $this->assertSame($payee->getId(), $transferItem['payee']['id']);
        $this->assertSame($payee->getEmail(), $transferItem['payee']['email']);
        $this->assertSame($debtor->getId(), $transferItem['payer']['id']);
        $this->assertSame($debtor->getEmail(), $transferItem['payer']['email']);
        $this->assertArrayHasKey('category', $transferItem);
        $this->assertNull($transferItem['category']);
    }

    public function testActivityInterleavesExpensesAndTransfersByOccurredOnDesc(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);

        $this->createExpense($user, $contact, '10.00', '2026-03-01', 'Expense 1');
        $this->createTransfer($contact, $user, '20.00', '2026-03-02', 'Transfer 2');
        $this->createExpense($contact, $user, '30.00', '2026-03-03', 'Expense 3');
        $this->createTransfer($user, $contact, '40.00', '2026-03-04', 'Transfer 4');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity');

        $this->assertJsonResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertSame(
            [
                ['transfer', 'Transfer 4'],
                ['expense', 'Expense 3'],
                ['transfer', 'Transfer 2'],
                ['expense', 'Expense 1'],
            ],
            array_map(static fn (array $item): array => [$item['type'], $item['title']], $response)
        );
    }

    public function testActivityPaginatesExpensesAndTransfersAsOneList(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);

        $this->createExpense($user, $contact, '10.00', '2026-04-01', 'Item 1');
        $this->createTransfer($contact, $user, '20.00', '2026-04-02', 'Item 2');
        $this->createExpense($contact, $user, '30.00', '2026-04-03', 'Item 3');
        $this->createTransfer($user, $contact, '40.00', '2026-04-04', 'Item 4');
        $this->createExpense($user, $contact, '50.00', '2026-04-05', 'Item 5');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity', ['limit' => 2, 'offset' => 2]);

        $this->assertJsonResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertCount(2, $response);
        $this->assertSame('Item 3', $response[0]['title']);
        $this->assertSame('expense', $response[0]['type']);
        $this->assertSame('Item 2', $response[1]['title']);
        $this->assertSame('transfer', $response[1]['type']);
    }

    public function testPaginationIsStableForItemsOnTheSameDate(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);

        $this->createExpense($user, $contact, '10.00', '2026-04-10', 'Expense A');
        $this->createExpense($contact, $user, '20.00', '2026-04-10', 'Expense B');
        $this->createTransfer($contact, $user, '30.00', '2026-04-10', 'Transfer A');
        $this->createTransfer($user, $contact, '40.00', '2026-04-10', 'Transfer B');

        $entityManager->flush();

        $client->loginUser($user);

        $pagedItems = [];
        for ($offset = 0; $offset < 10; ++$offset) {
            $client->request('GET', '/api/activity', ['limit' => 1, 'offset' => $offset]);
            $this->assertJsonResponseIsSuccessful();

            $page = $this->getJsonResponse();
            if ([] === $page) {
                break;
            }

            $this->assertCount(1, $page);
            $pagedItems[] = $page[0]['type'].':'.$page[0]['id'];
        }

        $this->assertCount(4, $pagedItems);
        $this->assertSame($pagedItems, array_values(array_unique($pagedItems)));

        $client->request('GET', '/api/activity', ['limit' => 10]);
        $this->assertJsonResponseIsSuccessful();

        $singleRequest = $this->getJsonResponse();
        $this->assertSame(
            $pagedItems,
            array_map(static fn (array $item): string => $item['type'].':'.$item['id'], $singleRequest)
        );
        $this->assertEqualsCanonicalizing(
            ['Expense A', 'Expense B', 'Transfer A', 'Transfer B'],
            array_map(static fn (array $item): string => $item['title'], $singleRequest)
        );
    }

    public function testActivityRejectsOutOfRangePagination(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->flush();

        $client->loginUser($user);

        $client->request('GET', '/api/activity', ['limit' => 101]);
        $this->assertResponseStatusCodeSame(400);

        $client->request('GET', '/api/activity', ['offset' => -1]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testActivityValueIsSignedPerExpenseSide(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $payee = UserFactory::createUser();
        $debtor = UserFactory::createUser();
        $entityManager->persist($payee);
        $entityManager->persist($debtor);

        $expense = new Expense($payee, 'Groceries', null, '100.00', new \DateTimeImmutable('2026-05-01'));
        $entityManager->persist($expense);
        $this->addDebt($expense, $debtor, '60.00');
        $this->addDebt($expense, $payee, '40.00');

        $entityManager->flush();

        $client->loginUser($payee);
        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();

        $payeeResponse = $this->getJsonResponse();
        $this->assertCount(1, $payeeResponse);
        $this->assertSame('60.00', $payeeResponse[0]['value']);
        $this->assertSame('100.00', $payeeResponse[0]['amount']);

        $client->loginUser($debtor);
        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();

        $debtorResponse = $this->getJsonResponse();
        $this->assertCount(1, $debtorResponse);
        $this->assertSame('-60.00', $debtorResponse[0]['value']);
    }

    public function testActivityValueIsSignedPerTransferSide(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $payer = UserFactory::createUser();
        $payee = UserFactory::createUser();
        $entityManager->persist($payer);
        $entityManager->persist($payee);

        $this->createTransfer($payer, $payee, '25.00', '2026-06-01', 'Settle up');

        $entityManager->flush();

        $client->loginUser($payer);
        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();

        $payerResponse = $this->getJsonResponse();
        $this->assertCount(1, $payerResponse);
        $this->assertSame('25.00', $payerResponse[0]['value']);

        $client->loginUser($payee);
        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();

        $payeeResponse = $this->getJsonResponse();
        $this->assertCount(1, $payeeResponse);
        $this->assertSame('-25.00', $payeeResponse[0]['value']);
    }

    public function testActivityExcludesItemsTheUserIsNotPartOf(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $strangerOne = UserFactory::createUser();
        $strangerTwo = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($strangerOne);
        $entityManager->persist($strangerTwo);

        $this->createExpense($strangerOne, $strangerTwo, '10.00', '2026-07-01', 'Not mine');
        $this->createTransfer($strangerOne, $strangerTwo, '10.00', '2026-07-02', 'Not mine either');
        $this->createExpense($user, $strangerOne, '10.00', '2026-07-03', 'Mine');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity');

        $this->assertJsonResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertCount(1, $response);
        $this->assertSame('Mine', $response[0]['title']);
    }

    public function testActivityFiltersByContact(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $otherContact = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);
        $entityManager->persist($otherContact);

        $this->createExpense($user, $contact, '10.00', '2026-08-01', 'Shared expense');
        $this->createTransfer($contact, $user, '20.00', '2026-08-02', 'Shared transfer');
        $this->createExpense($user, $otherContact, '30.00', '2026-08-03', 'Other expense');
        $this->createTransfer($user, $otherContact, '40.00', '2026-08-04', 'Other transfer');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity', ['contactId' => $contact->getId()]);

        $this->assertJsonResponseIsSuccessful();

        $response = $this->getJsonResponse();
        $this->assertSame(
            ['Shared transfer', 'Shared expense'],
            array_map(static fn (array $item): string => $item['title'], $response)
        );
    }

    public function testActivityContactFilterExcludesCoDebtorOnlyExpense(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $thirdParty = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);
        $entityManager->persist($thirdParty);

        $expense = new Expense($thirdParty, 'Third party dinner', null, '100.00', new \DateTimeImmutable('2026-09-01'));
        $entityManager->persist($expense);
        $this->addDebt($expense, $user, '50.00');
        $this->addDebt($expense, $contact, '50.00');

        $entityManager->flush();

        $client->loginUser($user);

        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();
        $this->assertCount(1, $this->getJsonResponse());

        $client->request('GET', '/api/activity', ['contactId' => $contact->getId()]);
        $this->assertJsonResponseIsSuccessful();
        $this->assertSame([], $this->getJsonResponse());
    }

    public function testActivityWithUnknownContactReturnsEmptyList(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);

        $this->createExpense($user, $contact, '10.00', '2026-10-01', 'Shared expense');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity', ['contactId' => 99999999]);

        $this->assertJsonResponseIsSuccessful();
        $this->assertSame([], $this->getJsonResponse());
    }

    public function testActivityContactFilterShowsPairwiseValue(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $otherDebtor = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->persist($contact);
        $entityManager->persist($otherDebtor);

        $myExpense = new Expense($user, 'Split three ways', null, '90.00', new \DateTimeImmutable('2026-09-02'));
        $entityManager->persist($myExpense);
        $this->addDebt($myExpense, $user, '30.00');
        $this->addDebt($myExpense, $contact, '30.00');
        $this->addDebt($myExpense, $otherDebtor, '30.00');

        $contactExpense = new Expense($contact, 'Their dinner', null, '60.00', new \DateTimeImmutable('2026-09-01'));
        $entityManager->persist($contactExpense);
        $this->addDebt($contactExpense, $user, '25.00');
        $this->addDebt($contactExpense, $otherDebtor, '35.00');

        $entityManager->flush();

        $client->loginUser($user);

        $client->request('GET', '/api/activity');
        $this->assertJsonResponseIsSuccessful();
        $this->assertSame(['60.00', '-25.00'], array_column($this->getJsonResponse(), 'value'));

        $client->request('GET', '/api/activity', ['contactId' => $contact->getId()]);
        $this->assertJsonResponseIsSuccessful();
        $this->assertSame(['30.00', '-25.00'], array_column($this->getJsonResponse(), 'value'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidQueryProvider(): array
    {
        return [
            'zero contactId' => ['contactId=0'],
            'negative contactId' => ['contactId=-1'],
            'non-numeric contactId' => ['contactId=abc'],
            'zero limit' => ['limit=0'],
        ];
    }

    /**
     * @dataProvider invalidQueryProvider
     */
    public function testActivityRejectsInvalidQuery(string $queryString): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity?'.$queryString);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testActivityRejectsOwnIdAsContact(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $entityManager->persist($user);
        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity', ['contactId' => $user->getId()]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testActivityUsesViewerNicknameAsDisplayName(): void
    {
        $client = static::createClient();
        $entityManager = $this->getEntityManager();

        $user = UserFactory::createUser();
        $named = UserFactory::createUser('named@example.com')->setName('Anna');
        $nicknamed = UserFactory::createUser('nicknamed@example.com')->setName('Robert');
        $entityManager->persist($user);
        $entityManager->persist($named);
        $entityManager->persist($nicknamed);
        $entityManager->persist(new Contact($user, $nicknamed, 'Bob'));

        $this->createExpense($named, $user, '10.00', '2026-10-02', 'From Anna');
        $this->createExpense($nicknamed, $user, '10.00', '2026-10-01', 'From Bob');

        $entityManager->flush();

        $client->loginUser($user);
        $client->request('GET', '/api/activity');

        $this->assertJsonResponseIsSuccessful();
        $response = $this->getJsonResponse();
        $this->assertSame('Anna', $response[0]['payee']['displayName']);
        $this->assertSame('Bob', $response[1]['payee']['displayName']);
    }

    public function testContactActivityIsSettledUpToTheLastTimeThePairWasEven(): void
    {
        [$client, $user, $contact] = $this->createClientAndPair();

        $this->createExpense($user, $contact, '30.00', '2026-05-01', 'Lunch');
        $this->createTransfer($contact, $user, '30.00', '2026-05-02', 'First settle-up');
        $this->createExpense($contact, $user, '80.10', '2026-05-03', 'Groceries');
        $this->createTransfer($user, $contact, '80.10', '2026-05-04', 'Second settle-up');
        $this->createExpense($user, $contact, '12.00', '2026-05-04', 'Dinner the same day');
        $this->createExpense($user, $contact, '5.00', '2026-05-05', 'Coffee');

        $this->getEntityManager()->flush();
        // The fixtures share a creation time, which is what orders rows within a day.
        $this->getEntityManager()->getConnection()->update('expense', ['created_at' => '2030-01-01 12:00:00'], ['title' => 'Dinner the same day']);

        $expected = [
            'Coffee' => false,
            'Dinner the same day' => false,
            'Second settle-up' => true,
            'Groceries' => true,
            'First settle-up' => true,
            'Lunch' => true,
        ];
        $this->assertSame($expected, $this->fetchSettledByTitle($client, $user, $contact));
        $this->assertSame($expected, $this->fetchSettledByTitle($client, $contact, $user));
    }

    public function testContactActivitySettledFlagDoesNotDependOnThePage(): void
    {
        [$client, $user, $contact] = $this->createClientAndPair();

        $this->createExpense($user, $contact, '30.00', '2026-05-01', 'Lunch');
        $this->createTransfer($contact, $user, '30.00', '2026-05-02', 'Settle-up');
        $this->createExpense($user, $contact, '10.00', '2026-05-03', 'Cinema');
        $this->createExpense($user, $contact, '10.00', '2026-05-04', 'Taxi');
        $this->getEntityManager()->flush();

        $this->assertSame(
            ['Cinema' => false, 'Settle-up' => true],
            $this->fetchSettledByTitle($client, $user, $contact, ['limit' => 2, 'offset' => 1]),
        );
    }

    public function testContactActivityIsNotSettledWhileAnotherCurrencyIsOpen(): void
    {
        [$client, $user, $contact] = $this->createClientAndPair();

        $euroExpense = new Expense($user, 'Hostel', null, '40.00', new \DateTimeImmutable('2026-05-01'), 'EUR');
        $this->getEntityManager()->persist($euroExpense);
        $debt = new Debt($contact, $euroExpense, '40.00', 'EUR');
        $euroExpense->addDebt($debt);
        $this->getEntityManager()->persist($debt);
        $this->createExpense($user, $contact, '30.00', '2026-05-02', 'Lunch');
        $this->createTransfer($contact, $user, '30.00', '2026-05-03', 'Settle-up');
        $this->getEntityManager()->flush();

        $this->assertSame(
            ['Settle-up' => false, 'Lunch' => false, 'Hostel' => false],
            $this->fetchSettledByTitle($client, $user, $contact),
        );
    }

    public function testBackdatedExpenseReopensSettledContactActivity(): void
    {
        [$client, $user, $contact] = $this->createClientAndPair();

        $this->createExpense($user, $contact, '30.00', '2026-05-01', 'Lunch');
        $this->createTransfer($contact, $user, '30.00', '2026-05-03', 'Settle-up');
        $this->getEntityManager()->flush();
        $this->assertSame(['Settle-up' => true, 'Lunch' => true], $this->fetchSettledByTitle($client, $user, $contact));

        $this->createExpense(
            $this->getEntityManager()->getReference(User::class, $user->getId()),
            $this->getEntityManager()->getReference(User::class, $contact->getId()),
            '20.00', '2026-05-02', 'Forgotten',
        );
        $this->getEntityManager()->flush();

        $this->assertSame(
            ['Settle-up' => false, 'Forgotten' => false, 'Lunch' => false],
            $this->fetchSettledByTitle($client, $user, $contact),
        );
    }

    public function testActivityWithoutContactHasNoSettledState(): void
    {
        [$client, $user, $contact] = $this->createClientAndPair();
        $this->createExpense($user, $contact, '30.00', '2026-05-01', 'Lunch');
        $this->getEntityManager()->flush();

        $this->assertSame(['Lunch' => null], $this->fetchSettledByTitle($client, $user, null));
    }

    /**
     * @return array{KernelBrowser, User, User}
     */
    private function createClientAndPair(): array
    {
        $client = static::createClient();
        $user = UserFactory::createUser();
        $contact = UserFactory::createUser();
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->persist($contact);

        return [$client, $user, $contact];
    }

    /**
     * @param array<string, int> $page
     *
     * @return array<string, ?bool> keyed by title, newest first
     */
    private function fetchSettledByTitle(KernelBrowser $client, User $viewer, ?User $contact, array $page = []): array
    {
        $client->loginUser($viewer);
        $client->request('GET', '/api/activity', $page + (null === $contact ? [] : ['contactId' => $contact->getId()]));
        $this->assertJsonResponseIsSuccessful();

        return array_column($this->getJsonResponse(), 'settled', 'title');
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function createExpense(User $payee, User $debtor, string $amount, string $occurredOn, string $title, ?string $description = null): Expense
    {
        $entityManager = $this->getEntityManager();

        $expense = new Expense($payee, $title, $description, $amount, new \DateTimeImmutable($occurredOn));
        $entityManager->persist($expense);
        $this->addDebt($expense, $debtor, $amount);

        return $expense;
    }

    private function addDebt(Expense $expense, User $payer, string $amount): void
    {
        $debt = new Debt($payer, $expense, $amount);
        $expense->addDebt($debt);
        $this->getEntityManager()->persist($debt);
    }

    private function createTransfer(User $payer, User $payee, string $amount, string $occurredOn, ?string $description = null): Transfer
    {
        $entityManager = $this->getEntityManager();

        $transfer = new Transfer($payer, $payee, $amount, new \DateTimeImmutable($occurredOn), $description);
        $entityManager->persist($transfer);

        return $transfer;
    }
}
