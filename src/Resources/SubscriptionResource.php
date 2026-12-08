<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Resources;

use DateTimeInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Data\BillingInterval;
use MemberFlow\Plorea\Data\Subscription;
use MemberFlow\Plorea\Data\SubscriptionCancellation;
use MemberFlow\Plorea\Data\SubscriptionCharge;
use MemberFlow\Plorea\Enums\RecurringType;
use MemberFlow\Plorea\Exceptions\ChargeFailedException;
use MemberFlow\Plorea\Http\IdempotencyKey;
use MemberFlow\Plorea\Pending\PendingSubscription;
use MemberFlow\Plorea\Pending\PendingSubscriptionUpdate;

class SubscriptionResource extends Resource
{
    /**
     * Start building a subscription linked to an active payment method.
     *
     * ```php
     * $subscription = Plorea::subscriptions()
     *     ->create('pm_63cd...', Amount::nok(19900), BillingInterval::monthly())
     *     ->externalId('ws_acme_456')
     *     ->title('Done CRM Pro')
     *     ->vat(rate: 0.25, amount: 3980)
     *     ->save();
     * ```
     */
    public function create(
        string $paymentMethodId,
        Amount $amount,
        BillingInterval $interval,
        RecurringType $recurringType = RecurringType::Subscription,
    ): PendingSubscription {
        return new PendingSubscription(
            $this->client,
            $this->tenantId(),
            $paymentMethodId,
            $amount,
            $interval,
            $recurringType,
        );
    }

    /**
     * The current stored state for a subscription.
     */
    public function find(string $subscriptionId): Subscription
    {
        return Subscription::fromArray(
            $this->client->get('subscriptions/'.rawurlencode($subscriptionId)),
        );
    }

    /**
     * Start building a partial update for a subscription.
     *
     * ```php
     * Plorea::subscriptions()->update('sub_774c...')
     *     ->quantity(10)
     *     ->amount(Amount::nok(39900))
     *     ->save();
     * ```
     */
    public function update(string $subscriptionId): PendingSubscriptionUpdate
    {
        return new PendingSubscriptionUpdate($this->client, $subscriptionId);
    }

    /**
     * Pause billing. Plorea clears nextChargeAt and its scheduler skips the
     * subscription; the stored payment method and charge history are kept.
     *
     * Captured 2026-10-01 (test): only an active subscription can be paused.
     * A trialing, canceled or already paused one is refused with 400
     * (ValidationException), e.g. "Cannot change status from trialing to
     * paused". To hold a trial, move its date with update()->nextChargeAt().
     */
    public function pause(string $subscriptionId): Subscription
    {
        return $this->update($subscriptionId)->pause()->save();
    }

    /**
     * Resume a paused subscription with the caller's explicit billing date.
     *
     * Captured 2026-10-01 (test): the response echoes nextChargeAt exactly
     * as sent. A date in the past is refused with 400 ("nextChargeAt cannot
     * be in the past") and the subscription stays paused, so to bill now
     * pass a moment a little ahead. Verified only from paused. An active
     * subscription is refused with 400; other statuses, payment_failed
     * included, are untested.
     *
     * Open question: no charge has been seen on the resumed date. A moved
     * nextChargeAt on an active, already-charged subscription is stored but
     * has never been charged (test, 4-5 October 2026; reported to Plorea).
     * Do not rely on resume() to restart billing; confirm the charge in
     * charges(). resume() is verified only from paused, not from
     * payment_failed.
     */
    public function resume(string $subscriptionId, DateTimeInterface $nextChargeAt): Subscription
    {
        return $this->update($subscriptionId)->resumeAt($nextChargeAt)->save();
    }

