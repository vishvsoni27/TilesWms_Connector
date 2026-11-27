<?php
declare(strict_types=1);

namespace TilesWms\Connector\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const XML_PATH_ENABLED            = 'tiles_wms/general/enabled';
    private const XML_PATH_API_URL            = 'tiles_wms/general/api_url';
    private const XML_PATH_API_KEY            = 'tiles_wms/general/api_key';
    private const XML_PATH_AUTO_SYNC_PRODUCTS = 'tiles_wms/general/auto_sync_products';
    private const XML_PATH_AUTO_SYNC_ORDERS   = 'tiles_wms/general/auto_sync_orders';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {}

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    public function getApiUrl(): string
    {
        $url = (string) $this->scopeConfig->getValue(self::XML_PATH_API_URL, ScopeInterface::SCOPE_STORE);
        return rtrim(trim($url), '/');
    }

        public function getApiKey(): string
    {
        $raw = (string) $this->scopeConfig->getValue(self::XML_PATH_API_KEY, ScopeInterface::SCOPE_STORE);
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        // Agar Magento Admin se encrypted save hua ho (0:X: pattern), tabhi decrypt karein
        if (preg_match('/^0:\d+:/', $raw)) {
            return trim($this->encryptor->decrypt($raw));
        }
        return $raw;
    }

    public function isProductSyncEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::XML_PATH_AUTO_SYNC_PRODUCTS, ScopeInterface::SCOPE_STORE);
    }

    public function isOrderSyncEnabled(): bool
    {
        return $this->isEnabled() && $this->scopeConfig->isSetFlag(self::XML_PATH_AUTO_SYNC_ORDERS, ScopeInterface::SCOPE_STORE);
    }
}