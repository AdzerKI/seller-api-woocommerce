<?php

namespace Opotopo\SellerApi\WooCommerce\Sync;

use DateTimeImmutable;
use DateTimeZone;
use Opotopo\SellerApi\WooCommerce\Schema;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Sync\ItemState;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Sync\ItemStore;

final class TableItemStore implements ItemStore
{
    private const DATETIME = 'Y-m-d H:i:s';

    private const PAGE = 1000;

    public function load(string $catalog): array
    {
        global $wpdb;
        $states = [];
        $after = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM %i WHERE catalog = %s AND id > %d ORDER BY id LIMIT %d',
                Schema::table(Schema::ITEMS),
                $catalog,
                $after,
                self::PAGE,
            ), ARRAY_A);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $states[$row['model_key']] = new ItemState(
                    $row['model_key'],
                    $row['sku'],
                    $row['advertisement_id'],
                    $row['fingerprint'],
                    $row['error'],
                    self::decoded($row['error_details']),
                    $row['synced_at'] === null ? null : new DateTimeImmutable($row['synced_at'], new DateTimeZone('UTC')),
                    $row['error_text'],
                    self::decoded($row['remarks']),
                );
            }
        } while (count($rows) === self::PAGE);

        return $states;
    }

    public function save(string $catalog, ItemState $state): void
    {
        global $wpdb;
        $wpdb->replace(Schema::table(Schema::ITEMS), [
            'catalog' => $catalog,
            'model_key' => $state->key,
            'sku' => $state->sku,
            'advertisement_id' => $state->advertisementId,
            'fingerprint' => $state->fingerprint,
            'error' => $state->error,
            'error_details' => self::encoded($state->errorDetails),
            'synced_at' => $state->syncedAt?->setTimezone(new DateTimeZone('UTC'))->format(self::DATETIME),
            'error_text' => $state->errorText,
            'remarks' => self::encoded($state->remarks),
        ]);
    }

    public function delete(string $catalog, array $keys): void
    {
        global $wpdb;
        if ($keys === []) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE catalog = %s AND model_key IN ('.implode(',', array_fill(0, count($keys), '%s')).')',
            Schema::table(Schema::ITEMS),
            $catalog,
            ...$keys,
        ));
    }

    public function keyOf(string $catalog, string $advertisementId): ?string
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            'SELECT model_key FROM %i WHERE advertisement_id = %s AND catalog = %s LIMIT 1',
            Schema::table(Schema::ITEMS),
            $advertisementId,
            $catalog,
        ));
    }

    /**
     * @return list<array{model_key: string, sku: string, error: ?string, error_details: ?array, error_text: ?string, remarks: ?array}>
     */
    public function issues(string $catalog): array
    {
        global $wpdb;

        return array_map(
            static fn (array $row) => ['error_details' => self::decoded($row['error_details']), 'remarks' => self::decoded($row['remarks'])] + $row,
            $wpdb->get_results($wpdb->prepare(
                'SELECT model_key, sku, error, error_details, error_text, remarks FROM %i WHERE catalog = %s AND (error IS NOT NULL OR remarks IS NOT NULL) ORDER BY error IS NULL, id LIMIT %d',
                Schema::table(Schema::ITEMS),
                $catalog,
                ItemStore::LISTED_FAILURES,
            ), ARRAY_A),
        );
    }

    private static function encoded(?array $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function decoded(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
