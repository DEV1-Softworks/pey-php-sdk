<?php

declare(strict_types=1);

namespace Dev1\Pey\Testing\Internal;

use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Dto\Response\TransactionPage;
use Dev1\Pey\Dto\Response\TransactionSummary;
use Dev1\Pey\Enum\CodiStatus;
use Dev1\Pey\Enum\PaymentLinkStatus;
use Dev1\Pey\Exception\NotFoundException;
use Dev1\Pey\Exception\ValidationException;
use Dev1\Pey\Http\ApiError;
use Dev1\Pey\Money\Amount;
use Dev1\Pey\Security\BankAccountGuard;
use Dev1\Pey\Testing\RecordedCall;
use Psr\Clock\ClockInterface;
use Random\Randomizer;

/**
 * In-memory state shared by the fake resources.
 *
 * @internal
 */
final class FakeState
{
    /**
     * The API key id that fake webhooks and bank accounts report.
     */
    public const API_KEY_ID = '01JFAKE0000000000000000000';

    /**
     * @var array<string, array{request: CreateQrRequest, createdAt: \DateTimeImmutable}>
     */
    public array $qrs = [];

    /**
     * @var array<string, CreatePushNotificationRequest> keyed by transaction id
     */
    public array $pushNotifications = [];

    /**
     * @var array<string, array{request: RegisterBankAccountRequest, status: CodiStatus, createdAt: \DateTimeImmutable}>
     */
    public array $bankAccounts = [];

    /**
     * @var array<string, array{request: CreatePaymentLinkRequest, amount: Amount, status: PaymentLinkStatus, createdAt: \DateTimeImmutable, transactions: list<TransactionSummary>}>
     */
    public array $paymentLinks = [];

    /**
     * @var array<string, Transaction> in creation order
     */
    public array $transactions = [];

    /**
     * @var array<string, string> transaction id => bank account id that received it
     */
    public array $transactionBankAccounts = [];

    /**
     * @var array<string, string> transaction id => QR id (IDC)
     */
    public array $transactionQrs = [];

    /**
     * @var list<RecordedCall>
     */
    public array $calls = [];

    /**
     * @var list<array{error: \Throwable, afterProcessing: bool}>
     */
    public array $failures = [];

    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const CROCKFORD_LETTERS = 'ABCDEFGHJKMNPQRSTVWXYZ';

    private const DIGITS = '0123456789';

    private const NONZERO_DIGITS = '123456789';

    private const UPPERCASE_ALPHANUMERIC = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * How many random ids to draw before giving up because every one was used.
     * A working random source needs one.
     */
    private const MAX_DRAWS = 100;

    private int $sequence = 0;

    /**
     * @param bool            $uniqueIds  random ids that no other fake generates, instead of ids numbered from 1
     * @param Randomizer|null $randomizer for tests only. Without one, ids come from random_int(), so the
     *                                    state holds no random engine, which serialize() would reject.
     */
    public function __construct(
        public readonly BankAccountGuard $guard,
        private readonly ClockInterface $clock,
        private bool $uniqueIds = false,
        private readonly ?Randomizer $randomizer = null,
    ) {}

    /**
     * Records the call, then applies a queued failure before or after running the operation.
     *
     * @template T
     *
     * @param list<mixed>   $arguments
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function call(string $method, array $arguments, \Closure $operation): mixed
    {
        $this->calls[] = new RecordedCall($method, $arguments);
        $failure = array_shift($this->failures);

        if ($failure !== null && !$failure['afterProcessing']) {
            throw $failure['error'];
        }

        $result = $operation();

        if ($failure !== null) {
            throw $failure['error'];
        }

        return $result;
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp());
    }

    /**
     * The last number used for a generated id. Always 0 with unique ids,
     * which are not numbered.
     */
    public function sequence(): int
    {
        return $this->sequence;
    }

    public function hasUniqueIds(): bool
    {
        return $this->uniqueIds;
    }

    /**
     * Takes the id mode and sequence of a restored snapshot. Numbered ids
     * continue after the restored ones; unique ids are drawn again whenever
     * one is already used.
     */
    public function restoreIds(bool $uniqueIds, int $sequence): void
    {
        $this->uniqueIds = $uniqueIds;
        $this->sequence = $sequence;
    }

