<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Testing;

use Dev1\Pey\Clock\SystemClock;
use Dev1\Pey\Dto\Payload;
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
use Dev1\Pey\Exception\BankAccountNotAllowedException;
use Dev1\Pey\Exception\ConfigurationException;
use Dev1\Pey\Exception\ConflictException;
use Dev1\Pey\Exception\InvalidSnapshotException;
use Dev1\Pey\Exception\NetworkException;
use Dev1\Pey\Exception\PeyException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Http\ApiError;
use Dev1\Pey\Http\Json;
use Dev1\Pey\Http\JsonNumber;
use Dev1\Pey\Http\JsonObject;
use Dev1\Pey\Money\Amount;
use Dev1\Pey\Pagination\Paginator;
use Dev1\Pey\Security\BankAccountGuard;
use Dev1\Pey\Security\Secret;
use Dev1\Pey\Testing\FakePeyClient;
use Dev1\Pey\Testing\Internal\FakeBankAccounts;
use Dev1\Pey\Testing\Internal\FakeCodi;
use Dev1\Pey\Testing\Internal\FakePaymentLinks;
use Dev1\Pey\Testing\Internal\FakeSnapshot;
use Dev1\Pey\Testing\Internal\FakeState;
use Dev1\Pey\Testing\Internal\FakeTransactions;
use Dev1\Pey\Testing\Internal\SnapshotObject;
use Dev1\Pey\Testing\RecordedCall;
use Dev1\Pey\Testing\SignedWebhook;
use Dev1\Pey\Testing\SimulatedPayment;
use Dev1\Pey\Testing\WebhookSigner;
use Dev1\Pey\Tests\Support\FakeScenario;
use Dev1\Pey\Tests\Support\MutableClock;
use Dev1\Pey\Tests\Support\StandardWebhooksVectors;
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
use Dev1\Pey\Webhooks\Event\CodiPushNotificationPaymentReceived;
use Dev1\Pey\Webhooks\EventFactory;
use Dev1\Pey\Webhooks\VerifiedWebhook;
use Dev1\Pey\Webhooks\WebhookVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * FakePeyClient::snapshot() and fromSnapshot(): the fake's state survives
 * between PHP processes.
 */
#[CoversClass(FakePeyClient::class)]
#[CoversClass(FakeSnapshot::class)]
#[CoversClass(SnapshotObject::class)]
#[CoversClass(FakeState::class)]
#[UsesClass(FakeCodi::class)]
#[UsesClass(FakeBankAccounts::class)]
#[UsesClass(FakePaymentLinks::class)]
#[UsesClass(FakeTransactions::class)]
#[UsesClass(RecordedCall::class)]
#[UsesClass(SimulatedPayment::class)]
#[UsesClass(WebhookSigner::class)]
#[UsesClass(SignedWebhook::class)]
#[UsesClass(WebhookVerifier::class)]
#[UsesClass(VerifiedWebhook::class)]
#[UsesClass(EventFactory::class)]
#[UsesClass(CodiPushNotificationPaymentReceived::class)]
#[UsesClass(Secret::class)]
#[UsesClass(Payload::class)]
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
#[UsesClass(ValidationException::class)]
#[UsesClass(ConflictException::class)]
#[UsesClass(NetworkException::class)]
#[UsesClass(BankAccountNotAllowedException::class)]
#[UsesClass(ConfigurationException::class)]
#[UsesClass(InvalidSnapshotException::class)]
final class FakePeyClientSnapshotTest extends TestCase
{
    private MutableClock $clock;

