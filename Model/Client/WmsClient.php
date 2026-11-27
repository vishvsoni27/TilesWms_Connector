<?php
declare(strict_types=1);

namespace TilesWms\Connector\Model\Client;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use TilesWms\Connector\Model\Config;

class WmsClient
{
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Send HTTP POST to WMS API
     */
    public function post(string $endpoint, array $payload): array
    {
        if (!$this->config->isEnabled()) {
            return ['success' => false, 'message' => 'WMS Connector is disabled in configuration.'];
        }

        $apiUrl = $this->config->getApiUrl();
        $apiKey = $this->config->getApiKey();
        $url = $apiUrl . '/' . ltrim($endpoint, '/');

        try {
            $client = new GuzzleClient(['timeout' => 15.0]);
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                    'x-api-key'    => $apiKey,
                ],
                'json' => $payload,
            ]);

            $body = (string) $response->getBody();
            return json_decode($body, true) ?? ['success' => true, 'raw' => $body];
        } catch (GuzzleException $e) {
            $this->logger->error('[TilesWms] POST failed on ' . $url . ': ' . $e->getMessage());
            return [
                'success' => false,
                'error'   => $e->getMessage()
            ];
        }
    }

    /**
     * Send HTTP GET to WMS API
     */
    public function get(string $endpoint): array
    {
        if (!$this->config->isEnabled()) {
            return ['success' => false, 'message' => 'WMS Connector is disabled in configuration.'];
        }

        $apiUrl = $this->config->getApiUrl();
        $apiKey = $this->config->getApiKey();
        $url = $apiUrl . '/' . ltrim($endpoint, '/');

        try {
            $client = new GuzzleClient(['timeout' => 10.0]);
            $response = $client->get($url, [
                'headers' => [
                    'Accept'    => 'application/json',
                    'x-api-key' => $apiKey,
                ]
            ]);

            $body = (string) $response->getBody();
            return json_decode($body, true) ?? ['success' => true, 'raw' => $body];
        } catch (GuzzleException $e) {
            $this->logger->error('[TilesWms] GET failed on ' . $url . ': ' . $e->getMessage());
            return [
                'success' => false,
                'error'   => $e->getMessage()
            ];
        }
    }

    public function testConnection(): array
    {
        return $this->get('/test-connection');
    }

    public function syncSources(array $sources): array
    {
        return $this->post('/sources', ['sources' => $sources]);
    }

    public function syncProducts(array $products): array
    {
        return $this->post('/products', ['products' => $products]);
    }

    public function syncInventory(array $inventory): array
    {
        return $this->post('/inventory', ['inventory' => $inventory]);
    }

    public function syncOrders(array $orders): array
    {
        return $this->post('/orders', ['orders' => $orders]);
    }
}