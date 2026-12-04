<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Testing;

use Dev1\Pey\Clock\SystemClock;
use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Request\UpdatePaymentLinkRequest;
use Dev1\Pey\Dto\Response\AmountBreakdown;
use Dev1\Pey\Dto\Response\BankAccount;
use Dev1\Pey\Dto\Response\BankAccountRegistration;
use Dev1\Pey\Dto\Response\CreatedPaymentLink;
use Dev1\Pey\Dto\Response\PaymentLink;
use Dev1\Pey\Dto\Response\PushNotification;
use Dev1\Pey\Dto\Response\QrCode;
use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Dto\Response\TransactionMetadata;
use Dev1\Pey\Dto\Response\TransactionPage;
use Dev1\Pey\Dto\Response\TransactionSummary;
use Dev1\Pey\Dto\Response\UpdatedPaymentLink;
use Dev1\Pey\Enum\CodiStatus;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Enum\PayableType;
use Dev1\Pey\Enum\PaymentLinkStatus;
use Dev1\Pey\Enum\PaymentMethod;
use Dev1\Pey\Enum\TransactionStatus;
use Dev1\Pey\Exception\ApiException;
use Dev1\Pey\Exception\NotFoundException;
use Dev1\Pey\Exception\PeyException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Http\ApiError;
use Dev1\Pey\Http\Json;
use Dev1\Pey\Http\JsonNumber;
use Dev1\Pey\Http\JsonObject;
use Dev1\Pey\Money\Amount;
use Dev1\Pey\Pagination\Paginator;
use Dev1\Pey\Security\BankAccountGuard;
use Dev1\Pey\Testing\FakePeyClient;
use Dev1\Pey\Testing\Internal\FakeBankAccounts;
use Dev1\Pey\Testing\Internal\FakeCodi;
use Dev1\Pey\Testing\Internal\FakePaymentLinks;
use Dev1\Pey\Testing\Internal\FakeSnapshot;
use Dev1\Pey\Testing\Internal\FakeState;
use Dev1\Pey\Testing\Internal\FakeTransactions;
use Dev1\Pey\Testing\Internal\SnapshotObject;
use Dev1\Pey\Testing\RecordedCall;
use Dev1\Pey\Testing\SimulatedPayment;
use Dev1\Pey\Tests\Support\FakeScenario;
use Dev1\Pey\Tests\Support\MutableClock;
use Dev1\Pey\Validation\AmountRules;
use Dev1\Pey\Validation\Clabe;
use Dev1\Pey\Validation\Expiration;
use Dev1\Pey\Validation\Metadata;
use Dev1\Pey\Validation\NumRef;
use Dev1\Pey\Validation\OpaqueId;
use Dev1\Pey\Validation\PhoneNumber;
use Dev1\Pey\Validation\Text;
use Dev1\Pey\Validation\Ulid;
use Dev1\Pey\Validation\Url;
use Dev1\Pey\Validation\Violations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The uniqueIds option, for tests that use one fake per Pey account.
 */
#[CoversClass(FakePeyClient::class)]
#[CoversClass(FakeState::class)]
#[CoversClass(FakeSnapshot::class)]
#[UsesClass(SnapshotObject::class)]
#[UsesClass(FakeCodi::class)]
#[UsesClass(FakeBankAccounts::class)]
#[UsesClass(FakePaymentLinks::class)]
#[UsesClass(FakeTransactions::class)]
#[UsesClass(RecordedCall::class)]
#[UsesClass(SimulatedPayment::class)]
#[UsesClass(Amount::class)]
#[UsesClass(Json::class)]
#[UsesClass(JsonNumber::class)]
#[UsesClass(JsonObject::class)]
#[UsesClass(ApiError::class)]
#[UsesClass(BankAccountGuard::class)]
#[UsesClass(Paginator::class)]
#[UsesClass(SystemClock::class)]
#[UsesClass(CreateQrRequest::class)]
#[UsesClass(CreatePushNotificationRequest::class)]
#[UsesClass(CreatePaymentLinkRequest::class)]
#[UsesClass(UpdatePaymentLinkRequest::class)]
#[UsesClass(RegisterBankAccountRequest::class)]
#[UsesClass(QrCode::class)]
#[UsesClass(PushNotification::class)]
#[UsesClass(BankAccountRegistration::class)]
#[UsesClass(BankAccount::class)]
#[UsesClass(CreatedPaymentLink::class)]
#[UsesClass(UpdatedPaymentLink::class)]
#[UsesClass(PaymentLink::class)]
#[UsesClass(Transaction::class)]
#[UsesClass(TransactionPage::class)]
#[UsesClass(TransactionSummary::class)]
#[UsesClass(TransactionMetadata::class)]
#[UsesClass(AmountBreakdown::class)]
#[UsesClass(CodiStatus::class)]
#[UsesClass(Entity::class)]
#[UsesClass(PayableType::class)]
#[UsesClass(PaymentLinkStatus::class)]
#[UsesClass(PaymentMethod::class)]
#[UsesClass(TransactionStatus::class)]
#[UsesClass(Violations::class)]
#[UsesClass(AmountRules::class)]
#[UsesClass(Clabe::class)]
#[UsesClass(Expiration::class)]
#[UsesClass(Metadata::class)]
#[UsesClass(NumRef::class)]
#[UsesClass(OpaqueId::class)]
#[UsesClass(PhoneNumber::class)]
#[UsesClass(Text::class)]
#[UsesClass(Ulid::class)]
#[UsesClass(Url::class)]
#[UsesClass(PeyException::class)]
#[UsesClass(ApiException::class)]
#[UsesClass(NotFoundException::class)]
#[UsesClass(ValidationException::class)]
final class FakePeyClientUniqueIdsTest extends TestCase
{
    private const UNIQUE_ULID = '/^01JFAKE[A-HJKMNP-TV-Z][0-9A-HJKMNP-TV-Z]{18}$/D';

