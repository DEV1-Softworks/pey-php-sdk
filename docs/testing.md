---
title: Testing
description: Test your Pey integration without network access, using the in-memory FakePeyClient and WebhookSigner.
---

# Testing

Pey has no sandbox, so your automated tests should not call Pey at all. The SDK ships an in-memory fake that behaves like the real client where it matters.

## FakePeyClient

`Dev1\Pey\Testing\FakePeyClient` implements `PeyClientInterface`. If your code type-hints the interface, pass the fake in tests:

```php
use Dev1\Pey\Testing\FakePeyClient;

$pey = new FakePeyClient(allowedClabes: ['032180000118359719']);   // the same allowlist as production
$checkout = new Checkout($pey);

$qr = $checkout->start($order);                    // your code calls $pey->codi()->createQr()
$payment = $pey->simulateQrPayment($qr->id);       // the payer pays

self::assertTrue($pey->transactions()->get($payment->transaction->id)->isPaid());
```

The fake:
- **validates like the real client**: the same request objects, id checks and `BankAccountGuard`. A test that passes here does not fail in production on input validation;
- **raises the same exceptions**: `NotFoundException` for unknown ids, `ConflictException` when updating a paid payment link, and so on;
- keeps state: push notifications stay `PENDING` until approved, payment links go from pending to paid, and bank accounts from `PENDING` to `ACTIVE`;
- paginates listings like Pey (newest first, opaque cursors).

### Simulations

| Method | Simulates |
|---|---|
| `simulateQrPayment($qrId, ?$amount)` | a payer paying a QR (an amount is required only for QRs created with amount 0) |
| `simulatePushNotificationPayment($transactionId)` | a payer approving a push notification |
| `simulatePaymentLinkPayment($id, $method, $tip)` | a customer paying a payment link |
| `activateBankAccount($id)` | Banxico activating a registered account |

Each returns the webhook body Pey would send (`$payment->webhookBody`), in the documented shape.

### Failures

```php
use Dev1\Pey\Exception\NetworkException;

$pey->failNext(NetworkException::create('POST', '/codi/qr', true, 'Refused', 'connection refused'));
$pey->failNextAfterProcessing(NetworkException::create('POST', '/codi/pn', true, 'Timeout', 'timed out'));
```

- `failNext()`: the next call fails without doing anything, like a connection Pey never received.
- `failNextAfterProcessing()`: the change happens and the call still fails, like a timeout after Pey processed the request.

For a POST, pass `true` as the third argument in both cases: the real client reports every network failure of a POST as possibly processed, because it cannot tell these two cases apart. Use them to test your handling of unknown outcomes with [`IdempotentRequests`](idempotency.md).

### Assertions on calls

```php
self::assertCount(1, $pey->callsTo('codi.createQr'));
$pey->recordedCalls();   // every call, in order, with its arguments
```

### One fake per Pey account

Each fake numbers its ids from 1, so two fakes generate the same ids. If your application uses several Pey accounts, for example one API key per tenant, and your tests give each account its own fake, pass `uniqueIds: true`:

```php
use Dev1\Pey\Testing\FakePeyClient;

$tenantA = new FakePeyClient(allowedClabes: $allowedClabes, uniqueIds: true);
$tenantB = new FakePeyClient(allowedClabes: $allowedClabes, uniqueIds: true);

$payment = $tenantA->simulateQrPayment($tenantA->codi()->createQr($request)->id);

$tenantB->transactions()->get($payment->transaction->id);   // NotFoundException
```

Without the option, `$tenantB` could hold its own transaction with the same id and return it, so a test that confirms a payment with the wrong tenant's client would pass.

With `uniqueIds: true`:

