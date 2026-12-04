<?php

declare(strict_types=1);

namespace Dev1\Pey\Testing\Internal;

use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Response\AmountBreakdown;
use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Dto\Response\TransactionMetadata;
use Dev1\Pey\Dto\Response\TransactionSummary;
use Dev1\Pey\Enum\CodiStatus;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Enum\PayableType;
use Dev1\Pey\Enum\PaymentLinkStatus;
use Dev1\Pey\Enum\PaymentMethod;
use Dev1\Pey\Enum\TransactionStatus;
use Dev1\Pey\Exception\BankAccountNotAllowedException;
use Dev1\Pey\Exception\InvalidSnapshotException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Http\Json;
use Dev1\Pey\Http\JsonObject;
use Dev1\Pey\Validation\AmountRules;
use Dev1\Pey\Validation\Violations;

/**
 * Writes FakeState as the versioned JSON document behind
 * FakePeyClient::snapshot(), and reads it back strictly.
 *
 * The reader decodes plain JSON and never instantiates a class that the data
 * names. It rebuilds every record through the SDK's own constructors, so the
 * request validators run again. It also checks that every id has the shape the
 * fake generates and is used once (numbered ids: not above the sequence), and
 * that every reference points to a record in the snapshot.
 *
 * Amounts are decimal strings with two places, timestamps are Unix seconds,
 * metadata is the string map Pey returns, and lists keep creation order.
 *
 * - Version 1: ids numbered from 1, up to "sequence".
 * - Version 2 adds "ids": "sequential" (as version 1) or "unique" (random
 *   ids, with "sequence" 0). A fake with numbered ids still writes version 1,
 *   which SDK 0.1.2 and 0.1.3 can read.
 *
 * ```
 * {"format": "dev1/pey-php-sdk:fake-client", "version": 2, "ids": "unique", "sequence": 0,
 *  "bankAccounts": [{"id", "codiStatus", "dateCreated", "request": {"alias", "name", "clabe", "entity"}}],
 *  "qrs": [{"id", "dateCreated", "request": {"amount", "concept", "expiration", "numRef", "generateImage", "bankAccountId", "metadata"}}],
 *  "pushNotifications": [{"transactionId", "request": {"amount", "phoneNumber", "concept", "expiration", "numRef", "bankAccountId", "metadata"}}],
 *  "paymentLinks": [{"id", "amount", "status", "dateCreated", "transactions": [Transaction Object], "request": {"amount", "successUrl", "backUrl", "hasTip", "clientReferenceId", "metadata"}}],
 *  "transactions": [{Transaction fields as Pey names them, "codiQrId", "bankAccountId"}]}
 * ```
 *
 * @internal use FakePeyClient::snapshot() and FakePeyClient::fromSnapshot()
 */
final class FakeSnapshot
{
    public const FORMAT = 'dev1/pey-php-sdk:fake-client';

    /**
     * The latest format version. The reader also accepts every earlier one.
     */
    public const VERSION = 2;

    /**
     * Written for fakes with numbered ids.
     */
    private const FIRST_VERSION = 1;

    private const SEQUENTIAL_IDS = 'sequential';

    private const UNIQUE_IDS = 'unique';

    /**
     * Ids carry their sequence number in at most 18 significant digits.
     */
    private const MAX_SEQUENCE = 999_999_999_999_999_999;

    private const MAX_DEPTH = 16;

    private const ULID_ID = '/^01JFAKE(\d{19})$/D';

    private const QR_ID = '/^FAKE(\d{6,19})$/D';

    private const UNIQUE_ULID_ID = '/^01JFAKE[A-HJKMNP-TV-Z][0-9A-HJKMNP-TV-Z]{18}$/D';

    private const UNIQUE_QR_ID = '/^[0-9][0-9A-Z]{9}$/D';

    private const ROOT = ['format', 'version', 'sequence', 'bankAccounts', 'qrs', 'pushNotifications', 'paymentLinks', 'transactions'];

    private const ROOT_WITH_IDS = ['format', 'version', 'ids', 'sequence', 'bankAccounts', 'qrs', 'pushNotifications', 'paymentLinks', 'transactions'];

