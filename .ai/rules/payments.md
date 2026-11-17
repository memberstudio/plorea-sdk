# Payments

Field-tested behaviour of payment links, statuses, refunds and the pay page.
Do not "fix" these to match what the API documentation implies.

## Amounts

**Minor units (øre).** `Amount::nok(450000)` is 4 500,00 kr. There is no
major-unit constructor, on purpose.

## Statuses

- open = `created` | `pending` | `active`
- paid = `authorised` | `paid`. **`authorised` is the only success state ever
  observed**, in test and live. Live payment-link payments still read
  `authorised` + `AUTHORISATION` more than two days after payment (2026-10).
  `paid` has never been seen; `isPaid()` keeps it defensively. `isPaid()`
  means "authorised by Adyen", not "captured": the API gives no capture signal
  (see "Capture is automatic" below).
- **A refused payment reports `failed`, NOT `refused`** (captured 2026-09-09).
  `refused` is a string the API never returns; earlier docs in this repo wrongly
  used it, so any `is('refused')` written from them was dead code.
- `refund_requested` / `cancel_requested` appear immediately after
  `payments/refund` / `payments/cancel` and persist until the provider settles.
- **VERIFIED 2026-11-09 (test):** `refunded`, `refund_failed` and
  `cancelled` (a withdrawn link). Fixtures `payment-status-fully-refunded`,
  `payment-status-refund-failed`, `cancel-payment-link-withdrawn`.
- **UNOBSERVED:** `captured`, `paid`, and any chargeback status. Plorea has published no complete
  status enum. Do not model a state machine on strings nobody has seen.
- `expired` has **never** been observed live. Judge expiry from the pay-page
  endpoint's computed `expired` flag or the stored `expiresAt`, never the
  status string.

The status endpoint returns HTTP 200 for open never-paid links and 404 for
unknown references.

`webhookEventCode` / `webhookSuccess` / `lastWebhookAt` describe Plorea's
**inbound** Adyen webhook — not webhooks sent to your app. On a refusal they
carry `AUTHORISATION` + `false`, which is the only decline signal: there is no
`failureReason`-style field on the payment status shape.

## Refunds

**Settlement takes HOURS, not minutes** — >11h observed 2026-09-09 in test;
Adyen batches test refunds. `refund_requested` means *accepted*, never
pending-and-doomed.

Size polling loops in hours. An hour-long timeout reports a healthy refund as
failed, and an app that then reverses its books or tells the customer does real
damage.

There is **no per-refund status field** on a payment-link status. Pre-settlement
the only signal is the payment's top-level `status == refund_requested` plus the
`lastRefund*` group. Post-settlement status and keys are **UNOBSERVED** there.
Exception, VERIFIED 2026-10-19 (test): a subscription charge's status has a
`refunds[]` list with a per-refund `status`, `settledAt` and
`refundPspReference` (see below).

**`refundPspReference` is response-only.** It exists on the
`POST payments/refund` response and never on `payments/status`, whose
`lastRefundRequestPspReference` identifies the *request*, not the refund.
Persist the `Refund` DTO at refund time — provider support asks for that
identifier and no later poll can recover it.

Status-body keys verified identical across three independent captures
(2026-09-09): 29 keys, all read by `PaymentStatus`. **`lastRefundStatus` does
not exist** — a report that it did turned out to be a `jq` null-read of a
missing key. Bodies seen since 2026-10-06 (test) also carry `refusalReason`
and `refundedTotal` (minor units). Since API 0.31 (fixtures of 2026-11-09)
`PaymentStatus` types them, plus `refundable` (`Refundability`),
`settledChargeTotal`, `merchantOrgNr` and, on charges, `reason`,
`retryNumber` and `failureReason`. `settledBy`, `settledAt` and the
`settledCharges` items stay untyped in `$raw`: the spec does not list them.

`status()` takes an optional `tenantId` query. Another tenant's reference
answers `404` (VERIFIED 2026-11-09, test).

