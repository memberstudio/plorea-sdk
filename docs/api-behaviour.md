# Verified API behaviour

Field notes from running the SDK against Plorea's live test environment. Every
claim here is dated and says how it was established. This page exists because
the Plorea API has behaviours that are surprising, undocumented, or contradict
what you would reasonably assume — and because knowing what has **not** been
verified is as important as knowing what has.

Anonymised captures of the real responses live in `tests/Fixtures/` and are run
through the SDK's DTOs by `tests/Feature/GoldenFixturesTest.php`. If Plorea
changes a shape, those tests fail.

**Legend:** ✅ observed on the wire · 📋 stated by Plorea, not observed ·
❌ known impossible to observe in test · ❓ open question

---

## Payments

### ✅ A refused payment reports `failed`, not `refused` — 2026-09-09

Captured from a real payment link paid with a card Adyen declines after a
completed 3DS2 challenge.

```json
{ "status": "failed", "webhookEventCode": "AUTHORISATION", "webhookSuccess": false }
```

Three things matter:

1. The status string is `failed`. Earlier versions of this SDK's documentation
   used `refused` in examples — that string never appears, so
   `$status->is('refused')` is dead code.
2. The decline is carried by the **inbound-webhook** fields:
   `webhookEventCode: "AUTHORISATION"` with `webhookSuccess: false`. Those
   fields describe the Adyen webhook *Plorea* received.
3. There is **no `failureReason`-style field** anywhere on the payment status
   shape. `status` is the only signal.

`isPaid()` and `isOpen()` both correctly return false, so money logic was never
affected. Fixture: `payment-status-refused.json`.

### ✅ No idempotency on duplicate references

Creating two payment links with the same reference produces two live, payable
links. This is why `firstOrCreate()` exists and why retries are off by default.

### ✅ Amounts are minor units (øre)

`10000` is 100,00 kr. There is no major-unit representation anywhere in the API.

### ✅ Status endpoint: 200 for open, 404 for unknown

An open, never-paid link returns HTTP 200. Only a genuinely unknown reference
404s.

### ✅ `expired` is never reported — links stay "open" forever

A link past its expiry keeps reporting an open status. Judge expiry from the
`expiresAt` returned at creation, or from the pay page's computed `expired`
flag. The status string will not tell you.

### ✅ Refunds and cancellations settle asynchronously

`refund_requested` / `cancel_requested` appear immediately and persist until
the provider settles — which can take a long time in test. Not a failure.

**How long is "a long time": more than 11 hours, observed 2026-09-09.** A
`POST payments/refund` returns `refund_requested` with a `refundPspReference`
right away, and the payment then sat unsettled for over eleven hours before
`payment.refunded` fired. Nothing was wrong with the refund.

This matters more than it looks, because it sets the horizon for any polling
loop. A job that polls a refund every few minutes and gives up after an hour —
a completely reasonable-looking design — will conclude the refund failed on a
refund that is merely in flight. Poll on a scale of hours, or wait for the
webhook and treat polling as the backstop. Never surface "refund failed" to a
user or reverse it in your own books on a timeout alone; `refund_requested`
means accepted, not pending-and-possibly-doomed.

Whether the test environment's latency reflects production is unknown.

**There is no per-refund status field.** Three independent captures of a
refund-requested payment returned an identical 29-key body, cross-checked
against this repo's fixtures on 2026-09-09 — same keys, same order, and every
one of them read by `PaymentStatus`. The refund's own PSP reference
(`refundPspReference`) exists only on the `POST payments/refund` response;
`payments/status` carries `lastRefundRequestPspReference`, which identifies the
request rather than the refund. Persist the `Refund` DTO — that identifier
cannot be recovered from a later poll.

What the top-level status becomes *after* settlement is still unobserved. A
refund and a cancellation requested on 2026-09-19 were both still
`refund_requested` / `cancel_requested` more than 24 hours later. Plorea states
(2026-09-21) that this is expected, because the provider processes
modifications asynchronously, and that the final statuses are `refunded` and
`cancelled`. Book on the request; do not wait for the final status.

Status bodies seen since 2026-10-06 also carry `refusalReason` and
`refundedTotal` (minor units). Since API 0.31 `PaymentStatus` types them. See
"Status, refund and cancel in API 0.31" below.

### ✅ Partial and full refunds on an `authorised` payment — 2026-10-09 (test)

Driven through a consuming app's real refund flow, on payment-link payments
that read `authorised`:

- **Partial:** 751 kr of a 1 650 kr payment. `refund_requested`,
  `refundedTotal: 75100`, `lastRefundAmount: 75100`, `lastCancelReference:
  null`. Partial refunds work, and this one was **not** turned into a cancel.
- **Full:** 899 kr. `refund_requested`, `refundedTotal: 89900`,
  `lastCancelReference: null`. A refund on an `authorised` payment is a
  refund, not a cancel.
- **Reported, not reconciled:** status reads 1–5 minutes later showed the
  top-level `status` as `authorised`, with `webhookEventCode: AUTHORISATION`.
  No CAPTURE event and no REFUND success or failure event arrived. On
  2026-09-09 and 2026-09-19 the top-level status itself became
  `refund_requested`. One run; re-check before relying on either reading.

Settlement is still unobserved. A refund Adyen later fails would leave an app
that booked it at `refund_requested` showing "refunded" while the money stays
captured. Book a refund as requested, and keep the booking reversible.

### ✅ A scheduled subscription charge refunds through the API; a cancel is refused but reads `cancelled` — 2026-10-19 (test)

One scheduled charge (`reason: "scheduled_charge"`, already charged) in test:

- `GET payments/status/{subscriptionId}-{chargeId}` resolved. It added
  `subscriptionId`, `chargeId`, `refundedTotal`, `refundStatus`, a `refunds[]`
  list and a `cancel*` group. The `lastRefund*` and `lastCancel*` fields were
  absent.
- `POST payments/refund` of 1 kr answered `refund_requested`, with
  `subscriptionId`, `chargeId`, `refundedTotal` and `refundStatus`. The
  `refunds[]` entry turned `refunded` with `settledAt` 34 seconds later.
- `POST payments/cancel` answered `cancel_requested`, not `409`. Adyen refused
  the cancel (`webhookEventCode: "CANCELLATION"`, `webhookSuccess: false`).
  The top-level `status` and the `charges()` item still turned `cancelled`,
  and the money stayed charged.
- No `payment.refunded` webhook arrived for the refund.

Fixtures: `payment-status-subscription-charge-refunded-cancel-refused.json`,
`refund-created-subscription-charge.json`,
`cancel-created-subscription-charge.json`. Reported to Plorea 2026-10-19.

**❓ Open:** whether production behaves the same (see the next entry), whether
a refund settles to a `payment.refunded` webhook, and why a refused cancel
reads `cancelled`.

### ✅ One scheduled subscription charge could not be refunded through the API — 2026-10-11

In production, `POST payments/refund` answered `{"error":"Payment not found"}`
for a scheduled charge, both with its `{subscriptionId}-{chargeId}` reference
and with its `pspReference` from `GET subscriptions/{id}/charges`.
`POST payments/cancel` on the same `authorised` charge also failed. The signup
charge is `reason: "scheduled_charge"` too. Refund such a charge in the Plorea
portal, then record that refund in your own system against the original
charge, so no other path refunds it again.

**❓ Open:** whether every scheduled charge behaves this way, and whether Plorea
plans an API path. A refund of a manual charge is untested.

### ✅ A paid pay-by-link accepts a second payment — 2026-10-17 (test)

Card via Adyen, pay-by-link, 10 NOK. Webhooks were read on the integrator's
own receiving server.

After the link is authorised, reopening its URL shows the payment form again.
There is no "already paid" page. The page redirects once, right after success;
a reload shows the form. A second payment was authorised. Reproduced twice, on
two separate links.

- Each payment sends its own `payment.authorised` (eventCode `AUTHORISATION`,
  `success: true`), with the same `reference` and `paymentLinkId` and a
  **different `pspReference`**.
- `GET payments/status/{reference}` keeps the **first** `pspReference`. Only
  `updatedAt` and `lastWebhookAt` move to the second payment's time. No count,
  amount or psp of the second payment appears in the status.
- A refund of the full amount targets the first psp (`paymentPspReference` =
  first). A second refund of the full amount fails with `422`
  `ValidationException` "Refund amount exceeds original payment amount".
  Since API 0.31 this is `400`, `RefundAmountExceededException`.
  `refundedTotal` caps refunds per reference at the link amount. **The second
  payment cannot be refunded through the API.**