- **Ids are random.** A fake never repeats one of its own ids. The chance that another fake generates the same id is negligible: about one in 10¹⁵ for a QR id, the shortest. A fake with unique ids never generates an id of a default fake.
- **Ids keep the formats the SDK validates**: ULIDs such as `01JFAKEQ7M2XK9D4TR1BWH0C5V`, 10-character QR ids such as `7K2M9QX4TB`, and 20-digit folios. Every simulation works with them.
- **Ids cannot be predicted.** Read them from results instead of hard-coding them.

By default, nothing changes: ids are numbered from 1 and are the same in every fake.

## Sharing the fake between processes

`FakePeyClient` lives in memory. A flow can span several PHP processes, for example a web request that creates a charge and a queue worker that simulates the payment. In that case, save the fake's state with `snapshot()`, and continue from it in the next process with `FakePeyClient::fromSnapshot()`:

```php
use Dev1\Pey\Testing\FakePeyClient;

// The web request
$pey = new FakePeyClient(allowedClabes: $allowedClabes);
$push = $pey->codi()->createPushNotification($request);
$storage->save($pey->snapshot());

// The queue worker, in another process
$pey = FakePeyClient::fromSnapshot($storage->load(), allowedClabes: $allowedClabes, clock: $clock);
$payment = $pey->simulatePushNotificationPayment($push->transactionId);
$storage->save($pey->snapshot());
```

`snapshot()` returns a JSON string. Its contents:

| State | In the snapshot |
|---|---|
| QRs, push notifications, payment links, bank accounts and transactions | Yes |
| The id sequence and the `uniqueIds` option | Yes: a restored fake never generates an id that a restored record uses, and a fake with unique ids restores with unique ids |
| The CLABE allowlist and the clock | No: pass them to `fromSnapshot()`, as to the constructor (the clock defaults to the system clock). Every bank account in the snapshot must be on the allowlist. Restored dates keep their values; only new events use the clock |
| Queued failures | Refused: `snapshot()` throws a `LogicException` while a `failNext()` or `failNextAfterProcessing()` failure is waiting. Let it fire first, or queue it again after restoring |
| Recorded calls | No: `recordedCalls()` starts empty in each process |

Keep in mind:

- **A snapshot holds personal data**: names, CLABEs and phone numbers, concepts, metadata, references and URLs. It never holds a secret: the fake has no API key, and webhook secrets stay in `WebhookSigner` and `WebhookVerifier`.
- **Read snapshots only from your application's own trusted storage.** `fromSnapshot()` validates everything again, as if it were your input, and never instantiates a class named in the data. A damaged or foreign snapshot throws `InvalidSnapshotException`, which names the field but never its value. A well-formed edit, though, is accepted.
- **Hold a lock from `fromSnapshot()` until the new snapshot is saved.** Each process reads, changes and writes the whole state, so two processes working at once would lose one's changes.
- **Treat the snapshot as opaque.** Its format is versioned and owned by the SDK: do not parse or edit it. A snapshot restores in any later 0.1.x release. A fake with unique ids writes a newer format version, so every process that reads its snapshots needs SDK 0.1.4 or later.
- `serialize()` of a `FakePeyClient` is not supported. Use `snapshot()`.

## WebhookSigner

`Dev1\Pey\Testing\WebhookSigner` signs a body with a **test** secret, so you can post it to your webhook endpoint and verify it with the real `WebhookVerifier`:

```php
use Dev1\Pey\Testing\WebhookSigner;

$signed = WebhookSigner::sign($testSecret, $payment->webhookBody);

$response = $client->post('/webhooks/pey', body: $signed->body, headers: $signed->headers);
```

Give `id` and `timestamp` to make the request deterministic, or to test duplicates and replays.

## Notes

- The fake does not model fees: `amountBreakdown->base` equals the amount, and `fee` is zero.
- By default, generated ids are deterministic and valid: ULIDs such as `01JFAKE0000000000000000001`, and QR ids such as `FAKE000001`. With `uniqueIds: true`, they are random and still valid (see [One fake per Pey account](#one-fake-per-pey-account)).
- Never use your production webhook secret in tests.
