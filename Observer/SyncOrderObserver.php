<?php
declare(strict_types=1);

namespace TilesWms\Connector\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use TilesWms\Connector\Model\Client\WmsClient;
use TilesWms\Connector\Model\Config;

class SyncOrderObserver implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly WmsClient $wmsClient,
        private readonly LoggerInterface $logger
    ) {}

    public function execute(Observer $observer): void
    {
        if (!$this->config->isOrderSyncEnabled()) {
            return;
        }

        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getIncrementId()) {
            return;
        }

        try {
            $shippingAddress = $order->getShippingAddress() ?: $order->getBillingAddress();
            $street = $shippingAddress ? $shippingAddress->getStreet() : [];

            $customerData = [
                'name'    => $order->getCustomerName() ?: ($shippingAddress ? $shippingAddress->getName() : 'Guest Customer'),
                'email'   => (string) $order->getCustomerEmail(),
                'phone'   => $shippingAddress ? (string) $shippingAddress->getTelephone() : null,
                'address' => is_array($street) ? implode(', ', $street) : (string) $street,
                'city'    => $shippingAddress ? (string) $shippingAddress->getCity() : null,
                'pincode' => $shippingAddress ? (string) $shippingAddress->getPostcode() : null,
            ];

            $items = [];
            foreach ($order->getAllVisibleItems() as $item) {
                $items[] = [
                    'sku'          => (string) $item->getSku(),
                    'qty'          => (float) $item->getQtyOrdered(),
                    'price'        => (float) $item->getPrice(),
                    'discount_pct' => (float) ($item->getDiscountPercent() ?: 0),
                    'tax_pct'      => (float) ($item->getTaxPercent() ?: 0),
                ];
            }

            if (empty($items)) {
                return;
            }

            $orderPayload = [
                'order_id'       => (string) $order->getIncrementId(),
                'order_date'     => (string) $order->getCreatedAt(),
                'magento_status' => (string) $order->getStatus(),
                'is_invoiced'    => (bool) $order->hasInvoices(),
                'is_shipped'     => (bool) $order->hasShipments(),
                'customer'       => $customerData,
                'items'          => $items,
                'payment_status' => ((float) $order->getBaseTotalDue() === 0.0 || $order->hasInvoices()) ? 'paid' : 'pending',
                'notes'          => (string) ($order->getCustomerNote() ?: '')
            ];

            $this->wmsClient->syncOrders([$orderPayload]);
        } catch (\Throwable $e) {
            $this->logger->error('[TilesWms] Real-time order sync failed for Order #' . $order->getIncrementId() . ': ' . $e->getMessage());
        }
    }
}