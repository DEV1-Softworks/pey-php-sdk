<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Testing\Internal;

use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Request\UpdatePaymentLinkRequest;
use Dev1\Pey\Dto\Response\AmountBreakdown;
use Dev1\Pey\Dto\Response\BankAccountRegistration;
use Dev1\Pey\Dto\Response\CreatedPaymentLink;
use Dev1\Pey\Dto\Response\PushNotification;
use Dev1\Pey\Dto\Response\QrCode;
use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Dto\Response\TransactionMetadata;
use Dev1\Pey\Dto\Response\TransactionSummary;
use Dev1\Pey\Dto\Response\UpdatedPaymentLink;
use Dev1\Pey\Enum\CodiStatus;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Enum\PayableType;
use Dev1\Pey\Enum\PaymentLinkStatus;
use Dev1\Pey\Enum\PaymentMethod;
use Dev1\Pey\Enum\TransactionStatus;
use Dev1\Pey\Exception\InvalidSnapshotException;
use Dev1\Pey\Exception\PeyException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Http\Json;
use Dev1\Pey\Http\JsonNumber;
use Dev1\Pey\Http\JsonObject;
use Dev1\Pey\Money\Amount;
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
 * Reading a snapshot is strict: anything snapshot() would not have written is
 * rejected, and the error never echoes a value.
 */
#[CoversClass(FakeSnapshot::class)]
#[CoversClass(SnapshotObject::class)]
#[CoversClass(InvalidSnapshotException::class)]
#[UsesClass(FakeState::class)]
#[UsesClass(FakePeyClient::class)]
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
#[UsesClass(BankAccountGuard::class)]
#[UsesClass(CreateQrRequest::class)]
#[UsesClass(CreatePushNotificationRequest::class)]
#[UsesClass(CreatePaymentLinkRequest::class)]
#[UsesClass(UpdatePaymentLinkRequest::class)]
#[UsesClass(RegisterBankAccountRequest::class)]
#[UsesClass(QrCode::class)]
#[UsesClass(PushNotification::class)]
#[UsesClass(BankAccountRegistration::class)]
#[UsesClass(CreatedPaymentLink::class)]
#[UsesClass(UpdatedPaymentLink::class)]
#[UsesClass(Transaction::class)]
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
#[UsesClass(PhoneNumber::class)]
#[UsesClass(Text::class)]
#[UsesClass(Ulid::class)]
#[UsesClass(Url::class)]
#[UsesClass(PeyException::class)]
#[UsesClass(ValidationException::class)]
final class FakeSnapshotTest extends TestCase
{
    /**
     * Passed as a value: removes the field at the path.
     */
    private const REMOVE = "\0remove";

    private const UNKNOWN_ULID = '01JFAKE0000000000000000099';

    // ----------------------------------------------------- the document

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDocumentsThatAreNotSnapshots(): iterable
    {
        $notAnObject = 'it is not a JSON object';
        $notASnapshot = 'it was not written by FakePeyClient::snapshot()';

        yield 'empty string' => ['', $notAnObject];
        yield 'not JSON' => ['{"format": ', $notAnObject];
        yield 'a number' => ['5', $notAnObject];
        yield 'a string' => ['"snapshot"', $notAnObject];
        yield 'null' => ['null', $notAnObject];
        yield 'nested too deep' => [str_repeat('[', 40) . str_repeat(']', 40), $notAnObject];
        yield 'an empty list' => ['[]', $notASnapshot];
        yield 'an empty object' => ['{}', $notASnapshot];
        yield 'another format' => ['{"format":"other","version":1}', $notASnapshot];
        yield 'a format that is not a string' => ['{"format":1,"version":1}', $notASnapshot];
    }

