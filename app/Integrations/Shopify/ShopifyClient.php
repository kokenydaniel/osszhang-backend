<?php

namespace App\Integrations\Shopify;

use App\Support\IntegrationUrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShopifyClient
{
    protected ?string $baseUrl = null;

    protected ?string $accessToken = null;

    public function __construct()
    {
        $this->baseUrl = config('services.shopify.url');
        $this->accessToken = config('services.shopify.token');
    }

    public function setCredentials(?string $url, ?string $token): void
    {
        $this->baseUrl = $url;
        $this->accessToken = $token;
    }

    public function getOrders(?string $sinceDate = null): array
    {
        if (! $this->baseUrl || ! $this->accessToken) {
            throw new \RuntimeException('Shopify configuration missing (URL or Token).');
        }

        // SSRF guard: only *.myshopify.com hosts may ever be called, no
        // matter what was stored as the shop URL, and never a host that
        // resolves to a private/reserved address.
        $host = IntegrationUrlGuard::normalizeShopifyHost($this->baseUrl);
        if ($host === null || IntegrationUrlGuard::isNonPublicHost($host)) {
            throw new \InvalidArgumentException('Invalid Shopify shop URL.');
        }

        $url = "https://{$host}/admin/api/2024-01/orders.json?status=any&limit=250";

        if ($sinceDate) {
            $url .= '&created_at_min='.urlencode($sinceDate);
        }

        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $this->accessToken,
            'Content-Type' => 'application/json',
        ])->timeout(30)->withoutRedirecting()->get($url);

        if ($response->failed()) {
            // Status only: the body may contain customer/order data.
            Log::error('Shopify API error', ['host' => $host, 'status' => $response->status()]);
            throw new \RuntimeException('Shopify API hiba: '.$response->status());
        }

        return $response->json('orders') ?? [];
    }
}
