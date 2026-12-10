<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\UserRepository;
use App\Service\Health\AccountHealthInspector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * /healthz says when mail has stopped arriving, by the health page's own rule.
 *
 * The case it exists for: a mailbox's password stops working, every sync of it
 * fails, and nothing else on the instance is wrong. Database, queue and workers
 * all stay green; only this turns. It must not turn for one dropped connection,
 * nor for an account somebody switched off.
 */
final class HealthMailSyncTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->user = $user;
        $this->connection->beginTransaction();
        // Start from a clean slate inside the transaction, whatever other tests left.
        $this->connection->executeStatement('UPDATE account SET sync_failure_count = 0, last_sync_error = NULL');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testSyncingAccountsReportOk(): void
    {
        $this->account(failures: 0, active: true);

        $body = $this->health();

        self::assertSame('ok', $body['mail_sync']);
        self::assertTrue($body['checks']['mail_sync']);
        self::assertSame('ok', $body['status']);
    }

    public function testOneDroppedConnectionIsNotAnOutage(): void
    {
        $this->account(failures: AccountHealthInspector::SYNC_FAILURES_BEFORE_REPORTING - 1, active: true);

        self::assertSame('ok', $this->health()['mail_sync']);
    }

    public function testAMailboxThatKeepsFailingTurnsItRed(): void
    {
        $this->account(failures: AccountHealthInspector::SYNC_FAILURES_BEFORE_REPORTING, active: true);

        $this->client->request('GET', '/healthz');
        $body     = json_decode((string) $this->client->getResponse()->getContent(), true);

        // Still serving: a failing mailbox is not a reason to restart the instance.
        self::assertResponseIsSuccessful();
        self::assertSame('ok', $body['status']);
        self::assertSame('failing', $body['mail_sync']);
        self::assertFalse($body['checks']['mail_sync']);
    }

    public function testASwitchedOffAccountDoesNotCount(): void
    {
        $this->account(failures: 50, active: false);

        self::assertSame('ok', $this->health()['mail_sync']);
    }

    public function testItNamesNoMailbox(): void
    {
        $account = $this->account(failures: 9, active: true);

        $this->client->request('GET', '/healthz');
        $raw = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString((string) $account->email, $raw);
        self::assertStringNotContainsString('refused', $raw);
    }

    /** @return array<string,mixed> */
    private function health(): array
    {
        $this->client->request('GET', '/healthz');

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function account(int $failures, bool $active): Account
    {
        $account = new Account();
        $account->usr            = $this->user;
        $account->email          = 'health-' . uniqid('', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->isActive       = $active;

        for ($i = 0; $i < $failures; ++$i) {
            $account->recordSyncFailure('Authentication refused');
        }

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}