### `refundable` answers "can I refund now?" — VERIFIED 2026-11-09 (test)

`canRequestRefund()` reads `refundable.canRequest`. A fully refunded payment
answers `false` with `reason` "The whole payment has already been
refunded.". `remainingAmount` is what a refund may still take.
`mayStillFail` is Plorea's own warning: a payment settled to a sub-merchant
is refused with `409` when its balance account cannot be resolved. A
partially refunded payment kept `status: refund_requested` while
`refundStatus` read `partially_refunded`: read `refundStatus`, not `status`.

### Partial and full refunds on `authorised` — VERIFIED 2026-10-09 (test)

Run through a consuming app's real refund flow, on payment-link payments that
read `authorised`:

- **A partial refund works.** 751 kr of a 1 650 kr payment: `refund_requested`,
  `refundedTotal: 75100`, `lastRefundAmount: 75100`, `lastCancelReference:
  null`. It was **not** turned into a cancel. Before this, partial refunds were
  untested.
- **A full refund on `authorised` is a refund, not a cancel.** 899 kr:
  `refund_requested`, `refundedTotal` = the full amount, `lastCancelReference:
  null`.
- **Reported, not reconciled:** status reads 1–5 minutes later showed the
  top-level `status` as `authorised` with `webhookEventCode: AUTHORISATION`,
  and no CAPTURE or REFUND event. On 2026-09-09/19 the top-level status itself
  flipped to `refund_requested`. One run; re-check before relying on either.
  Detect a refund from the `lastRefund*` group / `refundedTotal` as well as
  the status string.

**Settlement is still UNOBSERVED** — the final status, `refundedTotal` after
settlement, and any REFUND success or failure signal. `refund_requested` means
accepted, nothing more. A consuming app that books the refund as final at
that point will show "refunded" even if Adyen later fails the refund and the
money stays captured. Keep the booking reversible, or mark it "requested".

**Scheduled subscription charges: refund works, cancel lies** — VERIFIED 2026-10-19 (test, one scheduled charge)

- `POST payments/refund` on a `{subscriptionId}-{chargeId}` reference was
  accepted (`refund_requested`) and settled 34 s later. The response adds
  `subscriptionId`, `chargeId`, `refundedTotal` and `refundStatus`.
- `GET payments/status` resolved the same scheduled-charge reference, with
  `platform: subscription`, `reason: scheduled_charge`, `refundedTotal`,
  `refundStatus` and a `refunds[]` list. The `lastRefund*` fields were
  **absent**. An older manual-charge capture had `lastRefund*` and no list.
  So read `PaymentStatus::$refunds` / `$refundedTotal` when present, and fall
  back to `lastRefund*`.
- **No `payment.refunded` webhook arrived** for that refund. Poll `status()`.
- **Changed in API 0.31:** cancel on a captured charge now answers `409`
  "Charge has been captured; use refund" (`PaymentAlreadyCapturedException`,
  VERIFIED 2026-11-09, test). The history below is kept.
- `POST payments/cancel` on the already charged charge was **not** refused
  with `409`, contrary to what Plorea stated. It answered `cancel_requested`.
  Adyen refused it (`webhookEventCode: CANCELLATION`, `webhookSuccess: false`),
  yet `status` and the `charges()` item both turned `cancelled` while the
  money stayed charged. Never cancel a charged subscription charge; refund it.
  `PaymentStatus::isCancellationRefused()` detects the refused cancel.
- Production record, 2026-10-11 (one charge): the same refund answered
  `{"error":"Payment not found"}`, by reference and by `pspReference`, and a
  cancel also failed. The charge was refunded in the Plorea portal. Production
  has not been re-tested since; if a refund is refused there, refund in the
  portal and record that refund locally against the charge (amount, portal
  reference, outcome) so no later refund path refunds it again.

## One reference can take two payments, and status can hold the wrong psp — VERIFIED 2026-10-17 (test)

