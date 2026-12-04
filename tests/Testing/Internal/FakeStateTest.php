<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Testing\Internal;

use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Response\Transaction;
use Dev1\Pey\Dto\Response\TransactionMetadata;
use Dev1\Pey\Enum\CodiStatus;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Enum\PaymentLinkStatus;
use Dev1\Pey\Enum\PaymentMethod;
use Dev1\Pey\Enum\TransactionStatus;
use Dev1\Pey\Money\Amount;
use Dev1\Pey\Security\BankAccountGuard;
use Dev1\Pey\Testing\Internal\FakeState;
use Dev1\Pey\Tests\Support\FakeScenario;
use Dev1\Pey\Tests\Support\MutableClock;
use Dev1\Pey\Tests\Support\ZeroEngine;
use Dev1\Pey\Validation\AmountRules;
use Dev1\Pey\Validation\Clabe;
use Dev1\Pey\Validation\Metadata;
use Dev1\Pey\Validation\Text;
use Dev1\Pey\Validation\Ulid;
use Dev1\Pey\Validation\Url;
use Dev1\Pey\Validation\Violations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Random\Engine;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Id generation. FakePeyClientTest and FakePeyClientUniqueIdsTest cover the
 * rest through the public API.
 */
#[CoversClass(FakeState::class)]
#[UsesClass(BankAccountGuard::class)]
#[UsesClass(CreatePaymentLinkRequest::class)]
#[UsesClass(CreateQrRequest::class)]
#[UsesClass(RegisterBankAccountRequest::class)]
#[UsesClass(Transaction::class)]
#[UsesClass(TransactionMetadata::class)]
#[UsesClass(Amount::class)]
#[UsesClass(AmountRules::class)]
#[UsesClass(Clabe::class)]
#[UsesClass(Metadata::class)]
#[UsesClass(Text::class)]
#[UsesClass(Ulid::class)]
#[UsesClass(Url::class)]
#[UsesClass(Violations::class)]
final class FakeStateTest extends TestCase
{
    private const UNIQUE_ULID = '/^01JFAKE[A-HJKMNP-TV-Z][0-9A-HJKMNP-TV-Z]{18}$/D';

    private const UNIQUE_QR_ID = '/^[0-9][0-9A-Z]{9}$/D';

    private const UNIQUE_FOLIO = '/^[1-9][0-9]{19}$/D';

    public function testNumberedIdsShareOneSequence(): void
    {
        $state = self::state();

        self::assertSame('01JFAKE0000000000000000001', $state->nextUlid());
        self::assertSame('FAKE000002', $state->nextQrId());
        self::assertSame('00000000000000000003', $state->nextFolio());
        self::assertSame(3, $state->sequence());
        self::assertFalse($state->hasUniqueIds());
    }

    public function testUniqueIdsHaveTheirShapesAndAreNotNumbered(): void
    {
        $state = self::uniqueState();
        $ulids = [];
        $qrIds = [];
        $folios = [];

        for ($i = 0; $i < 500; ++$i) {
            $ulids[] = $state->nextUlid();
            $qrIds[] = $state->nextQrId();
            $folios[] = $state->nextFolio();
        }

        foreach ($ulids as $ulid) {
            self::assertMatchesRegularExpression(self::UNIQUE_ULID, $ulid);
            self::assertTrue(Ulid::isValid($ulid));
        }
        foreach ($qrIds as $qrId) {
            self::assertMatchesRegularExpression(self::UNIQUE_QR_ID, $qrId);
        }
        foreach ($folios as $folio) {
            self::assertMatchesRegularExpression(self::UNIQUE_FOLIO, $folio);
        }
        self::assertCount(500, array_unique($ulids));
        self::assertCount(500, array_unique($qrIds));
        self::assertCount(500, array_unique($folios));
        self::assertSame(0, $state->sequence());
        self::assertTrue($state->hasUniqueIds());
    }

    /**
     * Every character of each alphabet shows up, and nothing else: an
     * off-by-one in an alphabet's range would drop its last character.
     */
    public function testUniqueIdsUseEveryCharacterOfTheirAlphabets(): void
    {
        $state = self::uniqueState();
        $ulidTails = '';
        $ulidLetters = '';
        $qrTails = '';
        $qrHeads = '';
        $folioHeads = '';

        for ($i = 0; $i < 2_000; ++$i) {
            $ulid = $state->nextUlid();
            $ulidLetters .= $ulid[7];
            $ulidTails .= substr($ulid, 8);
            $qrId = $state->nextQrId();
            $qrHeads .= $qrId[0];
            $qrTails .= substr($qrId, 1);
            $folioHeads .= $state->nextFolio()[0];
        }

        self::assertSame('0123456789ABCDEFGHJKMNPQRSTVWXYZ', self::charactersOf($ulidTails));
        self::assertSame('ABCDEFGHJKMNPQRSTVWXYZ', self::charactersOf($ulidLetters));
        self::assertSame('0123456789', self::charactersOf($qrHeads));
        self::assertSame('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ', self::charactersOf($qrTails));
        self::assertSame('123456789', self::charactersOf($folioHeads));
    }

