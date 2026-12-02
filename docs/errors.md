# Error handling

Every exception extends `MemberFlow\Plorea\Exceptions\PloreaException`, so one
`catch` covers the package.

| Exception | Thrown when |
| --- | --- |
| `ValidationException` | 400 — invalid request data, or an operation the current state does not allow |
| `PaymentMethodInUseException` | 400 on `paymentMethods()->delete()` — subscriptions still use the method; `activeSubscriptionIds()` lists them. Extends `ValidationException` |
| `PaymentLinkCancelledException` | 410 on `payByLink()->find()`, 400 on `payByLink()->session()` — the link was withdrawn; `cancelledAt()` says when. Extends `ValidationException` |
| `RefundAmountExceededException` | 400 on `refund()` — the amount is more than what is left; `remainingAmount()`, `alreadyRefunded()`, `requestedAmount()`, `originalAmount()`. Extends `ValidationException` |
| `AuthenticationException` | 401 / 403 — invalid or missing API key, a tenant mismatch, or a request that reached the wrong environment |
| `ChargeFailedException` | 402 — a subscription charge was declined by the acquirer |
| `NotFoundException` | 404 — unknown reference or id |
| `NextChargeInPaidPeriodException` | 409 with `paidUntil` on a subscription update — the new `nextChargeAt` is inside a paid period; `paidUntil()` returns the period end. Send `allowEarlyCharge()` to charge anyway. Stated by Plorea 2026-10-14. A 409 without `paidUntil` is not this exception; one that fits none of the typed 409s is a plain `RequestException` |
| `PaymentAlreadyCapturedException` | 409 on `cancel()` — the payment or charge is captured; refund it. `paymentStatus()` returns the status in the body |
| `MerchantOnboardedByAnotherPartnerException` | 409 on `merchants()->onboarding()->start()` — another Plorea partner already onboarded the company; nothing is created. `merchantOrgNr()`. Captured live 2026-11-09 |
| `ServerException` | 5xx — Plorea-side error |
| `ConnectionException` | The API could not be reached |
| `PaymentAlreadyPaidException` | `firstOrCreate()` found the reference already paid |
| `PloreaException` | Everything else, including the SDK's own guards |

`ValidationException`, `AuthenticationException`, `ChargeFailedException`,
`NotFoundException`, `NextChargeInPaidPeriodException`,
`PaymentAlreadyCapturedException`, `MerchantOnboardedByAnotherPartnerException` and `ServerException` all extend `RequestException`, which
exposes the response:

```php
try {
    Plorea::subscriptions()->charge($id);
} catch (ChargeFailedException $e) {
    $e->status;              // 402
    $e->response?->json();   // the raw error body
    $e->getMessage();
}
```

## A 401 or 403 that is not about the API key

Since 2026-10-13 the API key sets the environment (`plr_test_` or
`plr_live_`). An `X-Environment` header that does not match the key returns
`403`, which the SDK throws as `AuthenticationException`. An ID from the other
environment returns `404` (`NotFoundException`). A live key with
`PLOREA_ENVIRONMENT` unset sends `test` and gets `403` on every call. Check
the variable before you rotate the key (stated by Plorea 2026-10-13; the
cross-environment `404` observed in production the same day).

Before 2026-10-13, `X-Environment` alone told Plorea which set of Adyen
credentials to use. Omitting it on `POST payments/refund` routed the call to
**live** credentials and came back `401` with `errorType: "security"`.
Nothing in the body suggested the environment was what went wrong, so it read
as a bad key (observed 2026-09-10). Plorea states that a missing header now
uses the key's environment. The refund case has not been re-tested.

A missing header cannot happen through the SDK. `PloreaClient` sets the header on every
request from one place. It is a trap for raw `curl` reproductions, which is
exactly what you reach for when a 401 has you doubting your key. Check the
header before you rotate anything.

## Reading the message

Plorea's error bodies are not consistently shaped, so the message falls back
through `error`, then `message`, then the raw body.

> [!WARNING]
> Validation messages are **static templates**. A request missing two required
> fields answers with a list of all five. Log them; show them to a developer;
> never parse them, and never render them to a customer as a list of what to
> fix.

## 400 vs 402 — a real distinction

```php
try {
    Plorea::subscriptions()->charge($id);
} catch (ChargeFailedException $e) {
    // 402 — the card was declined. Start dunning; the subscription is fine.
} catch (ValidationException $e) {
    // 400 — the subscription is not chargeable at all: cancelled, or its
    // payment method is not active. Your app sent a request it should not have.
}
```

Both a not-chargeable subscription and a not-active payment method return
**400**. A 402 is a card decline and nothing else.

## Not found