Card via Adyen, pay-by-link, 10 NOK, webhooks read on the integrator's own
receiving server. Two separate traps, both silent on the wire.

**A paid link takes a second payment.** After the link is `authorised`,
reopening its URL shows the payment form again. There is no "already paid"
page, and the page only redirects once, right after success. A second payment
was authorised. Reproduced twice, on two separate links.

- Each payment sends its own `payment.authorised` (AUTHORISATION,
  `success: true`). `reference` and `paymentLinkId` are the same;
  **`pspReference` is different**.
- `GET payments/status/{reference}` keeps the **first** `pspReference`. Only
  `updatedAt` and `lastWebhookAt` move. No count, amount or psp of the second
  payment appears.
- A full refund targets the first psp (`paymentPspReference` = first). A second
  full refund failed with `422` "Refund amount exceeds original payment
  amount" (2026-10-17; since API 0.31 it is `400` with the amounts, thrown as
  `RefundAmountExceededException`, VERIFIED 2026-11-09): `refundedTotal` caps refunds per reference at the
  link amount. **The second payment cannot be refunded through the API.**

**Declined, then paid: status and refund point at the declined try.** First
try with the Adyen test card that is always refused (blocked, code 907), second
try with a good card, both on the same page:

- After the decline: `status: failed`, a `pspReference` (psp A) is already
  assigned to the declined try, `webhookSuccess: false`, `refusalReason` set
  (the 907 text). Its webhook is AUTHORISATION, `success: false`, psp A.
  The webhook `data` has exactly 12 keys (reference, orderId, status, provider,
  pspReference, paymentLinkId, paymentLinkUrl, amount, currency, environment,
  eventCode, success) and **no `refusalReason`**. That key exists only on the
  status endpoint.
- After the good try: webhook AUTHORISATION, `success: true`, psp B. Status
  reads `authorised`, `webhookSuccess: true`, `refusalReason: null`, but
  **`pspReference` is still psp A**.
- A full API refund was accepted as `refund_requested` with
  `paymentPspReference` = psp A, the try that never took money. Status then
  read `refund_requested` and `refundedTotal` = the full amount. Psp B can no
  longer be refunded through the API. Nothing on the wire signals the miss.
- No REFUND webhook arrived in about 19 minutes. That matches 2026-10-09, when
  no REFUND event arrived either; see above.

**Rules for code and docs:**

- Persist `data.pspReference` from every `payment.authorised` webhook, per
  payment, not per reference. Never use the status `pspReference` to identify
  the payment that took money.
- A second successful webhook psp on an already-paid reference is a double
  payment. Refund it by hand (portal or Plorea). Never auto-refund it through
  the API.
- Before an API refund, check whether the reference ever had a declined
  attempt before the paid one. If so, the refund targets the declined psp:
  handle by hand.
- Do not add a `pspReference` list, a payment count or a refund-by-psp option
  to the SDK. The API offers none. Asked of Plorea on 2026-10-17, not
  delivered: block a second payment on a paid link, make the status
  `pspReference` the successful payment, let a refund name a `pspReference`.
- Test notes: Adyen test CVC values (e.g. 123) do **not** decline on Plorea's
  page, and the page has no cardholder-name field, so Adyen's holder-name
  refusal trick is unavailable. The always-blocked test card works.

## Idempotency-Key on charge and refund — spec 0.36.0, UNOBSERVED

