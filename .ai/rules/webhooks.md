# Webhooks

## Deliveries are SIGNED — captured 2026-08-26, test env

Deliveries carry **no** `Authorization` header. Instead:

| Header | Content |
| --- | --- |
| `x-plorea-signature` | base64 HMAC-SHA256 of the raw body |
| `x-plorea-event-id` | `evt_` + 32 hex |
| `x-plorea-event` | the event type, e.g. `payment.authorised` |

The signing key comes from Plorea — it is **not** the API key or the tenant id.
`AuthenticateWebhook` requires the signature and rejects an unsigned request,
whatever its `Authorization` header holds. Compare with `hash_equals`; fail
closed without a secret. The Authorization-echo fallback was removed on
2026-12-03 (owner decision): Plorea never sends the secret, so it was dead code
that accepted a request without proof of the body. Do not bring it back.

Payload shape (verified):
`{eventId, createdAt, tenantId, type, data: {reference, status, eventCode, success, …}}`.
See `tests/Fixtures/webhook-payment-authorised.json`.

`data` is a strict **subset** of the payment status shape — no
`merchantAccount` / `balanceAccountId` / `store`, no `lastRefund*` /
`lastCancel*`, and the only `createdAt` is the event's own.

`eventId` is duplicated in the `x-plorea-event-id` header, but **the signature
covers the raw body only** — the headers sit outside it, so they are the one
part of an otherwise valid delivery an attacker can rewrite. A replay with a
genuine body, a genuine signature and a fresh header value verifies fine and
would be double-processed by anything keyed on the header.

All three webhook events therefore expose `$event->eventId` and `$event->type`
read from the **body**. Deduplicate on those. Do not "simplify" the controller
to read the headers instead; `test_it_reads_the_event_id_from_the_signed_body_not_the_header`
pins it.

Still treat webhooks as pings and re-fetch `payments/status/{reference}`.

## Signature verification is PROVEN end-to-end — 2026-09-09

A real captured delivery was replayed against a live stack running
`AuthenticateWebhook`: the genuine request returned **200**, and the same
request with a one-byte payload edit (`NOK`→`EUR`) carrying the original
signature returned **403**.

The convention was confirmed alongside it: `base64(HMAC-SHA256(secret, raw UTF-8
body))` matched the header; the `hex2bin($secret)`-as-key variant did **not**.

**The middleware is correct as written — do not "fix" the key handling.**

**Rotation (API 0.31 spec, UNOBSERVED):** Plorea also sends
`X-Plorea-Signature-Next`, the same HMAC under the next secret. The middleware
accepts a delivery when either header verifies against the one configured
secret. Do not require both headers, and do not make the app hold two secrets:
one secret switched at any moment is the design. `WebhookTest` pins both
directions. `X-Plorea-Delivery-Attempt` is not signed: log it, never
deduplicate on it.

The check ran inside a consuming app, which is where the secret lives. Only a match/no-match
verdict crossed over; see [security.md](security.md) for why there is no golden
fixture for this and why that is deliberate.

Residual risk is the **bytes, not the algorithm**: any middleware that
re-encodes the body before the verifier sees it breaks the HMAC while the
payload still looks perfectly valid.

## Delivery operations — Stated by Plorea by e-mail, 2026-11-04 and 2026-12-03

Plorea wrote this to another integrator whose endpoint got no deliveries for
months. Nothing below has been seen on the wire. Do not name the integrator
in docs (`security.md`).

- **No Bearer, ever.** Plorea signs with `X-Plorea-Signature` and never sends
  the secret, so it never sends `Authorization: Bearer`. That is why
  `AuthenticateWebhook` has no Authorization fallback.
- **The secret comes from Plorea, through a password manager.** If you cannot
  prove which secret you hold, Plorea issues a new one. Do not try to recover
  the old one.
- **Retries.** "Anything other than 2xx counts as an error, and we retry five
  times." This contradicts the statement of 2026-09-21 ("never redelivered")
  and agrees with spec 0.89. Two statements against one, none observed: keep
  polling and keep the safe-default guidance.
- **Manual resend.** Plorea holds undelivered events and resends them on
  request after the endpoint is fixed, after one test delivery. A backfill of
  a longer period as webhooks is possible but "agreed separately".
- **No fixed IP.** Plorea sends from AWS. A WAF or bot protection must allow
  `POST` on the webhook **path**; an IP allowlist cannot work. Plorea offers
  to add a custom header with a value the integrator picks, for a WAF rule.
  A Cloudflare block answers `403` with its own HTML page, before the app.
- **No URL check, no alert.** A URL whose host did not resolve in DNS was
  registered and failed for weeks. Plorea counted 165 failed attempts over
  about 2.5 months before it told the integrator. Ask for a test delivery
  after every registration or change.
