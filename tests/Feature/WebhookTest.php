<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use MemberFlow\Plorea\Events\PaymentStatusUpdated;
use MemberFlow\Plorea\Events\SubscriptionChargeFailed;
use MemberFlow\Plorea\Events\SubscriptionChargeSucceeded;
use MemberFlow\Plorea\Events\WebhookReceived;
use MemberFlow\Plorea\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Symfony\Component\HttpFoundation\Response;

class WebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('plorea.webhooks.secret', 'whsec_test');
    }

    /**
     * The X-Plorea-Signature value for a payload: a base64-encoded
     * HMAC-SHA256 of the JSON body, matching how postJson() encodes it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function signatureFor(array $payload, string $secret = 'whsec_test'): string
    {
        return base64_encode(hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $secret, true));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    protected function postSignedWebhook(array $payload, ?string $signature = null)
    {
        return $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => $signature ?? $this->signatureFor($payload),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    protected function postUnsignedWebhook(array $payload, ?string $authorization = null)
    {
        $headers = $authorization === null ? [] : ['Authorization' => $authorization];

        return $this->postJson('/plorea/webhook', $payload, $headers);
    }

    public function test_it_handles_a_real_signed_webhook_and_dispatches_events(): void
    {
        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        $this->postSignedWebhook($payload)
            ->assertOk()
            ->assertSee('[accepted]');

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payload === $payload);
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'GOLDEN-2026-001'
            && $event->status === 'authorised');
    }

    /**
     * A real "payment.failed" delivery, captured 2026-09-09 roughly two
     * seconds after the payment status flipped.
     *
     * The type string is "payment.failed" in both the x-plorea-event header
     * and body.type — never "payment.refused", matching the status endpoint,
     * which reports a refusal as "failed". The body carries eventCode
     * "AUTHORISATION" with success false, mirroring the webhookEventCode /
     * webhookSuccess pair the status endpoint exposes afterwards, and no
     * refusal-reason field of any shape. `data` is a strict subset of the
     * payment status shape: no merchantAccount / balanceAccountId / store,
     * no lastRefund* or lastCancel*, and the only createdAt is the event's
     * own, not the payment's.
     */
    public function test_it_handles_a_real_failed_payment_webhook(): void
    {
        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-payment-failed');

        $this->postSignedWebhook($payload)
            ->assertOk()
            ->assertSee('[accepted]');

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payload === $payload);
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'GOLDEN-2026-REFUSED-001'
            && $event->status === 'failed');

        $this->assertArrayNotHasKey('failureReason', $payload['data']);
        $this->assertArrayNotHasKey('refusalReason', $payload['data']);

        // The event id is duplicated in the x-plorea-event-id header, but
        // only the body copy is covered by the signature — see
        // test_it_reads_the_event_id_from_the_signed_body_not_the_header.
        $this->assertSame('evt_00000000000000000000000000000009', $payload['eventId']);
    }

    /**
     * Every event carries the delivery's own identity, so consumers can
     * deduplicate and branch on the type without reaching into the payload
     * array.
     */
    public function test_it_exposes_the_event_id_and_type_on_every_webhook_event(): void
    {
        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $this->postSignedWebhook($this->fixture('webhook-payment-authorised'))->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventId === 'evt_00000000000000000000000000000001'
            && $event->type === 'payment.authorised');

        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->eventId === 'evt_00000000000000000000000000000001'
            && $event->type === 'payment.authorised');
    }

    public function test_it_exposes_the_event_id_and_type_on_subscription_charge_events(): void
    {
        Event::fake([SubscriptionChargeSucceeded::class]);

        $this->postSignedWebhook($this->fixture('webhook-subscription-charge-succeeded'))->assertOk();

        Event::assertDispatched(SubscriptionChargeSucceeded::class, fn (SubscriptionChargeSucceeded $event): bool => $event->eventId === 'evt_00000000000000000000000000000002'
            && $event->type === 'subscription.charge_succeeded');
    }

    /**
     * The signature covers the raw body and nothing else, so the
     * x-plorea-event-id header is the one part of an otherwise valid
     * delivery an attacker can still rewrite. Deduplicating on the header
     * would let a replay with a fresh header value be processed twice while
     * the signature still verified, so the events read the body copy.
     *
     * This posts a genuinely signed body alongside a contradictory header:
     * the request is accepted, and the body value is what reaches consumers.
     */
    public function test_it_reads_the_event_id_from_the_signed_body_not_the_header(): void
    {
        Event::fake([PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => $this->signatureFor($payload),
            'x-plorea-event-id' => 'evt_attacker_supplied_value',
            'x-plorea-event' => 'payment.refunded',
        ])->assertOk();

        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->eventId === 'evt_00000000000000000000000000000001'
            && $event->type === 'payment.authorised');
    }

    public function test_it_leaves_the_event_id_and_type_null_when_the_body_omits_them(): void
    {
        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $this->postSignedWebhook([
            'data' => ['reference' => 'GOLDEN-2026-001', 'status' => 'authorised'],
        ])->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->eventId === null && $event->type === null);
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->eventId === null && $event->type === null);
    }

    /**
     * "payment.refunded" is in Plorea's catalogue (confirmed 2026-09-09) but
     * has not been captured from the wire, so this asserts only that the
     * shared envelope routes it to PaymentStatusUpdated — the `data` body
     * below is constructed, not a golden fixture, and nothing beyond
     * `reference` and `status` is claimed about it.
     */
    public function test_it_routes_refunded_payment_events_to_payment_status_updated(): void
    {
        Event::fake([PaymentStatusUpdated::class]);

        $this->postSignedWebhook([
            'eventId' => 'evt_00000000000000000000000000000010',
            'createdAt' => '2026-09-09T12:00:00.000Z',
            'tenantId' => 'test-tenant',
            'type' => 'payment.refunded',
            'data' => [
                'reference' => 'GOLDEN-2026-001',
                'status' => 'refunded',
            ],
        ])->assertOk();

        Event::assertDispatched(
            PaymentStatusUpdated::class,
            fn (PaymentStatusUpdated $event): bool => $event->reference === 'GOLDEN-2026-001'
                && $event->status === 'refunded',
        );
    }

    public function test_it_handles_a_real_subscription_charge_webhook(): void
    {
        Event::fake([WebhookReceived::class, SubscriptionChargeSucceeded::class, PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-subscription-charge-succeeded');

        $this->postSignedWebhook($payload)
            ->assertOk()
            ->assertSee('[accepted]');

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payload === $payload);
        Event::assertDispatched(
            SubscriptionChargeSucceeded::class,
            fn (SubscriptionChargeSucceeded $event): bool => $event->subscriptionId === 'sub_test_golden'
                && $event->chargeId === 'chg_test_golden_2'
                && $event->reference === 'sub_test_golden-chg_test_golden_2'
                && $event->externalId === 'GOLDEN-EXT-001'
                && $event->reason === null
                && ! $event->isManualCharge(),
        );

        // The payload carries a data.reference, but it belongs to a
        // scheduler-created charge that the payment status endpoint refuses
        // with a 403 — raising PaymentStatusUpdated would walk listeners
        // straight into that failure.
        Event::assertNotDispatched(PaymentStatusUpdated::class);
    }

    public function test_it_flags_a_manual_charge_on_subscription_charge_events(): void
    {
        // Stated by Plorea on 2026-10-14: a manual charge sends the
        // subscription events with data.reason "manual_charge". Not captured
        // yet, so the reason is added to the scheduler captures.
        Event::fake([SubscriptionChargeSucceeded::class, SubscriptionChargeFailed::class]);

        foreach (['webhook-subscription-charge-succeeded', 'webhook-subscription-charge-failed'] as $fixture) {
            $payload = $this->fixture($fixture);
            $payload['data']['reason'] = 'manual_charge';

            $this->postSignedWebhook($payload)->assertOk();
        }

        Event::assertDispatched(SubscriptionChargeSucceeded::class, fn (SubscriptionChargeSucceeded $event): bool => $event->reason === 'manual_charge' && $event->isManualCharge());
        Event::assertDispatched(SubscriptionChargeFailed::class, fn (SubscriptionChargeFailed $event): bool => $event->reason === 'manual_charge' && $event->isManualCharge());
    }

    public function test_it_handles_a_real_failed_subscription_charge_webhook(): void
    {
        Event::fake([WebhookReceived::class, SubscriptionChargeFailed::class, SubscriptionChargeSucceeded::class, PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-subscription-charge-failed');

        $this->postSignedWebhook($payload)
            ->assertOk()
            ->assertSee('[accepted]');

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->payload === $payload);
        Event::assertDispatched(
            SubscriptionChargeFailed::class,
            fn (SubscriptionChargeFailed $event): bool => $event->subscriptionId === 'sub_test_golden'
                && $event->chargeId === 'chg_test_golden_3'
                && $event->reference === 'sub_test_golden-chg_test_golden_3'
                && $event->externalId === 'GOLDEN-EXT-001'
                && $event->failureReason === 'PaymentDetail not found'
                && $event->retryCount === 1
                && $event->eventId === 'evt_00000000000000000000000000000003'
                && $event->type === 'subscription.charge_failed',
        );

        // Same reasoning as the success event: the reference belongs to a
        // scheduler charge, which the payment status endpoint cannot resolve.
        Event::assertNotDispatched(SubscriptionChargeSucceeded::class);
        Event::assertNotDispatched(PaymentStatusUpdated::class);
    }

    public function test_a_failed_charge_without_a_reason_or_retry_count_still_dispatches(): void
    {
        Event::fake([SubscriptionChargeFailed::class]);

        $this->postSignedWebhook([
            'type' => 'subscription.charge_failed',
            'data' => ['subscriptionId' => 'sub_test_golden', 'failureReason' => '', 'retryCount' => '1'],
        ])->assertOk();

        Event::assertDispatched(
            SubscriptionChargeFailed::class,
            fn (SubscriptionChargeFailed $event): bool => $event->subscriptionId === 'sub_test_golden'
                && $event->failureReason === null
                && $event->retryCount === null
                && $event->chargeId === null,
        );
    }

    public function test_it_ignores_a_failed_charge_payload_without_a_subscription_id(): void
    {
        Event::fake([WebhookReceived::class, SubscriptionChargeFailed::class]);

        $this->postSignedWebhook([
            'type' => 'subscription.charge_failed',
            'data' => ['chargeId' => 'chg_test_golden_3'],
        ])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(SubscriptionChargeFailed::class);
    }

    public function test_a_manual_subscription_charge_arrives_as_a_payment_webhook(): void
    {
        Event::fake([SubscriptionChargeSucceeded::class, PaymentStatusUpdated::class]);

        // Manually created charges were observed emitting payment.authorised
        // rather than subscription.charge_succeeded, and their reference does
        // resolve through the payment status endpoint.
        $this->postSignedWebhook($this->fixture('webhook-payment-authorised-subscription-charge'))->assertOk();

        Event::assertDispatched(
            PaymentStatusUpdated::class,
            fn (PaymentStatusUpdated $event): bool => $event->reference === 'sub_test_golden-chg_test_golden_1'
                && $event->status === 'authorised',
        );
        Event::assertNotDispatched(SubscriptionChargeSucceeded::class);
    }

    public function test_it_acknowledges_unknown_subscription_event_types_without_guessing(): void
    {
        Event::fake([WebhookReceived::class, SubscriptionChargeSucceeded::class, SubscriptionChargeFailed::class, PaymentStatusUpdated::class]);

        // Only subscription.charge_succeeded and subscription.charge_failed
        // have been observed live. Any other subscription type reaches
        // consumers through WebhookReceived alone rather than through an
        // event built on a guessed shape.
        $this->postSignedWebhook([
            'type' => 'subscription.canceled',
            'data' => ['subscriptionId' => 'sub_test_golden', 'reference' => 'sub_test_golden-chg_test_golden_2'],
        ])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(SubscriptionChargeSucceeded::class);
        Event::assertNotDispatched(SubscriptionChargeFailed::class);
        Event::assertNotDispatched(PaymentStatusUpdated::class);
    }

    public function test_it_ignores_a_subscription_charge_payload_without_a_subscription_id(): void
    {
        Event::fake([WebhookReceived::class, SubscriptionChargeSucceeded::class]);

        $this->postSignedWebhook([
            'type' => 'subscription.charge_succeeded',
            'data' => ['chargeId' => 'chg_test_golden_2'],
        ])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(SubscriptionChargeSucceeded::class);
    }

    public function test_it_rejects_a_wrong_signature(): void
    {
        Event::fake([WebhookReceived::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        $this->postSignedWebhook($payload, $this->signatureFor($payload, 'whsec_other'))->assertForbidden();
        $this->postSignedWebhook($payload, 'not-a-signature')->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    /**
     * During a secret rotation Plorea signs the body twice: the current
     * secret in X-Plorea-Signature, the next in X-Plorea-Signature-Next.
     * The app holds one of them, so either header may be the one that
     * verifies.
     */
    public function test_it_accepts_a_rotation_delivery_that_verifies_under_either_header(): void
    {
        Event::fake([WebhookReceived::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        // The app still holds the current secret.
        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => $this->signatureFor($payload),
            'X-Plorea-Signature-Next' => $this->signatureFor($payload, 'whsec_next'),
        ])->assertOk();

        // The app has switched to the next secret before Plorea finished the rotation.
        config()->set('plorea.webhooks.secret', 'whsec_next');

        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => $this->signatureFor($payload, 'whsec_test'),
            'X-Plorea-Signature-Next' => $this->signatureFor($payload, 'whsec_next'),
        ])->assertOk();

        // A valid next-signature alone is enough, also next to an empty primary header.
        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => '',
            'X-Plorea-Signature-Next' => $this->signatureFor($payload, 'whsec_next'),
        ])->assertOk();

        Event::assertDispatchedTimes(WebhookReceived::class, 3);
    }

    public function test_it_rejects_a_rotation_delivery_when_neither_header_verifies(): void
    {
        Event::fake([WebhookReceived::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature' => $this->signatureFor($payload, 'whsec_old'),
            'X-Plorea-Signature-Next' => $this->signatureFor($payload, 'whsec_next'),
        ])->assertForbidden();

        // A next-signature alone is still a signed request: an Authorization header cannot rescue it.
        $this->postJson('/plorea/webhook', $payload, [
            'X-Plorea-Signature-Next' => $this->signatureFor($payload, 'whsec_next'),
            'Authorization' => 'whsec_test',
        ])->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_the_signature_wins_over_the_authorization_header_when_both_are_present(): void
    {
        Event::fake([WebhookReceived::class]);

        // The secret in an Authorization header must not rescue a request whose signature is wrong.
        $this->postJson('/plorea/webhook', ['reference' => 'ref-1'], [
            'X-Plorea-Signature' => 'bm90LXRoZS1yaWdodC1zaWduYXR1cmU=',
            'Authorization' => 'whsec_test',
        ])->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_it_reads_the_reference_from_nested_and_alternative_keys(): void
    {
        Event::fake([PaymentStatusUpdated::class]);

        $this->postSignedWebhook(['data' => ['reference' => 'ref-nested']])->assertOk();
        $this->postSignedWebhook(['merchantReference' => 'ref-merchant'])->assertOk();

        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'ref-nested');
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'ref-merchant');
    }

    public function test_it_reads_the_status_from_nested_and_alternative_keys(): void
    {
        Event::fake([PaymentStatusUpdated::class]);

        $this->postSignedWebhook(['reference' => 'ref-1', 'data' => ['status' => 'authorised']])->assertOk();
        $this->postSignedWebhook(['reference' => 'ref-2', 'data' => ['eventCode' => 'AUTHORISATION']])->assertOk();
        $this->postSignedWebhook(['reference' => 'ref-3', 'type' => 'payment.authorised'])->assertOk();

        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'ref-1'
            && $event->status === 'authorised');
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'ref-2'
            && $event->status === 'AUTHORISATION');
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'ref-3'
            && $event->status === 'payment.authorised');
    }

    public function test_it_acknowledges_payloads_without_a_reference(): void
    {
        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $this->postSignedWebhook(['eventCode' => 'AUTHORISATION'])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(PaymentStatusUpdated::class);
    }

    public function test_it_rejects_an_unsigned_request_even_when_it_carries_the_secret(): void
    {
        Event::fake([WebhookReceived::class]);

        // Plorea signs deliveries; an Authorization secret alone must not authenticate a webhook.
        $this->postUnsignedWebhook(['reference' => 'ref-1'], 'whsec_test')->assertForbidden();
        $this->postUnsignedWebhook(['reference' => 'ref-2'], 'Bearer whsec_test')->assertForbidden();
        $this->postUnsignedWebhook(['reference' => 'ref-3'], 'Bearer wrong-secret')->assertForbidden();
        $this->postUnsignedWebhook(['reference' => 'ref-4'])->assertForbidden();
        $this->postJson('/plorea/webhook', ['reference' => 'ref-5'], [
            'X-Plorea-Signature' => '',
            'X-Plorea-Signature-Next' => '',
            'Authorization' => 'whsec_test',
        ])->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_it_skips_authentication_when_verification_is_disabled(): void
    {
        config()->set('plorea.webhooks.verify', false);
        config()->set('plorea.webhooks.secret');

        Event::fake([WebhookReceived::class, PaymentStatusUpdated::class]);

        $payload = $this->fixture('webhook-payment-authorised');

        // No secret configured, no signature, no Authorization — still accepted.
        $this->postJson('/plorea/webhook', $payload)->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $event): bool => $event->reference === 'GOLDEN-2026-001');
    }

    public function test_it_still_verifies_by_default_when_the_verify_option_is_absent(): void
    {
        config()->offsetUnset('plorea.webhooks.verify');

        Event::fake([WebhookReceived::class]);

        $this->postJson('/plorea/webhook', ['reference' => 'ref-1'])->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_it_fails_closed_when_no_secret_is_configured(): void
    {
        config()->set('plorea.webhooks.secret');

        Event::fake([WebhookReceived::class]);

        $payload = ['reference' => 'ref-1'];

        $this->postSignedWebhook($payload, $this->signatureFor($payload, ''))->assertForbidden();
        $this->postUnsignedWebhook($payload, 'anything')->assertForbidden();

        Event::assertNotDispatched(WebhookReceived::class);
    }

    public function test_the_route_is_registered_with_the_configured_path(): void
    {
        $route = $this->app['router']->getRoutes()->getByName('plorea.webhook');

        $this->assertNotNull($route);
        $this->assertSame('plorea/webhook', $route->uri());
    }

    #[DefineEnvironment('disableWebhooks')]
    public function test_the_route_can_be_disabled(): void
    {
        $this->assertNull($this->app['router']->getRoutes()->getByName('plorea.webhook'));
    }

    protected function disableWebhooks(Application $app): void
    {
        $app['config']->set('plorea.webhooks.enabled', false);
    }
}