`subscriptions()->charge()` and `payments()->refund()` take `idempotencyKey:`,
sent as the `Idempotency-Key` header (max 128 chars; the SDK throws
`InvalidArgumentException` before sending an empty or longer key). Replay
(`replayed: true`) and the two 409s ("reused with different parameters", "still
in flight", both with `chargeId`) are **spec-documented, not observed**. Do not
write docs that call them verified. Charge without a key: the period is the
key. Refund without a key: every call is a new refund. Without a key the amount is
part of the default charge key (Stated by Plorea 2026-11-17): another amount is
a second charge. With an explicit key another amount is a 409, never a payment. Only these two routes take the
header; `payments/link` still has none.

## No idempotency on duplicate references

Creating twice gives two live, payable links. `firstOrCreate()` implements the
reuse/suffix strategy; an already-paid reference must fail loudly with
`PaymentAlreadyPaidException`. The check-then-create is not atomic — consuming
apps should wrap it in a per-reference lock if double submits are possible.

**The walk runs the whole suffix chain, not just up to the first reusable
link.** A superseded base reference stays `created` forever — nothing flips it
when the customer pays the `-1` link instead — so stopping at the first open
link would hand back a payable link for an invoice that was already settled
under a later suffix. Every suffix is probed until a 404 ends the chain; the
first reusable link found is held and returned only once the walk proves no
later suffix was paid. Cost is one extra status request per call, and
`PaymentAlreadyPaidException` can now carry the status of a *suffixed*
reference rather than only the base one.

## `merchantOrgNr` is contractually required

Stated by Plorea 2026-08-30. Always the invoice issuer's org nr: the client's
when the platform invoices on its behalf. **Refined 2026-11-17 (Stated by
Plorea):** it is the platform's own when the platform itself issues the invoice;
then the org nr must be registered under the sending tenant (else 404, in the
spec), and omitting it settles to the tenant's default store. Do not reword
docs back to "never the platform's". `store` / `balanceAccountId` are resolved
automatically and must not be sent.

The API does **not** enforce it (verified: a link without one still creates and
even gets a session), so **the SDK enforces it in `create()`** — a link that
cannot be paid out is worse than a loud failure.

`merchantOrgNr` / `merchantName` are **not** echoed on the create response.
They appear only on `pay/{id}`, which also gains a populated `partnerSplits`
once a merchant is attached.

First payment for a new org nr auto-starts KYC; payout is released on approval
(1–5 business days). Since API 0.31, `GET partners/merchants/{orgNr}` reads
KYC, store and card-method state, and `POST partners/merchants` starts
onboarding. See `partners-and-transactions.md`. The earlier "Invalid Store" / 422 at session time was
resolved by Plorea on 2026-08-30 (verified the same day: a retest link
on a fresh org nr created, and a session issued for it).

## `platform` goes on every request — 2026-09-15

Stated by Plorea. `platform` is **internal logging and reporting
only** — no functional effect on any endpoint. Send it on all calls, not just
payment-link creation.

`PloreaClient::post()` / `patch()` stamp it from `plorea.platform`, which has
**no default and must never gain one**. This is a public package: a default
would make every app that installs it report itself under a name it did not
choose, and Plorea's reporting would attribute that traffic to the wrong
integrator. Unset, the field is omitted entirely; each consuming app sets
`PLOREA_PLATFORM` to its own identifier. A value already in the payload wins,
which is what `PendingPaymentLink::platform()` relies on. `FakeClient` mirrors
this so a payload assertion that passes under the fake describes a real
request.

**Every verb, including reads.** A `GET` has no body, so it rides in the
query string: `payments/status/FIN-1?platform=...`. Plorea documented
`platform` as a body field and reads were deliberately left out at first. That
was reversed on 2026-09-15 — send it everywhere, since the field is
reporting-only and a read attributed to nobody is a gap in exactly the
reporting it exists for.

The cost is real and was accepted knowingly: **every read the SDK makes has a
different URL than it used to.** A consuming app that pins exact `GET` URLs in
its tests will break on upgrade. Stub on the path with a trailing wildcard
(`payments/status/FIN-1?*`), not on the bare URL. This repo's own suite had to
be rewritten that way — see `PlatformFieldTest` and the `?*` keys across
`tests/Feature/`.

One trap in that rewrite: a stub key must match every verb that hits the URL.
`subscriptions/sub_1` is both a `GET` (with a query) and a `PATCH` (without
one), so it needs `sub_1*`, not `sub_1?*`. And never widen a key past the
segment — `INV-1*` also swallows `INV-1-1`, which silently breaks the
firstOrCreate suffix walk.

It was **not** the cause of the refund/cancel `401`. That was a configuration
issue in the test environment, since resolved by Plorea. Do not re-litigate the
platform A/B.

## Capture is automatic — there is no capture API

Stated by Plorea 2026-09-15. Capture runs through AmendoPOS, typically minutes
after authorization. **Not observable:** no CAPTURE event has ever been seen.
Payments read `authorised` + `AUTHORISATION` 1–5 minutes later (test,
2026-10-09) and more than two days later (live, 2026-10). **A manual capture endpoint is on their roadmap and does
not exist today**, so do not add a `capture()` method or model a pending-capture
state. `authorised` is the terminal success state an integrator can observe —
which is already how `isPaid()` treats it.

## Embedded and native checkout

**Current state (2026-09-17): both surfaces work.** A browser Drop-in
authorises from a whitelisted origin, and a native iOS Drop-in authorises on a
payment session. The dated blocks below are how that was arrived at — read them
in order, and take the last one as the truth.

**2026-09-09 — blocked on a client key. (Superseded below.)**
`payByLink()->session()` (`POST payments/session`) is callable directly and
returns a live Adyen session — `pay.plorea.no` is just a Drop-in mounted on one.

But **`$session->clientKey` comes back `null`**, and lifting the key from the
hosted page's JS does not help: Adyen scopes client keys to an allowed-origins
list nobody else is on. The Drop-in mounts fine and *then* fails the
`/sessions/{id}/setup` preflight with CORS — late, and looking nothing like a
credential problem.

Needs Plorea to whitelist origins or issue a key. **No SDK change**: the DTO
exposes `clientKey` because the response has the field, not because it is
usable.

**Update 2026-09-15 — supported, gated on credentials.** Plorea confirmed the
flow is supported: on request they issue the integrator an Adyen client key
(test and live) and whitelist that integrator's origins, including
`http://localhost:*` for development (Plorea later said Adyen does not allow
`localhost`; see 2026-09-17). The key is issued out of band and lives
in the consuming app's environment — **never in this repo, and never a config
default here**. Nothing in the SDK changes until an origin-whitelisted session
has been mounted successfully and the shape is observed.

Native mobile is the same endpoint with one extra field: `channel` of `iOS` or
`Android` on `POST payments/session` makes the response carry the `clientKey`
the native Adyen SDK needs, and requires the app's bundle id / package name
whitelisted in Plorea's Adyen Customer Area. Today's working path needs none of
it: a WebView on the hosted pay page is `channel: "Web"` and already works. The
SDK sends no `channel` today — do not add one until an origin-whitelisted
session proves the shape.

**Update 2026-09-16 — built ahead of observation, deliberately.** The
"wait for the shape" rule above was overruled: native apps and web Drop-in were
being built at the same time, and the SDK had to be able to ask. What exists:

- `Enums\Channel` (`Web` / `iOS` / `Android`), sent as `channel` by
  `payByLink()->session(..., channel:)` and
  `paymentMethods()->setup()->channel()->session()`. **Omitted when not
  given** — a request without it is byte-identical to before, and Plorea
  treats it as `Web`. Never default it.
- `plorea.adyen_client_key` (`PLOREA_ADYEN_CLIENT_KEY`), **no default**, same reasoning as
  `platform`. Both session DTOs take the response's `clientKey` first and fall
  back to the configured one; `environment` falls back to
  `plorea.environment`. `raw` still holds the response untouched, so the
  fallback never hides what Plorea sent.
- Both session DTOs are `JsonSerializable` to `toCheckout()` —
  `sessionId`, `sessionData`, `clientKey`, `environment`. `raw` carries
  tenant, shopper reference and customer id; a consuming app's
  `response()->json($session)` must never ship those to a browser or an app.
  Do not widen `toCheckout()` without that in mind.
- `PaymentSession` reads `sessionId`/`sessionData` first, then Adyen's
  `id`/`data`. Plorea's own pay page does the same (2026-09-14, after it
  logged the response keys to debug). `PaymentMethodSession` reads only
  `sessionId`/`sessionData`: its response also carries a payment method id,
  which must never become a session id. No session id throws a
  `PloreaException`. An empty id must never reach Drop-in. The message names
  only the fields looked for, never the response keys: keys can hold
  customer data, and the message ends up in logs.

