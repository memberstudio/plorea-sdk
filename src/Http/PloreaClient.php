<?php

declare(strict_types=1);

namespace MemberFlow\Plorea\Http;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException as IlluminateConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException as IlluminateRequestException;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use MemberFlow\Plorea\Contracts\Client;
use MemberFlow\Plorea\Enums\Environment;
use MemberFlow\Plorea\Events\RequestSent;
use MemberFlow\Plorea\Events\ResponseReceived;
use MemberFlow\Plorea\Exceptions\ConnectionException;
use MemberFlow\Plorea\Exceptions\PloreaException;
use MemberFlow\Plorea\Exceptions\RequestException;

final readonly class PloreaClient implements Client
{
    /** Headers the client sets itself, lower case. */
    private const array OWN_HEADERS = ['authorization', 'x-environment', 'content-type', 'accept', 'host', 'content-length', 'user-agent'];

    /**
     * @param  array<string, mixed>  $config  The "plorea" configuration array.
     */
    public function __construct(
        private Factory $http,
        private array $config,
        private ?Dispatcher $events = null,
    ) {}

    public function get(string $uri, array $query = []): array
    {
        return $this->send('get', $uri, $this->withPlatform($query));
    }

    public function post(string $uri, array $payload = [], array $headers = []): array
    {
        return $this->send('post', $uri, $this->withPlatform($payload), $this->extraHeaders($headers));
    }

    /**
     * Laravel appends a repeated header instead of replacing it, so an extra
     * header must never name one the client sets itself.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    private function extraHeaders(array $headers): array
    {
        $safe = [];

        foreach ($headers as $name => $value) {
            if (! is_string($name) || preg_match('/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/', $name) !== 1) {
                throw new InvalidArgumentException('An extra header name must be an HTTP token.');
            }

            if (in_array(strtolower($name), self::OWN_HEADERS, true)) {
                throw new InvalidArgumentException("The client sets the {$name} header itself; it cannot be passed as an extra header.");
            }

            if (! is_string($value) || preg_match('/\A[\x20-\x7E]*\z/', $value) !== 1) {
                throw new InvalidArgumentException("The {$name} header value must be printable ASCII.");
            }

            $safe[$name] = $value;
        }

        return $safe;
    }

    public function patch(string $uri, array $payload = []): array
    {
        return $this->send('patch', $uri, $this->withPlatform($payload));
    }

    public function delete(string $uri, array $payload = []): array
    {
        return $this->send('delete', $uri, $this->withPlatform($payload));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function send(string $method, string $uri, array $data, array $headers = []): array
    {
        $this->events?->dispatch(new RequestSent(strtoupper($method), $uri, $data));

        $startedAt = microtime(true);

        try {
            /** @var Response $response */
            $response = $this->request()->withHeaders($headers)->{$method}($uri, $data);
        } catch (IlluminateConnectionException $exception) {
            // Redacts the API key from the wrapped Guzzle request before the
            // exception leaves the SDK — see ConnectionException::from().
            throw ConnectionException::from($exception);
        }

        $json = $response->json();
        $json = is_array($json) ? $json : null;

        $this->events?->dispatch(new ResponseReceived(
            strtoupper($method),
            $uri,
            $data,
            $response->status(),
            $json,
            round((microtime(true) - $startedAt) * 1000, 2),
        ));

        if ($response->failed()) {
            throw RequestException::fromResponse($response);
        }

        return $json ?? [];
    }

    /**
     * Plorea tags every request with the platform that sent it. It is
     * internal logging and reporting on their side with no functional effect
     * (confirmed by Plorea 2026-09-15), which is why it is set here rather
     * than threaded through each resource — one place means no endpoint can
     * be missed.
     *
     * Every request, reads included — on a GET it rides in the query string,
     * since there is no body to carry it.
     *
     * A value already in the payload wins; that is what
     * PendingPaymentLink::platform() relies on.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withPlatform(array $data): array
    {
        $platform = $this->config['platform'] ?? null;

        if (! is_string($platform) || $platform === '' || array_key_exists('platform', $data)) {
            return $data;
        }

        return [...$data, 'platform' => $platform];
    }

    private function request(): PendingRequest
    {
        $apiKey = $this->config['api_key'] ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            throw new PloreaException(
                'No Plorea API key is configured. Set the PLOREA_API_KEY environment variable.',
            );
        }

        $http = $this->config['http'] ?? [];

        $request = $this->http
            ->baseUrl(rtrim((string) ($this->config['base_url'] ?? 'https://payments.plorea.no'), '/'))
            ->withToken($apiKey)
            ->withHeaders(['X-Environment' => $this->environment()->value])
            ->acceptJson()
            ->asJson()
            ->timeout((int) ($http['timeout'] ?? 30))
            ->connectTimeout((int) ($http['connect_timeout'] ?? 10));

        $retryTimes = (int) ($http['retry']['times'] ?? 0);

        if ($retryTimes > 0) {
            return $request->retry(
                $retryTimes,
                (int) ($http['retry']['sleep'] ?? 100),
                fn ($exception): bool => $exception instanceof IlluminateConnectionException
                    || ($exception instanceof IlluminateRequestException && $exception->response->serverError()),
                throw: false,
            );
        }

        return $request;
    }

    /**
     * Whether this client's requests can reach live data.
     *
     * The client keeps the configuration it was built with, so this answers
     * for the requests it will send, even when the app config changed later.
     * A live environment or a live key counts: since 2026-10-13 the key
     * decides the environment. An invalid environment counts as live,
     * because nothing proves it is test.
     */
    public function targetsLive(): bool
    {
        $key = $this->config['api_key'] ?? null;

        if (is_string($key) && str_starts_with($key, 'plr_live_')) {
            return true;
        }

        $value = $this->config['environment'] ?? 'test';

        return $value instanceof Environment
            ? $value === Environment::Live
            : Environment::tryFrom(is_string($value) ? $value : '') !== Environment::Test;
    }

    private function environment(): Environment
    {
        $value = $this->config['environment'] ?? 'test';

        if ($value instanceof Environment) {
            return $value;
        }

        return Environment::tryFrom((string) $value) ?? throw new PloreaException(
            "Invalid Plorea environment [{$value}]. Supported values are \"test\" and \"live\".",
        );
    }
}