    private const UNIQUE_QR_ID = '/^[0-9][0-9A-Z]{9}$/D';

    private const UNIQUE_FOLIO = '/^[1-9][0-9]{19}$/D';

    // ------------------------------------------------------------- isolation

    public function testTwoFakesWithUniqueIdsNeverShareAnId(): void
    {
        $tenantA = self::generateEveryKindOfId(self::uniqueFake());
        $tenantB = self::generateEveryKindOfId(self::uniqueFake());

        foreach (['ulids', 'qrIds', 'folios'] as $kind) {
            self::assertSame([], array_values(array_intersect($tenantA[$kind], $tenantB[$kind])), $kind);
        }
        self::assertSame([], array_values(array_intersect(self::allIds($tenantA), self::allIds($tenantB))));
        self::assertCount(\count(self::allIds($tenantA)), array_unique(self::allIds($tenantA)), 'One fake never repeats an id.');
    }

    public function testAFakeWithUniqueIdsNeverSharesAnIdWithADefaultFake(): void
    {
        $default = self::generateEveryKindOfId(new FakePeyClient([FakeScenario::CLABE]));
        $unique = self::generateEveryKindOfId(self::uniqueFake());

        self::assertSame([], array_values(array_intersect(self::allIds($default), self::allIds($unique))));
    }

    public function testTwoDefaultFakesGenerateTheSameIds(): void
    {
        // This is why the option exists.
        self::assertSame(
            self::generateEveryKindOfId(new FakePeyClient([FakeScenario::CLABE])),
            self::generateEveryKindOfId(new FakePeyClient([FakeScenario::CLABE], uniqueIds: false)),
        );
    }

    /**
     * @return iterable<string, array{'qrPayment'|'push'|'account'|'link'|'qr', \Closure(FakePeyClient, string): mixed}>
     */
    public static function provideLookupsOfAnotherFakesRecords(): iterable
    {
        yield 'a QR payment' => ['qrPayment', static fn(FakePeyClient $pey, string $id): mixed => $pey->transactions()->get($id)];
        yield 'a push notification' => ['push', static fn(FakePeyClient $pey, string $id): mixed => $pey->transactions()->get($id)];
        yield 'a bank account' => ['account', static fn(FakePeyClient $pey, string $id): mixed => $pey->bankAccounts()->get($id)];
        yield 'a bank account\'s transactions' => ['account', static fn(FakePeyClient $pey, string $id): mixed => $pey->transactions()->listForBankAccount($id)];
        yield 'a payment link' => ['link', static fn(FakePeyClient $pey, string $id): mixed => $pey->paymentLinks()->get($id)];
        yield 'a QR\'s transactions' => ['qr', static fn(FakePeyClient $pey, string $id): mixed => $pey->transactions()->listForCodiQr($id)];
    }

