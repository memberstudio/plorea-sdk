# Payments

One-off payments in Plorea are **payment links**: you create a link, send your
customer to `pay.plorea.no`, and read the outcome back by reference.

## Create a payment link

`link()` takes the four required fields; everything else is chained.

```php
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Facades\Plorea;

$link = Plorea::payments()
    ->link(
        reference: 'FIN-2026-00123',          // your unique reference
        product: 'Faktura FIN-2026-00123',    // shown to the customer
        amount: Amount::nok(450000),          // 4 500,00 kr
        returnUrl: 'https://app.example/paid',
    )
    ->payerEmail('customer@example.com')
    ->invoiceUrl('https://app.example/invoices/123.pdf')
    ->orderId('ORD-99')
    ->merchant(orgNr: '999999999', name: 'Acme Gym AS', email: 'billing@example.com')
    ->create();

$link->url;        // https://pay.plorea.no/... — send the customer here
$link->id;         // pl_...
$link->reference;  // echoed back
$link->expiresAt;  // CarbonImmutable|null — store this
```

`reference` is yours and is the key you use for everything afterwards: status,
refunds, cancellations, webhook correlation. Use your own invoice or order
number.

**Store `expiresAt`.** It is the only reliable expiry signal — see
[Status](#status) below.

### Offer the customer's stored card

Set `shopperReference()` to the **same reference used for card setup**:

```php
$link = Plorea::payments()
    ->link('EXTRA-1', 'Extra usage', Amount::nok(85000), 'https://app.example/paid')
    ->shopperReference('customer-17')
    ->merchant(orgNr: '999999999')
    ->create();
```

**Provider-confirmed live on 2026-11-10:** the same shopper reference lets
the customer pay with their saved card without entering its details again.
OpenAPI 0.83.0 also permits a card saved for a subscription. The customer
confirms payment, and the bank may still require 3D Secure. This is not an
unattended charge. The SDK tests check request payloads, not a hosted payment.
The merchant must have active card methods.

The field is omitted unless set. It is separate from `doneId()` and
`payerEmail()`; neither identifies the stored card. Choose the shopper on your
server from the intended payer's record, not from untrusted checkout input.

`firstOrCreate()` sends it only when creating a link, including a suffixed
replacement. Reusing a link does **not** add or change its shopper. The
documented status and pay-page responses do not expose `shopperReference`, so
the SDK cannot verify an existing link's customer. Keep each reference and its
suffix chain bound to one invoice/order and one payer in your app. Do not
create another payable link just to add a shopper to an existing one.

This identifies the shopper, not a particular card. Keep normal checkout
authorization and payment reconciliation; a return-page visit is not proof
of payment. It does not replace subscription billing or settle an old debt
at the provider merely by creating the link.

### The merchant is required

```php
->merchant(orgNr: '999999999', name: 'Acme Gym AS', email: 'billing@example.com')
```

`merchantOrgNr` tells Plorea **who receives the payout**, so it is always the
invoice issuer's organisation number — your client's, never your own platform's.

The Plorea API accepts a link without it and only fails later, so the SDK
refuses to create one: `create()` throws `PloreaException` when the org number
is missing. That is a deliberate divergence from the API — a link that cannot
be paid out is worse than a loud failure at creation time.

`merchantName` and `merchantEmail` are optional but recommended; they are used
for KYC communication. Do **not** send a store or balance account — Plorea
resolves those from the org number, and `->store()` is deprecated for that
reason.

The create response does **not** echo the merchant back. The org number
reappears only on the pay page:

```php
Plorea::payByLink()->find($link->id)->merchantOrgNr;
```

### KYC can start with payment or explicit onboarding

The first payment for a new `merchantOrgNr` starts merchant onboarding
automatically. The merchant receives an onboarding email (at `merchantEmail`
when you supplied one). The link is payable throughout — the payout is simply
held until KYC is approved, typically 1–5 business days.

To read current KYC without starting it, use `Plorea::merchants()->status($orgNr)`.
Explicit onboarding is also available before the first payment; it sends a
real verification email and requires approval. See [Merchants and KYC](merchants.md).

## Reuse or create (`firstOrCreate`)

Plorea has **no idempotency on duplicate references**. Creating twice gives you
two live links for the same invoice, and both are payable.

```php
$link = Plorea::payments()
    ->link('FIN-2026-00123', 'Faktura FIN-2026-00123', Amount::nok(450000), 'https://app.example/paid')
    ->merchant(orgNr: '999999999')
    ->firstOrCreate();
```

`firstOrCreate()` looks the reference up first and then:

| Existing state | Result |
| --- | --- |
| Open, same amount / currency / tenant / environment, not expired | Returned as-is |
| Open but expired, dead (cancelled, refunded), or a different amount | Superseded — a new link on a suffixed reference (`FIN-2026-00123-1`, `-2`, …) |
| Already paid | Throws `PaymentAlreadyPaidException` (carries the `PaymentStatus`) |
| Unknown (404) | Creates the link |

Expiry is checked against the **pay page**, not the status endpoint: the status
endpoint exposes no expiry and its status string has never been observed to
flip to `expired`, so an open-but-expired link would otherwise be handed out
again.

The lookup walks the **whole** suffix chain before it answers. A superseded
base reference stays `created` forever — nothing flips it when the customer
pays the `-1` link instead — so a reusable link is only handed back once every
later suffix has been checked and none of them was paid. Two consequences for
you:

- One extra status request per call, since the walk always probes one suffix
  past the last one that exists.
- `PaymentAlreadyPaidException` can carry the status of a **suffixed**
  reference, not just the one you passed in. Read `$e->status->reference` if
  you need to know which one settled.

```php
use MemberFlow\Plorea\Exceptions\PaymentAlreadyPaidException;

try {
    $link = $pending->firstOrCreate();
} catch (PaymentAlreadyPaidException $e) {
    $e->status->pspReference;  // the settled payment
    // Never create a fresh link for a settled invoice — it would be payable twice.
}
```

Two caveats:

- **Not atomic.** Two requests racing on the same new reference can both
  create a link. Serialise per reference (`Cache::lock("plorea:{$reference}")`)
  if double submits are possible.
- **The suffix scheme assumes `{reference}-1` is not itself a real invoice** in
  your numbering. `maxAttempts` (default 10) bounds the search.

## Status

```php
$status = Plorea::payments()->status('FIN-2026-00123');

$status->isPaid();             // authorised by Adyen (capture is not observable)
$status->isOpen();             // created, pending, active — still payable
$status->isRefundRequested();  // refund accepted, provider settling
$status->isCancelRequested();  // cancel accepted, provider settling
$status->is('refunded');       // any raw string
$status->status;               // the raw string
$status->amount;               // Amount|null
$status->pspReference;
```

Use the helpers, not string comparison. Observed statuses:

| Group | Statuses |
| --- | --- |
| Open | `created`, `pending`, `active` |
| Paid | `authorised` — the only success state ever observed, in test and live. `paid` is handled defensively and has never been seen |
| Modification pending | `refund_requested`, `cancel_requested` |
| Terminal | `failed` (refused by the acquirer), `refunded`, `refund_failed`, `cancelled` (all three observed in test 2026-11-09) |

`captured`, `paid` and any chargeback status are unobserved.

### Can I refund now?

Since API 0.31 the status carries `refundable`:

```php
$status = Plorea::payments()->status('FIN-2026-00123');

$status->canRequestRefund();          // false when nothing is left, or the payment is not refundable
$status->refundable?->remainingAmount; // an Amount, or null
$status->refundable?->reason;          // why not, in Plorea's words
```

A partial refund reads `refund_requested` with `refundStatus:
"partially_refunded"`. `status()` takes an optional `tenantId`; another
tenant's reference is a `NotFoundException`.

A refusal is the one that surprises people: **a declined payment reports
`failed`, not `refused`** — captured 2026-09-09 from a real payment link taken
through a completed 3DS2 challenge and then declined by the acquirer. The
decline itself is carried by the inbound-webhook fields
(`webhookEventCode: "AUTHORISATION"`, `webhookSuccess: false`), and there is no
`failureReason`-style field anywhere on this shape, so `status` is the only
signal. `isPaid()` and `isOpen()` both correctly return false for it.

`expired` is handled defensively but **has never been observed live**. Links
past their expiry keep reporting an open status, so judge expiry from the
`expiresAt` you stored at creation (or from the pay page's computed `expired`
flag), never from the status string.

An unknown reference throws `NotFoundException` (404). An open, never-paid link
returns 200.

> [!NOTE]
> `webhookEventCode`, `webhookSuccess` and `lastWebhookAt` describe the inbound
> Adyen webhook **Plorea** received for the payment. They say nothing about the
> webhook Plorea sends to your application.

Before booking money, compare `$status->amount` against what you expected
locally and flag mismatches for manual handling rather than auto-booking.

### Capture is automatic

There is nothing to capture. Plorea states that it settles through AmendoPOS a
few minutes after authorization, and **no manual capture endpoint exists** — it
is on Plorea's roadmap, not in the API today (stated 2026-09-15). Treat
`authorised` as done: it is what `isPaid()` already returns true for. Do not
build a pending-capture state to wait in.

Capture itself is **not observable** through the API. No CAPTURE event has
been seen. Payments still read `authorised` with `webhookEventCode:
AUTHORISATION` 1–5 minutes after payment (test, 2026-10-09) and more than two
days after it (live, 2026-10). `isPaid()` therefore means "authorised by
Adyen", not "captured".

## Refund and cancel

```php
Plorea::payments()->refund(
    reference: 'FIN-2026-00123',
    modificationReference: 'FIN-2026-00123-refund-1',  // your unique reference for this attempt
    amount: Amount::nok(450000),                        // omit for a full refund
    reason: 'Customer requested refund',
);

Plorea::payments()->cancel('FIN-2026-00123', 'FIN-2026-00123-cancel-1');
```

Cancel a payment that has not settled; refund one that has.

Since API 0.31 (verified 2026-11-09, test):

- `cancel()` on an **unpaid link withdraws it**. The `PaymentCancellation`
  reads `cancelled` and `isLinkWithdrawn()` is true. The pay page then answers
  `410` and the session `400`: `PaymentLinkCancelledException`.
- `cancel()` on a **captured** payment or subscription charge throws
  `PaymentAlreadyCapturedException` (`409`). Refund instead.
- `refund()` for more than is left throws `RefundAmountExceededException`
  (`400`) with the amounts. See [Errors](errors.md#refund-and-cancel-refusals).

A refund on a payment that still reads `authorised` stays a refund — it is not
turned into a cancel. Verified 2026-10-09 (test) for both a partial refund
(751 kr of 1 650 kr: `refundedTotal` and `lastRefundAmount` 75100,
`lastCancelReference` null) and a full one.

Both return **immediately** with `refund_requested` / `cancel_requested` and
the provider settles asynchronously. Poll `status()` or wait for a
`payment.refunded` webhook for the final state. The requested status persists
in the meantime, so do not treat it as a failure.

### Keep the refund response — the PSP reference is only there

`refund()` returns a `Refund` whose `$refundPspReference` identifies the refund
at the provider. **On a payment link, that value never appears on
`payments()->status()`.** (A subscription charge's status lists it per refund in
`$status->refunds`; see [below](#refunds-on-subscription-charges).) The
status shape carries `lastRefundRequestPspReference`, which is a different
identifier for a different thing: the *request*, not the resulting refund.

So if you throw the `Refund` away and expect to recover the PSP reference from
a later status poll, you cannot — and it is the identifier Plorea and Adyen
support will ask you for. Persist it at the moment of the refund.

There is also **no per-refund status field** on a payment link. Until settlement, the
only signal is the payment's own top-level `status` being `refund_requested`,
plus the `lastRefund*` group. The top-level status flips there immediately
(from `paid` / `authorised`) while `webhookEventCode` stays `AUTHORISATION` —
that field describes the original authorisation and does not track the refund.
One run on 2026-10-09 (test) reported the top-level status still `authorised`
1–5 minutes after an accepted refund, with the `lastRefund*` group and
`refundedTotal` already set. That is not yet reconciled, so detect a refund
from `lastRefund*` (and `$status->raw['refundedTotal']`) as well as from the
status string.

### One reference can take two payments, and the status psp can be the wrong one

Verified 2026-10-17 (test). Two silent traps; `payments()->status()` shows
neither.

- **A paid pay-by-link accepts a second payment.** Reopening the link URL
  shows the form again. The second payment sends its own `payment.authorised`
  with the same `reference` and a different `pspReference`. `status()` keeps
  the first `$pspReference`. An API refund targets that first psp, and a second
  full refund fails with a `ValidationException` ("Refund amount exceeds
  original payment amount"), because `refundedTotal` caps refunds per
  reference. The second payment cannot be refunded through the API.
- **Declined, then paid.** The declined try is assigned a psp, and
  `$pspReference` stays on it after a good second try. An API refund is
  accepted, targets the declined psp, and counts the payment as refunded. The
  payment that took money can no longer be refunded through the API.

So: store `data.pspReference` from every `payment.authorised` webhook, per
payment. Do not use `$status->pspReference` to identify the payment that took
money. Treat a second successful psp on a paid reference as a double payment
and refund it by hand in the Plorea portal. Before an API refund, check whether
the reference had a declined attempt before the paid one; if it did, refund by
hand. Plorea was asked on 2026-10-17 to block a second payment, to put the
successful psp on the status, and to let a refund name a psp. Not delivered.
Details: [api-behaviour.md](api-behaviour.md).

> [!IMPORTANT]
> **Settlement took over 11 hours** in one observed test-environment refund
> (2026-09-09). Size any polling loop in hours, not minutes: a job that gives
> up after an hour will report a perfectly healthy refund as failed. Never
> reverse a refund in your own books, or tell a customer it failed, because a
> timeout elapsed — `refund_requested` means Adyen accepted it.

> [!WARNING]
> **Accepted is not settled.** What a refund looks like after settlement — and
> what a refund that Adyen later fails looks like — is unobserved. No REFUND
> success or failure event has been seen. If you book a refund as final at
> `refund_requested`, your books say "refunded" even when the money is still
> captured. Book it as requested, and keep it reversible.

`modificationReference` is your idempotency key for the modification itself.

### Refunds on subscription charges

Verified 2026-10-19 (test, one scheduled charge). A subscription charge refunds
like any payment, on its `{subscriptionId}-{chargeId}` reference:

```php
$reference = "{$charge->subscriptionId}-{$charge->id}";

$refund = Plorea::payments()->refund($reference, 'FIN-2026-00123-refund-1', Amount::nok(10000));
$refund->chargeId;        // the charge the refund belongs to
$refund->refundedTotal;   // Amount, the total refunded on this charge so far

$status = Plorea::payments()->status($reference);
$status->isSubscriptionCharge();   // true
$status->refundedTotal;            // Amount
$status->refundStatus;             // 'partially_refunded', …
foreach ($status->refunds as $item) {   // list<PaymentRefund>
    $item->reference;      // your modificationReference
    $item->isRefunded();   // settled at Adyen; $item->settledAt
}
```

- The refund settled 34 seconds after the request. Its entry in `refunds`
  turned `refunded`, with `settledAt` set.
- The `lastRefund*` fields were absent on that status. An older capture of a
  manual charge had `lastRefund*` and no `refunds` list. Read `refunds` and
  `refundedTotal` when present, and fall back to `lastRefund*`.
- No `payment.refunded` webhook arrived. Poll `status()`.
- **Never cancel a charged subscription charge.** `cancel()` was not refused
  with `409`, as Plorea stated it would be. Adyen refused the cancel, and the
  status and the `charges()` item still turned `cancelled` while the money
  stayed charged. `$status->isCancellationRefused()` detects this state.
- In production on 2026-10-11, a refund on one scheduled charge answered
  "Payment not found". Production has not been retested. If a refund is
  refused, refund in the Plorea portal and record that refund in your own
  system against the charge.

## The pay page

```php
$page = Plorea::payByLink()->find($link->id);

$page->expired;         // computed by Plorea — the authoritative expiry answer
$page->amount;
$page->merchantOrgNr;   // only place the merchant is echoed back
$page->merchantName;
$page->raw['partnerSplits'] ?? null;  // populated once a merchant is attached
```

### Embedded checkout

`pay.plorea.no` is itself just an Adyen Drop-in mounted on a session, so you
can render the same checkout on your own domain or in a native app:

```php
use MemberFlow\Plorea\Enums\Channel;

$session = Plorea::payByLink()->session($link->id, returnUrl: 'https://app.example/paid');
$session = Plorea::payByLink()->session($link->id, returnUrl: $appReturnUrl, channel: Channel::IOS);

return response()->json($session); // sessionId, sessionData, clientKey, environment
```

This needs a client key (`PLOREA_ADYEN_CLIENT_KEY`) and whitelisted origins or app
identifiers from Plorea. A WebView on the hosted pay page needs neither. See
[Embedded and native checkout](checkout.md).

## A complete flow

```php
// 1. Create (or reuse) the link and store its id, reference and expiry.
$link = Plorea::payments()
    ->link($invoice->reference, $invoice->title, Amount::nok($invoice->ore), route('paid'))
    ->payerEmail($invoice->customer->email)
    ->merchant(orgNr: $invoice->issuer->org_nr, name: $invoice->issuer->name)
    ->firstOrCreate();

$invoice->update([
    'plorea_link_id' => $link->id,
    'plorea_expires_at' => $link->expiresAt,
]);

// 2. Send the customer to $link->url.

// 3. React to the webhook — as a ping, not as truth.
Event::listen(PaymentStatusUpdated::class, function ($event) {
    $status = Plorea::payments()->status($event->reference);

    if ($status->isPaid()) {
        Invoice::where('reference', $event->reference)->first()?->markPaid($status);  // idempotently
    }
});

// 4. Poll open links on a schedule as a backstop — webhook delivery is best-effort.
```

The webhook, a status poll and the customer's return page can all race on the
same reference. Make the booking idempotent; do not rely on ordering.

See also: [Webhooks](webhooks.md) · [Error handling](errors.md) · [Verified API behaviour](api-behaviour.md)