    #[DataProvider('provideDocumentsThatAreNotSnapshots')]
    public function testDocumentsThatAreNotSnapshotsAreRejected(string $document, string $message): void
    {
        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage($message);

        self::read($document);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideOtherVersions(): iterable
    {
        yield 'version 3' => [3];
        yield 'version 0' => [0];
        yield 'version as a string' => ['1'];
        yield 'no version' => [self::REMOVE];
    }

    #[DataProvider('provideOtherVersions')]
    public function testOtherFormatVersionsAreRejected(mixed $version): void
    {
        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage('this SDK reads versions 1 to 2');

        self::read(self::with(self::snapshot(), ['version'], $version));
    }

    // ----------------------------------------------------- the records

    /**
     * @return iterable<string, array{list<string|int>, mixed, string}>
     */
    public static function provideInvalidFields(): iterable
    {
        $string = 'must be a string';
        $integer = 'must be a non-negative integer';
        $boolean = 'must be a boolean';
        $amount = 'must be a non-negative amount with two decimals';
        $enum = 'must be one of the documented values';
        $object = 'must be an object';
        $strings = 'must be an object of strings';
        $fakeId = 'must be an id generated by FakePeyClient';

        // The snapshot itself
        yield 'missing field' => [['qrs'], self::REMOVE, 'field "qrs" is missing'];
        yield 'extra field' => [['extra'], [], '"the snapshot" has a field that is not part of the format'];
        yield 'sequence as a string' => [['sequence'], '14', 'field "sequence" ' . $integer];
        yield 'negative sequence' => [['sequence'], -1, 'field "sequence" ' . $integer];
        yield 'sequence as a float' => [['sequence'], 14.0, 'field "sequence" ' . $integer];
        yield 'sequence above the maximum' => [['sequence'], 1_000_000_000_000_000_000, 'field "sequence" must be at most 999999999999999999'];
        yield 'sequence below an id' => [['sequence'], 13, 'field "paymentLinks[1].id" must be an id numbered no higher than the snapshot\'s sequence'];
        yield 'list as an object' => [['qrs'], ['first' => []], 'field "qrs" must be a list'];
        yield 'list as a string' => [['qrs'], 'none', 'field "qrs" must be a list'];
        yield 'list item as a string' => [['qrs', 0], 'qr', 'field "qrs[0]" ' . $object];
        yield 'list item as a list' => [['qrs', 0], [1, 2], 'field "qrs[0]" ' . $object];

        // Ids
        yield 'a ULID the fake did not generate' => [['bankAccounts', 0, 'id'], '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'field "bankAccounts[0].id" ' . $fakeId];
        yield 'the API key id' => [['bankAccounts', 0, 'id'], '01JFAKE0000000000000000000', 'field "bankAccounts[0].id" ' . $fakeId];
        yield 'an id as a number' => [['bankAccounts', 0, 'id'], 1, 'field "bankAccounts[0].id" ' . $string];
        yield 'an id beyond 18 digits' => [['bankAccounts', 0, 'id'], '01JFAKE9999999999999999999', 'field "bankAccounts[0].id" must be an id numbered no higher'];
        yield 'an IDC the fake did not generate' => [['qrs', 0, 'id'], 'AB12CD34EF', 'field "qrs[0].id" ' . $fakeId];
        yield 'an id another record uses' => [['paymentLinks', 1, 'id'], '01JFAKE0000000000000000001', 'field "paymentLinks[1].id" must be an id that no other record uses'];

        // Bank accounts
        yield 'unknown codiStatus' => [['bankAccounts', 0, 'codiStatus'], 'SUSPENDED', 'field "bankAccounts[0].codiStatus" ' . $enum];
        yield 'codiStatus Unknown' => [['bankAccounts', 0, 'codiStatus'], '', 'field "bankAccounts[0].codiStatus" ' . $enum];
        yield 'codiStatus as a number' => [['bankAccounts', 0, 'codiStatus'], 1, 'field "bankAccounts[0].codiStatus" ' . $enum];
        yield 'negative dateCreated' => [['bankAccounts', 0, 'dateCreated'], -5, 'field "bankAccounts[0].dateCreated" ' . $integer];
        yield 'missing request' => [['bankAccounts', 0, 'request'], self::REMOVE, 'field "bankAccounts[0].request" is missing'];
        yield 'request as a string' => [['bankAccounts', 0, 'request'], 'request', 'field "bankAccounts[0].request" ' . $object];
        yield 'extra request field' => [['bankAccounts', 0, 'request', 'taxId'], 'XAXX010101000', '"bankAccounts[0].request" has a field that is not part of the format'];
        yield 'CLABE with a wrong check digit' => [['bankAccounts', 0, 'request', 'clabe'], '032180000118359710', '"bankAccounts[0].request" breaks the request rules for: clabe'];
        yield 'empty name' => [['bankAccounts', 0, 'request', 'name'], '', '"bankAccounts[0].request" breaks the request rules for: name'];
        yield 'unknown entity' => [['bankAccounts', 0, 'request', 'entity'], 'COMPANY', 'field "bankAccounts[0].request.entity" ' . $enum];

        // QRs
        yield 'amount with one decimal' => [['qrs', 0, 'request', 'amount'], '150.5', 'field "qrs[0].request.amount" ' . $amount];
        yield 'negative amount' => [['qrs', 0, 'request', 'amount'], '-150.00', 'field "qrs[0].request.amount" ' . $amount];
        yield 'amount as a number' => [['qrs', 0, 'request', 'amount'], 150, 'field "qrs[0].request.amount" ' . $amount];
        yield 'amount that is not a number' => [['qrs', 0, 'request', 'amount'], 'free', 'field "qrs[0].request.amount" ' . $amount];
        yield 'expiration as a string' => [['qrs', 0, 'request', 'expiration'], '600', 'field "qrs[0].request.expiration" ' . $integer];
        yield 'expiration below the minimum' => [['qrs', 0, 'request', 'expiration'], 100, '"qrs[0].request" breaks the request rules for: expiration'];
        yield 'numRef too long' => [['qrs', 0, 'request', 'numRef'], '12345678', '"qrs[0].request" breaks the request rules for: numRef'];
        yield 'concept as a number' => [['qrs', 0, 'request', 'concept'], 5, 'field "qrs[0].request.concept" ' . $string];
        yield 'generateImage as a string' => [['qrs', 0, 'request', 'generateImage'], 'true', 'field "qrs[0].request.generateImage" ' . $boolean];
        yield 'metadata as a list' => [['qrs', 0, 'request', 'metadata'], ['a', 'b'], 'field "qrs[0].request.metadata" ' . $strings];
        yield 'metadata as a string' => [['qrs', 0, 'request', 'metadata'], 'none', 'field "qrs[0].request.metadata" ' . $strings];
        yield 'metadata value that is not a string' => [['qrs', 0, 'request', 'metadata'], ['orderId' => 7], 'field "qrs[0].request.metadata" ' . $strings];
        yield 'metadata key that is too long' => [['qrs', 0, 'request', 'metadata'], [str_repeat('k', 41) => 'v'], '"qrs[0].request" breaks the request rules for: metadata'];
        yield 'QR into an unknown bank account' => [['qrs', 0, 'request', 'bankAccountId'], self::UNKNOWN_ULID, 'field "qrs[0].request.bankAccountId" must be the id of a bank account in the snapshot'];

        // Push notifications
        yield 'push for an unknown transaction' => [['pushNotifications', 0, 'transactionId'], self::UNKNOWN_ULID, 'field "pushNotifications[0].transactionId" must be the id of a transaction in the snapshot'];
        yield 'invalid phone number' => [['pushNotifications', 0, 'request', 'phoneNumber'], '55123', '"pushNotifications[0].request" breaks the request rules for: phoneNumber'];
        yield 'push amount above the maximum' => [['pushNotifications', 0, 'request', 'amount'], '1000000.01', '"pushNotifications[0].request" breaks the request rules for: amount'];
        yield 'push into an unknown bank account' => [['pushNotifications', 0, 'request', 'bankAccountId'], self::UNKNOWN_ULID, 'field "pushNotifications[0].request.bankAccountId" must be the id of a bank account in the snapshot'];

        // Transactions
        yield 'unknown status' => [['transactions', 0, 'status'], 'REFUNDED', 'field "transactions[0].status" ' . $enum];
        yield 'status Unknown' => [['transactions', 0, 'status'], '', 'field "transactions[0].status" ' . $enum];
        yield 'lowercase currency' => [['transactions', 0, 'currency'], 'mxn', 'field "transactions[0].currency" must be an ISO 4217 code'];
        yield 'unknown payment method' => [['transactions', 0, 'paymentMethod'], 'CASH', 'field "transactions[0].paymentMethod" ' . $enum];
        yield 'unknown payableType' => [['transactions', 0, 'payableType'], 'INVOICE', 'field "transactions[0].payableType" ' . $enum];
        yield 'payableId as a number' => [['transactions', 0, 'payableId'], 3, 'field "transactions[0].payableId" ' . $string];
        yield 'description as a boolean' => [['transactions', 0, 'description'], true, 'field "transactions[0].description" ' . $string];
        yield 'amountBreakdown as a string' => [['transactions', 0, 'amountBreakdown'], 'none', 'field "transactions[0].amountBreakdown" ' . $object];
        yield 'amountBreakdown without fee' => [['transactions', 0, 'amountBreakdown', 'fee'], self::REMOVE, 'field "transactions[0].amountBreakdown.fee" is missing'];
        yield 'amountBreakdown with an extra field' => [['transactions', 0, 'amountBreakdown', 'tax'], '1.00', '"transactions[0].amountBreakdown" has a field that is not part of the format'];
        yield 'applicationFee that is not an amount' => [['transactions', 0, 'applicationFee'], 'fee', 'field "transactions[0].applicationFee" ' . $amount];
        yield 'dateCreated as a float' => [['transactions', 0, 'dateCreated'], 1_795_000_000.5, 'field "transactions[0].dateCreated" ' . $integer];
        yield 'datePaid as a string' => [['transactions', 0, 'datePaid'], '1795000000', 'field "transactions[0].datePaid" ' . $integer];
        yield 'missing metadata' => [['transactions', 0, 'metadata'], self::REMOVE, 'field "transactions[0].metadata" is missing'];
        yield 'bankCode as a string' => [['transactions', 0, 'metadata', 'bankCode'], '40012', 'field "transactions[0].metadata.bankCode" ' . $integer];
        yield 'externalMetadata value that is not a string' => [['transactions', 0, 'metadata', 'externalMetadata'], ['orderId' => 7], 'field "transactions[0].metadata.externalMetadata" ' . $strings];
        yield 'transaction of an unknown QR' => [['transactions', 0, 'codiQrId'], 'FAKE000099', 'field "transactions[0].codiQrId" must be the id of a QR in the snapshot'];
        yield 'transaction into an unknown bank account' => [['transactions', 0, 'bankAccountId'], self::UNKNOWN_ULID, 'field "transactions[0].bankAccountId" must be the id of a bank account in the snapshot'];

        // Payment links
        yield 'unknown link status' => [['paymentLinks', 0, 'status'], 'expired', 'field "paymentLinks[0].status" ' . $enum];
        yield 'zero link amount' => [['paymentLinks', 0, 'amount'], '0.00', 'field "paymentLinks[0].amount" must be a valid payment link amount'];
        yield 'http success URL' => [['paymentLinks', 0, 'request', 'successUrl'], 'http://shop.example/success', '"paymentLinks[0].request" breaks the request rules for: successUrl'];
        yield 'hasTip as a string' => [['paymentLinks', 0, 'request', 'hasTip'], 'yes', 'field "paymentLinks[0].request.hasTip" ' . $boolean];
        yield 'link transactions as a string' => [['paymentLinks', 0, 'transactions'], 'none', 'field "paymentLinks[0].transactions" must be a list'];
        yield 'link transaction that is unknown' => [['paymentLinks', 0, 'transactions', 0, 'transactionId'], self::UNKNOWN_ULID, 'field "paymentLinks[0].transactions[0].transactionId" must be the id of a transaction in the snapshot'];
        yield 'link transaction without datePaid' => [['paymentLinks', 0, 'transactions', 0, 'datePaid'], self::REMOVE, 'field "paymentLinks[0].transactions[0].datePaid" is missing'];
        yield 'link transaction with an unknown method' => [['paymentLinks', 0, 'transactions', 0, 'paymentMethod'], 'CASH', 'field "paymentLinks[0].transactions[0].paymentMethod" ' . $enum];
    }

    /**
     * @param list<string|int> $path
     */
    #[DataProvider('provideInvalidFields')]
    public function testInvalidFieldsAreRejectedWithTheirPath(array $path, mixed $value, string $message): void
    {
        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage($message);

        self::read(self::with(self::snapshot(), $path, $value));
    }

    public function testASequenceBeyondTheIntegerRangeIsRejected(): void
    {
        $snapshot = str_replace('"sequence":14,', '"sequence":99999999999999999999,', self::snapshot(), $count);
        self::assertSame(1, $count);

        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage('field "sequence" must be a non-negative integer');

        self::read($snapshot);
    }

    /**
     * @return iterable<string, array{array{string, int}, string}>
     */
    public static function provideDuplicatedRecords(): iterable
    {
        yield 'two QRs with one id' => [['qrs', 0], 'field "qrs[2].id" must be an id that no other record uses'];
        yield 'two transactions with one id' => [['transactions', 0], 'field "transactions[6].id" must be an id that no other record uses'];
        yield 'two push notifications for one transaction' => [['pushNotifications', 0], 'field "pushNotifications[2].transactionId" must be a transaction that no other push notification uses'];
    }

    /**
     * @param array{string, int} $record the list and the index of the record to append again
     */
    #[DataProvider('provideDuplicatedRecords')]
    public function testDuplicatedRecordsAreRejected(array $record, string $message): void
    {
        [$list, $index] = $record;
        $snapshot = self::snapshot();
        $items = self::at($snapshot, [$list]);
        self::assertIsArray($items);
        $copy = self::at($snapshot, [$list, $index]);

        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage($message);

        self::read(self::with($snapshot, [$list, \count($items)], $copy));
    }

    // ------------------------------------------------- what errors show

    /**
     * @return iterable<string, array{list<string|int>, mixed, string}>
     */
    public static function provideValuesThatMustNotBeEchoed(): iterable
    {
        yield 'a phone number' => [['pushNotifications', 0, 'request', 'phoneNumber'], '55-1234-5678', '1234'];
        yield 'a CLABE' => [['bankAccounts', 0, 'request', 'clabe'], '032180000118359710', '0321800001'];
        yield 'a name' => [['bankAccounts', 0, 'request', 'name'], str_repeat('Ana López ', 30), 'Ana'];
        yield 'a metadata key' => [['qrs', 0, 'request', 'metadata'], ['ana.lopez@example.com' . str_repeat('x', 30) => 'v'], 'ana.lopez'];
        yield 'a metadata value' => [['qrs', 0, 'request', 'metadata'], ['buyer' => str_repeat('ana.lopez@example.com', 30)], 'ana.lopez'];
        yield 'a field name' => [['qrs', 0, 'request', 'ana.lopez@example.com'], 'x', 'ana.lopez'];
        yield 'an amount' => [['qrs', 0, 'request', 'amount'], '123456.789', '123456'];
        yield 'an enum value' => [['bankAccounts', 0, 'codiStatus'], 'ana.lopez@example.com', 'ana.lopez'];
        yield 'a number' => [['qrs', 0, 'request', 'concept'], 5_512_345_678, '5512345678'];
    }

    /**
     * @param list<string|int> $path
     */
    #[DataProvider('provideValuesThatMustNotBeEchoed')]
    public function testErrorsNeverShowTheValue(array $path, mixed $value, string $needle): void
    {
        try {
            self::read(self::with(self::snapshot(), $path, $value));
            self::fail('Expected an InvalidSnapshotException.');
        } catch (InvalidSnapshotException $e) {
            self::assertStringNotContainsString($needle, $e->getMessage());
            self::assertNull($e->httpStatus());
            self::assertNull($e->errorType());
        }
    }

    // -------------------------------------------------- valid variations

    /**
     * Values the fake itself never writes, but that the format allows.
     *
     * @return iterable<string, array{list<string|int>, mixed}>
     */
    public static function provideValidValuesTheFakeDoesNotWrite(): iterable
    {
        yield 'no amountBreakdown' => [['transactions', 0, 'amountBreakdown'], null];
        yield 'an applicationFee' => [['transactions', 0, 'applicationFee'], '0.50'];
        yield 'no payableType' => [['transactions', 0, 'payableType'], null];
        yield 'payer details in the metadata' => [['transactions', 0, 'metadata'], [
            'clabe' => '002010077777777771',
            'bankCode' => 40002,
            'accountType' => 40,
            'description' => 'Pago',
            'trackingKey' => 'MBAN01002411200001',
            'externalMetadata' => ['orderId' => '7'],
        ]];
        yield 'a processing payment link' => [['paymentLinks', 1, 'status'], 'processing'];
    }

    /**
     * @param list<string|int> $path
     */
    #[DataProvider('provideValidValuesTheFakeDoesNotWrite')]
    public function testValuesTheFormatAllowsAreRestoredAsTheyAre(array $path, mixed $value): void
    {
        $snapshot = self::with(self::snapshot(), $path, $value);
        $state = self::state();

        FakeSnapshot::read($snapshot, $state);

        self::assertSame(json_decode($snapshot, true), json_decode(FakeSnapshot::write($state), true));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideIdModes(): iterable
    {
        yield 'numbered ids' => [false];
        yield 'unique ids' => [true];
    }

    #[DataProvider('provideIdModes')]
    public function testNothingIsRestoredUnlessTheWholeSnapshotIsValid(bool $uniqueIds): void
    {
        $state = self::state();
        $state->restoreIds(false, 3);
        $snapshot = $uniqueIds ? self::uniqueSnapshot() : self::snapshot();

        try {
            FakeSnapshot::read(self::with($snapshot, ['paymentLinks', 1, 'status'], 'expired'), $state);
            self::fail('Expected an InvalidSnapshotException.');
        } catch (InvalidSnapshotException) {
        }

        self::assertFalse($state->hasUniqueIds());
        self::assertSame(3, $state->sequence());
        self::assertSame([], $state->bankAccounts);
        self::assertSame([], $state->qrs);
        self::assertSame([], $state->transactions);
    }

    // ---------------------------------------------- version 2: unique ids

    public function testASnapshotWithUniqueIdsRestoresAndWritesTheSame(): void
    {
        $snapshot = self::uniqueSnapshot();
        $state = self::state();

        FakeSnapshot::read($snapshot, $state);

        self::assertTrue($state->hasUniqueIds());
        self::assertSame(0, $state->sequence());
        self::assertSame($snapshot, FakeSnapshot::write($state));
    }

    public function testVersion2WithSequentialIdsReadsLikeVersion1(): void
    {
        $snapshot = self::snapshot();
        $state = self::state();

        FakeSnapshot::read(self::with(self::with($snapshot, ['version'], 2), ['ids'], 'sequential'), $state);

        self::assertFalse($state->hasUniqueIds());
        self::assertSame(FakeScenario::SEQUENCE, $state->sequence());
        self::assertSame($snapshot, FakeSnapshot::write($state), 'Numbered ids are still written as version 1.');
    }

    public function testVersion1HasNoIdsField(): void
    {
        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage('"the snapshot" has a field that is not part of the format');

        self::read(self::with(self::snapshot(), ['ids'], 'sequential'));
    }

    /**
     * @return iterable<string, array{list<string|int>, mixed, string}>
     */
    public static function provideInvalidFieldsWithUniqueIds(): iterable
    {
        $fakeId = 'must be an id generated by FakePeyClient';
        $ulid = '01JFAKEQ7M2XK9D4TR1BWH0C5V';

        yield 'missing ids' => [['ids'], self::REMOVE, 'field "ids" is missing'];
        yield 'unknown ids' => [['ids'], 'random', 'field "ids" must be "sequential" or "unique"'];
        yield 'ids as a boolean' => [['ids'], true, 'field "ids" must be a string'];
        yield 'a sequence' => [['sequence'], 14, 'field "sequence" must be 0 when ids are unique'];
        yield 'a numbered ULID' => [['bankAccounts', 0, 'id'], '01JFAKE0000000000000000001', 'field "bankAccounts[0].id" ' . $fakeId];
        yield 'the API key id' => [['bankAccounts', 0, 'id'], '01JFAKE0000000000000000000', 'field "bankAccounts[0].id" ' . $fakeId];
        yield 'a ULID the fake did not generate' => [['transactions', 0, 'id'], '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'field "transactions[0].id" ' . $fakeId];
        yield 'a lowercase ULID' => [['paymentLinks', 0, 'id'], strtolower($ulid), 'field "paymentLinks[0].id" ' . $fakeId];
        yield 'a ULID with a letter Crockford leaves out' => [['paymentLinks', 0, 'id'], '01JFAKEI' . substr($ulid, 8), 'field "paymentLinks[0].id" ' . $fakeId];
        yield 'a ULID that is too long' => [['paymentLinks', 0, 'id'], $ulid . 'A', 'field "paymentLinks[0].id" ' . $fakeId];
        yield 'a numbered QR id' => [['qrs', 0, 'id'], 'FAKE000001', 'field "qrs[0].id" ' . $fakeId];
        yield 'a QR id that starts with a letter' => [['qrs', 0, 'id'], 'AB12CD34EF', 'field "qrs[0].id" ' . $fakeId];
        yield 'a lowercase QR id' => [['qrs', 0, 'id'], '7k2m9qx4tb', 'field "qrs[0].id" ' . $fakeId];
        yield 'a QR id that is too short' => [['qrs', 0, 'id'], '7K2M9QX4T', 'field "qrs[0].id" ' . $fakeId];
        yield 'a QR id with a trailing line break' => [['qrs', 0, 'id'], "7K2M9QX4TB\n", 'field "qrs[0].id" ' . $fakeId];
    }

    /**
     * @param list<string|int> $path
     */
    #[DataProvider('provideInvalidFieldsWithUniqueIds')]
    public function testInvalidFieldsWithUniqueIdsAreRejected(array $path, mixed $value, string $message): void
    {
        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage($message);

        self::read(self::with(self::uniqueSnapshot(), $path, $value));
    }

    /**
     * @return iterable<string, array{list<string|int>, list<string|int>, string}>
     */
    public static function provideUniqueIdsUsedTwice(): iterable
    {
        yield 'two bank accounts' => [['bankAccounts', 0, 'id'], ['bankAccounts', 1, 'id'], 'field "bankAccounts[1].id" must be an id that no other record uses'];
        yield 'two QRs' => [['qrs', 0, 'id'], ['qrs', 1, 'id'], 'field "qrs[1].id" must be an id that no other record uses'];
        yield 'a payment link and a transaction' => [['transactions', 0, 'id'], ['paymentLinks', 0, 'id'], 'field "paymentLinks[0].id" must be an id that no other record uses'];
    }

    /**
     * @param list<string|int> $source the record whose id is copied
     * @param list<string|int> $target the record that gets the same id
     */
    #[DataProvider('provideUniqueIdsUsedTwice')]
    public function testAUniqueIdUsedByTwoRecordsIsRejected(array $source, array $target, string $message): void
    {
        $snapshot = self::uniqueSnapshot();

        $this->expectException(InvalidSnapshotException::class);
        $this->expectExceptionMessage($message);

        self::read(self::with($snapshot, $target, self::at($snapshot, $source)));
    }

    // -------------------------------------------------------------- helpers

    private static function snapshot(): string
    {
        return FakeScenario::build(new MutableClock())->pey->snapshot();
    }

    private static function uniqueSnapshot(): string
    {
        return FakeScenario::build(new MutableClock(), uniqueIds: true)->pey->snapshot();
    }

    private static function state(): FakeState
    {
        return new FakeState(new BankAccountGuard([FakeScenario::CLABE, FakeScenario::SECOND_CLABE]), new MutableClock());
    }

    private static function read(string $snapshot): void
    {
        FakeSnapshot::read($snapshot, self::state());
    }

    /**
     * The snapshot with the value at $path replaced (or removed with REMOVE).
     *
     * @param list<string|int> $path
     */
    private static function with(string $snapshot, array $path, mixed $value): string
    {
        $changed = self::replace(json_decode($snapshot, true, 32, \JSON_THROW_ON_ERROR), $path, $value);

        return json_encode($changed, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param list<string|int> $path
     */
    private static function at(string $snapshot, array $path): mixed
    {
        $node = json_decode($snapshot, true, 32, \JSON_THROW_ON_ERROR);
        foreach ($path as $key) {
            if (!\is_array($node) || !\array_key_exists($key, $node)) {
                throw new \LogicException('The path does not exist in the snapshot.');
            }
            $node = $node[$key];
        }

        return $node;
    }

    /**
     * @param list<string|int> $path
     */
    private static function replace(mixed $node, array $path, mixed $value): mixed
    {
        $key = array_shift($path);
        if ($key === null) {
            return $value;
        }
        if (!\is_array($node)) {
            throw new \LogicException('The path does not exist in the snapshot.');
        }

        if ($path === [] && $value === self::REMOVE) {
            unset($node[$key]);
        } else {
            $node[$key] = self::replace($node[$key] ?? null, $path, $value);
        }

        return $node;
    }
}
