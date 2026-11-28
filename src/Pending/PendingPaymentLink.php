<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Pending;

use MemberFlow\Plorea\Concerns\FiltersNullValues;
use MemberFlow\Plorea\Contracts\Client;
use MemberFlow\Plorea\Data\Amount;
use MemberFlow\Plorea\Data\PaymentLink;
use MemberFlow\Plorea\Data\PaymentLinkCreated;
use MemberFlow\Plorea\Data\PaymentStatus;
use MemberFlow\Plorea\Exceptions\NotFoundException;
use MemberFlow\Plorea\Exceptions\PaymentAlreadyPaidException;
use MemberFlow\Plorea\Exceptions\PloreaException;

/**
 * Fluently configures and creates a payment link.
 */
class PendingPaymentLink
{
    use FiltersNullValues;

    protected ?string $orderId = null;

    protected ?string $doneId = null;

    protected ?string $shopperReference = null;

    protected ?string $payerEmail = null;

    protected ?string $invoiceUrl = null;

    protected ?bool $enableSplits = null;

    protected ?string $store = null;

    protected ?string $merchantOrgNr = null;

    protected ?string $merchantName = null;

    protected ?string $merchantCountry = null;

    protected ?string $merchantEmail = null;

    protected ?string $merchantPhone = null;

    public function __construct(
        protected readonly Client $client,
        protected string $tenantId,
        protected ?string $platform,
        protected string $reference,
        protected readonly string $product,
        protected readonly Amount $amount,
        protected readonly string $returnUrl,
        protected readonly ?string $environment = null,
    ) {}

    /**
     * Override the tenant from the package configuration.
     */
    public function tenant(string $tenantId): static
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    /**
     * The platform identifier included with the payment link.
     */
    public function platform(string $platform): static
    {
        $this->platform = $platform;

        return $this;
    }

    /**
     * Your own order identifier grouping related payment attempts.
     */
    public function orderId(string $orderId): static
    {
        $this->orderId = $orderId;

        return $this;
    }

    /**
     * The universal Done user identifier linked to this payment.
     */
    public function doneId(string $doneId): static
    {
        $this->doneId = $doneId;

        return $this;
    }

    /**
     * The reference used when storing this customer's card. The customer
     * confirms the payment on the hosted page; 3D Secure may still apply.
     */
    public function shopperReference(string $shopperReference): static
    {
        $this->shopperReference = $shopperReference;

        return $this;
    }

    /**
     * The payer's email address, used by Adyen to send a payment confirmation.
     */
    public function payerEmail(string $email): static
    {
        $this->payerEmail = $email;

        return $this;
    }

    /**
     * A link to the underlying invoice PDF, shown on the payment page.
     */
    public function invoiceUrl(string $url): static
    {
        $this->invoiceUrl = $url;

        return $this;
    }

    /**
     * The invoice issuer receiving the funds — always your client's
     * organisation number, never the platform's own. Required by Plorea:
     * without it the system does not know who should receive the payment.
     * Plorea starts KYC automatically for merchants it has not seen before;
     * name and email are optional but recommended for KYC communication.
     */
    public function merchant(
        string $orgNr,
        ?string $name = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $country = null,
    ): static {
        $this->merchantOrgNr = $orgNr;
        $this->merchantName = $name;
        $this->merchantEmail = $email;
        $this->merchantPhone = $phone;
        $this->merchantCountry = $country;

        return $this;
    }

    /**
     * Route the invoice amount directly to the merchant's store via splits.
     */
    public function enableSplits(bool $enabled = true): static
    {
        $this->enableSplits = $enabled;

        return $this;
    }

    /**
     * Use a specific Adyen store instead of the default tenant store.
     *
     * @deprecated Plorea resolves the store from `merchantOrgNr` automatically;
     *             sending a store is no longer needed.
     */
    public function store(string $store): static
    {
        $this->store = $store;

        return $this;
    }

    /**
     * Create the payment link.
     *
     * @throws PloreaException When no merchant organisation number is set.
     */
    public function create(): PaymentLinkCreated
    {
        // Plorea accepts a link without merchantOrgNr but cannot route the
        // payout without it, so fail here instead of after the customer pays.
        if ($this->merchantOrgNr === null || $this->merchantOrgNr === '') {
            throw new PloreaException(
                'Plorea requires a merchant organisation number — the invoice issuer (your client), '
                .'not your own. Set it with ->merchant(orgNr: ...).',
            );
        }

        return PaymentLinkCreated::fromArray(
            $this->client->post('payments/link', $this->toPayload()),
        );
    }