    private const BANK_ACCOUNT = ['id', 'codiStatus', 'dateCreated', 'request'];

    private const BANK_ACCOUNT_REQUEST = ['alias', 'name', 'clabe', 'entity'];

    private const QR = ['id', 'dateCreated', 'request'];

    private const QR_REQUEST = ['amount', 'concept', 'expiration', 'numRef', 'generateImage', 'bankAccountId', 'metadata'];

    private const PUSH_NOTIFICATION = ['transactionId', 'request'];

    private const PUSH_NOTIFICATION_REQUEST = ['amount', 'phoneNumber', 'concept', 'expiration', 'numRef', 'bankAccountId', 'metadata'];

    private const PAYMENT_LINK = ['id', 'amount', 'status', 'dateCreated', 'transactions', 'request'];

    private const PAYMENT_LINK_REQUEST = ['amount', 'successUrl', 'backUrl', 'hasTip', 'clientReferenceId', 'metadata'];

    private const TRANSACTION = [
        'id', 'status', 'amount', 'amountBreakdown', 'currency', 'paymentMethod', 'payableType', 'payableId',
        'description', 'applicationFee', 'dateCreated', 'datePaid', 'metadata', 'codiQrId', 'bankAccountId',
    ];

    private const TRANSACTION_SUMMARY = ['transactionId', 'paymentMethod', 'datePaid', 'amount', 'amountBreakdown', 'applicationFee', 'metadata'];

    private const AMOUNT_BREAKDOWN = ['base', 'tip', 'fee'];

    private const METADATA = ['clabe', 'bankCode', 'accountType', 'description', 'trackingKey', 'externalMetadata'];

    /**
     * @var array<int|string, true> sequence numbers, or unique ids, already used by a record
     */
    private array $usedIds = [];

    private function __construct(
        private readonly bool $uniqueIds,
        private readonly int $sequence,
    ) {}

    /**
     * @throws \LogicException when failures are queued: a Throwable cannot be saved
     */
    public static function write(FakeState $state): string
    {
        if ($state->failures !== []) {
            throw new \LogicException('FakePeyClient: a snapshot cannot hold queued failures (failNext(), failNextAfterProcessing()). Let them fire first, or queue them again after restoring.');
        }

        $bankAccounts = [];
        foreach ($state->bankAccounts as $id => $account) {
            $request = $account['request'];
            $bankAccounts[] = [
                'id' => $id,
                'codiStatus' => $account['status']->value,
                'dateCreated' => $account['createdAt']->getTimestamp(),
                'request' => [
                    'alias' => $request->alias,
                    'name' => $request->name,
                    'clabe' => $request->clabe,
                    'entity' => $request->entity->value,
                ],
            ];
        }

        $qrs = [];
        foreach ($state->qrs as $id => $qr) {
            $request = $qr['request'];
            $qrs[] = [
                'id' => $id,
                'dateCreated' => $qr['createdAt']->getTimestamp(),
                'request' => [
                    'amount' => $request->amount->toDecimalString(),
                    'concept' => $request->concept,
                    'expiration' => $request->expiration,
                    'numRef' => $request->numRef,
                    'generateImage' => $request->generateImage,
                    'bankAccountId' => $request->bankAccountId,
                    'metadata' => self::writeMetadataMap($request->metadata),
                ],
            ];
        }

        $pushNotifications = [];
        foreach ($state->pushNotifications as $transactionId => $request) {
            $pushNotifications[] = [
                'transactionId' => $transactionId,
                'request' => [
                    'amount' => $request->amount->toDecimalString(),
                    'phoneNumber' => $request->phoneNumber,
                    'concept' => $request->concept,
                    'expiration' => $request->expiration,
                    'numRef' => $request->numRef,
                    'bankAccountId' => $request->bankAccountId,
                    'metadata' => self::writeMetadataMap($request->metadata),
                ],
            ];
        }

        $paymentLinks = [];
        foreach ($state->paymentLinks as $id => $link) {
            $request = $link['request'];
            $paymentLinks[] = [
                'id' => $id,
                'amount' => $link['amount']->toDecimalString(),
                'status' => $link['status']->value,
                'dateCreated' => $link['createdAt']->getTimestamp(),
                'transactions' => array_map(self::writeTransactionSummary(...), $link['transactions']),
                'request' => [
                    'amount' => $request->amount->toDecimalString(),
                    'successUrl' => $request->successUrl,
                    'backUrl' => $request->backUrl,
                    'hasTip' => $request->hasTip,
                    'clientReferenceId' => $request->clientReferenceId,
                    'metadata' => self::writeMetadataMap($request->metadata),
                ],
            ];
        }

        $transactions = [];
        foreach ($state->transactions as $transaction) {
            $transactions[] = self::writeTransaction($transaction) + [
                'codiQrId' => $state->transactionQrs[$transaction->id] ?? null,
                'bankAccountId' => $state->transactionBankAccounts[$transaction->id] ?? null,
            ];
        }

        $header = $state->hasUniqueIds()
            ? ['format' => self::FORMAT, 'version' => self::VERSION, 'ids' => self::UNIQUE_IDS]
            : ['format' => self::FORMAT, 'version' => self::FIRST_VERSION];

        return Json::encodeObject($header + [
            'sequence' => $state->sequence(),
            'bankAccounts' => $bankAccounts,
            'qrs' => $qrs,
            'pushNotifications' => $pushNotifications,
            'paymentLinks' => $paymentLinks,
            'transactions' => $transactions,
        ]);
    }

