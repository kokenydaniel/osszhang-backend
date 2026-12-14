<?php

namespace App\Services\Bank;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenSSLAsymmetricKey;

/**
 * Thin Enable Banking API client (https://api.enablebanking.com).
 *
 * Auth is a short-lived RS256 JWT signed with the application private
 * key: header {typ, alg, kid=app_id}, claims {iss, aud, iat, exp<=iat+3600},
 * sent as a Bearer token. Everything goes through the Http facade so
 * tests can Http::fake() the whole flow.
 *
 * Logs and exceptions carry only the operation name, HTTP status and a
 * stable error code — never amounts, account uids, codes or bodies.
 */
class EnableBankingClient
{
    private ?OpenSSLAsymmetricKey $privateKey = null;

    private bool $privateKeyResolved = false;

    public function isEnabled(): bool
    {
        return (bool) config('enable_banking.enabled', true);
    }

    public function isConfigured(): bool
    {
        return $this->isEnabled()
            && filled(config('enable_banking.app_id'))
            && $this->privateKey() !== null
            && filled(config('enable_banking.redirect_url'));
    }

    /**
     * @return array<int, array<string, mixed>> raw ASPSP entries
     */
    public function aspsps(string $country = 'HU', string $psuType = 'personal'): array
    {
        $payload = $this->request('aspsps', 'GET', '/aspsps', [
            'country' => $country,
            'psu_type' => $psuType,
        ]);

        $aspsps = $payload['aspsps'] ?? null;

        return is_array($aspsps)
            ? array_values(array_filter($aspsps, 'is_array'))
            : [];
    }

    /**
     * Start a consent flow; returns the bank URL the user is sent to.
     */
    public function startAuth(
        string $aspspName,
        string $aspspCountry,
        string $state,
        CarbonImmutable $validUntil,
    ): string {
        $payload = $this->request('auth', 'POST', '/auth', [
            'access' => [
                'valid_until' => $validUntil->toIso8601String(),
                'balances' => true,
                'transactions' => false,
            ],
            'aspsp' => [
                'name' => $aspspName,
                'country' => $aspspCountry,
            ],
            'state' => $state,
            'redirect_url' => (string) config('enable_banking.redirect_url'),
            'psu_type' => 'personal',
        ]);

        $url = $payload['url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new EnableBankingException(
                'bank_auth_url_missing',
                'A bank nem adott bejelentkezési hivatkozást. Próbáld újra.',
            );
        }