**Guidance.** Read `data.pspReference` from every `payment.authorised` webhook
and store it per payment, not per reference. Treat a second successful webhook
psp on an already-paid reference as a double payment, and refund it by hand in
the Plorea portal. Do not refund it through the API.

**Wishlist, asked of Plorea 2026-10-17, not delivered:** block a second payment
on a paid link; make the status `pspReference` the payment that took money; let
a refund name a `pspReference`.

### ✅ Declined, then paid: the status psp and the refund point at the declined try — 2026-10-17 (test)

First try with the Adyen test card that is always refused (blocked, code 907).
Second try on the same page with a good card.

- **After the decline:** `status: failed`, a `pspReference` (psp A) is already
  assigned to the declined try, `webhookSuccess: false`, `refusalReason` =
  "907 Payment details are not supported for this country/ MCC combination".
  The webhook: AUTHORISATION, `success: false`, psp A. Its `data` has exactly 12
  keys (reference, orderId, status, provider, pspReference, paymentLinkId,
  paymentLinkUrl, amount, currency, environment, eventCode, success) and **no
  `refusalReason`**. That key exists only on the status endpoint.
- **After the good try:** webhook AUTHORISATION, `success: true`, psp B. Status
  reads `authorised`, `webhookSuccess: true`, `refusalReason: null` (cleared),
  but `pspReference` is **still psp A**, the declined try.
- **Refund of the full amount via the API:** accepted as `refund_requested`,
  `paymentPspReference` = psp A. Status: `refund_requested`, `refundedTotal` =
  the full amount. The refund targets a payment that never took money, Plorea
  counts the payment as refunded, and psp B can no longer be refunded through
  the API. Nothing on the wire signals the miss.
- **No REFUND webhook** arrived within about 19 minutes. This matches
  2026-10-09 (above), when no REFUND event arrived either.

**Guidance.** Do not use the status `pspReference` to identify the payment that
took money; the webhook with `success: true` is the only source. Before an API
refund, check whether the reference ever had a declined attempt before the paid
one. If so, the refund targets the declined psp: refund by hand.

**Test notes.** Adyen test CVC values (e.g. 123) do **not** cause a decline on
Plorea's page, and the page has no cardholder-name field, so Adyen's
holder-name refusal trick is unavailable. The always-blocked test card works.

**Wishlist, asked of Plorea 2026-10-17, not delivered:** same three items as
above; the second (status psp = the payment that took money) is the one this
case needs.

### 📋 Recovery, early charges and proposals — 2026-12-02 to 2026-12-04

Stated by Plorea, not observed by this SDK. **Current contract:**

- `subscription.charge_skipped`, `payment_failed` and `charge_blocked` are on
  for MemberFlow in TEST and production (2026-12-02).
- The early-charge `409 The period has not begun` (`allowEarlyCharge: true`
  as the exception) is on in TEST only (2026-12-02). Send it with
  `charge(..., allowEarlyCharge: true)`.
- `reactivate()` does not apply to `payment_failed` (400). Ways back: `settleCharge()`, or `PATCH` with a new card,
  `status: active` and a future `nextChargeAt` (still 400 for MemberFlow).
  `nextChargeAt` is removed after `payment_failed`.
- A manual charge on a failed period answers the first `402` and does not
  send the card again.
- A 0 kr row has a `reference` and no `pspReference`. Whether the `pending`
  fix is out is not confirmed.
- No per-period amount, and no one-off charge on a saved card.
- Adyen sends the network transaction ID for app-registered cards and for
  cards imported from Stripe.

**Proposals, not built — do not send them:** `failurePolicy:
{onFinalFailure: "continue"}` with `paidUntil`/`outstanding` and two new
events; `periodOverrides` `{periodStart, amount, chargeAt?, reason}`;
`POST /v1/payment-methods/{id}/charge` for a no-show fee (required
`Idempotency-Key`, code 38 → `409`); weekly retries of outstanding periods; a
per-card cap of 10 declines per 30 days. Current, not a proposal: cards
migrated from another provider are never used for one-off charges.

### ✅📋 0 kr periods, manual charges and SCA — 2026-11-30

Measured in test on 2026-11-30, then answered by Plorea the same day:

- ✅ `PATCH` with amount 0 on a `trialing` subscription answered `200`. On the
  charge date the card was not charged, the subscription went `active`, and
  `nextChargeAt` moved one interval.
- ✅ The scheduler's 0 kr row read `pending` with reason `zero_amount`, a
  `reference` and no `pspReference`, still `pending` after 24 minutes.
  📋 Plorea: a bug; the final status is `skipped_zero`, fixed after the
  1 December 2026 draws. A 0 kr period settled by a manual charge already
  reads `skipped_zero`. Recognise one by amount 0 and no `pspReference`;
  never read `reason`.
- ✅ A manual charge right after a 0 kr period was accepted and charged the
  card. 📋 Plorea: by design. It paid the **next** period in advance. With
  your own `Idempotency-Key` per period a repeat answers the first result.
- ✅ No `409 A charge is in flight` was seen with a write every ten seconds
  around the charge. 📋 Plorea: the lock is held under a second, and covers
  `PATCH` of amount, `nextChargeAt` and pausing only.
- 📋 `subscription.charge_skipped`, `subscription.payment_failed` and
  `subscription.charge_blocked` are off until asked for, per environment.
- 📋 SCA: a new subscription on a saved card is charged today as
  merchant-initiated, with no new authentication. Plorea's advice is a
  customer-present 3-D Secure payment for the first period, and a subscription
  that starts charging from the next period, `recurringType` "Subscription".
  Recovery after "Authentication required": a 3-D Secure payment, then
  `POST /subscriptions/{id}/charges/{chargeId}/settle` with `paymentId`.

### 📋 What Plorea said on 2026-11-17, not yet observed

- **A varying amount on a fixed schedule is `Subscription`**, not
  `UnscheduledCardOnFile`, given consent at card storage and notice before each
  charge. Without your own key, the amount is part of the default charge key
  (another amount is a second charge); with your own key, another amount gives
  409 and charges nothing (spec). Open: how to keep
  the scheduler from also charging the fixed amount.
- **A platform that is its own merchant sends its own org number** as
  `merchantOrgNr`, registered under the sending tenant (else 404). Leaving the
  field out settles to the tenant's default store. It pays only Plorea's part
  of the fee.
- **Allowed origins** have a self-service route that Plorea approves (`https`,
  no path, no wildcard). It is not in the spec (0.39.0).
- **No wallets yet**: Visa and Mastercard only. Apple Pay and Google Pay are
  possible on your own domain with domain verification. Vipps: unanswered.
- **No per-link tracking** (opened, views, started) in the API, and none
  planned: link previews count as opens. Plorea keeps logs for 90 days. Host
  your own landing page to count opens.
- **Fee, net and payout per transaction** are on Plorea's partner dashboard,
  not in the API for a tenant key. `GET /reports/*` takes the shared platform
  key only (tenant key: 403).

Spec 0.38.0 against the SDK:

- **Not in the SDK, tested and broken:** `shopperReference` on
  `POST payments/link`. The link is created, but `payments/session` fails with
  Adyen error `702` (below).
- **Not in the SDK, not tried:** `requireAuthentication` on
  `POST payments/link`, payment requests,
  `GET /v1/me`, and the `link.cancelled` / `link.paid_after_cancel` webhooks.
- **In the SDK, API side not seen:** partner onboarding (`merchants()`),
  webhook secret rotation (`X-Plorea-Signature-Next`), and the
  `payment.refunded` / `payment.refund_failed` webhooks.
- **In the SDK and captured:** withdrawing an unpaid link with
  `POST payments/cancel`, and the `refundable` block on the payment status.
- `billingAnchor`, `proration` and `trialDays` are "Not available" and
  answer 400.

### ✅ `merchantOrgNr` is not echoed back on create — 2026-09-07

The create response omits `merchantOrgNr` and `merchantName` entirely. They
appear only on `GET pay/{id}`, which also gains a populated `partnerSplits`
once a merchant is attached.

### 📋 `merchantOrgNr` is contractually required — Plorea, 2026-08-30

The API does **not** enforce it: a link created without one is accepted and
even issues a session (verified). The SDK enforces it in `create()` anyway,
because a link that cannot be paid out is worse than a loud failure. An earlier
"Invalid Store" / 422 at session time was resolved by Plorea on 2026-08-30 and
verified the same day.

### 📋 `platform` belongs on every request — Plorea, 2026-09-15

