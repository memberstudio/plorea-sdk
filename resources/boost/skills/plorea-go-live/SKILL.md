---
name: plorea-go-live
description: "Use this skill when preparing a Plorea Payments integration (memberflow/plorea) for production: switching from test to live, live API keys and PLOREA_ENVIRONMENT, registering the production webhook and its signing secret, merchant KYC before launch, retry and idempotency settings, monitoring Plorea requests, live Adyen client keys and whitelisting for embedded or native checkout, or running a first real transaction. Also use when reviewing a Plorea integration for launch readiness."
license: MIT
metadata:
  author: memberflow
---
# Going live with Plorea

Walk this list and report each item as done, missing, or not applicable. Most items fail silently.

## Credentials
- Live API key from Plorea, only in production env; rotate it if it has ever been in chat, a ticket or a log.
- `PLOREA_ENVIRONMENT=live` — it **defaults to `test`**. Since 2026-10-13 the key sets the environment and a header that does not match it returns `403`, so a live (`plr_live_`) key with the variable unset fails on every call.
- `PLOREA_TENANT_ID` for production; `PLOREA_PLATFORM` set to your own identifier (no default).

## Webhooks
- Production URL registered with Plorea (manual; ask for a separate URL per environment) and the production secret in `PLOREA_WEBHOOK_SECRET` — confirm with Plorea whether it differs from test.
- Plorea does **not** redeliver a failed webhook. Persist each delivery before processing; a `500` loses the event. (Spec 0.89 and a Plorea e-mail state retries; none seen, so keep this.)
- Allow `POST` on the webhook path in any WAF/bot protection. Plorea has no fixed IP, and a Cloudflare block is a `403` your app never sees.
- Get one test delivery from Plorea after registering. Plorea does not check the URL or warn you when deliveries fail.
- `PLOREA_WEBHOOK_VERIFY` true/unset. `false` lets anyone post fake events.
- Webhook path excluded from CSRF, or every delivery is a 419.
- Listeners queued, deduplicating on `$event->eventId` (not the header), re-fetching state rather than trusting payloads.
- A scheduled backstop polls open payments, pending card setups and `subscriptions()->needingAttention()` — card setup, cancel and reactivate emit nothing, and a lost `subscription.charge_failed` is never redelivered.

## Merchants
- `merchantOrgNr` is always the invoice issuer's, never your own.
- The first live payment for a new org number starts KYC; payout is held until approval (1–5 business days). Tell merchants.
- Subscriptions for a client company carry `->merchant()` too; KYC then starts on the first charge.
- OpenAPI 0.39.0 documents live-only, read-only merchant listing and status: `Plorea::merchants()->list()` returns a page with `nextCursor`; `status($orgNr)->kyc` reads `steps.kyc`, never the stale stored `kycStatus`. A status `404` can also mean another partner's merchant or a test key. Read deferred list entries again; do not infer failure or start onboarding.
- To onboard before payment, obtain explicit approval for that merchant, then use `merchants()->onboarding($orgNr, $email)->start()`. Only `start()` sends the POST; it requires live configuration and can start real verification, email the merchant and order card methods. Repeated POSTs do not update contact details and can order missing card methods. Poll with `status()`, not POST. Test with `Plorea::fake()` only.

## Money-handling code
- `PLOREA_RETRY_TIMES=0` unless every retried write is idempotent — retried link creation or charges double-bill.
- `firstOrCreate()` inside `Cache::lock()` per reference; handle `PaymentAlreadyPaidException`.
- Refund polling sized in **hours**; a timeout never reverses books or tells the customer it failed. Persist the `Refund` DTO.
- Booking is idempotent on the reference.

## Embedded / native checkout (if used)
- Live `PLOREA_ADYEN_CLIENT_KEY`; production origins (including customer-owned domains) and production app identifiers whitelisted for the live key.
- Universal links / App Links verified on the production domain; the return page completes `redirectResult`.
- CSP allows Adyen's **live** hosts. Apple Pay domain verification per domain, if wallets are shown.
- App Store / Play review: real-world services only, otherwise in-app purchase applies.
- Session endpoints return `response()->json($session)`, never `raw`.

## Observability
- Alert on `ResponseReceived` with `status >= 400` and on `ConnectionException`.
- Alert on stuck states: links past `expiresAt`, setups `pending_setup` past `expiresAt`.
- Confirm your own HTTP logging does not record the `Authorization` header.

## Launch test
One low-value live payment per shipped surface (hosted, web Drop-in, iOS, Android) for a KYC-approved merchant → webhook verified and booked once → refund, allowing hours to settle → if selling subscriptions, store a card and let a charge run.
