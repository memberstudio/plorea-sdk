# Changelog

All notable changes to `memberflow/plorea` will be documented in this file.

## v0.8.0 - 2026-12-07

### Added

- `subscriptions()->charge()` takes `idempotencyKey:` (sent as the
  `Idempotency-Key` header) and `allowEarlyCharge:` (sent as
  `allowEarlyCharge: true`). Both are off by default: a call without them
  sends exactly what it sent before. Neither is captured against Plorea yet.
- `payments()->refund()` takes `idempotencyKey:` too. Per the spec, a refund
  without a key is new on every call. Not captured.
- Both methods check the key before they send anything: 1 to 128 printable
  ASCII characters without spaces (the spec's limit is 128). Otherwise they
  throw `InvalidArgumentException`.
- `RecordedRequest::$headers` and `header()`, so a test can assert the key.
- `subscriptions()->settleCharge($subscriptionId, $chargeId, $paymentReference)`:
  `POST subscriptions/{id}/charges/{chargeId}/settle` with `paymentId`, for a
  failed charge the customer paid elsewhere (OpenAPI 0.32.0, unobserved). The
  response is returned as an array. `Plorea::fake()` answers the route.
- Docs: the 2026-11-30 contract on 0 kr periods (`skipped_zero`, and the
  `pending` bug until Plorea's fix), which period a manual charge pays, the
  charge lock's scope, the three opt-in subscription webhooks, and
  "Authentication required".
- Docs: Plorea's answers of 2026-12-02 and 2026-12-04 — `reactivate()` does
  not apply to `payment_failed` (recover with `settleCharge()` or PATCH), a manual charge on a failed period answers the first
  `402`, the early-charge `409` is on in TEST only, the three opt-in events are on, and the
  `failurePolicy`/`periodOverrides`/no-show proposals, marked as not built.

### Changed

- **Breaking for custom clients:** `Contracts\Client::post()` has a third
  parameter, `array $headers = []`. A class that implements `Client`, or
  overrides `FakeClient::post()`, must add it. Callers are not affected.
- **Breaking for subclasses:** a class that overrides
  `SubscriptionResource::charge()` must add the two new parameters.
  A class that overrides `PaymentResource::refund()` must add
  `?string $idempotencyKey = null`.
- `PloreaClient::post()` refuses an extra header that names one the client
  sets itself (`Authorization`, `X-Environment`, `Content-Type`, `Accept`).
- A transport error redacts `Idempotency-Key` from the wrapped request.

- API 0.31: `Plorea::transactions()` with `list()` and `all()` (cursor
  paging, `limit` 1–1000), returning `Transaction` and `TransactionPage`.
- `PaymentStatus::$refusalReason`, `$refundable` (the new `Refundability`),
  `$settledChargeTotal`, `$merchantOrgNr`, `$reason`, `$retryNumber`,
  `$failureReason` and `canRequestRefund()`.
- `PaymentCancellation::$paymentLinkId`, `$orderId`, `$amount`,
  `$cancelledAt`, `$alreadyCancelled` and `isLinkWithdrawn()`.
- `Refund::$splits`, `$splitsSource`, `$adyenStatus`;
  `PaymentRefund::$eventCode` and `isFailed()`.
- `payments()->status()` and `refund()` take an optional `$tenantId`.
- `RefundAmountExceededException` (400), `PaymentLinkCancelledException`
  (400/410), `PaymentAlreadyCapturedException` (409 on cancel) and
  `MerchantOnboardedByAnotherPartnerException` (409 on
  `merchants()->onboarding()->start()`, captured live).
- The webhook middleware accepts `X-Plorea-Signature-Next` during a secret
  rotation.
- `Plorea::fake()` answers the transaction route. Captured merchant fixtures
  use the released v0.7.0 merchant API and its live-only onboarding guard.
- MCP: the new `PaymentStatus` fields and `Refundability` are classified for
  masking. Four new field notes: `refund-amount-exceeded`, `cancel-captured`,
  `payment-link-withdrawn`, `merchant-not-ready`.

### Plorea API behaviour (API 0.31, verified 2026-11-09)

- A refund over the remaining amount is now `400` with the amounts (was
  `422`).
- Cancel on an unpaid link withdraws it. Cancel on a captured payment or
  charge is `409` (before, Adyen refused it and the status still read
  `cancelled`).
- `refunded`, `refund_failed` and `cancelled` are now observed statuses.
- The `Idempotency-Key` header did not work in test: three charges with one
  key made three charges. The SDK sends it only when you pass a key.
- `trialDays`, `billingAnchor` and `proration` were ignored in test. The SDK
  does not send them.
- A payment link with a `shopperReference` gets Adyen error `702` on its
  session.
- Transaction rows for subscription charges appear (the spec says they do
  not), and their status can be stale.
- A live subscription for a merchant without a store was never charged.
- The spec lists more `payment.*` webhook types; all raise
  `PaymentStatusUpdated`. None of the new ones is captured.

### Docs (Plorea field notes, 2026-11-17)

- `merchantOrgNr` is the platform's own only when the platform issues the
  invoice. Without it, the payment settles to the tenant's default store
  (stated by Plorea).
- A varying amount on a fixed schedule is `Subscription`. There is no safe
  pattern yet for charging it by hand: the scheduler question is open.
- Self-service allowed origins, wallets, and the spec's revive and settle
  routes, each marked with its evidence level.

## v0.7.0 - 2026-11-19

### Added

- `Plorea::merchants()` for partner merchant listing with tenant and cursor
  paging, read-only current KYC status, and explicit onboarding through
  `onboarding($merchantOrgNr, $email)->start()`. Building a request sends
  nothing; `start()` requires explicit live configuration and can start real
  verification, send email and order card methods. Poll with `status()`, not
  repeated POSTs.
- Typed `Merchant`, `MerchantPage`, `MerchantKyc` and `MerchantKycProblem`
  responses, plus fake defaults. KYC reads only `steps.kyc`, never stale
  stored `kycStatus`. Partial onboarding steps, deferred KYC and unknown
  provider codes are preserved. Based on OpenAPI 0.39.0 and verified with
  fake responses only; no live onboarding was started for this release.
- A read-only MCP server for coding agents: `php artisan mcp:start plorea`.
  It needs `laravel/mcp` (now under `suggest`) and stays off until
  `PLOREA_MCP_ENABLED=true`. Two tools: `check-setup` checks the configuration
  against the going-live list, with an optional read-only ping, and never
  prints a configured value; `field-note` returns the field-tested notes for
  an HTTP status, an exception class or a keyword. See `docs/mcp.md`.
- MCP `lookup` tool: reads a payment, a payment link, a subscription, its
  charges or a payment method with one GET request. Personal data is masked
  as `****` through a per-DTO allowlist (`PLOREA_MCP_MASK`, default `true`),
  and live reads are refused unless `PLOREA_MCP_ALLOW_LIVE=true`.
- MCP `send-test-webhook` tool: signs a fake `payment.authorised`,
  `payment.failed`, `subscription.charge_succeeded` or
  `subscription.charge_failed` event and sends it through the app's own
  webhook route inside PHP, so the real signature check and the app's
  listeners run. Nothing goes over the network. It refuses in production and
  in live.

### Fixed

- `subscriptions()->forExternalId()` now retains only exact `externalId`
  matches, including when `tenantId` is supplied. This also prevents
  `needingAttention()` from returning another customer's subscriptions when
  the API ignores the external-ID filter.

### Documentation

- Replace obsolete advice that no KYC API exists with read-only merchant
  status and explicit onboarding guidance, including live-only access,
  ambiguous `404` responses, ownership conflicts and repeat-POST effects.
- Record billing-day changes and `payment_failed` recovery findings already
  merged since v0.6.1.

## v0.6.1 - 2026-10-20

### Fixed

- `trialUntil()` sends `trialEndsAt` in UTC with `Z`
  (`2026-09-01T00:00:00.000Z`), the same as `nextChargeAt`. Before, it sent the
  date's own offset.

### Plorea API behaviour (stated by Plorea 2026-10-20)

- The late trial-end charge came from create: Plorea stored `trialEndsAt` as
  sent, with its offset, and the scheduler compared it as text against UTC. A
  minimum wait of 15 minutes after create also applied. Fixed on create; PATCH
  was already correct.
- All dates now come back in UTC (`2026-10-19T12:02:42.000Z`). A date without
  an offset, or a date that does not exist (30 February), gives `400`.
- `currentPeriodEnd` is null until the first charge, and `GET /subscriptions`
  now returns it too.
- OpenAPI 0.14.0 replaces 0.13.0, which had a format error. The SDK is
  hand-written and was not affected.

## v0.6.0 - 2026-10-19

### Added

- Subscription-charge refunds. Verified on one scheduled charge in test on
  2026-10-19: `payments()->refund()` on a `{subscriptionId}-{chargeId}`
  reference is accepted and settles, and `payments()->status()` resolves the
  reference.
- `PaymentStatus::$subscriptionId`, `$chargeId`, `$refundedTotal`,
  `$refundStatus`, `$refunds` (a list of the new `PaymentRefund`) and the
  `$cancelStatus`, `$cancelReference`, `$cancelPspReference` and
  `$cancelRequestedAt` group. On a subscription charge in test the
  `lastRefund*` fields were absent. Read `$refunds` and `$refundedTotal` when
  present, and fall back to `lastRefund*`.
- `PaymentStatus::isSubscriptionCharge()` (true when Plorea sends both
  `subscriptionId` and `chargeId`) and `isCancellationRefused()`.
- `Refund::$subscriptionId`, `$chargeId`, `$refundedTotal`, `$refundStatus`
  and `PaymentCancellation::$subscriptionId`, `$chargeId`.

### Plorea API behaviour (2026-10-19, test)

- A cancel on a charged subscription charge is not refused with `409`. Adyen
  refuses it, but the charge still reads `cancelled` and the money stays
  charged. Never cancel a charged subscription charge; refund it.
- No `payment.refunded` webhook arrived for a subscription-charge refund.
  Poll `status()`.
- Reported to Plorea. In production, a refund on one scheduled charge
  answered "Payment not found" on 2026-10-11. Production has not been
  retested.

## v0.5.0 - 2026-10-14

### Added

- `Subscription::$environment` (`test` or `live`). Plorea added `environment`
  to `GET` responses for subscriptions on 2026-10-13. It is `null` on older
  responses. `PaymentMethod`, `PaymentStatus` and `PaymentLink` already map it.
- `Subscription::$currentPeriodEnd`, the end of the period the last charge paid
  for. Verified in test on 2026-10-14: equal to `nextChargeAt` on active,
  charged subscriptions, and `null` on trialing and canceled ones.
- `PaymentMethod` card fields from 2026-10-14: `$last4`, `$brand`,
  `$expiryMonth`, `$expiryYear`, `$fundingSource`, `$walletType`, `$isToken`,
  `$tokenLast4`, `$physicalCardLast4`, `$physicalCardExpiryMonth` and
  `$physicalCardExpiryYear`. Show the `physicalCard*` fields to the customer.
  Verified in test on 2026-10-14. Older methods can have `null` here.
- `PendingSubscriptionUpdate::allowEarlyCharge()`. A new `nextChargeAt` inside a
  paid period is refused with `409` and `paidUntil`, thrown as the new
  `NextChargeInPaidPeriodException` with `paidUntil()`. A `409` without
  `paidUntil` stays a plain `RequestException`. Stated by Plorea 2026-10-14.
- `PaymentMethodCancellation::$adyenTokenDisabled`. Stated by Plorea
  2026-10-14, test only.
- `$reason` and `isManualCharge()` on `SubscriptionChargeSucceeded` and
  `SubscriptionChargeFailed`. Stated by Plorea 2026-10-14: a manual charge sends
  these events with `reason: "manual_charge"`. The dispatch is unchanged.

### Plorea API change (2026-10-13)

The API key now sets the environment: a `plr_test_` key reaches test, a
`plr_live_` key reaches live. An `X-Environment` that does not match the key
returns `403` (`AuthenticationException`). Without the header, Plorea uses the
key's environment. An ID from the other environment returns `404`. Lists show
only the key's environment. Stated by Plorea; the `404` and the live
`environment` value were observed in production the same day.

The SDK still sends `X-Environment` from `PLOREA_ENVIRONMENT`, which defaults
to `test`. **With a live key, set `PLOREA_ENVIRONMENT=live`, or every call
returns `403`.**

### Docs

No behaviour changes. Docs, rules and docblocks record field findings from
2026-10-06 to 2026-10-09, not covered by v0.4.0:

- `PaymentStatus::isPaid()` means "authorised by Adyen". `authorised` is the
  only success status ever observed; `paid` never has been. Capture is not
  observable through the API.
- A partial or full refund on an `authorised` payment stays a refund, not a
  cancel (test, 2026-10-09). `refund_requested` means accepted, not settled.
- Live `subscription.*` webhooks arrived at the test URL, labelled
  `environment: "test"`, until 2026-10-09. The `subscription.charge_failed`
  deliveries from v0.3.11 were live events, not test events. Plorea states
  the routing is fixed; not yet verified. Keep polling `needingAttention()`.
- One `subscription.charge_failed` arrives per failed attempt, the last one
  included (`retryCount` 1, 2, 3; production, 2026-10-01 to 2026-10-08).
- `charges()` is not reliably newest first. Sort by `createdAt`.
- In production, the first charge of a no-trial subscription came 15–25
  minutes after create, on the scheduler's next run.
- Incident, fixed 2026-10-09: every live scheduled charge failed with
  "PaymentDetail not found" from 2026-10-01 to 2026-10-09. Per Plorea, the
  scheduler charged live subscriptions against Adyen's test environment.
- A retry reset by Plorea sets `retryCount` 0 and moves the billing anchor to
  the new charge time (observed live). The API has no call for it.
- Plorea may pause subscriptions while they debug (per Plorea).
- `paymentMethods()->delete()` does not deactivate the stored card at Adyen
  today (per Plorea). Once Plorea changes that, deleting one of two methods
  sharing a `storedPaymentMethodId` may break the other.
- Trial end is charged in test, about 22 minutes late (2026-10-11). The
  scheduler first moved `nextChargeAt` 17 minutes forward without a charge,
  and the next period follows the delay. Read `nextChargeAt` back.
- The subscription list with the test key also returns live subscriptions.
  Check the payment method's `environment` before a write in an experiment.

### Changed

- The fixture `payment-status-paid.json` is now `payment-status-authorised.json`
  (test-only; its content is unchanged).

## v0.4.0 - 2026-10-11

### Breaking

- **Breaking for tests and direct callers:** a session response with no
  session id now throws `PloreaException`, both from the resources and from
  `PaymentSession::fromArray()` / `PaymentMethodSession::fromArray()`. Before,
  it gave an empty `sessionId`, which failed late, inside Drop-in. A custom
  `Plorea::fake()` stub for `payments/session` or
  `payment-methods/setup/session` must now include `sessionId`. The default
  fakes already do.

### Changed

- Docs: unverified subscription behaviours are now marked. A moved `nextChargeAt`
  on an `active`, already-charged subscription (plain PATCH, or pause then
  resume) is stored but has never been charged (open question, test 4-5
  October 2026). Leaving `payment_failed` is untested by PATCH, `resume()` and
  `reactivate()`. Changing `amount` and `nextChargeAt` together is unverified.
  The retry policy (three attempts about 24 hours apart, then `payment_failed`)
  is observed in production, not confirmed by Plorea. A retry charges the amount
  held when it runs (stated by Plorea). No-trial billing at once is seen in
  production, not in test. Docblocks no longer say that `reactivate()` resumes
  a `payment_failed` subscription.
- Docs: a refund and a cancel on one scheduled subscription charge failed in
  production with `Payment not found`, by reference and by `pspReference`
  (2026-10-11). Refund such a charge in the Plorea portal and record it in
  your own system. Whether every scheduled charge behaves this way is open.
- `PaymentSession` also reads Adyen's own field names, `id` and `data`, when
  `sessionId` or `sessionData` is missing or empty. Plorea's pay page reads
  both (2026-09-14). `PaymentMethodSession` does not: a card-setup response
  also carries a payment method id.
- `PaymentLink` also reads `orgNr`, `invoiceUrl` and `status: "expired"`,
  the other names Plorea's pay page accepts. An empty value counts as
  missing, so it does not hide the other name. `expired` is true when either
  `expired` is true or `status` is `expired`.

## v0.3.11 - 2026-10-07

### Added

- `Events\SubscriptionChargeFailed` for the `subscription.charge_failed`
  webhook: `subscriptionId`, `chargeId`, `reference`, `externalId`,
  `failureReason`, `retryCount`, `payload`, `eventId`, `type`. It does not
  also raise `PaymentStatusUpdated`.

Plorea had said a failed scheduler charge emits nothing, and the type is not in
their catalogue, but three deliveries were captured in the test environment on
2026-10-01 and 2026-10-06 (`failureReason` "PaymentDetail not found",
`retryCount` 1), with a golden fixture. Keep polling `needingAttention()`:
deliveries are never redelivered.

## v0.3.10 - 2026-10-06

### Added

- `Plorea::paymentMethods()->delete($id)` cancels a stored payment method and
  returns a `PaymentMethodCancellation` (`status`, `previousStatus`,
  `alreadyCancelled`, `cancelledAt`). A repeat call succeeds with
  `alreadyCancelled`.
- `PaymentMethodInUseException` (extends `ValidationException`) when
  subscriptions, trialing ones included, still use the method;
  `activeSubscriptionIds()` and `activeSubscriptions()` list them.
- `PaymentMethod::isCancelled()`.
- `Client::delete()`. **Custom `Client` implementations must add it.**
- The fake answers `DELETE payment-methods/{id}`, and reads the method back
  as `cancelled` afterwards.

Captured in the test environment 2026-10-06, with golden fixtures.

## v0.3.9 - 2026-10-02

### Added

- Native subscription `pause()` and `resume($id, $nextChargeAt)`, plus fluent
  `pause()` / `resumeAt()` / `nextChargeAt()` updates. Dates are sent in UTC.
- `Subscription::isPaused()`; intentional pauses are excluded from overdue checks
  and `needingAttention()`. Existing debt must remain tracked by the application.

Captured in the test environment 2026-10-01, with golden fixtures. A charge
after resume has not yet been observed; see `docs/api-behaviour.md`.

## v0.3.8 - 2026-10-01

### Added

- **`Subscription::isPastDue()`** for the `past_due` status, captured from
  production: a failed scheduled charge turns the subscription `past_due`,
  sets `retryCount` and `failureReason`, and moves `nextChargeAt` to the retry.

### Changed

- **`subscriptions()->needingAttention()` now also returns `past_due`
  subscriptions.** Before, it missed them: their `nextChargeAt` is the retry,
  so they are never overdue.

## v0.3.7 - 2026-09-30

### Changed

- **`paymentMethods()->setup(...)->merchant($orgNr, $name)` is now also sent
  by the hosted `create()`**, not only by the Drop-in session, as Plorea
  confirmed the hosted endpoint accepts it. Calls without `merchant()` send
  nothing new.

## v0.3.6 - 2026-09-30

### Added

- **`paymentMethods()->setup(...)->merchant($orgNr, $name)`** now also sends
  `merchantName` on the Drop-in card setup session, as Plorea asked. The name
  is optional; `merchant($orgNr)` keeps working unchanged.

## v0.3.5 - 2026-09-29

### Added

- **`paymentMethods()->setup(...)->merchant($orgNr)`** sends `merchantOrgNr`
  on the Drop-in card setup session, so the 3D Secure challenge shows the
  company the card is saved for instead of the platform. The hosted `create()`
  flow does not send it. Nothing breaks: without `merchant()`, nothing new is
  sent.

## v0.3.4 - 2026-09-28

### Fixed

- **The fake now sends `merchantOrgNr: null`** on reads of a subscription
  created without a merchant, instead of leaving the key out, matching the API
  since 2026-09-22.
- **The Boost guideline no longer says reads omit `merchantOrgNr`.** It has
  been returned by `find()` and the list since v0.3.3.

## v0.3.3 - 2026-09-22

Plorea now returns `merchantOrgNr` when a subscription is read, verified
against the test environment the day it shipped. No code change was needed to
read it: `Subscription::$merchantOrgNr` was already hydrated from any
response. Nothing breaks.

### Changed

- **`find()` and `forExternalId()` now carry `Subscription::$merchantOrgNr`**
  for a subscription created with a merchant. The charge history carries it on
  its envelope only; `charges()` still returns just the items.
- **`Plorea::fake()` echoes the organisation number on reads** of a
  subscription it created with one, as the API does. A test that asserted
  null on a read after `->merchant()` will now see the number.
- Docs, rules and the subscriptions skill describe the new read behaviour.
  Storing the organisation number on your own record is still recommended.

## v0.3.2 - 2026-09-21

Subscriptions can name the company that receives the money, verified against
Plorea's test environment the day Plorea shipped it. Nothing breaks:
`Subscription::$merchantOrgNr` is appended with a null default.

### Added

- **`PendingSubscription::merchant(orgNr, name, email)`**: sends
  `merchantOrgNr`, `merchantName` and `merchantEmail` on create, so every
  charge on the subscription is settled to that company. An organisation
  number that is not nine digits is a `ValidationException`.
- **`Subscription::$merchantOrgNr`**, populated from the create response.
  Plorea does not return it from `find()`, the list or `charges()`, so it is
  null on reads — persist it when you create. `Plorea::fake()` mirrors this.

### Changed

- **Docs no longer suggest answering `500` to get a webhook redelivered.**
  Plorea states that failed deliveries are not retried. The go-live checklist
  and skill now also cover one webhook URL per environment, a possibly shared
  signing secret, and onboarding a company to KYC before its first charge.

## v0.3.1 - 2026-09-19

Follows `payments/session` as it behaves since 2026-09-19, re-probed against
Plorea's test environment, and adds a Boost skill for recurring billing.
Nothing breaks: `PaymentSession::$channel` is appended with a null default and
`toCheckout()` is unchanged.

### Added

- **Boost skill `plorea-subscriptions`**: the lifecycle around recurring
  billing rather than the individual calls — storing the card first, guarding
  against a duplicate start, granting access on the first authorised charge
  instead of on `create()`, trials as delayed starts, the reconciliation job
  that is the only way to see a failed charge, changing card or price, and
  cancelling. `plorea-payments` and the core guideline point to it.
- **`PaymentSession::$channel`**, the channel Plorea opened the session for.
  Since 2026-09-19 `payments/session` answers like card setup: it validates
  `channel` (`400` for anything but `Web`, `iOS`, `Android`), echoes it, and
  returns a `clientKey` for every channel. `plorea.adyen_client_key` is now a
  fallback on both endpoints.

### Changed

- **`Plorea::fake()` returns a client key and the channel from
  `payments/session`**, mirroring Plorea. A test that asserted the configured
  key on a faked payment session now sees `test_FAKE_CLIENT_KEY`; stub the
  response without a key to exercise the fallback.

## v0.3.0 - 2026-09-18

Embedded and native checkout. Both surfaces were verified end to end against
Plorea's test environment before release: a browser Drop-in authorising from a
whitelisted origin, and a native iOS Drop-in authorising a payment and storing
a card on a device.

### Breaking

- **`PaymentSession` and `PaymentMethodSession` serialize to `toCheckout()`.**
  They implement `JsonSerializable`, so `response()->json($session)` sends the
  four checkout fields instead of every public property, including `raw` with
  tenant, shopper reference and customer id. Code that relied on the old JSON
  shape should read the properties directly. This is deliberate: the old shape
  leaked identifiers to whatever the response was handed to.

### Added

- **Native checkout: `Enums\Channel`.** `payByLink()->session()` takes an
  optional `$channel`, and `paymentMethods()->setup()` gains `channel()` for its
  Drop-in session. `Channel::IOS` / `Channel::Android` open a session for
  Adyen's native SDKs. Nothing is sent unless a channel is given, so existing
  calls are unchanged. `PaymentMethodSession::$channel` holds the channel Plorea
  echoes. In Plorea's test environment (2026-09-17) card setup honours
  `channel` and returns a client key; payments still ignore it.
- **`plorea.adyen_client_key` (`PLOREA_ADYEN_CLIENT_KEY`)** for the Adyen client key
  Plorea issues for embedded Drop-in. `PaymentSession::$clientKey` and the new
  `PaymentMethodSession::$clientKey` use the response's key first and fall
  back to it. `environment` falls back to `plorea.environment`. A key whose
  `test_` / `live_` prefix does not match `plorea.environment` throws a
  `PloreaException` instead of failing later inside Drop-in.
- **`toCheckout()` on both session DTOs**, returning `sessionId`,
  `sessionData`, `clientKey` and `environment`.
- Guides: [Embedded and native checkout](docs/checkout.md) and
  [Going live](docs/going-live.md). Boost skills: `plorea-checkout` and
  `plorea-go-live`.

### Changed

- The fake mirrors Plorea's test environment on 2026-09-17: card setup
  sessions return a client key and echo the channel, payment sessions return no
  key.
- Both surfaces are now observed rather than assumed: a browser Drop-in
  authorises from a whitelisted origin, and an iOS Drop-in authorises on a
  payment session using the configured key. See
  [Verified API behaviour](docs/api-behaviour.md).
- **The example merchant org number in the documentation changed** from a real,
  registered number to `999999999`. The old one passed the mod-11 check because
  it was genuinely assigned — to a company on the provider's side — and
  `merchantOrgNr` is the invoice issuer, the field payouts route on. Nothing in
  the package read it, so this affects copied examples only.

## v0.2.1 - 2026-09-10

### Added

- **Webhook events carry the delivery's identity.** `PaymentStatusUpdated`,
  `SubscriptionChargeSucceeded` and `WebhookReceived` now expose `$eventId`
  and `$type`, so consumers can deduplicate and branch without reaching into
  `$payload`. Both are appended to the constructors with null defaults, so
  existing positional construction is unaffected.
- **Deduplicate on `$event->eventId`, not on the `x-plorea-event-id` header.**
  The signature is computed over the raw body and covers nothing else, which
  makes the headers the one part of an otherwise valid delivery an attacker
  can rewrite: a replay carrying a genuine body, a genuine signature and a
  fresh header value verifies successfully and would be processed twice by any
  app keyed on the header. The events therefore read the signed body copy, and
  a test posts a signed body alongside a contradictory header to pin it. The
  previous documentation recommended the header, which was the unsafe half of
  a true statement — the id is duplicated there, but only one copy is signed.
  No middleware change; verification was never affected.
- **`subscriptions()->needingAttention()`** — the polling half of dunning.
  Returns subscriptions for an external id that report the `payment_failed`
  status **or** whose `nextChargeAt` is more than `$graceMinutes` (default 60)
  in the past. A failed scheduler charge emits no webhook, so this is the only
  way to notice one.
- **`Subscription::isOverdue(int $graceMinutes = 60, ?DateTimeInterface $now = null)`**
  — whether a scheduled charge is late. Plorea's scheduler charges within
  seconds of `nextChargeAt` and moves the date forward as it does, so a date
  still in the past means the cycle did not complete. A canceled subscription
  is never overdue: it keeps whatever `nextChargeAt` it had when scheduling
  stopped. This is derived entirely from fields captured on the wire, which is
  why `needingAttention()` leans on it rather than on the never-observed
  `payment_failed` status — if Plorea's documented failure shape turns out to
  differ, the overdue check still fires.
- `SubscriptionCharge::is()` and `isAuthorised()`. A freshly created charge
  reports `charge_created`, not `authorised` — read it back from `charges()`
  to find out how it landed.

### Changed

- `forExternalId()` and `charges()` no longer claim to return *all* records.
  Neither endpoint carries a cursor, page, offset or `hasMore` key, no paging
  parameters have been documented, and every capture is too small to tell
  whether the response is complete: one subscription, two charges. The list
  envelope's `count` agrees with the number of items returned at that size,
  which settles nothing. `charges()` is the more exposed of the two, having no
  count at all, so a truncated history would be indistinguishable from a
  complete one — and a monthly subscription accumulates history indefinitely.
  The SDK sends no paging parameters, because inventing names for them would
  be worse than sending none. `GoldenFixturesTest` now asserts
  `count === count($items)` on the list fixture and pins both envelopes' key
  sets, so a future capture that paginates fails the build rather than
  silently truncating. Verify large result sets against your own records until
  this is settled. A probe on 2026-09-10 confirmed both envelopes and settled
  nothing else: listing by tenant returned `count: 3` against 3 items, and the
  longest charge history available held 3 charges, which agrees under either
  reading. It also showed the list envelope echoes whichever filter you
  queried by, `externalId` or `tenantId`.

### Documented

- **A refund sent without the `X-Environment` header routes to Plorea's live
  Adyen credentials** and answers a bare `401` with `errorType: "security"`,
  carrying nothing that points at environment routing — so it reads as a bad
  API key (observed 2026-09-10). No call made through this SDK can hit it:
  `PloreaClient` sets the header on every request from one place, and
  `test_it_requests_a_refund` now pins that for the endpoint where getting it
  wrong is most expensive. The trap is for raw `curl` reproductions, which is
  what you reach for when a 401 has you doubting your key.

## v0.2.0 - 2026-09-09

### Documentation

- Full documentation now lives in `docs/`, split into guides (getting started,
  payments, payment methods, subscriptions, webhooks, testing, error handling,
  request logging), a complete `docs/api-reference.md` covering every public
  method, DTO property, enum and event, and `docs/api-behaviour.md` — a dated
  record of what has actually been observed against the live Plorea test
  environment, what was only stated by Plorea, and what is known to be
  impossible to reproduce in test. The README is now an overview that links
  into it.

### Fixed

- **A refused payment reports `status: "failed"`, not `"refused"`.** Captured
  2026-09-09 from a real declined authorisation. Previous documentation and
  the fake's stub examples used `refused`, a string the API never returns, so
  any `$status->is('refused')` written from those examples was dead code.
  `isPaid()` and `isOpen()` were already correct. The decline itself is
  carried by `webhookEventCode: "AUTHORISATION"` with `webhookSuccess: false`;
  there is no `failureReason`-style field on the payment status shape.

### Added

- `subscription.charge_succeeded` webhooks now dispatch a dedicated
  `SubscriptionChargeSucceeded` event carrying `subscriptionId`, `chargeId`,
  `reference` and `externalId`. It deliberately does not also raise
  `PaymentStatusUpdated` — firing both would book the same charge twice.
- Trial support: `->trialUntil()` creates the subscription `trialing` with
  `nextChargeAt` equal to `trialEndsAt`, and `isTrialing()` distinguishes it
  from `isActive()`.
- `RecurringType::CardOnFile` and `RecurringType::UnscheduledCardOnFile` are
  verified against the live API and echoed back on setup.
- Golden fixtures: anonymised captures of real API responses in
  `tests/Fixtures/`, asserted through the SDK's DTOs by
  `tests/Feature/GoldenFixturesTest.php`. Covers subscriptions, payment
  methods, trials, subscription webhooks, the create/update/reactivate error
  shapes, and the refused payment above.
- **Webhook signature verification is proven end to end** (2026-09-09). A real
  captured delivery was replayed against a live stack running
  `AuthenticateWebhook`: the genuine request was accepted, and the same request
  with a one-byte payload edit (`NOK` → `EUR`) carrying the original signature
  was rejected with 403. The convention was confirmed alongside it —
  `base64(HMAC-SHA256(secret, raw UTF-8 body))` matched the header, the
  hex-decoded-key variant did not. The middleware needs no change; this was
  previously the package's one entirely unverified security-relevant behaviour,
  and it is now verified in both directions rather than only against valid
  input. No secret or
  signature value entered this repository, and none ever should, which is also
  why this cannot be covered by a golden fixture.
- Embedded checkout is documented on `payByLink()->session()`: the session
  endpoint is callable directly and returns a live Adyen session, but
  `$session->clientKey` comes back **null** and Adyen scopes client keys to an
  allowed-origins list you will not be on. The Drop-in mounts and then fails a
  CORS preflight late, looking nothing like a credential problem. Embedding
  needs Plorea to whitelist your origins or issue you a key — ask before you
  build. No SDK change; the blocker is entirely credential-side.
- The refund PSP reference is documented as response-only: `refundPspReference`
  exists on the `POST payments/refund` response and never on
  `payments()->status()`, whose `lastRefundRequestPspReference` identifies the
  *request* rather than the refund. Persist the `Refund` DTO — that identifier
  cannot be recovered from a later poll, and it is what provider support asks
  for. There is no per-refund status field at all.
- Refund settlement latency is documented: a refund stayed `refund_requested`
  for **more than 11 hours** before `payment.refunded` fired (test environment,
  2026-09-09). Polling loops must be sized in hours — an hour-long timeout
  reports a healthy refund as failed.
- A real `payment.failed` webhook delivery is now captured as
  `tests/Fixtures/webhook-payment-failed.json` and asserted end to end through
  the signed webhook route. Three of Plorea's four catalogue types have now
  been observed on the wire; only `payment.refunded` is still routed on the
  shared envelope alone. The delivery confirms the type string is
  `payment.failed` in both the `x-plorea-event` header and `body.type`, that
  `eventId` is duplicated in `x-plorea-event-id` so deliveries can be
  deduplicated without parsing the body, and that `data` is a strict subset of
  the payment status shape carrying no refusal reason of any kind.

### Changed

- Webhook documentation now matches Plorea's official catalogue (confirmed
  2026-09-09): `payment.authorised`, `payment.failed`, `payment.refunded` →
  `PaymentStatusUpdated`; `subscription.charge_succeeded` →
  `SubscriptionChargeSucceeded`. Nothing is emitted for card setup,
  cancellation, reactivation, or a **failed** scheduler charge — those are
  poll-only, so dunning must poll.
- Scheduler-created charge references (`{subId}-{chgId}`) do not resolve
  through `payments()->status()`: 403 "Tenant mismatch" on 2026-09-04, 404
  "Payment not found" on retest 2026-09-09. Manual charges do resolve. Read
  scheduled outcomes from `charges()`. Reported to Plorea.
- `reactivate()` no longer double-bills a cancel-then-reactivate (fixed by
  Plorea, verified 2026-09-09), and reactivating an already-active
  subscription now returns 400. Guarding on an elapsed `accessEndsAt` is
  still recommended while production is unobserved.
- Documented that `failureReason` is null even for a genuine refusal, and that
  Plorea's validation messages are static templates — a request missing two
  fields lists all five — so they must never be parsed.

### Known limitations

- A **failing subscription charge cannot be reproduced** with Adyen's public
  test cards (verified 2026-09-08 and 2026-09-09). Adyen triggers refusals
  only through `paymentMethod.holderName` or
  `additionalData.RequestedTestAcquirerResponseCode`, both of which ride on
  the `/payments` request — i.e. card setup — where they refuse the
  verification and leave no stored card to charge. Consequently the 402
  `ChargeFailedException` body, the `payment_failed` subscription status, a
  populated `failureReason` / `retryCount`, and any `subscription.charge_failed`
  webhook are modelled from Plorea's documentation rather than observed.
  Write dunning code that tolerates a slightly different shape.

### Earlier in this cycle

- `merchantOrgNr` is now required when creating payment links — Plorea needs
  it to route the payout (it must be the invoice issuer's org number, never
  the platform's own). `create()` throws `PloreaException` when it is
  missing, since the API silently accepts the link and fails only at
  payment time. `->store()` is deprecated: Plorea resolves the store from
  the org number automatically.

## v0.1.0

- Initial release: payment links, payment status, refunds, cancellations,
  payment method setup (hosted + Drop-in), subscriptions (create, update,
  list by external ID, manual charges, charge history, cancel, reactivate),
  webhook scaffolding with events, and a full testing fake
  (`Plorea::fake()`).
- `firstOrCreate()` reuses an open payment link for a reference or creates
  one, guarding against duplicate live links. Reuse requires matching
  amount, currency, tenant, and environment, and verifies expiry against
  the pay-page endpoint. Already-paid references throw
  `PaymentAlreadyPaidException`.
- Webhook authentication matches Plorea's production behavior: the
  merchant-generated shared secret is compared with `hash_equals` and the
  route fails closed until `PLOREA_WEBHOOK_SECRET` is configured.
- `Plorea::fake()` mirrors the real API for status lookups: references
  with a created link report an open status, unknown references 404.
- Failed responses attached to `RequestException` have their transfer stats
  stripped so exception output never carries the `Authorization` header,
  and malformed response dates parse to `null` instead of throwing.
- CI: tests across PHP 8.4/8.5 × Laravel 12/13, Pint, PHPStan level 8,
  Rector, gitleaks secret scanning, and dependency audits.