- **Deduplication.** Plorea advises deduplicating on `X-Plorea-Event-Id`.
  Keep the body `eventId` (see above): the header is not signed.
- **Reconciliation.** Plorea points to `GET /transactions` and
  `GET /reports/merchants`. The SDK has no `reports/merchants` method.

## Catalogue — 4 types (Plorea, 2026-09-09), more planned

| Type | SDK event | Captured |
| --- | --- | --- |
| `payment.authorised` | `PaymentStatusUpdated` | Yes |
| `payment.failed` | `PaymentStatusUpdated` | Yes (2026-09-09) |
| `payment.refunded` | `PaymentStatusUpdated` | No — routed on the shared envelope |
| `subscription.charge_succeeded` | `SubscriptionChargeSucceeded` | Yes |
| `subscription.charge_failed` | `SubscriptionChargeFailed` | Yes (live events, delivered to the test URL, 2026-10-01 to 2026-10-08) — **not** in Plorea's catalogue |

**API 0.31 (spec of 2026-11) adds** `payment.captured`, `payment.refund_failed`,
`payment.cancelled`, `payment.cancel_failed`, `payment.cancelled_or_refunded`,
`payment.updated` (chargebacks and split refunds, told apart by `data.status`)
and `subscription.trial_will_end` (opt-in per tenant). **None is captured.**
Every `payment.*` type raises `PaymentStatusUpdated` on the shared envelope, so
the new payment types need no new dispatch. `subscription.trial_will_end`
reaches `WebhookReceived` only. Do not add a typed event for it without a
fixture.

**Spec 0.89 (2026-12-02, Stated by Plorea):** `subscription.trial_will_end` is
"NOT AVAILABLE": never sent, and its tenant settings have no effect. New
subscription events, none captured: opt-in `subscription.payment_failed`
(`attempts`, `maxRetries`, `failureReason`, `lastPaymentReference`),
`subscription.charge_skipped` (0 kr period) and `subscription.charge_blocked`;
`payment_method.setup_expired` (off by default per tenant and environment, and
only setups created after the switch; a setup left in `pending_setup` for a
day becomes `expired`; `data.setupLinkStatus`:
`never_opened`, `started`, `completed`, `link_expired`, `unknown`);
`payment_method.expired`; `receipt.ready`. From 0.89.0, `charge_failed` and
`payment_failed` may carry `refusalCode` and `actionRequired`, when enabled for
the tenant. `subscription.status_changed` is a history record (settle writes
it), not a webhook. All reach
`WebhookReceived` only. Same rule: no typed event without a fixture.

Everything else reaches consumers through `WebhookReceived` **only**. The SDK
does not invent typed events for shapes nobody has seen.

`payment.failed` carries the type string in both the header and `body.type` —
**never `payment.refused`** — with `eventCode: AUTHORISATION` + `success: false`
and no refusal-reason field of any shape.

## One `payment.authorised` per payment, not per reference — VERIFIED 2026-10-17 (test)

A paid pay-by-link accepted a second payment. It sent a second
`payment.authorised` with the same `reference` and `paymentLinkId` and a
**different `data.pspReference`**. A declined try also sends an AUTHORISATION
with `success: false` and its own psp. `GET payments/status` keeps the first
psp in both cases. The webhook is the only place the psp of each payment shows.
Persist it per delivery, and deduplicate on `eventId`, not on `reference`.
Full detail and the refund consequences: [payments.md](payments.md).

The decline webhook `data` has exactly 12 keys and no `refusalReason`:
reference, orderId, status, provider, pspReference, paymentLinkId,
paymentLinkUrl, amount, currency, environment, eventCode, success.

## Subscription webhooks — CAPTURED 2026-09-04

Registration is per tenant and points at whichever single URL was handed to
Plorea. By default there is no per-environment routing to fall back on, so a
tenant registered against one environment sends nothing at all to the other —
that is why an earlier run of these captures saw no deliveries. **Stated by
Plorea 2026-09-21:** a URL per environment is available on request, both
environments may share one signing secret, and a failed delivery is **never
redelivered** — so never document a 5xx as a way to get a retry.
**Spec 0.89 says otherwise (Stated by Plorea, UNOBSERVED):** "a failed delivery
retries the whole batch", `X-Plorea-Delivery-Attempt` counts from 1,
`GET webhooks/deliveries` lists every attempt (with `deadLettered`), and
`POST webhooks/deliveries/{id}/resend` re-sends the stored payload with the same
`eventId` plus `redeliver: true` (shared platform key only). Until a retry is
seen on the wire, keep polling and keep the "never redelivered" guidance in
consumer docs as the safe default. Plorea repeated the retry claim by e-mail
on 2026-11-04 ("retry five times"); see "Delivery operations" above.
Deduplicate on the body `eventId`, as now. If deliveries are
missing, check which URL is registered before suspecting the SDK. The
lifecycle run below is exactly 3 deliveries.