    /**
     * A valid ULID: 01JFAKE0000000000000000001 and up, or with unique ids
     * 01JFAKE followed by a letter and 18 random characters, such as
     * 01JFAKEQ7M2XK9D4TR1BWH0C5V. A digit never follows 01JFAKE in a unique
     * id, so it never equals a numbered one.
     */
    public function nextUlid(): string
    {
        if (!$this->uniqueIds) {
            return \sprintf('01JFAKE%019d', ++$this->sequence);
        }

        return $this->unusedId(
            fn(): string => '01JFAKE' . $this->random(self::CROCKFORD_LETTERS, 1) . $this->random(self::CROCKFORD, 18),
            fn(string $id): bool => isset($this->bankAccounts[$id]) || isset($this->paymentLinks[$id]) || isset($this->transactions[$id]),
        );
    }

    /**
     * A 10-character id shaped like Banxico's IDC: FAKE000001 and up, or with
     * unique ids a digit followed by 9 random digits or capital letters, such
     * as 7K2M9QX4TB. A unique id never starts with F, so it never equals a
     * numbered one.
     */
    public function nextQrId(): string
    {
        if (!$this->uniqueIds) {
            return \sprintf('FAKE%06d', ++$this->sequence);
        }

        return $this->unusedId(
            fn(): string => $this->random(self::DIGITS, 1) . $this->random(self::UPPERCASE_ALPHANUMERIC, 9),
            fn(string $id): bool => isset($this->qrs[$id]),
        );
    }

    /**
     * A 20-digit CoDi folio: 00000000000000000001 and up, or with unique ids
     * 20 random digits that do not start with 0, so they never equal a
     * numbered one. Folios are not stored, so there is nothing to compare
     * them with.
     */
    public function nextFolio(): string
    {
        if (!$this->uniqueIds) {
            return \sprintf('%020d', ++$this->sequence);
        }

        return $this->random(self::NONZERO_DIGITS, 1) . $this->random(self::DIGITS, 19);
    }

    public static function notFound(string $method, string $pathTemplate, string $type): NotFoundException
    {
        return NotFoundException::fromResponse($method, $pathTemplate, 404, new ApiError($type, 'Not found (FakePeyClient).', null));
    }

    public static function rejected(string $method, string $pathTemplate, string $type, string $message): ValidationException
    {
        return ValidationException::fromApiResponse($method, $pathTemplate, new ApiError($type, $message, null));
    }

    /**
     * Metadata as Pey returns it: every value as a string.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @return array<string, string>
     */
    public static function storedMetadata(array $metadata): array
    {
        $stored = [];
        foreach ($metadata as $key => $value) {
            $stored[(string) $key] = match (true) {
                $value === null => 'null',
                \is_bool($value) => $value ? 'true' : 'false',
                \is_int($value), \is_float($value) => json_encode($value, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR),
                \is_string($value) => $value,
                default => throw new \LogicException('Metadata values are validated as scalars.'),
            };
        }

        return $stored;
    }

    /**
     * Paginates newest first with an opaque cursor, like Pey.
     *
     * @param list<Transaction> $items oldest first
     */
    public function page(array $items, ?string $cursor, int $pageSize, string $pathTemplate): TransactionPage
    {
        $offset = 0;
        if ($cursor !== null) {
            if (preg_match('/^fake-cursor-(\d{1,9})$/D', $cursor, $match) !== 1) {
                throw self::rejected('GET', $pathTemplate, 'INVALID_PARAMETERS', 'Invalid nextToken');
            }
            $offset = (int) $match[1];
        }

        $newestFirst = array_reverse($items);
        $slice = \array_slice($newestFirst, $offset, $pageSize);
        $next = $offset + $pageSize < \count($newestFirst) ? 'fake-cursor-' . ($offset + $pageSize) : null;

        return new TransactionPage($slice, $next);
    }

    /**
     * Draws ids until one is not used by a record of this fake, restored
     * records included.
     *
     * @param \Closure(): string     $draw
     * @param \Closure(string): bool $isUsed
     */
    private function unusedId(\Closure $draw, \Closure $isUsed): string
    {
        for ($draws = 0; $draws < self::MAX_DRAWS; ++$draws) {
            $id = $draw();
            if (!$isUsed($id)) {
                return $id;
            }
        }

        throw new \LogicException(\sprintf('FakePeyClient: %d random ids in a row were already used; the random source is not working.', self::MAX_DRAWS));
    }

    /**
     * @param non-empty-string $alphabet
     * @param positive-int     $length
     */
    private function random(string $alphabet, int $length): string
    {
        $max = \strlen($alphabet) - 1;
        $random = '';
        for ($i = 0; $i < $length; ++$i) {
            $random .= $alphabet[$this->randomizer !== null ? $this->randomizer->getInt(0, $max) : random_int(0, $max)];
        }

        return $random;
    }
}