**Update 2026-09-17, morning — probed against Plorea test. (Card setup is
superseded below; the rest still holds.)** Both session endpoints
accept any `channel` (unknown strings and an integer included) and none of it
changes the response: `payments/session` answers `clientKey: null` for native
channels, and `payment-methods/setup/session` has no `clientKey` key at all.
Native support is **not live in test** yet at this point. Consequences for this
repo:

- **Keep sending `channel`.** It is ignored, not rejected, so the SDK is ready
  when Plorea's side lands. Do not add a default. (Card setup now reads it —
  see below.)
- **The fake is never more generous than Plorea**; a consuming app's test
  must see the same fallback it will get in production. (Superseded below.)
- **`payments/session` rejected a non-http(s) `returnUrl`** with `400`
  (`returnUrl must be a valid http(s) URL`). (Lifted the same day, below.)
- **`plorea.adyen_client_key` must match `plorea.environment`.** A key whose
  prefix is not `{environment}_` throws a `PloreaException` when a session
  resolves it, because Adyen fails that mismatch late, inside Drop-in.

**Later on 2026-09-17 — Plorea's native rollout, re-probed.** Card setup now
validates `channel` (case-sensitive, `400` otherwise), echoes it
(`PaymentMethodSession::$channel`) and returns a `clientKey` for every
channel, `Web` included — a different key from the web key Plorea issued out of
band. `payments/session` still ignores `channel` and returns `clientKey: null`.
Both endpoints now accept a custom-scheme `returnUrl`, so the rejection above
is history. Plorea does not whitelist `localhost`. The fake mirrors all of it:
card setup returns `test_FAKE_CLIENT_KEY` and the channel, payments return no
key. Re-probe (`vendor/bin/testbench plorea:probe --app-return-url`) before
changing either half.