    /**
     * @return iterable<string, array{\Closure(FakeState, string): void}>
     */
    public static function provideRecordsThatHoldAUlid(): iterable
    {
        yield 'a bank account' => [static function (FakeState $state, string $id): void {
            $state->bankAccounts[$id] = [
                'request' => new RegisterBankAccountRequest('BBVA', 'Pagos con Pey S.A. de C.V.', FakeScenario::CLABE, Entity::Business),
                'status' => CodiStatus::Pending,
                'createdAt' => new \DateTimeImmutable('@1795000000'),
            ];
        }];
        yield 'a payment link' => [static function (FakeState $state, string $id): void {
            $state->paymentLinks[$id] = [
                'request' => new CreatePaymentLinkRequest('5', 'https://shop.example/ok', 'https://shop.example/back'),
                'amount' => Amount::fromString('5'),
                'status' => PaymentLinkStatus::Pending,
                'createdAt' => new \DateTimeImmutable('@1795000000'),
                'transactions' => [],
            ];
        }];
        yield 'a transaction' => [static function (FakeState $state, string $id): void {
            $state->transactions[$id] = self::transaction($id);
        }];
    }

    /**
     * @param \Closure(FakeState, string): void $store
     */
    #[DataProvider('provideRecordsThatHoldAUlid')]
    public function testAUniqueUlidThatARecordHoldsIsDrawnAgain(\Closure $store): void
    {
        // The same seed draws the same ids, so the twin shows what comes next.
        $twin = self::uniqueState();
        $taken = $twin->nextUlid();
        $next = $twin->nextUlid();

        $state = self::uniqueState();
        $store($state, $taken);

        self::assertSame($next, $state->nextUlid());
    }

    public function testAUniqueQrIdThatAQrHoldsIsDrawnAgain(): void
    {
        $twin = self::uniqueState();
        $taken = $twin->nextQrId();
        $next = $twin->nextQrId();

        $state = self::uniqueState();
        $state->qrs[$taken] = ['request' => new CreateQrRequest('5'), 'createdAt' => new \DateTimeImmutable('@1795000000')];

        self::assertSame($next, $state->nextQrId());
    }

    /**
     * A broken source draws the lowest id every time.
     *
     * @return iterable<string, array{\Closure(FakeState): string, string, \Closure(FakeState, string): void}>
     */
    public static function provideDrawsThatCheckForUse(): iterable
    {
        yield 'a ULID' => [
            static fn(FakeState $state): string => $state->nextUlid(),
            '01JFAKEA000000000000000000',
            static function (FakeState $state, string $id): void {
                $state->transactions[$id] = self::transaction($id);
            },
        ];
        yield 'a QR id' => [
            static fn(FakeState $state): string => $state->nextQrId(),
            '0000000000',
            static function (FakeState $state, string $id): void {
                $state->qrs[$id] = ['request' => new CreateQrRequest('5'), 'createdAt' => new \DateTimeImmutable('@1795000000')];
            },
        ];
    }

    /**
     * @param \Closure(FakeState): string         $draw
     * @param \Closure(FakeState, string): void $store
     */
    #[DataProvider('provideDrawsThatCheckForUse')]
    public function testDrawingStopsWhenTheRandomSourceKeepsReturningAUsedId(\Closure $draw, string $lowest, \Closure $store): void
    {
        $state = self::uniqueState(new ZeroEngine());
        self::assertSame($lowest, $draw($state));
        $store($state, $lowest);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('100 random ids in a row were already used');

        $draw($state);
    }

    public function testABrokenRandomSourceStillGivesAFolio(): void
    {
        // Folios are not stored, so nothing is checked and nothing is drawn again.
        $state = self::uniqueState(new ZeroEngine());

        self::assertSame('10000000000000000000', $state->nextFolio());
        self::assertSame('10000000000000000000', $state->nextFolio());
    }

    public function testRestoringIdsSwitchesTheModeAndTheSequence(): void
    {
        $state = self::state();

        $state->restoreIds(true, 0);
        self::assertTrue($state->hasUniqueIds());
        self::assertMatchesRegularExpression(self::UNIQUE_ULID, $state->nextUlid());
        self::assertSame(0, $state->sequence());

        $state->restoreIds(false, 41);
        self::assertFalse($state->hasUniqueIds());
        self::assertSame('FAKE000042', $state->nextQrId());
    }

    private static function state(): FakeState
    {
        return new FakeState(new BankAccountGuard([]), new MutableClock());
    }

    private static function uniqueState(?Engine $engine = null): FakeState
    {
        return new FakeState(new BankAccountGuard([]), new MutableClock(), true, new Randomizer($engine ?? new Mt19937(2026)));
    }

    private static function transaction(string $id): Transaction
    {
        return new Transaction(
            $id,
            TransactionStatus::Paid,
            Amount::fromString('5'),
            null,
            'MXN',
            PaymentMethod::Codi,
            null,
            null,
            null,
            null,
            new \DateTimeImmutable('@1795000000'),
            new \DateTimeImmutable('@1795000000'),
            new TransactionMetadata(),
        );
    }

    /**
     * The distinct characters of $text, sorted.
     */
    private static function charactersOf(string $text): string
    {
        $characters = array_unique(str_split($text));
        sort($characters);

        return implode('', $characters);
    }
}