        return $url;
    }

    /**
     * Exchange the callback code for a session.
     *
     * @return array{session_id: string, accounts: array<int, mixed>, valid_until: ?string}
     */
    public function createSession(string $code): array
    {
        $payload = $this->request('sessions', 'POST', '/sessions', [
            'code' => $code,
        ]);

        $sessionId = $payload['session_id'] ?? null;
        if (! is_string($sessionId) || $sessionId === '') {
            throw new EnableBankingException(
                'bank_session_missing',
                'A banki kapcsolat létrehozása nem sikerült. Próbáld újra.',
            );
        }

        $validUntil = $payload['access']['valid_until'] ?? null;

        return [
            'session_id' => $sessionId,
            'accounts' => is_array($payload['accounts'] ?? null)
                ? array_values($payload['accounts'])
                : [],
            'valid_until' => is_string($validUntil) && $validUntil !== ''
                ? $validUntil
                : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>> raw balance entries
     */
    public function balances(string $accountUid): array
    {
        $payload = $this->request(
            'balances',
            'GET',
            '/accounts/'.rawurlencode($accountUid).'/balances',
        );

        $balances = $payload['balances'] ?? null;

        return is_array($balances)
            ? array_values(array_filter($balances, 'is_array'))
            : [];
    }

    /**
     * Best-effort session revocation. An already-gone session (404) is a
     * success; other failures throw so the caller can log the code and
     * still disconnect locally.
     */
    public function deleteSession(string $sessionId): void
    {
        $this->request(
            'delete_session',
            'DELETE',
            '/sessions/'.rawurlencode($sessionId),
            allowNotFound: true,
        );
    }

    /**
     * Signed JWT for one API call. Public so tests can verify the exact
     * header/claims/signature contract.
     */
    public function jwt(?int $issuedAt = null): string
    {
        if (! $this->isConfigured()) {
            throw EnableBankingException::notConfigured();
        }

        $iat = $issuedAt ?? time();
        $header = [
            'typ' => 'JWT',
            'alg' => 'RS256',
            'kid' => (string) config('enable_banking.app_id'),
        ];
        $claims = [
            'iss' => 'enablebanking.com',
            'aud' => 'api.enablebanking.com',
            'iat' => $iat,
            'exp' => $iat + 3600,
        ];

        $signingInput = $this->base64UrlEncode((string) json_encode($header))
            .'.'.$this->base64UrlEncode((string) json_encode($claims));

        $signature = '';
        $signed = openssl_sign(
            $signingInput,
            $signature,
            $this->privateKey(),
            OPENSSL_ALGO_SHA256,
        );

        if (! $signed) {
            throw new EnableBankingException(
                'bank_signing_failed',
                'A banki kapcsolat aláírása nem sikerült a szerveren.',
                503,
            );
        }

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    /**
     * @param  array<string, mixed>  $data  query for GET, JSON body otherwise
     * @return array<string, mixed>
     */
    private function request(
        string $operation,
        string $method,
        string $path,
        array $data = [],
        bool $allowNotFound = false,
    ): array {
        if (! $this->isConfigured()) {
            throw EnableBankingException::notConfigured();
        }

        $baseUrl = rtrim((string) config(
            'enable_banking.base_url',
            'https://api.enablebanking.com',
        ), '/');

        try {
            $pending = Http::withToken($this->jwt())
                ->acceptJson()
                ->timeout(15)
                ->connectTimeout(5);

            $response = match ($method) {
                'GET' => $pending->get($baseUrl.$path, $data),
                'POST' => $pending->post($baseUrl.$path, $data),
                'DELETE' => $pending->delete($baseUrl.$path),
                default => throw new \InvalidArgumentException("Unsupported method {$method}"),
            };
        } catch (ConnectionException) {
            Log::warning('bank.enable_banking_unreachable', ['operation' => $operation]);

            throw new EnableBankingException(
                'bank_unreachable',
                'A banki szolgáltatás most nem érhető el. Próbáld újra később.',
            );
        }

        if ($allowNotFound && $response->status() === 404) {
            return [];
        }

        if (! $response->successful()) {
            throw $this->mapError($operation, $response);
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    private function mapError(string $operation, Response $response): EnableBankingException
    {
        $status = $response->status();

        Log::warning('bank.enable_banking_error', [
            'operation' => $operation,
            'status' => $status,
        ]);

        return match (true) {
            $status === 401 || $status === 403 => new EnableBankingException(
                'bank_auth_failed',
                'A banki szolgáltatás elutasította a szerver hitelesítését. Ellenőrizd az Enable Banking beállításokat.',
                502,
            ),
            $status === 429 => new EnableBankingException(
                'bank_rate_limited',
                'A banki szolgáltatás átmenetileg korlátoz. Próbáld újra később.',
                429,
            ),
            $status >= 500 => new EnableBankingException(
                'bank_unreachable',
                'A banki szolgáltatás most nem érhető el. Próbáld újra később.',
            ),
            default => new EnableBankingException(
                'bank_request_failed',
                'A banki kérés nem sikerült. Próbáld újra.',
            ),
        };
    }

    private function privateKey(): ?OpenSSLAsymmetricKey
    {
        if ($this->privateKeyResolved) {
            return $this->privateKey;
        }
        $this->privateKeyResolved = true;

        $raw = config('enable_banking.private_key');
        if (! is_string($raw) || trim($raw) === '') {
            return $this->privateKey = null;
        }

        // Secrets are often stored single-line with literal "\n" escapes.
        $pem = str_replace(['\\r\\n', '\\n', '\\r'], "\n", trim($raw));

        if (! str_contains($pem, '-----BEGIN')) {
            // Bare base64 body: wrap it as a PKCS#8 private key.
            $body = preg_replace('/\s+/', '', $pem) ?? '';
            $pem = "-----BEGIN PRIVATE KEY-----\n"
                .chunk_split($body, 64, "\n")
                ."-----END PRIVATE KEY-----\n";
        }

        $key = openssl_pkey_get_private($pem);

        return $this->privateKey = $key === false ? null : $key;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
