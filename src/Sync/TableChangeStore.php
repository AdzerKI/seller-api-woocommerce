<?php

namespace Opotopo\SellerApi\WooCommerce\Sync;

use Opotopo\SellerApi\WooCommerce\Schema;

final class TableChangeStore
{
    private const MICROSECONDS = 1000000;

    public function add(int $productId): void
    {
        global $wpdb;
        if ($productId <= 0) {
            return;
        }
        $changedAt = (int) (microtime(true) * self::MICROSECONDS);
        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (model_key, changed_at) VALUES (%s, %d) ON DUPLICATE KEY UPDATE changed_at = %d',
            Schema::table(Schema::CHANGES),
            (string) $productId,
            $changedAt,
            $changedAt,
        ));
    }

    /**
     * @return array<string, int>
     */
    public function take(int $limit): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT model_key, changed_at FROM %i ORDER BY changed_at LIMIT %d',
            Schema::table(Schema::CHANGES),
            $limit,
        ), ARRAY_A);

        return array_map('intval', array_column($rows, 'changed_at', 'model_key'));
    }

    /**
     * @param  array<string, int>  $taken
     */
    public function done(array $taken): void
    {
        global $wpdb;
        if ($taken === []) {
            return;
        }
        $arguments = [Schema::table(Schema::CHANGES)];
        foreach ($taken as $key => $changedAt) {
            array_push($arguments, (string) $key, $changedAt);
        }
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE '.implode(' OR ', array_fill(0, count($taken), '(model_key = %s AND changed_at <= %d)')),
            ...$arguments,
        ));
    }
}
