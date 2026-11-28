---
name: plorea-payments
description: "Use this skill when working with the Plorea Payments SDK (memberflow/plorea) in a Laravel app. Trigger when creating or handling payment links, checking payment status, refunding or cancelling payments, storing cards / payment methods, creating or managing subscriptions, handling Plorea webhooks, or testing Plorea integrations with Plorea::fake(). Covers the Plorea facade, Amount minor units, firstOrCreate and PaymentAlreadyPaidException, merchant KYC onboarding, webhook signature verification, and the fake client's assertions and stubs."
license: MIT
metadata:
  author: memberflow
---
# Plorea Payments

All access goes through the `MemberFlow\Plorea\Facades\Plorea` facade. Amounts are **minor units** (`Amount::nok(450000)` = 4 500,00 kr).

## Payment links

```php
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Facades\Plorea;

$link = Plorea::payments()
    ->link(
        reference: 'FIN-2026-00123',          // your unique reference
        product: 'Faktura FIN-2026-00123',
        amount: Amount::nok(450000),
        returnUrl: 'https://app.example/paid',
    )
    ->payerEmail('customer@example.com')
    ->invoiceUrl('https://app.example/invoices/123.pdf')
    // Required: the invoice issuer (the client) — never the platform's own org nr:
    ->merchant(orgNr: '999999999', name: 'Acme Gym AS', email: 'billing@example.com')
    ->create();

$link->url;       // send the customer here
$link->id;        // pl_...
$link->expiresAt; // store this — expiry is judged from it, not from status
```

`merchantOrgNr` is required — `create()` throws `PloreaException` without it, because Plorea accepts the link but cannot route the payout. Name and email are optional but recommended (KYC communication). Never send a store or balance account; Plorea resolves those from the org number. The first payment for a new org number starts KYC automatically — the merchant receives an onboarding email, and the payout is released once KYC is approved (1–5 business days).

A company that another Plorea partner already onboarded: `Plorea::merchants()->onboarding($orgNr, $email)->start()` throws `MemberFlow\Plorea\Exceptions\MerchantOnboardedByAnotherPartnerException` (409, `merchantOrgNr()`) ("Merchant is onboarded by another partner"), and `status()` gives 404. A payment link with that org number is still created and opens. Which balance account receives the money is unobserved, so do not treat the 409 as "ready" or as "unusable"; ask Plorea.

The create response does not echo the merchant back; the org number only
reappears on the pay page (`Plorea::payByLink()->find($id)->merchantOrgNr`).

For a customer-present payment with a stored card, add `->shopperReference($referenceUsedForCardSetup)`. Choose the reference from the authorized payer's server-side record. Plorea confirmed live saved-card reuse without re-entry on 2026-11-10; the customer confirms payment and may still need 3D Secure. The merchant must have active card methods. This identifies a shopper, not a particular card, and does not authorize unattended billing. SDK tests check payloads, not hosted payment. Omit the method to keep the old payload. `firstOrCreate()` applies it only to new links: reuse neither changes nor verifies the shopper, because the documented reads do not expose it. Keep the reference and suffix chain bound to one payer; do not mint another payable link just to add a shopper.

Prefer `->firstOrCreate()` over `->create()`: Plorea has no idempotency on duplicate references. It returns an existing open link as-is, supersedes dead or amount-changed links with a suffixed reference (`-1`, `-2`, ...), and throws `MemberFlow\Plorea\Exceptions\PaymentAlreadyPaidException` when the reference is already paid — catch it, never create a fresh link for a settled invoice. The check-then-create is not atomic; wrap in `Cache::lock()` per reference if double submits are possible. The lookup walks the whole suffix chain before reusing anything — a superseded base reference stays `created` forever, so an open link is only returned once no later suffix is found paid. Budget one extra status request per call, and read `$e->status->reference` on the exception: it may name a suffixed reference rather than the one you passed in.

Capture is automatic (AmendoPOS, minutes after authorization) and there is **no capture API** — `authorised` is the terminal success state, so never build a pending-capture wait or expose a `capture()` method. `platform` is added to every request when `plorea.platform` (`PLOREA_PLATFORM`) is set — in the body on writes, in the query string on reads, so reads carry `?platform=...`. It is Plorea's internal reporting only and nothing is sent when unset.

