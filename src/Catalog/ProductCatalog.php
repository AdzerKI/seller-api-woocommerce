<?php

namespace Opotopo\SellerApi\WooCommerce\Catalog;

use DateTimeImmutable;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Catalog\KeyedCatalogSource;
use WC_Product;

final class ProductCatalog implements KeyedCatalogSource
{
    public const TYPES = ['simple', 'variable'];

    private const STATUS = 'publish';

    private const HIDDEN = 'hidden';

    private const PAGE = 100;

    public function mapping(): array
    {
        return [
            'shop_category' => ProductRecord::SHOP_CATEGORY,
            'fields' => [
                'sku' => ProductRecord::SKU,
                'title' => ProductRecord::TITLE,
                'description' => ProductRecord::DESCRIPTION,
                'price' => ProductRecord::PRICE,
                'quantity' => ProductRecord::QUANTITY,
                'quantityAt' => ProductRecord::QUANTITY_AT,
                'stockTracked' => ProductRecord::STOCK_TRACKED,
                'barcode' => ProductRecord::BARCODE,
                'brand' => ProductRecord::BRAND,
            ],
            'attributes' => ProductRecord::ATTRIBUTES,
            'images' => ['cover' => ProductRecord::COVER, 'gallery' => ProductRecord::GALLERY],
            'variants' => [
                'each' => ProductRecord::VARIANTS,
                'name' => VariantRecord::NAME,
                'price' => VariantRecord::PRICE,
                'quantity' => VariantRecord::QUANTITY,
                'stock_tracked' => VariantRecord::STOCK_TRACKED,
                'attributes' => VariantRecord::ATTRIBUTES,
                'image' => VariantRecord::IMAGE,
                'files' => VariantRecord::FILES,
            ],
            'parcel' => [
                'weight' => ProductRecord::WEIGHT,
                'length' => ProductRecord::LENGTH,
                'width' => ProductRecord::WIDTH,
                'height' => ProductRecord::HEIGHT,
            ],
            'product_card' => ['code' => ProductRecord::PRODUCT_CODE],
        ];
    }

    public function records(): iterable
    {
        return $this->select([]);
    }

    public function recordsOf(array $keys): iterable
    {
        $ids = array_values(array_filter(array_map('intval', $keys)));

        return $ids === [] ? [] : $this->select(['include' => $ids]);
    }

    private function select(array $filter): iterable
    {
        $ids = wc_get_products(array_merge([
            'status' => self::STATUS,
            'type' => self::TYPES,
            'limit' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'ids',
        ], $filter));
        foreach (array_chunk($ids, self::PAGE) as $chunk) {
            $readAt = new DateTimeImmutable;
            _prime_post_caches($chunk);
            foreach ($chunk as $id) {
                $product = wc_get_product($id);
                if ($product instanceof WC_Product && $product->get_catalog_visibility() !== self::HIDDEN) {
                    yield new ProductRecord($product, $readAt);
                }
            }
            wp_cache_flush_runtime();
        }
    }
}
