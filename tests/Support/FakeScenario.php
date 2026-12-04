<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Support;

use Dev1\Pey\Dto\Request\CreatePaymentLinkRequest;
use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Dto\Request\UpdatePaymentLinkRequest;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Enum\PaymentMethod;
use Dev1\Pey\Testing\FakePeyClient;

/**
 * A FakePeyClient that holds every kind of record in every state the fake
 * produces, for snapshot tests.
 */
final class FakeScenario
{
    public const CLABE = '032180000118359719';

    public const SECOND_CLABE = '012180001234567899';

    /**
     * Valid, but never allowlisted.
     */
    public const OTHER_CLABE = '002010077777777771';

    public const PHONE = '5512345678';

    public const SECOND_PHONE = '5587654321';

    /**
     * The last sequence number the scenario uses with numbered ids.
     */
    public const SEQUENCE = 14;

    public function __construct(
        public readonly FakePeyClient $pey,
        public readonly string $activeAccount,
        public readonly string $pendingAccount,
        public readonly string $qr,
        public readonly string $openQr,
        public readonly string $pendingPush,
        public readonly string $paidPush,
        public readonly string $paidLink,
        public readonly string $pendingLink,
    ) {}

    public static function build(MutableClock $clock, bool $uniqueIds = false): self
    {
        $pey = new FakePeyClient([self::CLABE, self::SECOND_CLABE], $clock, $uniqueIds);

        $activeAccount = $pey->bankAccounts()->register(new RegisterBankAccountRequest('BBVA', 'Pagos con Pey S.A. de C.V.', self::CLABE, Entity::Business))->id;
        $pey->activateBankAccount($activeAccount);
        $pendingAccount = $pey->bankAccounts()->register(new RegisterBankAccountRequest('Personal', 'Ana López', self::SECOND_CLABE, Entity::Person))->id;
        $clock->advance(10);

        $qr = $pey->codi()->createQr(new CreateQrRequest(
            '150.00',
            concept: 'Order #1',
            expiration: 600,
            numRef: '1234567',
            generateImage: true,
            bankAccountId: $activeAccount,
            metadata: ['orderId' => 7, 'gift' => false, 'note' => null, 'ratio' => 1.5, 'buyer' => 'Ana'],
        ))->id;
        $pey->simulateQrPayment($qr);

        $openQr = $pey->codi()->createQr(new CreateQrRequest('0', expiration: 0))->id;
        $clock->advance(5);
        $pey->simulateQrPayment($openQr, '42.50');
        $pey->simulateQrPayment($openQr, '10');

        $pendingPush = $pey->codi()->createPushNotification(new CreatePushNotificationRequest(
            '150',
            self::PHONE,
            concept: 'Order #2',
            expiration: 900,
            numRef: '42',
            bankAccountId: $activeAccount,
            metadata: ['orderId' => 'A-2'],
        ))->transactionId;
        $paidPush = $pey->codi()->createPushNotification(new CreatePushNotificationRequest('99.99', self::SECOND_PHONE))->transactionId;
        $clock->advance(30);
        $pey->simulatePushNotificationPayment($paidPush);

        $paidLink = $pey->paymentLinks()->create(new CreatePaymentLinkRequest(
            '300.00',
            'https://shop.example/success',
            'https://shop.example/cart',
            hasTip: true,
            clientReferenceId: 'order-3',
            metadata: ['orderId' => 3],
        ))->id;
        $pey->paymentLinks()->update(new UpdatePaymentLinkRequest($paidLink, '320.00'));
        $pey->simulatePaymentLinkPayment($paidLink, PaymentMethod::Card, '20');

        $pendingLink = $pey->paymentLinks()->create(new CreatePaymentLinkRequest('50', 'https://shop.example/ok', 'https://shop.example/back'))->id;

        return new self($pey, $activeAccount, $pendingAccount, $qr, $openQr, $pendingPush, $paidPush, $paidLink, $pendingLink);
    }

    /**
     * Restores the scenario's snapshot with its allowlist.
     */
    public static function restore(string $snapshot, MutableClock $clock): FakePeyClient
    {
        return FakePeyClient::fromSnapshot($snapshot, [self::CLABE, self::SECOND_CLABE], $clock);
    }

    /**
     * Everything the public API reads about the scenario's records.
     *
     * @return array<string, mixed>
     */
    public function observe(FakePeyClient $pey): array
    {
        return [
            'activeAccount' => $pey->bankAccounts()->get($this->activeAccount),
            'pendingAccount' => $pey->bankAccounts()->get($this->pendingAccount),
            'paidLink' => $pey->paymentLinks()->get($this->paidLink),
            'pendingLink' => $pey->paymentLinks()->get($this->pendingLink),
            'pendingPush' => $pey->transactions()->get($this->pendingPush),
            'paidPush' => $pey->transactions()->get($this->paidPush),
            'apiKeyPage' => $pey->transactions()->listForApiKey(),
            'allForApiKey' => iterator_to_array($pey->transactions()->allForApiKey(), false),
            'activeAccountPage' => $pey->transactions()->listForBankAccount($this->activeAccount),
            'pendingAccountPage' => $pey->transactions()->listForBankAccount($this->pendingAccount),
            'qrPage' => $pey->transactions()->listForCodiQr($this->qr),
            'openQrPage' => $pey->transactions()->listForCodiQr($this->openQr),
        ];
    }
}
