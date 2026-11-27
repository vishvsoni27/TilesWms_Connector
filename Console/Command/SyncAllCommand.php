<?php
declare(strict_types=1);

namespace TilesWms\Connector\Console\Command;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TilesWms\Connector\Model\Client\WmsClient;

class SyncAllCommand extends Command
{
    public function __construct(
        private readonly State $appState,
        private readonly WmsClient $wmsClient,
        private readonly ProductCollectionFactory $productCollectionFactory,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly StockRegistryInterface $stockRegistry,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('wms:sync:all')
            ->setDescription('Synchronize Warehouses, Products, and Inventory with Tiles WMS')
            ->addOption('test', null, InputOption::VALUE_NONE, 'Test API handshake only')
            ->addOption('sources', null, InputOption::VALUE_NONE, 'Sync Warehouses / Sources only')
            ->addOption('products', null, InputOption::VALUE_NONE, 'Sync Catalog Products only')
            ->addOption('stock', null, InputOption::VALUE_NONE, 'Sync Inventory Stock only');

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (\Throwable $e) {
            // Area code already configured
        }

        $output->writeln('<info>=======================================</info>');
        $output->writeln('<info>  Tiles WMS Connector - CLI Sync Tool  </info>');
        $output->writeln('<info>=======================================</info>');

        $testOnly     = $input->getOption('test');
        $sourcesOnly  = $input->getOption('sources');
        $productsOnly = $input->getOption('products');
        $stockOnly    = $input->getOption('stock');
        $syncAll      = !$testOnly && !$sourcesOnly && !$productsOnly && !$stockOnly;

        // 1. Handshake Check
        $output->writeln("\n<comment>1. Testing WMS API Handshake...</comment>");
        $conn = $this->wmsClient->testConnection();
        if (empty($conn['success'])) {
            $output->writeln('<error>Connection Failed: ' . ($conn['error'] ?? 'Handshake failed') . '</error>');
            return Command::FAILURE;
        }
        $tenantName = $conn['data']['tenant_name'] ?? 'Tiles WMS Tenant';
        $output->writeln("<info>✓ Connected successfully! Authenticated Tenant: {$tenantName}</info>");

        if ($testOnly) {
            return Command::SUCCESS;
        }

        // 2. Sync Warehouses
        if ($syncAll || $sourcesOnly) {
            $output->writeln("\n<comment>2. Syncing Sources / Warehouses...</comment>");
            $this->syncSources($output);
        }

        // 3. Sync Catalog Products
        if ($syncAll || $productsOnly) {
            $output->writeln("\n<comment>3. Syncing Catalog Products...</comment>");
            $this->syncProducts($output);
        }

        // 4. Sync Inventory Levels
        if ($syncAll || $stockOnly) {
            $output->writeln("\n<comment>4. Syncing Inventory Stock...</comment>");
            $this->syncStock($output);
        }

        $output->writeln("\n<info>🎉 All synchronization tasks completed successfully!</info>");
        return Command::SUCCESS;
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

    private function syncSources(OutputInterface $output): void
    {
        $sourcesPayload = [
            [
                'code'      => 'magento_main_wh',
                'name'      => 'Magento Central Depot',
                'city'      => 'Ahmedabad',
                'is_active' => true,
            ]
        ];

        $res = $this->wmsClient->syncSources($sourcesPayload);
        if (!empty($res['success'])) {
            $output->writeln('<info>✓ Sources synced successfully.</info>');
        } else {
            $output->writeln('<error>Failed to sync sources: ' . ($res['error'] ?? 'Unknown error') . '</error>');
        }
    }

    private function syncProducts(OutputInterface $output): void
    {
        // Pre-load all category names in 1 query to avoid 2000+ separate queries
        $categoryMap = [];
        try {
            $catCollection = $this->categoryCollectionFactory->create()->addAttributeToSelect('name');
            foreach ($catCollection as $cat) {
                if ($cat->getName()) {
                    $categoryMap[$cat->getId()] = (string) $cat->getName();
                }
            }
        } catch (\Throwable $e) {
            // fallback
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect(['name', 'price', 'status'])
            ->addCategoryIds()
            ->setPageSize(100);

        $total = $collection->getSize();
        $output->writeln("<comment>Found {$total} products in Magento catalog.</comment>");

        $batch = [];
        $count = 0;

        foreach ($collection as $product) {
            $catIds = $product->getCategoryIds();
            $catId = $catIds[0] ?? null;
            $categoryName = ($catId && isset($categoryMap[$catId])) ? $categoryMap[$catId] : 'General';

            $brand = $this->getSafeAttributeText($product, 'brand');
            $size  = $this->getSafeAttributeText($product, 'size');

            $batch[] = [
                'sku'        => (string) $product->getSku(),
                'name'       => (string) ($product->getName() ?: $product->getSku()),
                'price'      => (float) $product->getPrice(),
                'category'   => $categoryName,
                'brand'      => $brand,
                'size_label' => $size,
                'is_active'  => (int) $product->getStatus() === 1,
            ];

            if (count($batch) >= 50) {
                $this->wmsClient->syncProducts($batch);
                $count += count($batch);
                $output->writeln("  Synced {$count} / {$total} products...");
                $batch = [];
            }
        }

        if (!empty($batch)) {
            $this->wmsClient->syncProducts($batch);
            $count += count($batch);
            $output->writeln("  Synced {$count} / {$total} products.");
        }

        $output->writeln("<info>✓ All products pushed to WMS.</info>");
    }

    private function syncStock(OutputInterface $output): void
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect(['sku']);

        $total = $collection->getSize();
        $output->writeln("<comment>Syncing stock for {$total} products...</comment>");

        $inventoryBatch = [];
        $count = 0;
        foreach ($collection as $product) {
            $sku = (string) $product->getSku();
            try {
                $stockItem = $this->stockRegistry->getStockItemBySku($sku);
                $qty = (float) $stockItem->getQty();
            } catch (\Throwable $e) {
                $qty = 0.0;
            }

            $inventoryBatch[] = [
                'sku'         => $sku,
                'source_code' => 'magento_main_wh',
                'quantity'    => $qty,
            ];

            if (count($inventoryBatch) >= 50) {
                $this->wmsClient->syncInventory($inventoryBatch);
                $count += count($inventoryBatch);
                $output->writeln("  Synced stock for {$count} / {$total} products...");
                $inventoryBatch = [];
            }
        }

        if (!empty($inventoryBatch)) {
            $this->wmsClient->syncInventory($inventoryBatch);
            $count += count($inventoryBatch);
            $output->writeln("  Synced stock for {$count} / {$total} products.");
        }

        $output->writeln("<info>✓ Stock levels synced with WMS.</info>");
    }
}