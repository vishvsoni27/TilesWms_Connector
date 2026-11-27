<?php
declare(strict_types=1);

namespace TilesWms\Connector\Observer;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use TilesWms\Connector\Model\Client\WmsClient;
use TilesWms\Connector\Model\Config;

class SyncProductObserver implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly WmsClient $wmsClient,
        private readonly LoggerInterface $logger
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isProductSyncEnabled()) {
            return;
        }

        /** @var Product $product */
        $product = $observer->getEvent()->getProduct();
        if (!$product || !$product->getSku()) {
            return;
        }

        try {
            $categoryName = 'General';
            $categoryCollection = $product->getCategoryCollection()->addAttributeToSelect('name');
            foreach ($categoryCollection as $category) {
                if ($category->getName()) {
                    $categoryName = $category->getName();
                    break;
                }
            }

            $brand = $this->getSafeAttributeText($product, 'brand');
            $size  = $this->getSafeAttributeText($product, 'size');

            $payload = [
                'sku'        => (string) $product->getSku(),
                'name'       => (string) ($product->getName() ?: $product->getSku()),
                'price'      => (float) $product->getPrice(),
                'category'   => $categoryName,
                'brand'      => $brand,
                'size_label' => $size,
                'is_active'  => (int) $product->getStatus() === Status::STATUS_ENABLED
            ];

            $this->wmsClient->syncProducts([$payload]);
        } catch (\Throwable $e) {
            $this->logger->error('[TilesWms] Real-time product sync failed for SKU ' . $product->getSku() . ': ' . $e->getMessage());
        }
    }

    private function getSafeAttributeText($product, string $attributeCode): ?string
    {
        try {
            $attr = $product->getResource()->getAttribute($attributeCode);
            if ($attr && $attr->usesSource()) {
                $text = $attr->getSource()->getOptionText($product->getData($attributeCode));
                return is_string($text) ? $text : null;
            }
            $val = $product->getData($attributeCode);
            return (is_scalar($val) && (string)$val !== '') ? (string)$val : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}