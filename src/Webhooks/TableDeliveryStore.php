<?php

namespace Opotopo\SellerApi\WooCommerce\Webhooks;

use Opotopo\SellerApi\WooCommerce\Lock;
use Opotopo\SellerApi\WooCommerce\Schema;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Webhooks\DeliveryStore;

final class TableDeliveryStore implements DeliveryStore
{
    private const LOCK = 'webhook:';

    private const TTL = 2 * DAY_IN_SECONDS;

    public function acquire(string $webhookId): bool
    {
        return Lock::acquire(self::LOCK.$webhookId);
    }

    public function release(string $webhookId): void
    {
        Lock::release(self::LOCK.$webhookId);
    }

    public function processed(string $webhookId): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE webhook_id = %s', Schema::table(Schema::DELIVERIES), $webhookId)) !== null;
    }

    public function markProcessed(string $webhookId): void
    {
        global $wpdb;
        $table = Schema::table(Schema::DELIVERIES);
        $now = time();
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE processed_at < %d', $table, $now - self::TTL));
        $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (webhook_id, processed_at) VALUES (%s, %d)', $table, $webhookId, $now));
    }
}