`NotFoundException` is a normal control-flow answer, not an error, in the
places where "does this exist?" is the question:

```php
try {
    $status = Plorea::payments()->status($reference);
} catch (NotFoundException) {
    $status = null;  // never created, or a typo in the reference
}
```

An open, never-paid link returns 200. Only genuinely unknown references 404.

## Already paid

```php
use MemberFlow\Plorea\Exceptions\PaymentAlreadyPaidException;

try {
    $link = $pending->firstOrCreate();
} catch (PaymentAlreadyPaidException $e) {
    $e->status;  // the settled PaymentStatus — pspReference, amount, ...
}
```

This one is deliberately loud. Silently creating a fresh link for a settled
invoice makes it payable twice; there is no safe default, so the SDK refuses to
pick one.

## Refund and cancel refusals

Captured in test on 2026-11-09 (API 0.31).

- **A refund over the remaining amount** answers `400` with the amounts.
  The SDK throws `RefundAmountExceededException`. Before API 0.31 the same
  refusal was a `422`. Read `remainingAmount()` and refund at most that.
  Ask first with `status($reference)->canRequestRefund()`.
- **A cancel on a captured payment or charge** answers `409`. The SDK throws
  `PaymentAlreadyCapturedException`. Refund instead. The two messages
  differ ("use /payments/refund" and "use refund"), so match on the class.
- **A cancel on an unpaid link** withdraws the link. It is not an error.
  After that, the pay page answers `410` and a new session `400`; both throw
  `PaymentLinkCancelledException`.
- **Onboarding a company that another partner onboarded** answers `409`
  "Merchant is onboarded by another partner". The spec does not list it. The
  SDK throws `MerchantOnboardedByAnotherPartnerException` (409); `merchantOrgNr()` returns the org number. A payment link for that company could
  be created and its pay page opened (2026-11-09, live). A paid link and
  where the money goes are not observed.
- The spec also lists a `422` for a split refund and a `409` when a
  sub-merchant's balance account cannot be resolved. Nobody has seen either.
  They reach you as `RequestException` (422) and `RequestException` (409).

## Retries and idempotency

`PLOREA_RETRY_TIMES` retries connection errors and 5xx responses. Default is
**0**, on purpose:

| Operation | Safe to retry |
| --- | --- |
| `status()`, `find()`, `charges()`, `forExternalId()` | Yes — reads |
| `POST payments/link` | **No** — no idempotency; a retry can create a second live link |
| `refund()`, `cancel()` | Yes, with the *same* `modificationReference` |
| `subscriptions()->charge()` | **No** — the idempotency key is not proven (see below) |
| `create()` a subscription | **No** |

API 0.31 documents an `Idempotency-Key` header. **Do not rely on it.** In
test on 2026-11-09 a repeated key created a second row, moved
`nextChargeAt`, and a reused key with a different amount was booked as
authorised. The SDK does not send the header by itself.

`subscriptions()->charge()` takes an optional `idempotencyKey:` and sends it
as the header. Use one key per charge you intend to make. For the period's
own charge that can be `"{$subscriptionId}:{$periodStart}"`. A second,
separate charge in the same period (an extra seat) needs its own key, or the
intended behaviour returns the first charge's answer for it.

Plorea described the intended behaviour by e-mail on 2026-12-01: the same key
and amount return the first answer; another amount, or a charge in flight,
gives `409`. **Nobody has captured that.** Until a capture exists, treat the
key as if it did nothing:

- Keep `PLOREA_RETRY_TIMES` at 0 or 1 for the client that sends a charge. A
  value of 2 or more sends a keyed charge again after a timeout or a 5xx,
  before your code can look.
- After a timeout, read `charges()` before you send again, with or without a
  key.

A transport error redacts the key from the wrapped request, like the API key.
Laravel's own `RequestSending` event still carries both headers.

For payment links, use `firstOrCreate()` rather than retrying. For anything
else non-idempotent, fail and reconcile by reading state back.

A timeout is not a failure — it is an unknown. Re-read state before deciding.

## Never leak the key

The SDK strips transfer stats from failed responses so exception output cannot
carry the `Authorization` header, and `RequestSent` / `ResponseReceived` carry
no headers at all. A connection failure is redacted the same way: Guzzle's
exception keeps the outbound request, so `ConnectionException` rewrites the
header in the wrapped chain before it reaches you — and drops the chain
entirely if it cannot. That is why `$e->getPrevious()` is occasionally null on
a transport failure. Keep that property when you log:

```php
report($e);                      // fine
Log::error($e->getMessage());    // fine
Log::error(json_encode($request->headers->all()));  // never
```

See also: [Testing](testing.md) · [Request logging](request-logging.md)
