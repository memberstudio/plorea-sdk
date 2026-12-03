<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Http;

use InvalidArgumentException;

/**
 * Builds the Idempotency-Key header for the two routes that accept one:
 * POST subscriptions/{id}/charge and POST payments/refund.
 *
 * The OpenAPI spec caps the key at 128 characters and refuses a longer one
 * with 400. The SDK also refuses spaces and anything outside printable
 * ASCII, because a header value cannot carry them safely. It checks before
 * sending, so a bad key fails before anything is charged or refunded.
 */
final class IdempotencyKey
{
    public const string HEADER = 'Idempotency-Key';

    public const int MAX_LENGTH = 128;

    /**
     * @return array<string, string> No header when no key is given.
     *
     * @throws InvalidArgumentException When the key is empty, over 128 characters or not printable ASCII.
     */
    public static function headers(?string $key): array
    {
        if ($key === null) {
            return [];
        }

        if (preg_match('/\A[\x21-\x7E]{1,'.self::MAX_LENGTH.'}\z/', $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'An Idempotency-Key is 1 to %d printable ASCII characters without spaces.',
                self::MAX_LENGTH,
            ));
        }

        return [self::HEADER => $key];
    }
}