    /**
     * Subscriptions matching an external reference (e.g. a workspace ID).
     *
     * The response is {externalId, count, items} with no cursor, page or
     * hasMore key, and every capture so far has held a single item, so
     * whether "count" is the total or just what was returned is unverified
     * and the endpoint has never been seen to paginate. The SDK sends no
     * paging parameters, because guessing their names would be worse than
     * not sending them. If you hold more than a handful of subscriptions
     * against one external id, verify the count against your own records
     * before trusting this to be exhaustive.
     *
     * Only rows whose externalId equals the one asked for are returned.
     * With tenantId set, Plorea ignored the externalId filter and returned
     * the whole tenant: 120 rows, 2 of them a match (seen 2026-10-20,
     * reported to Plorea). A row without a string externalId is dropped too:
     * every captured list row carries one, and a row that cannot be matched
     * must not reach needingAttention() as this customer's.
     *
     * @return Collection<int, Subscription>
     */
    public function forExternalId(string $externalId, ?string $tenantId = null, ?string $status = null): Collection
    {
        $response = $this->client->get('subscriptions', $this->withoutNulls([
            'externalId' => $externalId,
            'tenantId' => $tenantId,
            'status' => $status,
        ]));

        $items = is_array($response['items'] ?? null) ? $response['items'] : [];

        return new Collection($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): Subscription => Subscription::fromArray($item))
            ->filter(fn (Subscription $subscription): bool => $subscription->externalId === $externalId)
            ->values();
    }

    /**
     * Subscriptions for an external reference that look like they need a
     * human — the polling half of dunning.
     *
     * A failed scheduler charge does emit subscription.charge_failed
     * (observed 2026-10-01 to 2026-10-08), but a lost delivery is never
     * redelivered and a stalled cycle emits nothing, so run this on a
     * schedule for each of your billed entities as well. In live, those
     * webhooks went to the test URL until 2026-10-09 (Plorea states it is
     * fixed; not yet verified), so do not drop this poll.
     *
     * A subscription is returned when it reports past_due (a failed charge
     * Plorea is retrying, captured from production 2026-10-01) or
     * payment_failed (retries ran out; seen in production 6-8 October 2026),
     * or when its nextChargeAt
     * is more than $graceMinutes in the past. The checks are independent: a
     * past_due subscription has its nextChargeAt moved to the retry, so it is
     * not overdue, and the overdue check catches a cycle that stalled without
     * any failure status.
     *
     * This tells you which subscriptions to look at, not what went wrong.
     * Read charges() for that — a scheduler charge cannot be resolved
     * through payments()->status().
     *
     * ```php
     * foreach (Plorea::subscriptions()->needingAttention($workspace->externalId) as $subscription) {
     *     $latest = Plorea::subscriptions()->charges($subscription->id)
     *         ->sortByDesc('createdAt')
     *         ->first();
     *
     *     if ($latest?->isAuthorised() !== true) {
     *         // Prompt for a new card. Do not branch on failureReason — it
     *         // is the provider's free-text message, not a stable code.
     *     }
     * }
     * ```
     *
     * @return Collection<int, Subscription>
     */
    public function needingAttention(
        string $externalId,
        ?string $tenantId = null,
        int $graceMinutes = 60,
    ): Collection {
        return $this->forExternalId($externalId, $tenantId)
            ->filter(fn (Subscription $subscription): bool => $subscription->isPastDue()
                || $subscription->hasPaymentFailure()
                || $subscription->isOverdue($graceMinutes))
            ->values();
    }

    /**
     * Create a manual charge using the subscription's stored payment method.
     *
     * VAT falls back to the subscription's values when omitted.
     *
     * $idempotencyKey is sent as the Idempotency-Key header: one key per
     * intended charge, stable across retries of that charge. Per the OpenAPI
     * spec (0.36.0 and later), a repeat with the same key and amount answers
     * the first call's result with `replayed: true` and charges nothing; the
     * same key with another amount or currency answers 409. Without a key,
     * the subscription's period is the key. The key did NOT work in test on
     * 2026-11-09, and the replay and the 409 are not captured since. Until a
     * capture proves them, a key is no reason to retry, and configured
     * retries still resend the charge. Read charges() first.
     *
     * $allowEarlyCharge sends allowEarlyCharge: true, for a charge before the
     * period starts (Plorea's announced 409 block; not captured yet).
     *
     * @throws ChargeFailedException When the charge is declined.
     * @throws InvalidArgumentException When the key is empty, over 128 characters or not printable ASCII.
     */
    public function charge(
        string $subscriptionId,
        ?Amount $amount = null,
        ?string $reason = null,
        ?float $vatRate = null,
        ?int $vatAmount = null,
        ?string $idempotencyKey = null,
        bool $allowEarlyCharge = false,
    ): SubscriptionCharge {
        return SubscriptionCharge::fromArray($this->client->post(
            'subscriptions/'.rawurlencode($subscriptionId).'/charge',
            $this->withoutNulls([
                'reason' => $reason,
                'amount' => $amount?->toArray(),
                'vatRate' => $vatRate,
                'vatAmount' => $vatAmount,
                'allowEarlyCharge' => $allowEarlyCharge ? true : null,
            ]),
            IdempotencyKey::headers($idempotencyKey),
        ));
    }

    /**
     * Settle a failed charge with a payment the customer made elsewhere,
     * for example a 3-D Secure payment link after "Authentication required"
     * (stated by Plorea 2026-11-30; OpenAPI 0.32.0 and later).
     *
     * Plorea's spec: send your own payment's reference as `paymentId`. The
     * payment must be paid, in the same tenant, environment and currency.
     * The charge keeps its `failed` status and gains `settledBy` and
     * `settledAt`. The subscription goes from `past_due` or `payment_failed`
     * back to `active`, its retry count is reset, and `nextChargeAt` moves
     * to the next calendar slot after now. `chargeId` is the key: the same
     * `paymentId` again answers 200 with `idempotent: true`; another payment
     * on a settled charge answers 409. No webhook is sent.
     *
     * Unobserved by this SDK. The response is returned as Plorea sends it,
     * because no captured fixture types its fields yet.
     *
     * @return array<string, mixed>
     */
    public function settleCharge(string $subscriptionId, string $chargeId, string $paymentReference): array
    {
        return $this->client->post(
            'subscriptions/'.rawurlencode($subscriptionId).'/charges/'.rawurlencode($chargeId).'/settle',
            ['paymentId' => $paymentReference],
        );
    }

    /**
     * Recorded charges for a subscription, failed attempts included.
     *
     * The order is not reliable: the test capture came back newest first,
     * but a live read on 2026-10-08 did not. Sort by createdAt before you
     * take the latest charge.
     *
     * The response is {subscriptionId, items} — no count and no paging keys
     * of any kind, so a truncated history would be indistinguishable from a
     * complete one. A subscription with a merchant adds merchantOrgNr to the
     * envelope (not to the items); read it from find() instead. The longest capture holds two items. Treat a long-lived
     * monthly subscription's history as unverified territory.
     *
     * @return Collection<int, SubscriptionCharge>
     */
    public function charges(string $subscriptionId): Collection
    {
        $response = $this->client->get('subscriptions/'.rawurlencode($subscriptionId).'/charges');

        $items = is_array($response['items'] ?? null) ? $response['items'] : [];

        return new Collection($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): SubscriptionCharge => SubscriptionCharge::fromArray($item))
            ->values();
    }

    /**
     * Cancel a subscription and clear future scheduling.
     */
    public function cancel(string $subscriptionId, ?string $reason = null): SubscriptionCancellation
    {
        return SubscriptionCancellation::fromArray($this->client->post(
            'subscriptions/'.rawurlencode($subscriptionId).'/cancel',
            $this->withoutNulls(['reason' => $reason]),
        ));
    }

    /**
     * Reactivate a canceled subscription. In one test (2026-09-09), Plorea
     * recomputed nextChargeAt and did not charge the period already paid
     * during a 10-minute poll. Production is unobserved. Verified only from
     * canceled. An active subscription is refused with 400. Plorea stated on
     * 2026-12-04 that payment_failed is refused with 400 too: recover that
     * with settleCharge() or a PATCH instead.
     */
    public function reactivate(string $subscriptionId): Subscription
    {
        return Subscription::fromArray($this->client->post(
            'subscriptions/'.rawurlencode($subscriptionId).'/reactivate',
        ));
    }
}