**Prefer the response's key** — confirmed 2026-09-17 by replaying Adyen's
`/sessions/{id}/setup` preflight. Adyen enforces allowed origins **per key and
only when an `Origin` header is present**: with no `Origin` (a native SDK) two
different keys both answered `200`, while from a browser origin only the key
the session returned was accepted. A native app therefore works with a key
whose origins are unset, and a web Drop-in does not. Never conclude from a
working app that the key is right for the web.
`plorea.adyen_client_key` is the fallback, not the truth.

**Both surfaces verified 2026-09-17, evening.** A browser Drop-in (Adyen Web
5.71.0) mounted on a payment session from a whitelisted origin, using the key
the setup session returned, authorised end to end and reported back. A native
iOS Drop-in (Adyen 5.20.2, `Environment.test`) authorised a payment session
using the configured key, with no origin or key error anywhere. Because Plorea
does not set `authenticationData.threeDSRequestData.nativeThreeDS`, a 3-D
Secure challenge on a native session arrives as a browser redirect and returns
through the app's `returnUrl` — handle the redirect, not just the native
challenge.

**2026-09-19 — `payments/session` now matches card setup, re-probed.** It now behaves like
card setup: `channel` validated (case-sensitive, `400` otherwise), echoed
(`PaymentSession::$channel`, `Web` when none is sent), and a `clientKey`
returned for every channel — the same key card setup returns. This supersedes
every "`payments/session` ignores `channel` / returns `clientKey: null`" line
above. The fake mirrors it: both endpoints return `test_FAKE_CLIENT_KEY` and
the channel. **The configured-key fallback stays** — it is what the DTO does
when a response has no key, and `payment-session-native.json` pins it. The bare
domain is whitelisted on the returned key; `localhost` is still not.