    /**
     * Both fakes hold one record of each kind, so a lookup can only fail
     * because the ids differ.
     *
     * @param 'qrPayment'|'push'|'account'|'link'|'qr' $record
     * @param \Closure(FakePeyClient, string): mixed     $lookup
     */
    #[DataProvider('provideLookupsOfAnotherFakesRecords')]
    public function testOneFakesRecordIsNotFoundInAnother(string $record, \Closure $lookup): void
    {
        $tenantA = self::uniqueFake();
        $tenantB = self::uniqueFake();
        $idOfA = self::createOneOfEach($tenantA)[$record];
        self::createOneOfEach($tenantB);

        $lookup($tenantA, $idOfA);

        $this->expectException(NotFoundException::class);

        $lookup($tenantB, $idOfA);
    }

    // -------------------------------------------------------------- formats

    public function testUniqueIdsPassTheSdksValidationAndWorkWithEverySimulation(): void
    {
        $pey = self::uniqueFake();
        $ids = self::generateEveryKindOfId($pey);

        foreach ($ids['ulids'] as $ulid) {
            self::assertTrue(Ulid::isValid($ulid), $ulid);
            self::assertMatchesRegularExpression(self::UNIQUE_ULID, $ulid);
        }
        foreach ($ids['qrIds'] as $qrId) {
            self::assertTrue(OpaqueId::isValid($qrId), $qrId);
            self::assertSame(10, \strlen($qrId));
            self::assertMatchesRegularExpression(self::UNIQUE_QR_ID, $qrId);
        }
        foreach ($ids['folios'] as $folio) {
            self::assertMatchesRegularExpression(self::UNIQUE_FOLIO, $folio);
        }

        // The fake's own lookups validate ids like the real client.
        $created = self::createOneOfEach($pey);
        self::assertTrue($pey->transactions()->get($created['qrPayment'])->isPaid());
        self::assertSame(TransactionStatus::Pending, $pey->transactions()->get($created['push'])->status);
        self::assertSame(CodiStatus::Active, $pey->bankAccounts()->get($created['account'])->codiStatus);
        self::assertSame(PaymentLinkStatus::Pending, $pey->paymentLinks()->get($created['link'])->status);
        self::assertCount(1, $pey->transactions()->listForCodiQr($created['qr'])->items);
        self::assertCount(1, $pey->transactions()->listForBankAccount($created['account'])->items);
    }

    public function testDefaultFakesStillNumberIdsFromOne(): void
    {
        self::assertSame('FAKE000001', (new FakePeyClient())->codi()->createQr(new CreateQrRequest('5'))->id);
        self::assertSame(
            '01JFAKE0000000000000000001',
            (new FakePeyClient())->paymentLinks()->create(new CreatePaymentLinkRequest('5', 'https://shop.example/ok', 'https://shop.example/back'))->id,
        );
        self::assertSame(
            '00000000000000000002',
            (new FakePeyClient())->codi()->createPushNotification(new CreatePushNotificationRequest('5', FakeScenario::PHONE))->codiId,
        );
    }

    // ------------------------------------------------------------- snapshots

    public function testAFakeWithUniqueIdsRoundTripsAndKeepsTheOption(): void
    {
        $clock = new MutableClock(1_795_000_000);
        $scenario = FakeScenario::build($clock, uniqueIds: true);
        $snapshot = $scenario->pey->snapshot();

        $restored = FakeScenario::restore($snapshot, $clock);

        self::assertEquals($scenario->observe($scenario->pey), $scenario->observe($restored));
        self::assertSame($snapshot, $restored->snapshot());

        $restoredIds = [$scenario->activeAccount, $scenario->pendingAccount, $scenario->paidPush, $scenario->pendingPush, $scenario->paidLink, $scenario->pendingLink];
        foreach ($restored->transactions()->allForApiKey() as $transaction) {
            $restoredIds[] = $transaction->id;
        }
        $newQr = $restored->codi()->createQr(new CreateQrRequest('5'))->id;
        $newLink = $restored->paymentLinks()->create(new CreatePaymentLinkRequest('5', 'https://shop.example/ok', 'https://shop.example/back'))->id;

        self::assertMatchesRegularExpression(self::UNIQUE_QR_ID, $newQr);
        self::assertNotContains($newQr, [$scenario->qr, $scenario->openQr]);
        self::assertMatchesRegularExpression(self::UNIQUE_ULID, $newLink);
        self::assertNotContains($newLink, $restoredIds);
    }