## Merchant listing, KYC and onboarding

`Plorea::merchants()->list(tenantId: ..., limit: 25, cursor: ...)` returns `MerchantPage`; follow `nextCursor` until null. `status($orgNr, tenantId: ...)` returns `Merchant`. Both GET endpoints are read-only and live-only in OpenAPI 0.39.0. Tenant defaults to configuration; a tenant key can omit it when unconfigured. A shared key requires it for listing and onboarding.

Read `$merchant->kyc->status` / `isApproved()` from `steps.kyc`, not the stale stored `kycStatus`. `deferred` means the list skipped that lookup; read it again. Branch on problem `code` or `type`, not operator-facing `message`; `pendingStatus` / `1_77` is ordinary processing. A status `404` does not distinguish unknown from another partner's merchant or a test key.

`onboarding($orgNr, $email)` only builds a request. After explicit approval for that merchant, `->start()` sends a real onboarding POST and requires live configuration. It can start verification, email the merchant and order card methods. Repeats can order missing methods but cannot change email, phone or country. `200`/`201` may be partial success; inspect `steps` and poll with GET. Another partner's merchant returns `409`. Use `Plorea::fake()` before resolving resources in tests; the live configuration guard still applies to `start()`.

## Status

```php
$status = Plorea::payments()->status('FIN-2026-00123');

$status->isPaid();             // authorised or paid — money moved
$status->isOpen();             // created, pending, active — still payable
$status->isRefundRequested();  // accepted, provider settling asynchronously
$status->isCancelRequested();
```

Use the helpers, not string comparison. A **refused payment reports `failed`, not `refused`** (captured 2026-09-09) — `$status->is('failed')`; the decline itself shows as `webhookEventCode: AUTHORISATION` with `webhookSuccess: false`, and the reason is in `$status->refusalReason` (typed since API 0.31). `expired` never appears live — links past expiry keep reporting open; judge expiry from the stored `expiresAt`. The `webhookEventCode` / `webhookSuccess` / `lastWebhookAt` fields describe Plorea's inbound Adyen webhook, not webhooks sent to your app. Verify `$status->amount` against your local expectation before booking; on mismatch, flag for manual handling.

## Refund / cancel

```php
Plorea::payments()->refund('FIN-2026-00123', modificationReference: 'FIN-2026-00123-refund-1', amount: Amount::nok(450000), reason: '...');
Plorea::payments()->cancel('FIN-2026-00123', 'FIN-2026-00123-cancel-1');
```

Since API 0.31: `cancel()` on an **unpaid link withdraws it** (`isLinkWithdrawn()`; the link then throws `PaymentLinkCancelledException`), `cancel()` on a captured payment or charge throws `PaymentAlreadyCapturedException` (refund instead), and a refund over what is left throws `RefundAmountExceededException`. Ask first: `$status->canRequestRefund()` and `$status->refundable?->remainingAmount`. Do not send an `Idempotency-Key`: it did not work in test (2026-11-09).

Otherwise both return immediately with `refund_requested` / `cancel_requested`; the provider settles asynchronously — poll `status()` or wait for a webhook. **Settlement takes hours** (>11h observed 2026-09-09), so size polling loops in hours: an hour-long timeout reports a healthy refund as failed, and reversing your books or telling the customer on that basis does real damage. `refund_requested` means accepted. On a payment link there is no per-refund status field (a subscription charge has one in `$status->refunds`, see below) — pre-settlement the only signal is top-level `status` plus the `lastRefund*` group, and `webhookEventCode` stays `AUTHORISATION` because it describes the original authorisation.

**Persist the `Refund` DTO.** On a payment link, `refundPspReference` exists only on the refund response and never on `payments/status`, whose `lastRefundRequestPspReference` identifies the *request* rather than the refund. No later poll can recover it, and it is the identifier provider support asks for.

**Two payments on one reference (verified 2026-10-17, test).** A paid pay-by-link accepts a second payment and sends a second `payment.authorised` with the same `reference` and a different `data.pspReference`; `status()->pspReference` keeps the first. After a declined try then a paid one, `status()->pspReference` stays on the declined try, and an API refund targets it: accepted, counted as refunded, money not returned, and the paying psp can no longer be refunded through the API. So: store `data.pspReference` from every `payment.authorised` webhook per payment; treat a second successful psp on a paid reference as a double payment and refund it by hand in the Plorea portal; before an API refund, check whether the reference ever had a declined attempt, and refund by hand if so. The decline webhook carries no `refusalReason`; only `status()` does.

