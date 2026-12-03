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
| The id sequence | Yes: new ids continue after the restored ones |
| The CLABE allowlist and the clock | No: pass them to `fromSnapshot()`, as to the constructor (the clock defaults to the system clock). Every bank account in the snapshot must be on the allowlist. Restored dates keep their values; only new events use the clock |
| Queued failures | Refused: `snapshot()` throws a `LogicException` while a `failNext()` or `failNextAfterProcessing()` failure is waiting. Let it fire first, or queue it again after restoring |
| Recorded calls | No: `recordedCalls()` starts empty in each process |

Keep in mind:

- **A snapshot holds personal data**: names, CLABEs and phone numbers, concepts, metadata, references and URLs. It never holds a secret: the fake has no API key, and webhook secrets stay in `WebhookSigner` and `WebhookVerifier`.
- **Read snapshots only from your application's own trusted storage.** `fromSnapshot()` validates everything again, as if it were your input, and never instantiates a class named in the data. A damaged or foreign snapshot throws `InvalidSnapshotException`, which names the field but never its value. A well-formed edit, though, is accepted.
- **Hold a lock from `fromSnapshot()` until the new snapshot is saved.** Each process reads, changes and writes the whole state, so two processes working at once would lose one's changes.
- **Treat the snapshot as opaque.** Its format is versioned and owned by the SDK: do not parse or edit it. A snapshot restores in any later 0.1.x release.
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
- Generated ids are deterministic and valid: ULIDs such as `01JFAKE0000000000000000001`, and QR ids such as `FAKE000001`.
- Never use your production webhook secret in tests.