    public function testTheSnapshotRecordsTheOption(): void
    {
        $unique = self::decode(FakeScenario::build(new MutableClock(), uniqueIds: true)->pey->snapshot());
        $default = self::decode(FakeScenario::build(new MutableClock())->pey->snapshot());

        self::assertSame(2, $unique['version'] ?? null);
        self::assertSame('unique', $unique['ids'] ?? null);
        self::assertSame(0, $unique['sequence'] ?? null);

        self::assertSame(1, $default['version'] ?? null, 'Default fakes keep writing version 1, which SDK 0.1.2 and 0.1.3 read.');
        self::assertArrayNotHasKey('ids', $default);
        self::assertSame(FakeScenario::SEQUENCE, $default['sequence'] ?? null);
    }

    public function testTwoFakesRestoredFromOneSnapshotStillNeverShareNewIds(): void
    {
        $snapshot = self::uniqueFake()->snapshot();

        $first = self::generateEveryKindOfId(FakePeyClient::fromSnapshot($snapshot, [FakeScenario::CLABE]));
        $second = self::generateEveryKindOfId(FakePeyClient::fromSnapshot($snapshot, [FakeScenario::CLABE]));

        self::assertSame([], array_values(array_intersect(self::allIds($first), self::allIds($second))));
    }

    // ------------------------------------------------------------ serialize

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideIdModes(): iterable
    {
        yield 'numbered ids' => [false];
        yield 'unique ids' => [true];
    }

    /**
     * Native serialize() is not a supported way to save a fake (snapshot() is),
     * but it worked until 0.1.4 added a random engine to every fake, which PHP
     * refuses to serialize. The Laravel bridge serializes fakes to prove that
     * they hold no secret, so a fake must keep nothing that serialize() rejects.
     */
    #[DataProvider('provideIdModes')]
    public function testAFakeHoldsNothingThatSerializeRejects(bool $uniqueIds): void
    {
        $pey = new FakePeyClient([FakeScenario::CLABE], uniqueIds: $uniqueIds);
        self::generateEveryKindOfId($pey);

        self::assertNotSame('', serialize($pey));
    }

    // -------------------------------------------------------------- helpers

    private static function uniqueFake(): FakePeyClient
    {
        return new FakePeyClient([FakeScenario::CLABE], uniqueIds: true);
    }

    /**
     * Runs every flow that generates an id.
     *
     * @return array{ulids: list<string>, qrIds: list<string>, folios: list<string>}
     */
    private static function generateEveryKindOfId(FakePeyClient $pey): array
    {
        $created = self::createOneOfEach($pey);
        $push = $pey->codi()->createPushNotification(new CreatePushNotificationRequest('20', FakeScenario::PHONE));
        $paidPush = $pey->simulatePushNotificationPayment($push->transactionId)->transaction->id;
        $linkPayment = $pey->simulatePaymentLinkPayment($created['link'])->transaction->id;

        return [
            'ulids' => [$created['account'], $created['qrPayment'], $created['push'], $created['link'], $paidPush, $linkPayment],
            'qrIds' => [$created['qr']],
            'folios' => [$created['folio'], $push->codiId],
        ];
    }

    /**
     * An active bank account, a paid QR, a pending push notification and a
     * pending payment link.
     *
     * @return array{account: string, qr: string, qrPayment: string, push: string, folio: string, link: string}
     */
    private static function createOneOfEach(FakePeyClient $pey): array
    {
        $account = $pey->bankAccounts()->register(new RegisterBankAccountRequest('BBVA', 'Pagos con Pey S.A. de C.V.', FakeScenario::CLABE, Entity::Business))->id;
        $pey->activateBankAccount($account);
        $qr = $pey->codi()->createQr(new CreateQrRequest('150.00', bankAccountId: $account))->id;
        $qrPayment = $pey->simulateQrPayment($qr)->transaction->id;
        $push = $pey->codi()->createPushNotification(new CreatePushNotificationRequest('99.99', FakeScenario::PHONE, bankAccountId: $account));
        $link = $pey->paymentLinks()->create(new CreatePaymentLinkRequest('300.00', 'https://shop.example/ok', 'https://shop.example/back'))->id;

        return ['account' => $account, 'qr' => $qr, 'qrPayment' => $qrPayment, 'push' => $push->transactionId, 'folio' => $push->codiId, 'link' => $link];
    }

    /**
     * @param array{ulids: list<string>, qrIds: list<string>, folios: list<string>} $ids
     *
     * @return list<string>
     */
    private static function allIds(array $ids): array
    {
        return [...$ids['ulids'], ...$ids['qrIds'], ...$ids['folios']];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decode(string $snapshot): array
    {
        $decoded = json_decode($snapshot, true, 32, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