- A **scheduler** charge emits `subscription.charge_succeeded` with
  `data: {subscriptionId, chargeId, reference, customerId, shopperReference, externalId, amount: {value, currency}, pspReference, nextChargeAt, environment}`.
- A **manual** `charge()` emits `payment.authorised` with the ordinary flat
  payment `data` shape (n=1 for the manual case, before 2026-10-14).
- **Stated by Plorea 2026-10-14 (not tested by us):** a manual charge now also
  sends `subscription.charge_succeeded` / `subscription.charge_failed` with
  `reason: "manual_charge"`. Whether `payment.authorised` still comes too is
  UNOBSERVED. Do not change the dispatch until a capture exists. The events
  expose `data.reason` as `$reason` / `isManualCharge()` (null when absent);
  that reads the payload and does not change the dispatch.

`WebhookController` dispatches `SubscriptionChargeSucceeded` for the former and
**deliberately does not also dispatch `PaymentStatusUpdated`** — firing both
would have every listener book the same charge twice, and that
`{subId}-{chgId}` reference does not resolve through the payment status
endpoint anyway (see [subscriptions.md](subscriptions.md)).

Fixtures: `webhook-subscription-charge-succeeded.json`,
`webhook-payment-authorised-subscription-charge.json`.

Deliveries seen on staging in 2026-10 also carry `splitsEnabled` and
`merchantOrgNr` in `data`; the fixture predates them and nothing reads them.

## TRAP (fixed per Plorea): live `subscription.*` webhooks went to the TEST URL — VERIFIED 2026-10-08

With one URL per environment registered, live `payment.*` deliveries reach the
live URL. Live `subscription.*` deliveries did **not**: all 12 live
`subscription.charge_failed` events from 2026-10-01 to 2026-10-08 arrived at
the **test** URL with `data.environment: "test"`, and the live URL received
none. The ids exist only in live. Reported to Plorea 2026-10-09.

**Stated by Plorea 2026-10-09:** fixed. The cause was the same as the charge
incident (live subscriptions handled by the test-side scheduler). `subscription.*`
now goes to the live URL with `data.environment: "live"`,
`subscription.charge_succeeded` included. **Not yet verified on the wire.**

- Until a live `subscription.*` delivery is seen at the live URL with
  `environment: "live"`, keep treating `data.environment` on a
  `subscription.*` delivery as unreliable. Do not "fix" the SDK to filter on
  it — that would drop deliveries if the routing regresses.
- **Keep polling** `needingAttention()` / `charges()`. Deliveries are never
  redelivered, so polling stays the guarantee either way.
- A test endpoint that books what it receives can book live subscriptions.

## `subscription.charge_failed` — CAPTURED 2026-10-01 to 2026-10-08 (live events, at the test URL)

The fixture's three deliveries (2026-10-01, 2026-10-06) were first taken for
test events. They were **live** charges, misrouted to the test URL (trap
above). Identical shape, all `failureReason: "PaymentDetail not found"` and
`retryCount: 1`. Plorea had said on 2026-09-09 that a failed charge emits
nothing; the wire says otherwise.

VERIFIED 2026-10-06 to 2026-10-08 (live): **one delivery per attempt**, the
last retry included, with `retryCount` 1, 2, 3.

`data: {subscriptionId, chargeId, reference, customerId, shopperReference, externalId, amount: {value, currency}, failureReason, retryCount, environment}`
— **no** `pspReference`, **no** `nextChargeAt`, no top-level `environment`.
`customerId` was a string on all three. Fixture
`webhook-subscription-charge-failed.json`.

`WebhookController` dispatches `SubscriptionChargeFailed` (`failureReason`,
`retryCount` typed; anything else → null) and, like the success event,
**not** `PaymentStatusUpdated`.

UNOBSERVED: whether a card decline looks the same. Every failure seen so far
is `"PaymentDetail not found"`, a fixed Plorea incident (see
[subscriptions.md](subscriptions.md)). A failed
delivery is never redelivered, so **dunning keeps polling
`needingAttention()`** — the event makes it faster, not optional.

## No webhook exists for setup / PM activation, cancel or reactivate

A full lifecycle emitted only the two types above. **Do NOT add events for
them** — those API calls return the new state synchronously. A **failed**
scheduler charge does announce itself (see above), but polling stays.
