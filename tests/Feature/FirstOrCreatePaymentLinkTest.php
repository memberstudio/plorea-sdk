<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Enums\Environment;
use MemberFlow\Plorea\Exceptions\PaymentAlreadyPaidException;
use MemberFlow\Plorea\Exceptions\PloreaException;
use MemberFlow\Plorea\Facades\Plorea;
use MemberFlow\Plorea\Pending\PendingPaymentLink;
use MemberFlow\Plorea\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class FirstOrCreatePaymentLinkTest extends TestCase
{
    protected function pending(): PendingPaymentLink
    {
        return Plorea::payments()
            ->link('INV-1', 'Invoice INV-1', Amount::nok(50000), 'https://app.test/paid')
            ->merchant(orgNr: '999999999');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function statusResponse(array $overrides = []): array
    {
        return [
            'reference' => 'INV-1',
            'status' => 'active',
            'amount' => 50000,
            'currency' => 'NOK',
            'environment' => 'test',
            'paymentLinkId' => 'pl_existing',
            'paymentLinkUrl' => 'https://pay.plorea.no/pl_existing',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function linkResponse(array $overrides = []): array
    {
        return [
            'id' => 'pl_existing',
            'reference' => 'INV-1',
            'amount' => 50000,
            'currency' => 'NOK',
            'environment' => 'test',
            'expired' => false,
            ...$overrides,
        ];
    }

    public function test_it_creates_when_no_payment_exists(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->shopperReference('customer-17')->firstOrCreate();

        $this->assertSame('pl_new', $link->id);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ($request->data()['reference'] ?? null) === 'INV-1'
            && ($request->data()['shopperReference'] ?? null) === 'customer-17');
    }

    /** @return iterable<string, array{?string}> */
    public static function shoppers(): iterable
    {
        yield 'no shopper' => [null];
        yield 'shopper supplied only for creation' => ['customer-17'];
    }

    #[DataProvider('shoppers')]
    public function test_it_reuses_an_open_link_with_the_same_amount(?string $shopper): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response($this->linkResponse()),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
        ]);

        $pending = $this->pending();
        if ($shopper !== null) {
            $pending->shopperReference($shopper);
        }

        $link = $pending->firstOrCreate();

        $this->assertSame('pl_existing', $link->id);
        $this->assertSame('https://pay.plorea.no/pl_existing', $link->url);

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_it_reuses_an_open_link_when_the_expiry_lookup_is_unavailable(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response(['error' => 'Unavailable'], 500),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_existing', $link->id);
    }

    public function test_it_throws_when_the_payment_is_already_paid(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['status' => 'paid'])),
        ]);

        try {
            $this->pending()->firstOrCreate();
            $this->fail('Expected PaymentAlreadyPaidException.');
        } catch (PaymentAlreadyPaidException $e) {
            $this->assertSame('INV-1', $e->status->reference);
            $this->assertTrue($e->status->isPaid());
        }
    }

    public function test_an_authorised_payment_also_counts_as_paid(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['status' => 'authorised'])),
        ]);

        $this->expectException(PaymentAlreadyPaidException::class);

        $this->pending()->firstOrCreate();
    }

    public function test_it_suffixes_the_reference_when_the_link_is_dead(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['status' => 'expired'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ($request->data()['reference'] ?? null) === 'INV-1-1');
    }

    public function test_it_suffixes_the_reference_when_the_open_link_has_expired(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response($this->linkResponse(['expired' => true])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->shopperReference('customer-17')->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ($request->data()['reference'] ?? null) === 'INV-1-1'
            && ($request->data()['shopperReference'] ?? null) === 'customer-17');
    }

    public function test_it_suffixes_the_reference_when_the_expiry_date_has_passed(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response($this->linkResponse(['expiresAt' => '2020-01-01T00:00:00Z'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);
    }

    public function test_it_suffixes_the_reference_when_the_environment_differs(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['environment' => 'live'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);
    }

    public function test_it_suffixes_the_reference_when_the_amount_differs(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['amount' => 99900])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_new', $link->id);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && ($request->data()['reference'] ?? null) === 'INV-1-1'
            && ($request->data()['amount'] ?? null) === 50000);
    }

    public function test_it_throws_after_exhausting_all_reference_suffixes(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1*' => Http::response($this->statusResponse(['environment' => 'live'])),
        ]);

        try {
            $this->pending()->firstOrCreate(maxAttempts: 2);
            $this->fail('Expected PloreaException.');
        } catch (PloreaException $e) {
            $this->assertStringContainsString('Unable to find or create a payment link for [INV-1]', $e->getMessage());
        }

        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_it_reuses_an_open_link_when_the_expiry_lookup_cannot_connect(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => fn (): never => throw new ConnectionException('Connection timed out'),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_existing', $link->id);
    }

    /**
     * The hazard the full-chain walk exists for: an open base link sitting in
     * front of a suffix that was already paid. Returning the base on sight
     * would hand out a payable link for a settled invoice.
     */
    public function test_it_refuses_an_open_base_link_when_a_later_suffix_was_paid(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response($this->linkResponse()),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response($this->statusResponse([
                'reference' => 'INV-1-1',
                'status' => 'authorised',
                'amount' => 70000,
            ])),
        ]);

        try {
            $this->pending()->shopperReference('customer-17')->firstOrCreate();
            $this->fail('Expected PaymentAlreadyPaidException.');
        } catch (PaymentAlreadyPaidException $e) {
            $this->assertSame('INV-1-1', $e->status->reference);
        }

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_it_reuses_the_first_reusable_link_once_the_chain_ends(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response($this->linkResponse()),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response($this->statusResponse([
                'reference' => 'INV-1-1',
                'amount' => 70000,
            ])),
            'payments.plorea.no/payments/status/INV-1-2?*' => Http::response(['error' => 'Payment not found'], 404),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_existing', $link->id);

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_it_suffixes_the_reference_when_the_stored_link_no_longer_exists(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse()),
            'payments.plorea.no/pay/pl_existing?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Payment not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);
    }

    public function test_it_suffixes_the_reference_when_the_currency_differs(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['currency' => 'EUR'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_new', $link->id);
    }

    public function test_it_suffixes_the_reference_when_the_tenant_differs(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['tenantId' => 'someone-elses-tenant'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('pl_new', $link->id);
    }

    public function test_an_enum_environment_still_guards_reuse(): void
    {
        config()->set('plorea.environment', Environment::Live);

        Http::fake([
            'payments.plorea.no/payments/status/INV-1?*' => Http::response($this->statusResponse(['environment' => 'test'])),
            'payments.plorea.no/payments/status/INV-1-1?*' => Http::response(['error' => 'Not found'], 404),
            'payments.plorea.no/payments/link' => Http::response(['paymentLinkId' => 'pl_new', 'paymentLinkUrl' => 'https://pay.plorea.no/pl_new', 'reference' => 'INV-1-1', 'status' => 'created']),
        ]);

        $link = $this->pending()->firstOrCreate();

        $this->assertSame('INV-1-1', $link->reference);
    }

    public function test_the_reference_is_restored_after_exhausting_suffixes(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/INV-1*' => Http::response($this->statusResponse(['environment' => 'live'])),
        ]);

        $pending = $this->pending();

        try {
            $pending->firstOrCreate(maxAttempts: 1);
            $this->fail('Expected PloreaException.');
        } catch (PloreaException) {
            $this->assertSame('INV-1', $pending->toPayload()['reference']);
        }
    }
}