## Embedded checkout

`Plorea::payByLink()->session($linkId, returnUrl: ..., channel: Channel::Web)` opens the Adyen session `pay.plorea.no` mounts, so you can render Drop-in on your own domain or in a native app. It needs `PLOREA_ADYEN_CLIENT_KEY` and your origins (or app identifiers) whitelisted by Plorea. Return `response()->json($session)`, never `raw`. For the full flow, use the `plorea-checkout` skill; for production readiness, `plorea-go-live`.

## Payment methods (stored cards)

```php
use MemberFlow\Plorea\Enums\RecurringType;

// Hosted page:
$method = Plorea::paymentMethods()->setup('customer-123', RecurringType::Subscription, 'https://app.example/return')->create();
return redirect($method->adyenPaymentLinkUrl);

// Or Adyen Drop-in session:
$session = Plorea::paymentMethods()->setup('customer-123', RecurringType::Subscription, 'https://app.example/return')->session();

// Poll until stored:
$method = Plorea::paymentMethods()->find($method->id);
$method->isPendingSetup();  // customer has not finished the flow
$method->isActive();        // card stored — cardLast4, cardBrand, expiryDate populated
$method->physicalCardLast4; // since 2026-10-14: the digits on the customer's card; show these
$method->hasFailed();       // verification refused, no card stored
```