    /**
     * Reuse an existing open link for the reference, or create one.
     *
     * Plorea has no idempotency on duplicate references, so this checks the
     * stored payment state first: an open, unexpired link with the same
     * amount and environment is returned as-is; a dead link (expired,
     * cancelled, refunded) or an open link with a different amount is
     * superseded by a new link with a suffixed reference ("{reference}-1",
     * "-2", ...). A reference that has already been paid throws, since a
     * fresh link for a settled invoice would be payable again.
     *
     * The whole suffix chain is walked before any link is handed back, not
     * just up to the first reusable one. An open base link can sit in front
     * of a suffix that was already paid — base open at 100, an amount change
     * mints "-1" at 200, the customer pays "-1" — and returning the base on
     * sight would hand out a payable link for a settled invoice. The walk
     * ends at the first reference Plorea does not know, which is where a new
     * link is created.
     *
     * Two calls racing on the same new reference can still both create a
     * link — Plorea offers no server-side guard, so serialize concurrent
     * calls per reference in your application (e.g. `Cache::lock()`) if
     * double submits are possible. Suffixed references are assumed to be
     * owned by this method; avoid a reference scheme where "{reference}-1"
     * is itself a real, distinct invoice.
     *
     * shopperReference applies only when creating a new link. Reuse does
     * not update it, and the documented read responses do not expose it.
     * Keep each reference and its suffixes bound to one customer in your app;
     * this method cannot verify or change an existing link's card identity.
     *
     * @throws PaymentAlreadyPaidException When the payment has already completed.
     */
    public function firstOrCreate(int $maxAttempts = 10): PaymentLinkCreated
    {
        $base = $this->reference;
        $reusable = null;

        try {
            for ($attempt = 0; $attempt <= $maxAttempts; $attempt++) {
                $this->reference = $attempt === 0 ? $base : "{$base}-{$attempt}";

                try {
                    $status = PaymentStatus::fromArray(
                        $this->client->get('payments/status/'.rawurlencode($this->reference)),
                    );
                } catch (NotFoundException) {
                    // The end of the chain. Nothing beyond this suffix can
                    // have been paid, so an earlier reusable link is safe.
                    return $reusable instanceof PaymentStatus
                        ? PaymentLinkCreated::fromArray($reusable->raw)
                        : $this->create();
                }

                if ($status->isPaid()) {
                    throw new PaymentAlreadyPaidException($status);
                }

                // Only the first reusable link is kept — the walk continues
                // to prove no later suffix was paid, and checking expiry on
                // the rest would cost a pay-page request each.
                if (! $reusable instanceof PaymentStatus && $this->isReusable($status)) {
                    $reusable = $status;
                }
            }

            if ($reusable instanceof PaymentStatus) {
                return PaymentLinkCreated::fromArray($reusable->raw);
            }

            throw new PloreaException(
                "Unable to find or create a payment link for [{$base}] within {$maxAttempts} reference suffixes.",
            );
        } finally {
            // The loop mutates the reference while probing suffixes; restore
            // it so the builder can be retried or inspected afterwards.
            $this->reference = $base;
        }
    }

    /**
     * Whether the stored payment behind an existing reference can be handed
     * out again instead of creating a new link.
     */
    protected function isReusable(PaymentStatus $status): bool
    {
        if (! $status->isOpen()
            || ! $status->amount instanceof Amount
            || $status->amount->value !== $this->amount->value
            || strcasecmp($status->amount->currency, $this->amount->currency) !== 0
            || $status->paymentLinkUrl === null
            || $status->paymentLinkId === null
        ) {
            return false;
        }

        if ($status->tenantId !== null && $status->tenantId !== $this->tenantId) {
            return false;
        }

        if ($this->environment !== null
            && $status->environment !== null
            && strcasecmp($this->environment, $status->environment) !== 0
        ) {
            return false;
        }

        return ! $this->hasExpired($status->paymentLinkId);
    }

    /**
     * The status endpoint exposes no expiry and its status string has not
     * been observed to flip to "expired", so expiry has to come from the
     * link itself.
     */
    protected function hasExpired(string $paymentLinkId): bool
    {
        try {
            $link = PaymentLink::fromArray(
                $this->client->get('pay/'.rawurlencode($paymentLinkId)),
            );
        } catch (NotFoundException) {
            // The pay page no longer knows the link — it is dead, so a new
            // one has to be created.
            return true;
        } catch (PloreaException) {
            // The link lookup is a best-effort guard; when it is unavailable
            // (server error, network failure), fall back to trusting the
            // open status.
            return false;
        }

        return $link->expired || $link->expiresAt?->isPast() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return $this->withoutNulls([
            'platform' => $this->platform,
            'tenantId' => $this->tenantId,
            'doneId' => $this->doneId,
            'shopperReference' => $this->shopperReference,
            'orderId' => $this->orderId,
            'reference' => $this->reference,
            'product' => $this->product,
            'amount' => $this->amount->value,
            'currency' => $this->amount->currency,
            'email' => $this->payerEmail,
            'returnUrl' => $this->returnUrl,
            'invoice_url' => $this->invoiceUrl,
            'enableSplits' => $this->enableSplits,
            'store' => $this->store,
            'merchantOrgNr' => $this->merchantOrgNr,
            'merchantName' => $this->merchantName,
            'merchantCountry' => $this->merchantCountry,
            'merchantEmail' => $this->merchantEmail,
            'merchantPhone' => $this->merchantPhone,
        ]);
    }
}
