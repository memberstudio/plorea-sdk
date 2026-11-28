<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Exceptions\AuthenticationException;
use MemberFlow\Plorea\Exceptions\NotFoundException;
use MemberFlow\Plorea\Exceptions\PloreaException;
use MemberFlow\Plorea\Exceptions\RequestException;
use MemberFlow\Plorea\Exceptions\ServerException;
use MemberFlow\Plorea\Exceptions\ValidationException;
use MemberFlow\Plorea\Facades\Plorea;
use MemberFlow\Plorea\Tests\TestCase;

class PaymentResourceTest extends TestCase
{
    public function test_it_creates_a_payment_link(): void
    {
        Http::fake([
            'payments.plorea.no/payments/link' => Http::response([
                'status' => 'created',
                'environment' => 'test',
                'paymentLinkUrl' => 'https://pay.plorea.no/pl_123',
                'paymentLinkId' => 'pl_123',
                'reference' => 'FIN-2026-00123',
                'tenantId' => 'test-tenant',
                'provider' => 'plorea',
                'splitsEnabled' => true,
                'partnerSplitsApplied' => true,
                'expiresAt' => '2026-10-21T10:00:00Z',
            ]),
        ]);

        $link = Plorea::payments()
            ->link('FIN-2026-00123', 'Faktura FIN-2026-00123', Amount::nok(450000), 'https://app.example/paid')
            ->payerEmail('customer@example.com')
            ->invoiceUrl('https://app.example/invoices/123.pdf')
            ->merchant(orgNr: '999999999', name: 'Acme Gym AS', email: 'billing@example.com')
            ->create();

        $this->assertSame('https://pay.plorea.no/pl_123', $link->url);
        $this->assertSame('pl_123', $link->id);
        $this->assertSame('FIN-2026-00123', $link->reference);
        $this->assertTrue($link->splitsEnabled);
        $this->assertTrue($link->partnerSplitsApplied);
        $this->assertSame('2026-10-21 10:00:00', $link->expiresAt?->format('Y-m-d H:i:s'));

        Http::assertSent(function (Request $request): bool {
            $this->assertSame('https://payments.plorea.no/payments/link', $request->url());
            $this->assertSame('Bearer plr_test_key', $request->header('Authorization')[0]);
            $this->assertSame('test', $request->header('X-Environment')[0]);
            $this->assertSame([
                // PendingPaymentLink carries the configured platform itself,
                // so the client finds the key already set and leaves it alone.
                'platform' => 'memberflow',
                'tenantId' => 'test-tenant',
                'reference' => 'FIN-2026-00123',
                'product' => 'Faktura FIN-2026-00123',
                'amount' => 450000,
                'currency' => 'NOK',
                'email' => 'customer@example.com',
                'returnUrl' => 'https://app.example/paid',
                'invoice_url' => 'https://app.example/invoices/123.pdf',
                'merchantOrgNr' => '999999999',
                'merchantName' => 'Acme Gym AS',
                'merchantEmail' => 'billing@example.com',
            ], $request->data());

            return true;
        });
    }

    public function test_it_creates_a_payment_link_for_a_stored_card_shopper(): void
    {
        Http::fake([
            'payments.plorea.no/payments/link' => Http::response([
                'paymentLinkId' => 'pl_extra',
                'paymentLinkUrl' => 'https://pay.plorea.no/pl_extra',
                'reference' => 'EXTRA-1',
            ]),
        ]);

        $link = Plorea::payments()
            ->link('EXTRA-1', 'Extra usage', Amount::nok(85000), 'https://app.example/paid')
            ->doneId('done-user-42')
            ->shopperReference('stored-card-customer-17')
            ->merchant(orgNr: '999999999')
            ->create();

        $this->assertSame('pl_extra', $link->id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://payments.plorea.no/payments/link'
            && $request->data() === [
                'platform' => 'memberflow',
                'tenantId' => 'test-tenant',
                'doneId' => 'done-user-42',
                'shopperReference' => 'stored-card-customer-17',
                'reference' => 'EXTRA-1',
                'product' => 'Extra usage',
                'amount' => 85000,
                'currency' => 'NOK',
                'returnUrl' => 'https://app.example/paid',
                'merchantOrgNr' => '999999999',
            ]);
    }

    public function test_it_refuses_to_create_a_payment_link_without_a_merchant_org_nr(): void
    {
        Http::fake();

        $this->expectException(PloreaException::class);
        $this->expectExceptionMessage('merchant organisation number');

        Plorea::payments()
            ->link('FIN-2026-00123', 'Faktura FIN-2026-00123', Amount::nok(450000), 'https://app.example/paid')
            ->create();
    }

    public function test_it_fetches_payment_status(): void
    {
        Http::fake([
            'payments.plorea.no/payments/status/FIN-2026-00123?*' => Http::response([
                'reference' => 'FIN-2026-00123',
                'status' => 'authorised',
                'pspReference' => 'KZN8ZJVSMQR3JM65',
                'amount' => 450000,
                'currency' => 'NOK',
                'webhookEventCode' => 'AUTHORISATION',
                'webhookSuccess' => true,
            ]),
        ]);

        $status = Plorea::payments()->status('FIN-2026-00123');

        $this->assertTrue($status->isAuthorised());
        $this->assertTrue($status->is('AUTHORISED'));
        $this->assertTrue($status->isPaid());
        $this->assertFalse($status->isOpen());
        $this->assertSame(450000, $status->amount?->value);
        $this->assertSame(4500.0, $status->amount->inMajorUnits());
        $this->assertTrue($status->webhookSuccess);
    }