Internal logging and reporting on Plorea's side, with no functional effect on
any endpoint. The SDK adds it to every `POST` and `PATCH` body from
`plorea.platform`: in the body on `POST` and `PATCH`, and in the query string
on `GET`, which has no body to carry it. Reads therefore have a different URL
than they did before — `payments/status/FIN-1?platform=...` — which matters if
you assert exact URLs anywhere.

It was also **not** the cause of the `401` on refund and cancel. That was a
configuration issue in the test environment, since resolved by Plorea (see
"The refund/cancel `401` is gone" below).

### 📋 Capture is automatic; there is no capture API — Plorea, 2026-09-15

Capture runs through AmendoPOS, typically within minutes of authorization. A
manual capture endpoint is on Plorea's roadmap and does not exist today, so
`authorised` is the end of the story from the SDK's side. No `capture()` method
exists, and adding one would have nothing to call.

**Not observable.** No CAPTURE event has been seen. Payments read `authorised`
with `webhookEventCode: AUTHORISATION` 1–5 minutes after payment (test,
2026-10-09) and more than two days after it (live, 2026-10). `authorised` is
the only success status ever seen; `paid` never has. `isPaid()` means
"authorised by Adyen", not "captured".

### 📋 Embedded and native checkout are supported, on request — Plorea, 2026-09-15

This supersedes the blocker recorded on 2026-09-09 above. Plorea issues the
Adyen client key (`ADYEN_CLIENT_KEY_TEST` / `_LIVE`) and whitelists the origins
you give them, which is what the Drop-in's `/sessions/{id}/setup` preflight was
failing on. A native Adyen SDK flow additionally needs `channel: "iOS"` or
`"Android"` on `POST payments/session` — that is what makes the response carry a
usable `clientKey` — plus your bundle-id / package-name whitelisted in their
Adyen account. A WebView on the hosted pay page needs none of this; it is the
`Web` channel already in use.

**Update 2026-09-16.** The SDK now sends `channel` when asked (`Channel`), on
both `payments/session` and `payment-methods/setup/session`, and resolves the
client key from the response or `plorea.adyen_client_key`. That was a decision to
build ahead of observation; the shapes are still 📋, not ✅:

- A native-channel session response, and the `clientKey` in it: **unobserved**.
- `channel` on `payment-methods/setup/session`: asked, **unconfirmed**.
- A custom-scheme (non-https) `returnUrl`: **unobserved**.
- `environment` on a live session: **unobserved**. Adyen Web expects `live`
  for Europe, which is what `X-Environment` already uses.
- A web Drop-in mounted on a whitelisted origin end to end: **unobserved**.

Most of that list was answered the next day — see below.

### ✅ `channel` is accepted and ignored; a session carries no key — 2026-09-17, morning

**Every line of this entry was superseded later the same day — read on.** It is
kept because it is the before-picture that the rollout below is a change from.

Probed against Plorea test on 2026-09-17, on both session endpoints:

- **`channel` is not read.** `Web`, `iOS`, `Android`, a lowercase `ios`, an
  unknown string and an integer all return `200`. Nothing rejects a value, and
  nothing in the response echoes one.
- **No `clientKey` for any channel.** `payments/session` returns
  `clientKey: null` for native channels too; `payment-methods/setup/session`
  has no `clientKey` key at all. The key Plorea issues out of band is the only
  key there is today, for web and native alike.
- **`environment` is `test`**, from both endpoints.
- **`payments/session` requires an http(s) `returnUrl`.** A custom scheme is
  rejected with `400` and `{"error": "returnUrl must be a valid http(s) URL"}`.
  `payment-methods/setup/session` accepts the same custom-scheme URL — the two
  endpoints validate differently.

So the native path Plorea described (2026-09-15) is **not live in test** as of
this probe. The SDK still sends `channel`, since it is ignored rather than
rejected, and the configured key is what a native app must use until Plorea's
side lands.

Unobserved at this point — all three were settled the same evening, below: a
client key that works from a whitelisted origin, a Drop-in mounted end to end,
and a live `environment` value.

### ✅ Native support, partly rolled out — later on 2026-09-17

Plorea announced native support on both session endpoints the same day.
Probed again afterwards:

- **`payment-methods/setup/session`** validates `channel` —
  `{"error": "channel must be one of Web, iOS, Android"}` for anything else,
  lowercase `ios` included — and echoes it in the response (`Web` when none is
  sent). It returns a `clientKey` for **every** channel, `Web` included.
- **`payments/session`** is unchanged: any `channel` is accepted and
  `clientKey` is `null`.
- **Both endpoints now accept a custom-scheme `returnUrl`.**
- The key card setup returns differs from the one issued out of band, and
  both are valid. Replaying Adyen's `/sessions/{id}/setup` preflight against a
  payment session: with **no `Origin` header** — what a native SDK sends —
  both keys answer `200`. With a browser `Origin`, only the returned key is
  accepted from whitelisted origins (`200`); the other answers `403`
  everywhere. So the origin allow-list is per key and applies to browsers
  only, which is why a native app works with a key whose origins are unset.
  A session's `clientKey` is the safest choice; the SDK already prefers it.
- A wildcard origin covers subdomains at any depth, but not the bare domain.
  `localhost` is not whitelisted, at any port.

### ✅ Native Drop-in, verified on device — 2026-09-17, evening