    private FakeScenario $scenario;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(1_795_000_000);
        $this->scenario = FakeScenario::build($this->clock);
    }

    // ------------------------------------------------------------ round trip

    public function testEveryRecordReadsTheSameAfterARoundTrip(): void
    {
        $original = $this->scenario->pey;
        $restored = FakeScenario::restore($original->snapshot(), $this->clock);

        self::assertEquals($this->scenario->observe($original), $this->scenario->observe($restored));
    }

    public function testARestoredFakeWritesTheSameSnapshot(): void
    {
        $snapshot = $this->scenario->pey->snapshot();

        self::assertSame($snapshot, FakeScenario::restore($snapshot, $this->clock)->snapshot());
    }

    public function testARestoredFakeBehavesLikeTheOriginalFromThenOn(): void
    {
        $original = $this->scenario->pey;
        $restored = FakeScenario::restore($original->snapshot(), $this->clock);
        $this->clock->advance(60);

        // Each step reads a part of the state that only behavior shows: the
        // QR's concept, numRef, bank account and typed metadata reappear in
        // the payment webhook, and so on.
        self::assertEquals($this->continueScenario($original), $this->continueScenario($restored));
        self::assertSame($original->snapshot(), $restored->snapshot());
    }

    public function testAnEmptyFakeRoundTrips(): void
    {
        $restored = FakePeyClient::fromSnapshot((new FakePeyClient())->snapshot(), clock: $this->clock);

        self::assertSame([], iterator_to_array($restored->transactions()->allForApiKey(), false));
        self::assertSame('FAKE000001', $restored->codi()->createQr(new CreateQrRequest('5'))->id);
    }

    // ----------------------------------------------------------- processes

    public function testAPushNotificationCreatedInOneProcessIsPaidAndConfirmedInOthers(): void
    {
        $clock = new MutableClock(1_795_000_000);

        // A web request creates the charge.
        $web = new FakePeyClient([FakeScenario::CLABE], $clock);
        $push = $web->codi()->createPushNotification(new CreatePushNotificationRequest('150.00', FakeScenario::PHONE, concept: 'Order #9'));
        $stored = $web->snapshot();

        // A queue worker simulates the payment and delivers the webhook.
        $clock->advance(45);
        $worker = FakePeyClient::fromSnapshot($stored, [FakeScenario::CLABE], $clock);
        $payment = $worker->simulatePushNotificationPayment($push->transactionId);
        $stored = $worker->snapshot();

        $signed = WebhookSigner::sign(StandardWebhooksVectors::SECRET, $payment->webhookBody, timestamp: $clock->now()->getTimestamp());
        $event = (new WebhookVerifier(StandardWebhooksVectors::SECRET, clock: $clock))->verify($signed->body, $signed->headers)->event;
        self::assertInstanceOf(CodiPushNotificationPaymentReceived::class, $event);
        self::assertSame($push->transactionId, $event->transactionId);

        // An artisan command confirms the payment through the API.
        $command = FakePeyClient::fromSnapshot($stored, [FakeScenario::CLABE], $clock);
        $transaction = $command->transactions()->get($push->transactionId);

        self::assertTrue($transaction->isPaid());
        self::assertSame('150.00', $transaction->amountBreakdown?->base->toDecimalString());
        self::assertSame(1_795_000_000, $transaction->dateCreated->getTimestamp());
        self::assertSame(1_795_000_045, $transaction->datePaid?->getTimestamp());
    }

    public function testNewIdsContinueAfterTheRestoredOnes(): void
    {
        $restored = FakeScenario::restore($this->scenario->pey->snapshot(), $this->clock);

        self::assertSame('FAKE000015', $restored->codi()->createQr(new CreateQrRequest('5'))->id);
        self::assertSame(
            '01JFAKE0000000000000000016',
            $restored->paymentLinks()->create(new CreatePaymentLinkRequest('5', 'https://shop.example/ok', 'https://shop.example/back'))->id,
        );
    }

    public function testPaginationCursorsStayValidInAnotherProcess(): void
    {
        $pey = $this->scenario->pey;
        for ($payment = 0; $payment < 25; ++$payment) {
            $pey->simulateQrPayment($this->scenario->openQr, '1');
        }
        $cursor = $pey->transactions()->listForCodiQr($this->scenario->openQr)->nextToken;
        self::assertNotNull($cursor);

        $restored = FakeScenario::restore($pey->snapshot(), $this->clock);

        self::assertEquals(
            $pey->transactions()->listForCodiQr($this->scenario->openQr, $cursor),
            $restored->transactions()->listForCodiQr($this->scenario->openQr, $cursor),
        );
    }

    // -------------------------------------------------- what is not saved

    /**
     * @return iterable<string, array{\Closure(FakePeyClient, \Throwable): void}>
     */
    public static function provideWaysToQueueAFailure(): iterable
    {
        yield 'failNext' => [static fn(FakePeyClient $pey, \Throwable $failure) => $pey->failNext($failure)];
        yield 'failNextAfterProcessing' => [static fn(FakePeyClient $pey, \Throwable $failure) => $pey->failNextAfterProcessing($failure)];
    }

    /**
     * @param \Closure(FakePeyClient, \Throwable): void $queue
     */
    #[DataProvider('provideWaysToQueueAFailure')]
    public function testASnapshotRefusesQueuedFailures(\Closure $queue): void
    {
        $pey = $this->scenario->pey;
        $queue($pey, NetworkException::create('POST', '/codi/qr', true, 'Timeout', 'Operation timed out'));

        try {
            $pey->snapshot();
            self::fail('Expected a LogicException.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('cannot hold queued failures', $e->getMessage());
        }

        try {
            $pey->codi()->createQr(new CreateQrRequest('5'));
        } catch (NetworkException) {
        }

        self::assertJson($pey->snapshot(), 'Once the failure has fired, the state can be saved.');
    }

    public function testRecordedCallsStayInTheProcessThatMadeThem(): void
    {
        self::assertNotSame([], $this->scenario->pey->recordedCalls());

        $restored = FakeScenario::restore($this->scenario->pey->snapshot(), $this->clock);

        self::assertSame([], $restored->recordedCalls());
        $restored->transactions()->get($this->scenario->paidPush);
        self::assertCount(1, $restored->callsTo('transactions.get'));
    }

    public function testNewEventsUseTheRestoringClockWhileStoredDatesKeepTheirValues(): void
    {
        $created = $this->scenario->pey->transactions()->get($this->scenario->pendingPush)->dateCreated;
        $restored = FakeScenario::restore($this->scenario->pey->snapshot(), new MutableClock(1_796_000_000));

        $payment = $restored->simulatePushNotificationPayment($this->scenario->pendingPush);

        self::assertSame(1_796_000_000, $payment->transaction->datePaid?->getTimestamp());
        self::assertEquals($created, $payment->transaction->dateCreated);
        self::assertEquals($created, $restored->transactions()->get($this->scenario->pendingPush)->dateCreated);
    }

    // ------------------------------------------------------------ allowlist

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideAllowlistsWithoutAStoredAccount(): iterable
    {
        yield 'empty' => [[]];
        yield 'an unrelated CLABE' => [[FakeScenario::OTHER_CLABE]];
        yield 'only one of the stored CLABEs' => [[FakeScenario::CLABE]];
    }

    /**
     * @param list<string> $allowedClabes
     */
    #[DataProvider('provideAllowlistsWithoutAStoredAccount')]
    public function testEveryStoredBankAccountMustBeOnTheRestoringAllowlist(array $allowedClabes): void
    {
        try {
            FakePeyClient::fromSnapshot($this->scenario->pey->snapshot(), $allowedClabes, $this->clock);
            self::fail('Expected a BankAccountNotAllowedException.');
        } catch (BankAccountNotAllowedException $e) {
            self::assertStringNotContainsString(FakeScenario::CLABE, $e->getMessage());
            self::assertStringNotContainsString(FakeScenario::SECOND_CLABE, $e->getMessage());
        }
    }

    public function testTheRestoringAllowlistGovernsNewRegistrations(): void
    {
        $snapshot = $this->scenario->pey->snapshot();
        $wider = FakePeyClient::fromSnapshot($snapshot, [FakeScenario::CLABE, FakeScenario::SECOND_CLABE, FakeScenario::OTHER_CLABE], $this->clock);

        $registration = $wider->bankAccounts()->register(new RegisterBankAccountRequest('Other', 'Otra Empresa', FakeScenario::OTHER_CLABE, Entity::Business));
        self::assertSame(CodiStatus::Pending, $wider->bankAccounts()->get($registration->id)->codiStatus);

        $this->expectException(BankAccountNotAllowedException::class);

        FakeScenario::restore($snapshot, $this->clock)
            ->bankAccounts()->register(new RegisterBankAccountRequest('Other', 'Otra Empresa', FakeScenario::OTHER_CLABE, Entity::Business));
    }

    public function testTheRestoringAllowlistIsValidatedLikeTheConstructors(): void
    {
        $this->expectException(ConfigurationException::class);

        FakePeyClient::fromSnapshot($this->scenario->pey->snapshot(), ['12345'], $this->clock);
    }

    // --------------------------------------------------------------- format

    public function testTheSnapshotIsVersionedJsonWithoutFloats(): void
    {
        $snapshot = $this->scenario->pey->snapshot();
        $decoded = json_decode($snapshot, true, 32, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertSame('dev1/pey-php-sdk:fake-client', $decoded['format'] ?? null);
        self::assertSame(1, $decoded['version'] ?? null);
        self::assertSame(FakeScenario::SEQUENCE, $decoded['sequence'] ?? null);
        self::assertSame([], self::floatsIn($decoded), 'Amounts are decimal strings, never floats.');
        self::assertStringContainsString('"amount":"320.00"', $snapshot);
    }

    // -------------------------------------------------------------- helpers

    /**
     * Drives the scenario's remaining flows and returns everything they show.
     *
     * @return array<string, mixed>
     */
    private function continueScenario(FakePeyClient $pey): array
    {
        $outcome = [
            'qrPayment' => $pey->simulateQrPayment($this->scenario->qr),
            'openQrPayment' => $pey->simulateQrPayment($this->scenario->openQr, '7.25'),
            'pushPayment' => $pey->simulatePushNotificationPayment($this->scenario->pendingPush),
            'linkPayment' => $pey->simulatePaymentLinkPayment($this->scenario->pendingLink, PaymentMethod::Codi, '1.50'),
            'activation' => $pey->activateBankAccount($this->scenario->pendingAccount),
            'newQr' => $pey->codi()->createQr(new CreateQrRequest('12.00')),
            'newLink' => $pey->paymentLinks()->create(new CreatePaymentLinkRequest('8', 'https://shop.example/ok', 'https://shop.example/back')),
        ];

        try {
            $pey->paymentLinks()->update(new UpdatePaymentLinkRequest($this->scenario->paidLink, '1.00'));
            $outcome['paidLinkUpdate'] = 'updated';
        } catch (ConflictException $e) {
            $outcome['paidLinkUpdate'] = $e->errorType();
        }

        return $outcome + $this->scenario->observe($pey);
    }

    /**
     * @return list<float>
     */
    private static function floatsIn(mixed $value): array
    {
        if (\is_float($value)) {
            return [$value];
        }

        $floats = [];
        if (\is_array($value)) {
            foreach ($value as $item) {
                $floats = [...$floats, ...self::floatsIn($item)];
            }
        }

        return $floats;
    }
}