    public function test_it_requests_a_refund(): void
    {
        Http::fake([
            'payments.plorea.no/payments/refund' => Http::response([
                'status' => 'refund_requested',
                'reference' => 'FIN-2026-00123',
                'modificationReference' => 'FIN-2026-00123-refund-1',
                'refundPspReference' => 'ZQDMC8PSNNJPS865',
                'paymentPspReference' => 'KZN8ZJVSMQR3JM65',
                'amount' => 450000,
                'currency' => 'NOK',
            ]),
        ]);

        $refund = Plorea::payments()->refund(
            'FIN-2026-00123',
            'FIN-2026-00123-refund-1',
            reason: 'Customer requested refund',
        );

        $this->assertSame('refund_requested', $refund->status);
        $this->assertSame(450000, $refund->amount?->value);

        // The X-Environment assertion is not incidental: refunding without
        // that header routes to Plorea's *live* Adyen credentials and answers
        // a bare 401 with errorType "security", carrying nothing to suggest
        // the environment is what went wrong (observed against staging
        // 2026-09-10). PloreaClient sets it on every request from one place,
        // so SDK callers cannot hit it — this pins that for the endpoint
        // where getting it wrong is most expensive.
        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'reference' => 'FIN-2026-00123',
            'modificationReference' => 'FIN-2026-00123-refund-1',
            'reason' => 'Customer requested refund',
            'platform' => 'memberflow',
        ] && $request->header('X-Environment') === ['test']);
    }

    public function test_it_requests_a_cancellation(): void
    {
        Http::fake([
            'payments.plorea.no/payments/cancel' => Http::response([
                'status' => 'cancel_requested',
                'reference' => 'FIN-2026-00123',
                'modificationReference' => 'FIN-2026-00123-cancel-1',
            ]),
        ]);

        $cancellation = Plorea::payments()->cancel('FIN-2026-00123', 'FIN-2026-00123-cancel-1');

        $this->assertSame('cancel_requested', $cancellation->status);
        $this->assertSame('FIN-2026-00123', $cancellation->reference);
    }

    public function test_it_maps_error_responses_to_exceptions(): void
    {
        $expectations = [
            400 => ValidationException::class,
            401 => AuthenticationException::class,
            404 => NotFoundException::class,
            500 => ServerException::class,
        ];

        $sequence = Http::sequence();

        foreach (array_keys($expectations) as $statusCode) {
            $sequence->push(['error' => 'Something failed'], $statusCode);
        }

        Http::fake(['*' => $sequence]);

        foreach ($expectations as $statusCode => $exception) {
            try {
                Plorea::payments()->status('ref');
                $this->fail("Expected {$exception} for status {$statusCode}.");
            } catch (RequestException $caught) {
                $this->assertInstanceOf($exception, $caught);
                $this->assertSame('Something failed', $caught->getMessage());
                $this->assertSame($statusCode, $caught->status);
            }
        }
    }

    public function test_it_falls_back_when_the_error_body_has_an_unexpected_shape(): void
    {
        Http::fake(['*' => Http::response('upstream exploded', 500)]);

        try {
            Plorea::payments()->status('ref');
            $this->fail('Expected ServerException.');
        } catch (ServerException $caught) {
            $this->assertStringContainsString('status 500', $caught->getMessage());
            $this->assertStringContainsString('upstream exploded', $caught->getMessage());
            $this->assertSame('upstream exploded', $caught->response?->body());
        }
    }

    public function test_it_falls_back_to_the_message_key_when_error_is_absent(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Something else failed'], 500)]);

        try {
            Plorea::payments()->status('ref');
            $this->fail('Expected ServerException.');
        } catch (ServerException $caught) {
            $this->assertSame('Something else failed', $caught->getMessage());
        }
    }

    public function test_it_falls_back_to_a_generic_message_for_an_empty_body(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        try {
            Plorea::payments()->status('ref-empty');
            $this->fail('Expected ServerException.');
        } catch (ServerException $caught) {
            $this->assertSame('Plorea request failed with status 500.', $caught->getMessage());
        }
    }

    public function test_it_falls_back_to_a_generic_message_for_an_html_body(): void
    {
        Http::fake(['*' => Http::response('<html><body>Bad Gateway</body></html>', 502)]);

        try {
            Plorea::payments()->status('ref-html');
            $this->fail('Expected RequestException.');
        } catch (RequestException $caught) {
            $this->assertSame('Plorea request failed with status 502.', $caught->getMessage());
        }
    }

    public function test_it_requires_an_api_key(): void
    {
        config()->set('plorea.api_key');

        $this->expectException(PloreaException::class);
        $this->expectExceptionMessage('No Plorea API key is configured');

        Plorea::payments()->status('ref');
    }
}