An iOS integration (Adyen's Drop-in/Sessions SDK 5.20.2, `Environment.test`)
mounted both session types with `channel: "iOS"` and a custom-scheme
`returnUrl`:

- **Card setup** used the key in the response. The payment method reached
  `active`.
- **A payment** carries no key, so the app used the configured one. Drop-in
  mounted, a test card authorised, and Plorea reported `authorised` a minute
  later. The falling back this SDK does is therefore what makes native payment
  work today, and it confirms from the app side that Adyen checks neither
  origin nor bundle id on this path: no error mentioning origin, client key or
  `403` appeared anywhere.
- **3-D Secure arrived as a browser redirect**, not as Adyen's native 3DS2
  challenge: the challenge opened Adyen's test simulator in an in-app browser
  and returned through the custom scheme, which the app handled. Plorea's
  session does not ask for native 3DS2
  (`authenticationData.threeDSRequestData.nativeThreeDS`), so a native
  integration must handle the redirect and its return URL regardless of
  channel.

### ✅ Web Drop-in and 3DS, verified end to end — 2026-09-17, late

- **A browser Drop-in authorises from a whitelisted origin.** Adyen Web 5.71.0
  mounted on a payment session from a whitelisted staging subdomain, using the
  key a setup session returned, was accepted at `/sessions/{id}/setup` with the
  browser's `Origin` present, offered `scheme` and `googlepay`, and reported
  `Authorised`. Plorea moved the payment to `authorised` and the
  `AUTHORISATION` webhook arrived.
- **Authorisation survives a 3DS challenge.** The redirect returns through the
  app's custom scheme and Plorea reports `authorised`.
- **A refused challenge does reach Plorea**, as
  `webhookEventCode: "AUTHORISATION"` with `webhookSuccess: false` — the same
  shape as any other decline, still with no reason field.

### ✅ An unsubmitted session never reaches a terminal state — 2026-09-17

A session that is created and then abandoned — the customer closes Drop-in, or
never opens it — still reads `created` more than an hour later, with no webhook
fields set. Like payment links, which never report `expired`, a session has no
observed terminal state. **Do not poll a session waiting for it to fail.** Time
the attempt out yourself and open a new session for the next try.

### ✅ `payments/session` now matches card setup — 2026-09-19

Plorea announced the fix on 2026-09-18; probed the day after
(`plorea:probe --app-return-url`), it supersedes the `payments/session` lines
of the 2026-09-17 entries above:

- **`channel` is validated**, exactly like card setup: a lowercase `ios`, an
  unknown string and an integer all answer `400` with
  `{"error": "channel must be one of Web, iOS, Android"}`.
- **`channel` is echoed**, and is `Web` when none is sent. The response is now
  `sessionId`, `sessionData`, `environment`, `channel`, `clientKey`.
- **A `clientKey` comes back for every channel**, `Web` included, with https
  and custom-scheme return URLs alike. It is the same key card setup returns,
  so `plorea.adyen_client_key` is now a pure fallback on both endpoints.
- **The bare domain is whitelisted.** Replaying Adyen's `/sessions/{id}/setup`
  preflight with the returned key: the bare production domain and its
  subdomains answer `200`; `localhost` and an unrelated origin still answer
  `403`; no `Origin` answers `200`.

### 📋 What Plorea said on 2026-09-18, not yet observed

- **The key the sessions return is the web Drop-in key**, and the one to use.
  A client key is tied to the origins registered on it. The hosted pay page
  mounts its Drop-in with a key of its own (observed 2026-09-19), registered
  for the pay page's origin, so that key answers `403` from any other origin.
  Configure only a key Plorea issued for your origins — or none, and use the
  one the session returns.
- **App ids are not enforced.** Adyen does no native origin check on app
  calls, so unregistered bundle ids / package names block nothing (matches the
  2026-09-17 device test). Plorea registers them formally before go-live.
- **Native 3DS2 is coming**: `nativeThreeDS: "preferred"` on sessions with
  channel `iOS` / `Android`, in an upcoming deploy. Until it is observed, a native app
  must keep handling the redirect.
- **`refusalReason` is coming** on `GET payments/status/{reference}`, same
  deploy. **Delivered:** seen on status bodies since 2026-10-06 and typed on
  `PaymentStatus` since API 0.31.
- **Customers' own domains: route the payment step through your own
  whitelisted subdomain.** The wildcard covers every subdomain; no API for
  registering single origins is planned. *Superseded 2026-11-17: Plorea named
  a self-service origins route; see the 2026-11-17 entry.*

### ✅ The refund/cancel `401` is gone — 2026-09-19

Plorea reported it resolved on 2026-09-18. Re-tested the day after:

- **Refund**: a 10 kr link paid on the hosted pay page reached `authorised`
  within a minute; `POST payments/refund` answered `refund_requested` with a
  `refundPspReference`.
- **Cancel**: the payment from the original report (authorised 2026-09-10,
  `401` on every attempt until 2026-09-11) accepted a cancel and reads
  `cancel_requested` with a `lastCancelRequestPspReference`.
- On this refund, `lastRefundRequestPspReference` on the status body equals the
  `refundPspReference` from the refund response. One sample — keep persisting
  the `Refund` DTO.

Still unobserved: a live `environment` value, a live client key, and any
Android channel on a device.

### ✅ Status, refund and cancel in API 0.31 — 2026-11-09 (test)

Captured in test against API 0.31. `PaymentStatus` now types `refusalReason`,
`refundedTotal`, `refundable`, `settledChargeTotal` and `merchantOrgNr`. A
charge item also carries `reason`, `retryNumber` and `failureReason`.

- **`refundable`** answers "can I refund now?": `originalAmount`,
  `refundedTotal`, `remainingAmount`, `canRequest`, `reason` and
  `mayStillFail`. A fully refunded payment reads `canRequest: false` with a
  reason. Read it with `canRequestRefund()`.
- **Statuses observed:** a partial refund reads `refund_requested` with
  `refundStatus: "partially_refunded"`. A full refund and a failed refund
  turned `refunded` and `refund_failed`. `refunds[]` items carry `eventCode`.
- **`status()` and `refund()` take a `tenantId`.** Another tenant's reference
  answers `404`.
- **Refund over the remaining amount:** `400` (was `422`) with
  `originalAmount`, `alreadyRefunded`, `requestedAmount` and
  `remainingAmount`. The SDK throws `RefundAmountExceededException`.
- **Cancel on an unpaid link withdraws it.** The answer is `cancelled` with
  `cancelledAt`. A second cancel answers the same with `alreadyCancelled:
  true`. The pay page then answers `410` and `payments/session` `400`:
  `PaymentLinkCancelledException`.
- **Cancel on a captured payment or charge:** `409`,
  `PaymentAlreadyCapturedException`. The two messages differ ("Payment has
  been captured; use /payments/refund" and "Charge has been captured; use
  refund"). This replaces the 2026-10-19 behaviour at the top of this page.

**Not in the spec, but on the wire:** `settledBy`, `settledAt` and the
`settledCharges` items. The SDK leaves them in `raw`.

**❓ Unobserved:** the spec's `422` split-refund body and `409`
balance-account body. They fall through to the generic exceptions.

Fixtures: `payment-status-partially-refunded.json`,
`payment-status-fully-refunded.json`, `payment-status-refund-failed.json`,
`payment-status-subscription-charge-refundable.json`,
`refund-amount-exceeded.json`, `cancel-payment-link-withdrawn*.json`,
`cancel-captured-*.json`, `pay-page-cancelled.json`,
`payment-session-link-cancelled.json`.

### ✅ `Idempotency-Key` does not work — 2026-11-09 (test)

API 0.31 documents an `Idempotency-Key` header. In test, a repeated key
created a second row and moved `nextChargeAt`. A reused key with a different
amount was booked as `authorised`. The SDK does not send the header by
itself; `subscriptions()->charge(idempotencyKey: …)` sends it on request. See
[errors.md](errors.md#retries-and-idempotency). Reported to Plorea. Plorea
described a working key by e-mail on 2026-12-01; not captured again since.

### ✅ A stored-card payment link has no working session — 2026-11-09 (test)

A payment link created with a `shopperReference` is accepted. Its
`payments/session` then fails with Adyen error `702`
(`storedPaymentMethodMode` unknown). A plain link's session works. The SDK
does not expose `shopperReference` on links. Reported to Plorea.

### ✅ Transactions: `GET transactions` — 2026-11-09 (test)

`Plorea::transactions()->list()` and `all()` read the tenant's payment rows,
newest first: payment links, card setups and refunds.

- `limit` is 1–1000. A page of 705 rows came back in one call. A cursor from
  another endpoint gets `400`. Without a tenant Plorea answers `404`, so the
  SDK sends the configured one.
- The spec says subscription charges are absent. Rows named
  `{subscriptionId}-{chargeId}` do appear. **Their status can be stale:** one
  read `created` while `payments/status` for the same reference read
  `authorised`. Read `payments()->status()` before you act on a row.
- Card-setup rows read `platform: "unknown"`.
- `webhookEventCode` is the last Adyen event Plorea received, not a webhook it
  sent you.

Fixture: `transactions-page.json`.

---

## Payment methods

### ✅ Statuses: `pending_setup` → `active` | `failed` — 2026-09-04

`failed` is terminal. The 1 NOK setup verification authorisation was refused,
so no card was stored and `storedPaymentMethodId` stays null. No retry of that
method can succeed.

### ✅ `failureReason` is null even for a genuine refusal — 2026-09-09

Branch on `status` alone.

### ✅ Validation messages are static templates — 2026-09-09

A request missing two required fields answers with a list of **all five**.
Never parse a Plorea validation message.

### ✅ Delete — captured 2026-10-06 (test)

`DELETE payment-methods/{id}` moves the method to `cancelled` (UK spelling;
subscriptions say `canceled`). Fixtures `payment-method-deleted.json`,
`payment-method-deleted-again.json`, `payment-method-delete-in-use.json`,
`payment-method-cancelled.json`.

- **200:** `{paymentMethodId, tenantId, customerId, shopperReference,
  environment, status: "cancelled", previousStatus, cancelledAt, updatedAt}`.
  A slim body: no card details and no recurring type.
- **Repeat:** 200 `{paymentMethodId, tenantId, status, alreadyCancelled: true,
  updatedAt}`. No `previousStatus`, no `cancelledAt`.
- **In use:** 400 `{error, paymentMethodId, activeSubscriptionIds,
  activeSubscriptions: [{subscriptionId, status, nextChargeAt, title}]}`. A
  `trialing` subscription blocks it too, and the method stays `active`.
- **Unknown id:** 404 `"Payment method not found"`.
- **Read after delete:** the full method, `status: "cancelled"`,
  `storedPaymentMethodId` and card details unchanged, no `cancelledAt` key.
- **Subscription on a cancelled method:** 400 `"Payment method is not active"`.
- **A sibling sharing the stored card** (same shopper, same
  `storedPaymentMethodId`) still reads `active` and **can still be charged**:
  a manual charge on a new subscription on the sibling was `Authorised`
  (test, 2026-10-06, after the delete). Production is unobserved.
- **📋 Adyen side — Plorea, 2026-10-09:** the delete cancels only the Plorea
  method. It does not deactivate the stored card or token at Adyen today.
  Plorea plans to change that. Once they do, a delete may also break a
  sibling that shares the `storedPaymentMethodId`.

Until 2026-10-05 the route was missing in API Gateway: every DELETE answered a
bare 404 `{"message":"Not Found"}`, the same as a non-existent path. That body
means "route missing", not "method missing".

---

## Subscriptions

### ✅ Statuses: `active`, `trialing`, `canceled` — 2026-09-04 / 2026-09-07; `past_due`, `paused` — 2026-10-01

US spelling. `trialing` is a distinct state, not a flavour of active. `past_due`
is what a failed scheduled charge produces — see below.

### ❓ First charge without a trial — production charged at once, test did not (2026-10-11)

The create response already carries the first `nextChargeAt`. In an earlier test
run the scheduler charged within seconds unless a trial was set. In
**production** (2026-10, 7 of 7 no-trial subscriptions) the first attempt came
15–25 minutes after creation: the scheduler runs about every five minutes. A
no-trial signup on 2026-10-10 was charged the same way:
`GET /subscriptions/{id}/charges` showed `reason: "scheduled_charge"`,
`status: "authorised"`.

**❓ Open: test, 2026-10-06.** New subscriptions without a trial were not charged
in test. The scheduler kept moving `nextChargeAt` 15 to 20 minutes forward.
Confirm the first charge in the charge history.

### ✅ Trials — 2026-09-07

`trialUntil()` produces status `trialing` with `nextChargeAt` exactly equal to
`trialEndsAt`, and nothing is charged until it lapses. Cancelling **during** a
trial returns `accessEndsAt: null`, because it is derived from the last charge
and there is none. Treat null as "access ends now".

### ✅ Trial end is charged, late, and the anchor follows the delay — 2026-10-11 (test)

A fresh 1 NOK monthly subscription on a stored test card, with the trial
ending 10 minutes after create. Polled every minute until 30 minutes after
the trial end, then cancelled.

| Time after trial end | Observed |
| --- | --- |
| +3 min | still `trialing`, no charge; `nextChargeAt` pushed +17 min, `trialEndsAt` unchanged |
| +22 min | one charge, `authorised`, 1 NOK, `retryNumber: 0`; status `active` |
| same read | `nextChargeAt` = the **pushed** time + 1 month, not trial end + 1 month |
| +30 min | unchanged; `retryCount: 0`, `failureReason: null` throughout |

So the scheduler does charge at trial end, but it first postponed the date
without a charge or a `failureReason` — the same 15–20 minute push seen on
new subscriptions without a trial on 2026-10-06 (see above). This time the
charge did follow. The billing anchor then moves by the delay.
Do not derive the next period from `trialEndsAt`; read `nextChargeAt` back.

**Cause — stated by Plorea 2026-10-20.** Create stored `trialEndsAt` as sent,
with its `+02:00` offset, and the scheduler compared that text against UTC.
A minimum wait of 15 minutes after create also applied. Plorea fixed create;
PATCH was already correct. Plorea now returns every date in UTC
(`2026-10-19T12:02:42.000Z`) and rejects a date without an offset, or a date
that does not exist (30 February), with 400. The scheduler now validates the
format. In production, trials ending on 1 and 15 January 2027 would have been
charged one hour late; Plorea corrected them before any charge. The SDK now
sends `trialEndsAt` in UTC with `Z`, the same as `nextChargeAt`.
The fixed timing is not yet re-observed on the wire.

### ✅ `merchantOrgNr` on subscriptions — 2026-09-21

`POST subscriptions` accepts `merchantOrgNr`, `merchantName` and
`merchantEmail`. The create response echoes **`merchantOrgNr` only**, as its
last key, for both an `active` and a `trialing` create
(`subscription-created-merchant.json`). This differs from payment links, whose
create response echoes nothing. An organisation number that is not nine digits
returns `400` — "Invalid merchantOrgNr — must be 9 digits". The first scheduled
charge on such a subscription authorised normally.

On that date, `GET subscriptions/{id}`, `GET subscriptions` and the items from
`GET subscriptions/{id}/charges` did **not** return the field. That changed the
next day — see below.

### ✅ `merchantOrgNr` on subscription reads — 2026-09-22

Plorea added the field to reads. Captured on a trial subscription created with
a merchant: `GET subscriptions/{id}` returns `merchantOrgNr`
(`subscription-merchant.json`), and so does each item of `GET subscriptions`
(`subscription-list-merchant.json`). `GET subscriptions/{id}/charges` carries
it once, on the envelope — `{subscriptionId, merchantOrgNr, items}` — not on
each charge (`subscription-charges-merchant.json`). A subscription created
without a merchant returns the key as `null`. The name and email are still not
returned anywhere.

### 📋 What `merchantOrgNr` does on a subscription — Plorea, 2026-09-21

Every charge inherits the company. KYC for a company Plorea has not seen
starts on the first charge, and settlement splits apply from that charge. The
organisation number is included on charge webhooks. A subscription without the
field behaves as before. None of this is observable from the API responses.

A stored payment method is tied to the shopper reference, not to a company:
the same method can be charged for different organisation numbers under one
tenant.

The earlier advice to onboard through a self-paid payment link is superseded
by **OpenAPI 0.39.0, checked 2026-11-19**: `GET /partners/merchants` lists
merchants, `GET /partners/merchants/{merchantOrgNr}` reads current status, and
`POST /partners/merchants` starts onboarding. Both reads are read-only and
live-only. Use `steps.kyc`, not the stale stored `kycStatus`. POST can email
the merchant; repeats can order missing card methods. These are documented
contracts, not live verification in this SDK. See [Merchants and KYC](merchants.md).

**Changed in API 0.31 (2026-11-09):** the onboarding can now be read, and
started, through `partners/merchants`. See the next entry.

### ✅ Merchant onboarding state: `partners/merchants` — 2026-11-09 (live)

`GET partners/merchants` and `GET partners/merchants/{merchantOrgNr}` return
each merchant with its onboarding steps: `merchant`, `legalEntity`, `kyc`,
`balanceAccount`, `store`, `cardMethods` and `partnerRow`. The SDK reads them
with `Plorea::merchants()->list()` (follow `nextCursor`) and `status()`.

- The routes are live only. A test key gets `400` "Partner merchants are live
  only" on the list and `404` on a single merchant.
- The list accepts `limit` 1–100. `101` gets `400`. A cursor from another
  endpoint gets `400`.
- The `kyc` step reads `approved`, `action_required` (with up to ten
  `problems`, for example code `2_8036` "'bankAccount' was missing.") or
  `deferred`. `deferred` means the list ran out of time before it read KYC.
  The page counts these in `kycDeferred`. Ask again.
- A merchant can read `approved` with no store. A live subscription for such
  a merchant was never charged (2026-11-06 to 2026-11-09). Check
  `$merchant->kyc->isApproved()`, `$merchant->storeId` and
  `$merchant->steps['cardMethods']['status']` before you route money to a merchant.

**📋 Not observed:** a successful `POST partners/merchants` (`onboarding()->start()`).
Plorea states that it creates what is missing and e-mails the KYC link.

**✅ Observed 2026-11-09 (live):** a company that another Plorea partner
already onboarded answers `409` "Merchant is onboarded by another partner",
with `merchantOrgNr`. Nothing is created. `GET partners/merchants/{orgNr}`
answered `404` for the same company, so a `404` does not mean the company is
free to onboard. The SDK throws `MerchantOnboardedByAnotherPartnerException` (status 409).

**✅ Observed 2026-11-09 (live):** the 409 does not block payment links. A
10 kr link with the same organisation number answered `200`. The create
response read `store: null` and `balanceAccountId: null`. `GET
payments/status` then read a store id and `splitsEnabled: true`, with
`balanceAccountId` still `null`. The pay page opened and showed the payment.

**📋 Not observed:** a paid link for such a company, which balance account
receives the money, and whether the partner split applies. `status()` answers
`404`, so current KYC and store readiness cannot be read for it. Asked Plorea on
2026-11-09.

Fixture: `partner-merchants-page.json`, `partner-merchant.json` (anonymised).

### ✅ Charge shapes — 2026-09-04

`POST .../charge` returns `status: "charge_created"` with Adyen's answer in
`resultCode`. History items from `charges()` report the settled
`status: "authorised"` with `reason: "manual_charge" | "scheduled_charge"`.
A charge's payment reference is `{subscriptionId}-{chargeId}`.

### ✅ A failed scheduled charge: `past_due` — captured 2026-10-01 (production)

Seen on a live monthly subscription whose first scheduled charge failed. The
subscription read back:

- `status: "past_due"`, `retryCount: 1`;
- `failureReason` populated with the provider's message (`"PaymentDetail not found"`);
- `lastChargeAt` unchanged (null, as nothing had ever succeeded) and
  `lastPaymentReference` set to the failed charge's `{subscriptionId}-{chargeId}`;
- `nextChargeAt` moved to the failure time plus `retryPolicy.retryIntervalDays`
  (one day with the default `{maxRetries: 3, retryIntervalDays: 1}`);
- `customerId` populated — the first time it was seen non-null.

The `charges()` item reported `status: "failed"`, `reason: "scheduled_charge"`,
`retryNumber: 0` and the same `failureReason`. A `subscription.charge_failed`
webhook **was** sent, but to the registered *test* URL and labelled
`environment: "test"` — see
[the routing trap](#-live-subscription-webhooks-went-to-the-test-url--2026-10-08).

Because `nextChargeAt` moves forward, a `past_due` subscription is **not**
overdue — `needingAttention()` checks the status as well.

**✅ After the last retry — observed in production 6–8 October 2026.** One
subscription with the default policy was tried three times, about 24 hours
apart. Then it read `status: "payment_failed"`, `retryCount: 3`,
`nextChargeAt: null`. It was not `canceled`. This is **observed, not confirmed by
Plorea** as a fixed policy (❓ open).

**📋 Stated by Plorea (9 October):** a retry charges the amount the subscription
holds when the retry runs.

**No verified API route takes `payment_failed` back to billing.** Superseded
in part by Plorea's statement of 2026-12-04: see "Recovery, early charges and
proposals" above. The record below is unchanged.

- `PATCH` with `status: active`: 400 "Cannot change status from
  payment_failed to active" (production, 12–17 October 2026).
- `cancel()` works: `canceled`, `nextChargeAt` null, `accessEndsAt` null, on a
  subscription that had never been charged (production, 2026-10-20). ❓ Charges,
  refunds and webhooks from that cancel are unobserved.
- The verified way back to billing is a new subscription on the same payment method. See
  "Moving the billing day" below.

**❓ Untested ways out of `payment_failed`:**

- `PATCH` with `amount` and `nextChargeAt`: not tried. Changing both in one
  update is unverified on any status.
- `resume()`: verified only `paused` → `active`. An `active` subscription gives
  400 with `allowedTransitions: ["paused"]`.
- `reactivate()`: verified only from `canceled`. An `active` subscription gives 400
  "Only canceled subscriptions can be reactivated". Other statuses are untested.
- Plorea's manual retry reset (9 October) gave `status: active` and
  `retryCount: 0`, but it charged the card **at once** and moved the billing
  anchor. The API has no call for that reset.

Fixture: `subscription-past-due.json`.

### ✅ After the last retry: `payment_failed` — 2026-10-06 to 2026-10-08 (production)

Two live subscriptions failed their first scheduled charge and both retries:

- **Three attempts, about 24 hours apart.** The scheduler slot moved about
  five minutes each time (20:34, 20:39, 20:44 UTC).
- After the third, the status is **`payment_failed`, not `canceled`**, with
  `retryCount: 3` and `nextChargeAt: null`. `lastChargeAt` does not move on a
  retry.
- `charges()` lists every attempt: `status: "failed"`,
  `reason: "scheduled_charge"`, a `pspReference`, a `failureReason` and
  `retryNumber` 0, 1, 2.
- **One `subscription.charge_failed` per attempt**, with `retryCount` 1, 2, 3.
  `retryCount` counts failed attempts; `retryNumber` is zero-based.
- **`charges()` is not reliably newest first.** These three came back in the
  order retry 1, retry 2, retry 0. The two-charge test capture was newest
  first. Sort by `createdAt`.

No fixture yet for the `payment_failed` read.

### 📋 A retry charges the current amount — Plorea, 2026-10-09

A retry uses the amount the subscription has when the retry runs, not the
amount of the failed attempt.

### ✅ Retries reset by Plorea — 2026-10-09 (production)

On request, Plorea reset the retries of five live `past_due` subscriptions and
charged them again. There is no API for the reset. Each read back:

- `status: "active"`, `retryCount: 0`;
- the new charge in `charges()` with `status: "authorised"` and a
  `pspReference`;
- `nextChargeAt` one interval after the **new** charge time. A monthly cycle
  that had been due on the 8th is now due on the 9th, so the billing anchor
  moves.

Plorea also stated that they had **paused** some of these subscriptions while
debugging, without notice, and resumed them before the charge.

### ✅ Every live scheduled charge failed — 2026-10-01 to 2026-10-09 (fixed)

All live scheduler charges in that window (12 attempts) failed with
`failureReason: "PaymentDetail not found"`. The cards had been stored without
error, from both web and native, and the subscriptions were created without
error.

**Cause, stated by Plorea 2026-10-09:** the scheduler charged live
subscriptions against Adyen's **test** environment, where the live cards do
not exist. The `pspReference`s on those failed items are test references.
Nothing reached live: no bank declined and no money moved. Fixed 2026-10-09
with a separate live scheduler and a guard that rejects a charge whose
environment does not match. The retried charges were `authorised` the same
day (verified). This was an incident, not how the API behaves.

### ✅ Pause and resume — captured 2026-10-01 (test)

Recommended by Plorea on 2026-10-01: `PATCH subscriptions/{id}` with
`{"status": "paused"}`, and `{"status": "active", "nextChargeAt": "..."}` to
resume. Probed the same evening on fresh 1 NOK monthly subscriptions:

| Request | Result |
| --- | --- |
| pause an `active` subscription | 200, `status: "paused"`, `nextChargeAt: null` |
| read it back | `lastChargeAt`, card and amounts kept; `accessEndsAt`, `canceledAt` null; no `pausedAt` key |
| pause a `trialing` one | 400 "Cannot change status from trialing to paused", `allowedTransitions: []` |
| pause a `paused` one | 400, `allowedTransitions: ["active"]` |
| pause a `canceled` one | 400, `allowedTransitions: []` |
| `status: "frozen"` | 400 "status can only be set to active or paused" |
| `nextChargeAt` alone on a `paused` one | 200, still `paused`, date set |
| `nextChargeAt` alone on a `trialing` one | 200, still `trialing`; `trialEndsAt` unchanged |
| resume with no date (none set) | 400 "nextChargeAt is required when reactivating a paused subscription" |
| resume with no date (one set while paused) | 200, `active`, keeps that date |
| resume with a past date | 400 "nextChargeAt cannot be in the past"; stays `paused` |
| resume with a future date | 200, `active`, `nextChargeAt` exactly as sent |
| resume an `active` one | 400, `allowedTransitions: ["paused"]` |

Both PATCH responses are the short update projection (no charge history
fields). A paused subscription is returned by the list endpoint, with and
without a `status=paused` filter.

**❓ Open: no charge was seen after resume.** Three subscriptions, each with
one settled charge, were paused and resumed with `nextChargeAt` two minutes
ahead. None was charged — checked 3, 16 and 41 minutes after the date — and
each stayed `active` with the lapsed date. Reactivate lag was 7 s to 4.5 min,
so this is longer than any scheduler delay seen before. Raised with Plorea
2026-10-01. `isOverdue()` reports this state after the grace period.

**❓ Open, wider (4–5 October, test):** moving `nextChargeAt` on an `active`,
already-charged subscription stores the new date, but the subscription has
**never** been charged on it. Tried: a plain PATCH and pause → resume with a
date, both date formats, four scheduler runs. Reported to Plorea 2026-10-05,
still open. Only `trialing` subscriptions with a moved date were charged. Do not
build fixed billing days or resume-with-date flows on this.
Changing `amount` and `nextChargeAt` in one update is **unverified**.

Unobserved: whether a webhook fires on pause or resume (the catalogue says
nothing does), and production.

Fixtures: `subscription-paused.json`, `subscription-paused-find.json`,
`subscription-resumed.json`, `subscription-pause-trialing-refused.json`,
`subscription-resume-past-date.json`,
`subscription-next-charge-moved-trialing.json`.

### ✅ Not-chargeable returns 400, not 402 — 2026-09-04

Both a not-chargeable subscription and a not-active payment method return
**400**. 402 is a card decline and nothing else.

### ✅ Reactivate: fixed, then hardened — 2026-09-09

`reactivate()` used to charge unconditionally, billing a customer twice for a
period they had already paid. Originally observed on a DAILY subscription
reactivated 33 seconds after cancelling; scheduler lag between reactivation and
the resulting charge ranged from 7 seconds to about 4.5 minutes across runs.

Fixed by Plorea and verified 2026-09-09: a single cancel → reactivate on a
subscription with one settled charge left the charge count unchanged across a
10-minute poll, and set `nextChargeAt` to exactly one interval after that
charge. Reactivating an **already active** subscription now returns 400,
"Only canceled subscriptions can be reactivated", so neither shape can
double-charge.

Production remains unobserved. Guarding on an elapsed `accessEndsAt` still
costs nothing.

### ❓ Scheduler-charge references do not resolve as payments

`payments/status/{subId}-{chgId}` answered **403 "Tenant mismatch"** on
2026-09-04 and **404 "Payment not found"** when retested on 2026-09-09 against
a fresh, authorised, same-tenant scheduler charge — twice, 25 minutes apart,
with the reference taken verbatim from the charge's own `reference` field.

**Manual** charges resolve there normally: `payment-status-subscription-charge.json`
is a real capture, returning `platform: "subscription"` with a null
`paymentLinkId`. So the endpoint is not restricted to payment links — the split
is specifically manual versus scheduled.

Reported to Plorea. Read scheduled outcomes from `charges()`.

### ✅ Moving the billing day: cancel and create again — 2026-10-20

No verified call moves the billing day of a live subscription. In test, these steps
worked:

1. Cancel the old subscription.
2. Create a new subscription on the same payment method, with `trialEndsAt` set to the new billing day.

Set the new billing day on or after the old `accessEndsAt`, or the customer pays
twice for the overlap.

- Plorea asked for **no new consent**. The new subscription has a **new id**;
  relink it in your own records.
- It read `trialing`, with `nextChargeAt` equal to `trialEndsAt`.
- The first charge came **4 minutes 49 seconds** after `trialEndsAt`. After it,
  the status read `active`, and `nextChargeAt` and `currentPeriodEnd` both read
  `trialEndsAt` + one interval. The billing day held.
- A cancel after that charge gave `accessEndsAt` = **the charge time** + one
  interval, not `trialEndsAt` + one interval. It is a few minutes later than
  the `currentPeriodEnd` read before the cancel.

In production on 2026-10-20 the same steps gave a `trialing` subscription with
`nextChargeAt` equal to `trialEndsAt`. Its first charge is not yet seen.

### ⚠️ `externalId` is ignored when `tenantId` is set — 2026-10-20

`GET subscriptions?externalId=…&tenantId=…` returned the whole tenant: 120 rows,
2 of them with the asked-for `externalId`. Without `tenantId`, the filter
worked. Reported to Plorea. The SDK drops rows whose `externalId` differs from
the one asked for, and drops rows without a string `externalId`.

### ❓ Neither list endpoint has been seen to paginate — probed 2026-09-10

`GET subscriptions` returns `{count, items}` plus an echo of whichever filter
you queried by: `externalId` when listing by external id, `tenantId` when
listing by tenant. `GET subscriptions/{id}/charges` returns
`{subscriptionId, items}`. Neither carries a cursor, page, offset or `hasMore`
key, and no paging parameters have been documented.

A deliberate probe on 2026-09-10 confirmed both shapes and settled nothing
else. Listing by tenant returned `count: 3` against 3 items, and the longest
charge history available — a daily-interval subscription running since
2026-09-04 — held 3 charges. At n=3 `count` agreeing with the number of items
is what you would see under either reading, so nothing distinguishes "this is
everything" from "this is the first page".

The charge endpoint is the more exposed of the two: with no count at all, a
truncated history is indistinguishable from a complete one, and a monthly
subscription accumulates history indefinitely.

The SDK sends no paging parameters, because inventing names for them would be
worse than not sending any, and both methods say so in their docblocks. A
tripwire in `GoldenFixturesTest` asserts `count === count($items)` on the list
fixture, so a future capture where they diverge fails the build.

Settling it takes time rather than effort: a page-crossing dataset cannot be
manufactured on demand without spamming real Adyen test subscriptions. A
daily-interval subscription left running accumulates roughly 30 charges a
month unattended, and its charges can be read once the history is long enough
to cross any plausible page size.

### 📋 The API key sets the environment — Plorea, 2026-10-13

In production since 2026-10-13 12:07, as Plorea states it:

- A `plr_test_` key reaches test. A `plr_live_` key reaches live.
- An `X-Environment` header that does not match the key returns `403`. Without
  the header, Plorea uses the key's environment.
- An ID from the other environment returns `404`.
- Lists show only the key's environment. Until then, the test-key list also
  returned live subscriptions (see the 2026-10-11 re-check above).
- `GET` on subscriptions, payment methods and payments returns `environment`.

✅ **Observed 2026-10-13, about 12:20 (production, read-only):** a live key read
a live subscription and got `200` with `environment: "live"`. A test key got
`404` for the same ID. The `403` on a mismatched header, the empty-header
default and the list filter are not observed yet.

`PloreaClient` sends `X-Environment` from `plorea.environment`, which defaults
to `test`. A live key with `PLOREA_ENVIRONMENT` unset therefore gets `403` on
every call. `Subscription::$environment` maps the new field.

### ✅ A refund without `X-Environment` hits live credentials — 2026-09-10

> Superseded, as stated by Plorea: since 2026-10-13 a missing header uses the
> key's environment (see above). Not re-tested on refund.

`POST payments/refund` sent without the `X-Environment` header routes to
Plorea's **live** Adyen credentials and answers a bare `401` with
`errorType: "security"`. Nothing in the response suggests that environment
routing is what went wrong, so it reads as a bad API key.

`PloreaClient` sets the header on every request from a single place, so no
call made through this SDK can hit it. It is a trap for anyone reproducing a
call with raw `curl` — including debugging a refund against a copied request.
`test_it_requests_a_refund` pins the header on the endpoint where getting it
wrong is most expensive.

### ✅ `trialDays`, `billingAnchor` and `proration` are ignored — 2026-11-09 (test)

API 0.31 adds the three fields to subscription create. Test ignored all three:
eight subscriptions came back `active` with an immediate charge date. The SDK
does not send them. Do not use them until they are observed working. Reported
to Plorea.

---

## Webhooks

### ✅ Deliveries are signed — captured 2026-08-26

No `Authorization` header. Instead:

| Header | Content |
| --- | --- |
| `x-plorea-signature` | base64 HMAC-SHA256 of the raw body |
| `x-plorea-event-id` | `evt_` + 32 hex |
| `x-plorea-event` | the type |

Payload: `{eventId, createdAt, tenantId, type, data: {...}}`.

The signature covers the **raw body only**. The headers are outside it, so
`x-plorea-event-id` and `x-plorea-event` can be rewritten on an otherwise valid
delivery without breaking verification. Deduplicate on the body's `eventId`,
which the SDK exposes as `$event->eventId`.

### ✅ Subscription deliveries — captured 2026-09-04

A **scheduler** charge emits `subscription.charge_succeeded` with
`data: {subscriptionId, chargeId, reference, customerId, shopperReference,
externalId, amount: {value, currency}, pspReference, nextChargeAt,
environment}`. A **manual** `charge()` emitted `payment.authorised` with the
ordinary flat payment shape (captured before 2026-10-14). Since 2026-10-14,
Plorea states that a manual charge also sends `subscription.charge_succeeded`
or `subscription.charge_failed` with `reason: "manual_charge"`. Whether
`payment.authorised` still comes is unobserved.

Webhook registration is manual and **per tenant**. Until 2026-09-21 Plorea
delivered to the one URL you gave them, with no per-environment routing, so a
tenant registered against production sent nothing at all to a staging run —
that is the shape of this trap, and it has been walked into. If deliveries are
missing, confirm which URL is registered before suspecting your listener.

### 📋 Routing, signing and redelivery — Plorea, 2026-09-21

- Plorea can register one URL per environment (test and live) on request.
  Ask for it; it is not the default. `data.environment` remains a useful
  second filter for `payment.*` — not yet for `subscription.*` (see below).
- The same signing secret may be used for both environments. Do not assume
  the test and live secrets differ — ask.
- **A failed delivery is not retried.** There is no automatic redelivery, so a
  `500` from your endpoint loses the event. Polling is not a nicety.

### ✅ Live subscription webhooks went to the test URL — 2026-10-08

With one URL registered per environment, live `payment.*` events reach the live
URL as expected. Live `subscription.*` events did **not**: every live
`subscription.charge_failed` (12 between 2026-10-01 and 2026-10-08) went to
the **test** URL, with `data.environment: "test"`. The live URL received none.
The ids in them exist only in live. Reported to Plorea 2026-10-09.

**📋 Plorea, 2026-10-09:** fixed, with the same cause as the charge incident
above. `subscription.*` now goes to the live URL with
`data.environment: "live"`, `subscription.charge_succeeded` included. Not yet
verified on the wire.

- Until a live delivery is seen at the live URL, do **not** trust
  `environment` on a `subscription.*` delivery. A test endpoint that books
  what it receives can book live subscriptions.
- Keep polling `needingAttention()` and `charges()`. A delivery is never
  redelivered.

### 📋 The catalogue is four types — Plorea, 2026-09-09

`payment.authorised`, `payment.failed`, `payment.refunded`,
`subscription.charge_succeeded`. More are planned. Three have now been observed
on the wire; only `payment.refunded` is still routed on the shared envelope
alone.

**Changed in API 0.31 (spec of 2026-11):** the spec now lists
`payment.authorised`, `payment.failed`, `payment.captured`,
`payment.refunded`, `payment.refund_failed`, `payment.cancelled`,
`payment.cancel_failed`, `payment.cancelled_or_refunded` and
`payment.updated`, plus `subscription.charge_succeeded`,
`subscription.charge_failed` and `subscription.trial_will_end` (opt-in per
tenant). `payment.updated` carries chargebacks and split refunds; `data.status`
tells them apart. Every `payment.*` type raises `PaymentStatusUpdated`. Only
the captured types have fixtures; the rest are routed on the shared envelope.

### 📋 Signature rotation and delivery attempts — API 0.31 spec

- During a secret rotation Plorea also sends `X-Plorea-Signature-Next`: the
  same HMAC under the next secret. The middleware accepts a delivery when
  either header verifies. You can switch `PLOREA_WEBHOOK_SECRET` at any point
  during the rotation. No rotation observed yet.
- `X-Plorea-Delivery-Attempt` counts the tries. It is not signed. Use it for
  logging only, never for deduplication.

### ✅ `payment.failed` delivery — captured 2026-09-09

Delivered about two seconds after the payment status flipped, for the refused
payment above.

- The type is `payment.failed` in **both** the `x-plorea-event` header and
  `body.type`. Never `payment.refused`.
- `eventId` is duplicated in the `x-plorea-event-id` header. Use the body copy
  as your idempotency key — only that one is signed.
- The body carries `eventCode: "AUTHORISATION"` with `success: false`,
  mirroring the `webhookEventCode` / `webhookSuccess` pair the status endpoint
  exposes afterwards. No refusal-reason field of any shape.
- `data` is a strict **subset** of the payment status shape: no
  `merchantAccount`, `balanceAccountId`, `store` or `splitsEnabled`, no
  `lastRefund*` / `lastCancel*`, and no `createdAt`/`updatedAt` for the payment
  itself — the top-level `createdAt` is the event's.

Fixture: `webhook-payment-failed.json`.

### 📋 Nothing is emitted for setup, cancel or reactivate

Confirmed by Plorea 2026-09-09. These transitions are poll-only. Plorea said
the same of a failed scheduler charge, but see below.

### ✅ `subscription.charge_failed` — captured 2026-10-01 to 2026-10-08 (live events, delivered to the test URL)

The fixture's three deliveries (2026-10-01 and 2026-10-06) were first taken
for test events. They were **live** charges, delivered to the test URL and
labelled `environment: "test"` — see the routing trap above. Identical shape:
`data: {subscriptionId, chargeId, reference, customerId, shopperReference,
externalId, amount: {value, currency}, failureReason, retryCount,
environment}`. No `pspReference`, no `nextChargeAt`. All were `"PaymentDetail
not found"`, `retryCount: 1`. Not in Plorea's catalogue.

Since observed: **one delivery per attempt**, the last retry included
(`retryCount` 1, 2, 3; 2026-10-06 to 2026-10-08). Still unobserved: a real
card decline. Deliveries are never redelivered, so keep polling.
Fixture: `webhook-subscription-charge-failed.json`.

### ✅ Signature verification proven end to end — 2026-09-09

`AuthenticateWebhook` uses `PLOREA_WEBHOOK_SECRET` as the HMAC key
**verbatim** — the characters of the secret, not the bytes they spell.

A real captured delivery was replayed against a live stack running this
middleware. The genuine request returned `200 [accepted]`; the same request with
a **one-byte** payload edit (`NOK` → `EUR`) and the original signature returned
`403`. Separately, `base64(HMAC-SHA256(secret, raw UTF-8 body))` matched the
44-character header exactly while the hex-decoded-key variant did not.

Both halves matter. The first says genuine traffic is accepted; the second says
tampered traffic is rejected. A verifier that only ever sees valid input can
pass every test while doing nothing at all — this one demonstrably rejects.

The check was run inside a consuming application, which is where the signing
secret lives; this repository has never held a secret, and never should. The result
came back as a match/no-match verdict only — no secret and no signature value
crossed into this repo, and none belongs in a fixture. That is also why there
is no golden test for it: a fixture proving signature verification would have
to contain a real signature over a real body, which is exactly the artefact
this repo refuses to store.

The remaining exposure is not the algorithm but the bytes it runs over: any
middleware that re-encodes the body before `AuthenticateWebhook` sees it will
break verification while the payload still looks valid.

---

## What cannot be reproduced in test

### ❌ A subscription charge that fails

**Verified impossible with the public Adyen test cards, 2026-09-09** — twice,
independently. The reasoning below is why, so you do not have to repeat it.

The blocked shape in test is the 402 `ChargeFailedException` body, and any
failure from a real card decline. A failed scheduled charge — `past_due`, a
populated `failureReason`, a non-zero `retryCount`, the
`subscription.charge_failed` webhook, and `payment_failed` after the last
retry — was observed in **production** between 2026-10-01 and 2026-10-08 (see
above), all with `"PaymentDetail not found"` (charges sent to Adyen's test
environment) rather than a decline. A real decline is unobserved, and it still
cannot be produced in test.

**Re-checked 2026-10-11:** the test tenant still has no `payment_failed`
subscription of its own. The list endpoint, called with the test key, also
returned live subscriptions — two of them `payment_failed` — because it had no
environment filter. Their payment methods report `environment: "live"`, which
is how to tell them apart. Plorea states that lists show only the key's
environment since 2026-10-13. They were not touched. So the recovery of a
`payment_failed` subscription (PATCH amount + `nextChargeAt`, `nextChargeAt`
alone, `resume`) remains unobserved in test.

Why it cannot be done:

1. Adyen triggers refusals **only** through `paymentMethod.holderName` (e.g.
   `NOT_ENOUGH_BALANCE`, `CARD_EXPIRED`) or
   `additionalData.RequestedTestAcquirerResponseCode`
   ([result codes](https://docs.adyen.com/development-resources/testing/result-codes)).
   Both are fields on the `/payments` request — which, for a stored card, is
   the **setup**. Empirically: the `NOT_ENOUGH_BALANCE` holder name refuses the
   setup verification itself, leaving `storedPaymentMethodId: null` and a
   `failed` method. There is no card to charge later.
2. Custom test cards do not help. Adyen states verbatim: *"If your goal is to
   test failure scenarios, there is no need to generate your own test card.
   Instead, refer to Testing result codes and refusal reasons"*
   ([create test cards](https://docs.adyen.com/development-resources/testing/create-test-cards)).
   Ranges minted in the Customer Area carry no decline behaviour.
3. Every card on Adyen's published list is symmetric-approve, and every one
   carries a **future** fixed expiry (03/2030, one 12/2030). There is no
   expired card to store-then-decline with.
4. Amount-based refusal triggering does not apply — that mechanism is
   in-person/terminal only, not ecommerce.
5. Plorea's scheduler charges the stored method server-side with no passthrough
   for either lever. The SDK controls only the amount.

**Unblocking requires Plorea**, either by provisioning a test card that stores
successfully and declines on a later charge, or by exposing
`RequestedTestAcquirerResponseCode` passthrough on
`POST subscriptions/{id}/charge`. Both have been requested.

Consequently: the fake's 402 stub is modelled from Plorea's documentation, not
from an observation; `past_due` and `payment_failed` are observed in
production. Write dunning code that
tolerates a shape slightly different from what the SDK models — branch on
`status`, and do not require `failureReason` to be present.

### ✅ A refused one-off payment — closed 2026-09-09

The payment-link path **is** reproducible, and was. Adyen refuses the card
`4000 0000 0000 0259` after a full 3DS2 challenge — not because it is an Adyen
test card (it is not; it is in Stripe's range and appears nowhere on Adyen's
published list) but precisely because Adyen does not recognise it. The hosted
pay page exposes only card number, expiry and CVC iframes, so the `holderName`
lever is unreachable there too.

Capture: `payment-status-refused.json`.