    /**
     * Validates the whole snapshot, then replaces $into's records and sequence
     * with it.
     *
     * @throws InvalidSnapshotException       when the snapshot is not one that write() produced, or breaks a rule
     * @throws BankAccountNotAllowedException when a stored bank account's CLABE is not on $into's allowlist
     */
    public static function read(#[\SensitiveParameter] string $snapshot, FakeState $into): void
    {
        try {
            $decoded = json_decode($snapshot, true, self::MAX_DEPTH, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw InvalidSnapshotException::malformed();
        }

        // Identify the document before reading it strictly, so that another
        // JSON document is reported as such, not as a missing field.
        if (!\is_array($decoded)) {
            throw InvalidSnapshotException::malformed();
        }
        if (($decoded['format'] ?? null) !== self::FORMAT) {
            throw InvalidSnapshotException::unsupportedFormat();
        }
        $version = $decoded['version'] ?? null;
        if ($version !== self::FIRST_VERSION && $version !== self::VERSION) {
            throw InvalidSnapshotException::unsupportedVersion(self::VERSION);
        }

        $root = SnapshotObject::root($decoded, $version === self::FIRST_VERSION ? self::ROOT : self::ROOT_WITH_IDS);
        $uniqueIds = $version === self::VERSION && match ($root->string('ids')) {
            self::SEQUENTIAL_IDS => false,
            self::UNIQUE_IDS => true,
            default => throw InvalidSnapshotException::invalidField('ids', \sprintf('"%s" or "%s"', self::SEQUENTIAL_IDS, self::UNIQUE_IDS)),
        };

        $sequence = $root->int('sequence');
        if ($sequence > self::MAX_SEQUENCE) {
            throw InvalidSnapshotException::invalidField('sequence', \sprintf('at most %d', self::MAX_SEQUENCE));
        }
        if ($uniqueIds && $sequence !== 0) {
            throw InvalidSnapshotException::invalidField('sequence', '0 when ids are unique');
        }

        (new self($uniqueIds, $sequence))->restore($root, $into);
    }

    private function restore(SnapshotObject $root, FakeState $into): void
    {
        $bankAccounts = [];
        foreach ($root->objects('bankAccounts', self::BANK_ACCOUNT) as $record) {
            $id = $this->claimId($record, 'id', self::ULID_ID, self::UNIQUE_ULID_ID);
            $fields = $record->object('request', self::BANK_ACCOUNT_REQUEST);
            $request = self::request($fields, static fn(): RegisterBankAccountRequest => new RegisterBankAccountRequest(
                $fields->string('alias'),
                $fields->string('name'),
                $fields->string('clabe'),
                $fields->enum('entity', Entity::class),
            ));

            // The allowlist is the restoring process's configuration, and it
            // binds stored accounts too: a snapshot cannot bypass the guard.
            $into->guard->assertAllowed($request->clabe);

            $bankAccounts[$id] = [
                'request' => $request,
                'status' => $record->enum('codiStatus', CodiStatus::class),
                'createdAt' => $record->timestamp('dateCreated'),
            ];
        }

        $qrs = [];
        foreach ($root->objects('qrs', self::QR) as $record) {
            $id = $this->claimId($record, 'id', self::QR_ID, self::UNIQUE_QR_ID);
            $fields = $record->object('request', self::QR_REQUEST);
            $request = self::request($fields, static fn(): CreateQrRequest => new CreateQrRequest(
                $fields->amount('amount'),
                $fields->nullableString('concept'),
                $fields->nullableInt('expiration'),
                $fields->nullableString('numRef'),
                $fields->bool('generateImage'),
                $fields->nullableString('bankAccountId'),
                $fields->stringMap('metadata'),
            ));
            self::assertReference($bankAccounts, $request->bankAccountId, $fields->field('bankAccountId'), 'a bank account');

            $qrs[$id] = ['request' => $request, 'createdAt' => $record->timestamp('dateCreated')];
        }

        $transactions = [];
        $transactionQrs = [];
        $transactionBankAccounts = [];
        foreach ($root->objects('transactions', self::TRANSACTION) as $record) {
            $transaction = self::readTransaction($record, $this->claimId($record, 'id', self::ULID_ID, self::UNIQUE_ULID_ID));

            $codiQrId = $record->nullableString('codiQrId');
            self::assertReference($qrs, $codiQrId, $record->field('codiQrId'), 'a QR');
            if ($codiQrId !== null) {
                $transactionQrs[$transaction->id] = $codiQrId;
            }

            $bankAccountId = $record->nullableString('bankAccountId');
            self::assertReference($bankAccounts, $bankAccountId, $record->field('bankAccountId'), 'a bank account');
            if ($bankAccountId !== null) {
                $transactionBankAccounts[$transaction->id] = $bankAccountId;
            }

            $transactions[$transaction->id] = $transaction;
        }

        $pushNotifications = [];
        foreach ($root->objects('pushNotifications', self::PUSH_NOTIFICATION) as $record) {
            $transactionId = $record->string('transactionId');
            self::assertReference($transactions, $transactionId, $record->field('transactionId'), 'a transaction');
            if (isset($pushNotifications[$transactionId])) {
                throw InvalidSnapshotException::invalidField($record->field('transactionId'), 'a transaction that no other push notification uses');
            }

            $fields = $record->object('request', self::PUSH_NOTIFICATION_REQUEST);
            $request = self::request($fields, static fn(): CreatePushNotificationRequest => new CreatePushNotificationRequest(
                $fields->amount('amount'),
                $fields->string('phoneNumber'),
                $fields->nullableString('concept'),
                $fields->nullableInt('expiration'),
                $fields->nullableString('numRef'),
                $fields->nullableString('bankAccountId'),
                $fields->stringMap('metadata'),
            ));
            self::assertReference($bankAccounts, $request->bankAccountId, $fields->field('bankAccountId'), 'a bank account');

            $pushNotifications[$transactionId] = $request;
        }

        $paymentLinks = [];
        foreach ($root->objects('paymentLinks', self::PAYMENT_LINK) as $record) {
            $id = $this->claimId($record, 'id', self::ULID_ID, self::UNIQUE_ULID_ID);
            $fields = $record->object('request', self::PAYMENT_LINK_REQUEST);
            $request = self::request($fields, static fn(): CreatePaymentLinkRequest => new CreatePaymentLinkRequest(
                $fields->amount('amount'),
                $fields->string('successUrl'),
                $fields->string('backUrl'),
                $fields->bool('hasTip'),
                $fields->nullableString('clientReferenceId'),
                $fields->stringMap('metadata'),
            ));

            // The current amount, which update() may have changed.
            $amount = $record->amount('amount');
            $violations = new Violations();
            AmountRules::checkPaymentLink($amount, 'amount', $violations);
            if (!$violations->isEmpty()) {
                throw InvalidSnapshotException::invalidField($record->field('amount'), 'a valid payment link amount');
            }

            $summaries = [];
            foreach ($record->objects('transactions', self::TRANSACTION_SUMMARY) as $summary) {
                $transactionId = $summary->string('transactionId');
                self::assertReference($transactions, $transactionId, $summary->field('transactionId'), 'a transaction');
                $summaries[] = new TransactionSummary(
                    $transactionId,
                    $summary->enum('paymentMethod', PaymentMethod::class),
                    $summary->timestamp('datePaid'),
                    $summary->amount('amount'),
                    self::readAmountBreakdown($summary),
                    $summary->nullableAmount('applicationFee'),
                    self::readMetadata($summary),
                );
            }

            $paymentLinks[$id] = [
                'request' => $request,
                'amount' => $amount,
                'status' => $record->enum('status', PaymentLinkStatus::class),
                'createdAt' => $record->timestamp('dateCreated'),
                'transactions' => $summaries,
            ];
        }

        $into->bankAccounts = $bankAccounts;
        $into->qrs = $qrs;
        $into->pushNotifications = $pushNotifications;
        $into->paymentLinks = $paymentLinks;
        $into->transactions = $transactions;
        $into->transactionQrs = $transactionQrs;
        $into->transactionBankAccounts = $transactionBankAccounts;
        $into->restoreIds($this->uniqueIds, $this->sequence);
    }

    /**
     * Accepts an id only in the shape the fake generates and only once. A
     * numbered id must also not be above the sequence, so ids generated after
     * restoring never collide with restored ones; the fake draws a unique id
     * again when it is already used.
     *
     * @param string $numbered the pattern of numbered ids, which captures the number
     * @param string $unique   the pattern of unique ids
     */
    private function claimId(SnapshotObject $record, string $key, string $numbered, string $unique): string
    {
        $id = $record->string($key);
        $path = $record->field($key);

        if ($this->uniqueIds) {
            if (preg_match($unique, $id) !== 1) {
                throw InvalidSnapshotException::invalidField($path, 'an id generated by FakePeyClient');
            }
            $this->claim($id, $path);

            return $id;
        }

        $digits = preg_match($numbered, $id, $match) === 1 ? ltrim($match[1] ?? '', '0') : '';
        $number = \strlen($digits) <= 18 ? (int) $digits : \PHP_INT_MAX;

        if ($number === 0) {
            throw InvalidSnapshotException::invalidField($path, 'an id generated by FakePeyClient');
        }
        if ($number > $this->sequence) {
            throw InvalidSnapshotException::invalidField($path, 'an id numbered no higher than the snapshot\'s sequence');
        }
        $this->claim($number, $path);

        return $id;
    }

    private function claim(int|string $id, string $path): void
    {
        if (isset($this->usedIds[$id])) {
            throw InvalidSnapshotException::invalidField($path, 'an id that no other record uses');
        }
        $this->usedIds[$id] = true;
    }

    /**
     * Builds a request object, whose constructor validates it as it would
     * validate the application's input.
     *
     * @template T of object
     *
     * @param \Closure(): T $build
     *
     * @return T
     */
    private static function request(SnapshotObject $fields, \Closure $build): object
    {
        try {
            return $build();
        } catch (ValidationException $e) {
            // Top-level field names only: metadata errors are reported under
            // each metadata key, and a key may be personal data.
            $names = array_map(static fn(string $field): string => explode('.', $field, 2)[0], array_keys($e->errors()));

            throw InvalidSnapshotException::invalidRequest($fields->path(), array_values(array_unique($names)));
        }
    }

    /**
     * @param array<string, mixed> $records
     */
    private static function assertReference(array $records, ?string $id, string $path, string $what): void
    {
        if ($id !== null && !isset($records[$id])) {
            throw InvalidSnapshotException::invalidField($path, \sprintf('the id of %s in the snapshot', $what));
        }
    }

    private static function readTransaction(SnapshotObject $record, string $id): Transaction
    {
        $currency = $record->string('currency');
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw InvalidSnapshotException::invalidField($record->field('currency'), 'an ISO 4217 code such as "MXN"');
        }

        return new Transaction(
            $id,
            $record->enum('status', TransactionStatus::class),
            $record->amount('amount'),
            self::readAmountBreakdown($record),
            $currency,
            $record->enum('paymentMethod', PaymentMethod::class),
            $record->nullableEnum('payableType', PayableType::class),
            $record->nullableString('payableId'),
            $record->nullableString('description'),
            $record->nullableAmount('applicationFee'),
            $record->timestamp('dateCreated'),
            $record->nullableTimestamp('datePaid'),
            self::readMetadata($record),
        );
    }

    private static function readAmountBreakdown(SnapshotObject $record): ?AmountBreakdown
    {
        $fields = $record->nullableObject('amountBreakdown', self::AMOUNT_BREAKDOWN);

        return $fields === null ? null : new AmountBreakdown($fields->amount('base'), $fields->amount('tip'), $fields->amount('fee'));
    }

    private static function readMetadata(SnapshotObject $record): TransactionMetadata
    {
        $fields = $record->object('metadata', self::METADATA);

        return new TransactionMetadata(
            $fields->nullableString('clabe'),
            $fields->nullableInt('bankCode'),
            $fields->nullableInt('accountType'),
            $fields->nullableString('description'),
            $fields->nullableString('trackingKey'),
            $fields->stringMap('externalMetadata'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeTransaction(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'status' => $transaction->status->value,
            'amount' => $transaction->amount->toDecimalString(),
            'amountBreakdown' => self::writeAmountBreakdown($transaction->amountBreakdown),
            'currency' => $transaction->currency,
            'paymentMethod' => $transaction->paymentMethod->value,
            'payableType' => $transaction->payableType?->value,
            'payableId' => $transaction->payableId,
            'description' => $transaction->description,
            'applicationFee' => $transaction->applicationFee?->toDecimalString(),
            'dateCreated' => $transaction->dateCreated->getTimestamp(),
            'datePaid' => $transaction->datePaid?->getTimestamp(),
            'metadata' => self::writeMetadata($transaction->metadata),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeTransactionSummary(TransactionSummary $summary): array
    {
        return [
            'transactionId' => $summary->transactionId,
            'paymentMethod' => $summary->paymentMethod->value,
            'datePaid' => $summary->datePaid->getTimestamp(),
            'amount' => $summary->amount->toDecimalString(),
            'amountBreakdown' => self::writeAmountBreakdown($summary->amountBreakdown),
            'applicationFee' => $summary->applicationFee?->toDecimalString(),
            'metadata' => self::writeMetadata($summary->metadata),
        ];
    }

    /**
     * @return array{base: string, tip: string, fee: string}|null
     */
    private static function writeAmountBreakdown(?AmountBreakdown $breakdown): ?array
    {
        return $breakdown === null ? null : [
            'base' => $breakdown->base->toDecimalString(),
            'tip' => $breakdown->tip->toDecimalString(),
            'fee' => $breakdown->fee->toDecimalString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function writeMetadata(TransactionMetadata $metadata): array
    {
        return [
            'clabe' => $metadata->clabe,
            'bankCode' => $metadata->bankCode,
            'accountType' => $metadata->accountType,
            'description' => $metadata->description,
            'trackingKey' => $metadata->trackingKey,
            'externalMetadata' => new JsonObject($metadata->externalMetadata),
        ];
    }

    /**
     * Request metadata as Pey stores it: every value as a string. The fake
     * only ever exposes metadata in this form, so nothing observable changes.
     *
     * @param array<array-key, mixed> $metadata
     */
    private static function writeMetadataMap(array $metadata): JsonObject
    {
        return new JsonObject(FakeState::storedMetadata($metadata));
    }
}