**Stated by Plorea 2026-09-18, not observed — do not model before it is:**
`nativeThreeDS: "preferred"` on native sessions and `refusalReason` on
`payments/status` (an upcoming deploy); Adyen does not enforce app ids on
native calls; customers' own domains go through a whitelisted wildcard
subdomain, with no origin-registration API planned.
2026-11-17 (Stated by Plorea): a self-service route `POST
/v1/self-service/allowed-origins` exists, Plorea-approved, https only, no path,
no wildcard. It is NOT in spec 0.39.0: add no SDK method until it is.

**Only use a client key issued for your origins — or the one the session
returns.** Client keys are origin-scoped. The hosted pay page mounts its
Drop-in with a key of its own (observed 2026-09-19), registered for
`pay.plorea.no`, so it answers `403` from any consuming app's web origin. Never
configure that one.

**Refund and cancel work again — VERIFIED 2026-09-19.** Plorea reported the
`401` of 2026-09-10/11 resolved on 2026-09-18. A fresh payment
refunded to `refund_requested`; the originally failing payment cancelled to
`cancel_requested`.

Still **UNOBSERVED**: an Android Drop-in on a device, a live client key, and a
live `environment` value.

## The API key sets the environment — stated by Plorea, 2026-10-13

A `plr_test_` key reaches test, a `plr_live_` key reaches live. An
`X-Environment` that does not match the key returns `403`
(`AuthenticationException`); an ID from the other environment returns `404`
(observed in production 2026-10-13). The SDK still sends the header from
`plorea.environment` (default `test`), so a live key needs
`PLOREA_ENVIRONMENT=live`. **Do not stop sending the header**, and do not guess
the environment from the key prefix without a maintainer decision.

## A refund without `X-Environment` hits LIVE credentials — 2026-09-10

Superseded as stated by Plorea on 2026-10-13: a missing header now uses the
key's environment. Not re-tested on refund. The section below is the history.

`POST payments/refund` sent without the `X-Environment` header routes to
Plorea's **live** Adyen credentials and answers a bare `401` with
`errorType: "security"`. Nothing in the body hints that environment routing is
the problem, so it reads as a bad API key and sends you hunting the wrong bug.

`PloreaClient::request()` sets the header on every request from one place, so
no call through the SDK can hit it — **do not move that header to individual
resources.** The trap is for raw `curl` reproductions of an SDK request.
`test_it_requests_a_refund` pins it.

## Cancel in API 0.31: withdraw a link, refuse a capture — VERIFIED 2026-11-09 (test)

- **Unpaid link:** `payments/cancel` withdraws it. The body is `{status:
  "cancelled", reference, paymentLinkId, orderId, amount, currency,
  cancelledAt, environment}`; `isLinkWithdrawn()` is true. A second cancel
  answers the same with `alreadyCancelled: true`.
- After that, `GET pay/{id}` answers `410` and `payments/session` answers
  `400`, both with `cancelledAt`. Both throw
  `PaymentLinkCancelledException`. Fixtures `pay-page-cancelled`,
  `payment-session-link-cancelled`.
- **Captured payment or charge:** `409`, `PaymentAlreadyCapturedException`.
  The messages differ: "Payment has been captured; use /payments/refund" and
  "Charge has been captured; use refund". Match on the class, never on the
  message. The body carries `status` (`authorised`), read through
  `paymentStatus()`. The SDK routes a 409 to this class only when the
  message also contains "captured": the unobserved balance-account 409 may
  carry the same fields. Likewise a withdrawn link needs a string
  `cancelledAt`, not just the key.
- **Refund over the remaining amount:** `400` (was `422`) with
  `originalAmount`, `alreadyRefunded`, `requestedAmount`, `remainingAmount`
  and `currency`: `RefundAmountExceededException`. Fixture
  `refund-amount-exceeded`. The `422` split body and the `409`
  balance-account body in the spec are **UNOBSERVED**; they fall through to
  the generic exceptions.
- `refund()` takes an optional `tenantId` in the body.