Both flows authorise and reverse a 1 NOK verification charge to store the
card; the customer is never billed for it. `failed` is terminal — start a new
setup, never retry the charge. Creating or updating a subscription with a
non-active method fails with a 400 `ValidationException` ("Payment method is
not active"). `failureReason` is null even on a real refusal, so branch on
`status` alone. Validation messages are static templates — one missing field
still lists all five — so never parse them.

## Subscriptions

The calls are below. For the lifecycle around them — access on first charge, dunning, duplicate-start protection — use the `plorea-subscriptions` skill.

```php
use MemberFlow\Plorea\Data\{Amount, BillingInterval};

$subscription = Plorea::subscriptions()
    ->create('pm_...', Amount::nok(19900), BillingInterval::monthly())
    ->externalId('ws_acme_456')
    ->trialUntil(now()->addDays(14))
    ->retryPolicy(3, retryIntervalDays: 2)
    ->save();

Plorea::subscriptions()->update($subscription->id)->amount(Amount::nok(39900))->save();
Plorea::subscriptions()->cancel($subscription->id, 'customer_requested');
Plorea::subscriptions()->reactivate($subscription->id);
Plorea::subscriptions()->forExternalId('ws_acme_456', status: 'active');
Plorea::subscriptions()->charge($subscription->id, reason: 'extra_seat');
```

Plorea owns the billing schedule — your app never triggers the recurring
charge. Billing should start at once: `create()` already returns the first
`nextChargeAt`. A no-trial signup was charged at once in production
(2026-10-10), but not in test on 2026-10-06 (open question), so confirm the
first charge in `charges()`.
`reactivate()` sets the subscription active again and recomputes
`nextChargeAt` — it does not resume the old cadence. It used to charge
unconditionally, billing the same period twice on cancel-then-reactivate;
fixed by Plorea and verified on the test environment 2026-09-09 (single
cancel → reactivate, charge count unchanged over a 10-minute poll,
`nextChargeAt` set one interval after the settled charge). Reactivating an
already-active subscription is refused with a 400 `ValidationException`
("Only canceled subscriptions can be reactivated"), so that shape cannot
charge either. Production is still unobserved, so guarding on `accessEndsAt`
stays cheap insurance.

With `trialUntil()` the subscription is created `trialing` with `nextChargeAt`
equal to `trialEndsAt` — nothing is charged until the trial ends, and a
trialing subscription is not `isActive()`. Cancelling during a trial leaves
`accessEndsAt` **null** (it is derived from the last charge, and there is
none) — treat null as "access ends now", not "never ends".

Statuses are `active`, `trialing`, `paused`, `past_due` and `canceled` (US
spelling) — use `isActive()`, `isPaused()`, `isCanceled()`, `isPastDue()`, or
`is('...')`, never string comparison. Cancelling clears `nextChargeAt` and sets `accessEndsAt` one
interval after the last charge; gate access on that date, not on
`canceledAt`.

Charges: the POST returns `status: charge_created` with Adyen's answer in
`resultCode`, while `charges()` history items report the settled `status`
(`authorised`) and a `reason` of `manual_charge` or `scheduled_charge`. A
declined card throws `ChargeFailedException` (402); a subscription that is not
chargeable at all throws `ValidationException` (400) — different failures,
handle them differently.

Each charge produces a payment referenced `{subscriptionId}-{chargeId}`, also
on `$subscription->lastPaymentReference`, resolvable via
`Plorea::payments()->status(...)` — but **only for manual charges**. A
scheduler-created reference does not resolve: 403 "Tenant mismatch" on
2026-09-04, 404 "Payment not found" when retested 2026-09-09 against a fresh
authorised charge. Always read scheduled outcomes from `charges()`; dunning
must poll that, never `payments()->status()`. Since 2026-10-19 (test, one
charge) a scheduler reference resolves too; production is unobserved.

**Subscription charges (verified 2026-10-19, test, one scheduled charge).**
`refund()` on `{subscriptionId}-{chargeId}` works: accepted, settled in 34 s.
On that status, read `$status->refunds` (a list of `PaymentRefund`) and
`$status->refundedTotal`; the `lastRefund*` fields were absent (an older manual-charge capture had only `lastRefund*`, so fall back to them). No
`payment.refunded` webhook arrived, so poll `status()`. **Never `cancel()` a
charged subscription charge**: it was not refused with `409`, Adyen refused the
cancel, and the charge still turned `cancelled` while the money stayed
charged. `$status->isCancellationRefused()` detects that. In production on
2026-10-11 a refund on one scheduled charge answered "Payment not found"; if
that happens, refund in the Plorea portal and record it locally.

### Dunning

A failed scheduler charge emits `subscription.charge_failed` →
`SubscriptionChargeFailed`, but a lost delivery is never retried, so poll as
well:

```php
foreach (Plorea::subscriptions()->needingAttention($workspace->externalId) as $subscription) {
    $latest = Plorea::subscriptions()->charges($subscription->id)->sortByDesc('createdAt')->first();

    if ($latest?->isAuthorised() !== true) {
        // prompt for a new card — do not branch on failureReason, it is
        // the provider's free-text message, not a stable code
    }
}
```

`needingAttention()` returns a subscription reporting `past_due` or
`payment_failed` (seen in production after three failed attempts; the way out is
untested) **or** one whose `nextChargeAt` is
more than `$graceMinutes` (default 60) in the past. A failed scheduled charge
turns the subscription `past_due` with `retryCount` and `failureReason` set and
`nextChargeAt` moved to the retry, so it is not overdue — the status check
catches it. The overdue check catches a cycle that stalled without any failure
status. Canceled subscriptions are never overdue.

Neither `forExternalId()` nor `charges()` has been observed to paginate, and
neither sends paging parameters. Verify large result sets against your own
records.

## Webhooks

The package registers `POST /plorea/webhook` and verifies the `X-Plorea-Signature` header (base64 HMAC-SHA256 of the raw body, secret used as the key verbatim) against `PLOREA_WEBHOOK_SECRET`. It fails closed without a secret; `PLOREA_WEBHOOK_VERIFY=false` is staging-only. Exclude `plorea/webhook` from CSRF verification.

Plorea's catalogue (confirmed 2026-09-09) has four types, with more planned: `payment.authorised`, `payment.failed`, `payment.refunded` → `PaymentStatusUpdated`; `subscription.charge_succeeded` → `SubscriptionChargeSucceeded`. Everything else arrives as `WebhookReceived` only.

Every event carries `$event->eventId` and `$event->type`, read from the request **body**. Deduplicate on `$event->eventId` — the signature covers the raw body only, so the `x-plorea-event-id` header can be rewritten on an otherwise valid delivery and keying on it would let a replay through twice.

Treat webhooks as pings — re-fetch the authoritative state:

```php
use MemberFlow\Plorea\Events\PaymentStatusUpdated;

Event::listen(PaymentStatusUpdated::class, function (PaymentStatusUpdated $event) {
    $status = Plorea::payments()->status($event->reference);

    if ($status->isPaid()) {
        // mark paid — idempotently: webhook, status poll and return page can race
    }
});
```

One reference can produce several `payment.authorised` deliveries (a second payment on a paid link). Each has its own `data.pspReference`; store it per delivery and deduplicate on `eventId`, not on `reference`.

Delivery is best-effort — also run a scheduled job polling `status()` for open links.

### Subscription webhooks

Verified from real deliveries (2026-09-04). A **scheduler** charge emits
`subscription.charge_succeeded` → `SubscriptionChargeSucceeded`. A **manual**
`charge()` emits `payment.authorised` → `PaymentStatusUpdated`. Plorea
confirmed on 2026-09-09 that nothing is emitted for card setup (success or
failure), cancel or reactivate — those are poll-only. A **failed** scheduler
charge emits `subscription.charge_failed` → `SubscriptionChargeFailed`
(captured 2026-10-01/06; adds `failureReason`, `retryCount`). Keep polling
`subscriptions()->needingAttention()` too: deliveries are never retried.

```php
use MemberFlow\Plorea\Events\SubscriptionChargeSucceeded;

Event::listen(SubscriptionChargeSucceeded::class, function (SubscriptionChargeSucceeded $event) {
    $subscription = Plorea::subscriptions()->find($event->subscriptionId);

    // extend access idempotently — ->status, ->nextChargeAt, ->accessEndsAt
    // since 2026-10-14 a manual charge lands here too: skip renewal receipts when
    // $event->isManualCharge()
    // $event->externalId links back to your own entity
});
```

`SubscriptionChargeSucceeded` does not also raise `PaymentStatusUpdated`:
firing both would double-book the same charge, and the `{subId}-{chgId}`
reference does not resolve for scheduler charges anyway. Read it from
`charges()`.

Every other `subscription.*` type arrives only as `WebhookReceived` — branch on
`type` and re-fetch. Never rely on webhooks alone for billing state; schedule a
job that refreshes active subscriptions via `find()` / `forExternalId()`.

## Testing

```php
Plorea::fake();

// ... exercise code ...

Plorea::assertSent('payments/link');
Plorea::assertSent(fn ($request) => $request->input('amount') === 50000);
Plorea::assertSentCount(1);

// Stub endpoints with arrays, callables, or exceptions:
Plorea::fake([
    'payments/status/*' => ['reference' => 'ref-1', 'status' => 'failed'],
    'subscriptions/*/charge' => new ChargeFailedException('Charge failed: Refused', 402),
]);
```

The fake mirrors the real API: a reference it has created a link for reports an open status (so `firstOrCreate()` works); unknown references throw `NotFoundException`; a creation whose stub threw is visible to `assertSent()` but does not make the reference findable. Defaults echo the request — a future `trialEndsAt` reports `trialing`, a filtered list applies your `tenantId` / `status`, a manual charge echoes your amount and VAT. Never put real API keys in tests or fixtures.

## Errors

All exceptions extend `MemberFlow\Plorea\Exceptions\PloreaException`: `ValidationException` (400), `AuthenticationException` (401/403), `ChargeFailedException` (402), `NotFoundException` (404), `ServerException` (5xx), `ConnectionException`, `PaymentAlreadyPaidException`. HTTP errors expose `$e->status` and `$e->response?->json()`. Never log the API key or `Authorization` headers.

**A 401 or 403 is not always about the key.** Since 2026-10-13 the API key sets the environment (`plr_test_` / `plr_live_`). An `X-Environment` that does not match the key returns `403` (`AuthenticationException`), and an ID from the other environment returns `404`. A live key with `PLOREA_ENVIRONMENT` unset sends `test` and fails on every call. Before 2026-10-13, omitting the header on `POST payments/refund` routed to **live** credentials and returned `401` with `errorType: "security"` (observed 2026-09-10). The SDK sets the header on every request, so this only bites raw `curl` reproductions — which is exactly what you reach for when a 401 has you doubting your key. Check the header before rotating anything.
