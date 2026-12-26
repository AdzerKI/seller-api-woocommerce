<?php

namespace Opotopo\SellerApi\WooCommerce\Orders;

use Opotopo\SellerApi\WooCommerce\Catalog\VariantRecord;
use Opotopo\SellerApi\WooCommerce\Lock;
use Opotopo\SellerApi\WooCommerce\Plugin;
use Opotopo\SellerApi\WooCommerce\Sync\TableItemStore;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\LogisticsApi;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\CancelFulfillmentRequestDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\CarrierPointResponseDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\DispatchFulfillmentRequestDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\FulfillmentResponseDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\HandOverFulfillmentRequestDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\OrderApi;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Currency;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\CourierDay;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\DispatchForm;
use OpotopoSellerApiVendor\Opotopo\SellerApi\SellerApiClient;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Webhooks\FulfillmentStatusChanged;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Webhooks\PurchaseCreated;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Webhooks\PurchaseRevoked;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Webhooks\ReturnStatusChanged;
use OpotopoSellerApiVendor\Psr\Http\Message\StreamInterface;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

final class PlatformOrders
{
    public const FULFILLMENT_META = '_opotopo_fulfillment_id';

    public const STATUS_META = '_opotopo_fulfillment_status';

    public const PURCHASE_META = '_opotopo_purchase_id';

    public const SOURCE = 'opotopo';

    private const LOCK = 'fulfillment:';

    private const LOCK_WAIT = 10;

    private const CANCELLED = 'CANCELLED';

    private const STATUSES = ['RECEIVED' => 'completed', self::CANCELLED => 'cancelled'];

    private const REDUCED_META = '_reduced_stock';

    private const RESTOCKED_META = '_restock_refunded_items';

    private const ACTIVE_STATUS = 'processing';

    private readonly OrderApi $api;

    public function __construct(
        private readonly SellerApiClient $client,
        private readonly TableItemStore $items,
    ) {
        $this->api = new OrderApi($client);
    }

    public function __invoke(PurchaseCreated|PurchaseRevoked|FulfillmentStatusChanged|ReturnStatusChanged $event): void
    {
        $fulfillmentId = $event instanceof PurchaseRevoked ? self::fulfillmentOf($event->purchaseId) : $event->fulfillmentId;
        if ($fulfillmentId === null) {
            return;
        }
        self::locked($fulfillmentId, function () use ($event, $fulfillmentId): void {
            $order = self::order($fulfillmentId);
            if ($order === null && ! $event instanceof PurchaseCreated) {
                return;
            }
            // OTO-CLI-0168
            $fulfillment = $this->api->fulfillmentGetById($fulfillmentId);
            $order ??= $this->create($fulfillment);
            if ($order !== null) {
                $this->follow($order, $fulfillment);
            }
        });
    }

    public static function order(string $fulfillmentId): ?WC_Order
    {
        $orders = wc_get_orders([
            'limit' => 1,
            'type' => 'shop_order',
            'status' => array_keys(wc_get_order_statuses()),
            'meta_query' => [['key' => self::FULFILLMENT_META, 'value' => $fulfillmentId]],
        ]);

        return $orders[0] ?? null;
    }

    private static function fulfillmentOf(string $purchaseId): ?string
    {
        global $wpdb;
        $itemId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = %s AND meta_value = %s ORDER BY order_item_id LIMIT 1",
            self::PURCHASE_META,
            $purchaseId,
        ));
        $order = $itemId === 0 ? null : wc_get_order(wc_get_order_id_by_order_item_id($itemId));

        return $order instanceof WC_Order ? self::fulfillmentId($order) : null;
    }

    private static function locked(string $fulfillmentId, callable $work): void
    {
        if (! Lock::acquire(self::LOCK.$fulfillmentId, self::LOCK_WAIT)) {
            throw new RuntimeException('Fulfillment '.esc_html($fulfillmentId).' is locked');
        }
        try {
            $work();
        } finally {
            Lock::release(self::LOCK.$fulfillmentId);
        }
    }

    private function create(FulfillmentResponseDto $fulfillment): ?WC_Order
    {
        $lines = array_filter($fulfillment['items'], static fn (array $line) => ! isset($line['revokedAt']));
        if ($lines === []) {
            return null;
        }
        $order = new WC_Order;
        $order->set_created_via(self::SOURCE);
        $order->set_currency(Currency::PLATFORM);
        $order->set_payment_method_title(__('OPOTOPO', 'opotopo-seller-api'));
        foreach ($lines as $line) {
            $order->add_item($this->line($line));
        }
        $shipping = new WC_Order_Item_Shipping;
        $shipping->set_method_title($fulfillment['tariffCarrierName'] ?? self::method($fulfillment['method']));
        $shipping->set_total($fulfillment['method'] === DispatchForm::OWN_DELIVERY ? (string) ($fulfillment['deliveryPrice'] ?? 0) : '0');
        $order->add_item($shipping);
        $order->set_shipping_first_name($fulfillment['recipientName'] ?? '');
        $order->set_shipping_phone($fulfillment['recipientPhone'] ?? '');
        $order->set_shipping_address_1($fulfillment['deliveryAddressLine'] ?? $fulfillment['carrierPointAddressLine'] ?? $fulfillment['pickupAddressLine'] ?? '');
        $order->set_shipping_city($fulfillment['carrierPointCity'] ?? '');
        $order->set_shipping_postcode($fulfillment['deliveryPostalCode'] ?? '');
        $order->set_customer_note($fulfillment['deliveryComment'] ?? '');
        $order->update_meta_data(self::FULFILLMENT_META, $fulfillment['id']);
        $order->calculate_totals(false);
        $order->set_date_paid(time());
        $order->set_status(self::ACTIVE_STATUS);
        $order->save();
        $order->add_order_note(implode("\n", array_filter([
            /* translators: %s: OPOTOPO order number */
            sprintf(__('OPOTOPO order %s', 'opotopo-seller-api'), $fulfillment['orderId']),
            self::method($fulfillment['method']),
            $fulfillment['carrierPointName'] ?? $fulfillment['pickupLocationName'] ?? null,
        ])));

        return wc_get_order($order->get_id());
    }

    private function line(array $line): WC_Order_Item_Product
    {
        $item = new WC_Order_Item_Product;
        $product = $this->product($line['advertisementId'], $line['variantName'] ?? null);
        if ($product !== null) {
            $item->set_product($product);
        }
        $item->set_name(implode(' — ', array_filter([$line['title'] ?? $product?->get_name(), $line['variantName'] ?? null])));
        $item->set_quantity($line['quantity']);
        $item->set_subtotal((string) $line['amount']);
        $item->set_total((string) $line['amount']);
        $item->add_meta_data(self::PURCHASE_META, $line['id'], true);

        return $item;
    }

    private function product(string $advertisementId, ?string $variant): ?WC_Product
    {
        $key = $this->items->keyOf(Plugin::CATALOG, $advertisementId);
        $product = $key === null ? null : wc_get_product((int) $key);
        if (! $product instanceof WC_Product) {
            return null;
        }
        if (! $product instanceof WC_Product_Variable || $variant === null) {
            return $product;
        }
        foreach ($product->get_children() as $child) {
            $variation = wc_get_product($child);
            if ($variation instanceof WC_Product_Variation && VariantRecord::name($variation) === $variant) {
                return $variation;
            }
        }

        return $product;
    }

    /**
     * @return iterable<int, array{WC_Order_Item_Product, array}>
     */
    private static function purchases(WC_Order $order, FulfillmentResponseDto $fulfillment): iterable
    {
        $lines = array_column($fulfillment['items'], null, 'id');
        foreach ($order->get_items() as $itemId => $item) {
            $line = $lines[$item->get_meta(self::PURCHASE_META)] ?? null;
            if ($line !== null) {
                yield $itemId => [$item, $line];
            }
        }
    }

    // OTO-CLI-0171
    private function refund(WC_Order $order, FulfillmentResponseDto $fulfillment): void
    {
        $refunds = [];
        foreach (self::purchases($order, $fulfillment) as $itemId => [$item, $line]) {
            $share = min(1, $line['refundedQuantity'] / $line['quantity']);
            $quantity = wc_stock_amount($line['refundedQuantity']) - abs($order->get_qty_refunded_for_item($itemId));
            $total = round($item->get_total() * $share - $order->get_total_refunded_for_item($itemId), wc_get_price_decimals());
            if ($quantity > 0 || $total > 0) {
                $refunds[$itemId] = ['qty' => max(0, $quantity), 'refund_total' => max(0, $total)];
            }
        }
        if ($refunds === []) {
            return;
        }
        $refund = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => min(array_sum(array_column($refunds, 'refund_total')), (float) $order->get_remaining_refund_amount()),
            'reason' => __('Refunded on OPOTOPO', 'opotopo-seller-api'),
            'line_items' => $refunds,
            'refund_payment' => false,
            'restock_items' => false,
        ]);
        if (is_wp_error($refund)) {
            throw new RuntimeException(esc_html($refund->get_error_message()));
        }
    }

    // OTO-CLI-0171
    private function restock(WC_Order $order, FulfillmentResponseDto $fulfillment): void
    {
        $returned = [];
        foreach (self::purchases($order, $fulfillment) as $itemId => [$item, $line]) {
            $quantity = min(
                wc_stock_amount($line['restockedQuantity']) - (int) $item->get_meta(self::RESTOCKED_META),
                (int) $item->get_meta(self::REDUCED_META),
            );
            if ($quantity > 0) {
                $returned[$itemId] = ['qty' => $quantity];
            }
        }
        if ($returned !== []) {
            wc_restock_refunded_items($order, $returned);
        }
    }

    public function fulfillment(WC_Order $order): FulfillmentResponseDto
    {
        return $this->api->fulfillmentGetById(self::fulfillmentId($order));
    }

    /**
     * @return list<CarrierPointResponseDto>
     */
    public function dropOffPoints(WC_Order $order): array
    {
        return $this->api->fulfillmentDropOffPoints(self::fulfillmentId($order));
    }

    /**
     * @return list<CourierDay>
     */
    public function courierDays(WC_Order $order): array
    {
        return array_map(CourierDay::of(...), $this->api->fulfillmentCourierDays(self::fulfillmentId($order)));
    }

    public function dispatch(WC_Order $order, DispatchFulfillmentRequestDto $request): void
    {
        $this->advance($order, fn (string $fulfillmentId) => $this->api->fulfillmentDispatch($fulfillmentId, $request));
    }

    public function handOver(WC_Order $order, string $pickupCode): void
    {
        $this->advance($order, fn (string $fulfillmentId) => $this->api->fulfillmentHandOver(
            $fulfillmentId,
            new HandOverFulfillmentRequestDto(['pickupCode' => $pickupCode]),
        ));
    }

    public function cancel(WC_Order $order, ?string $reason): void
    {
        $this->advance($order, fn (string $fulfillmentId) => $this->api->fulfillmentCancel(
            $fulfillmentId,
            new CancelFulfillmentRequestDto(['reason' => $reason]),
        ));
    }

    private function advance(WC_Order $order, callable $action): void
    {
        $fulfillmentId = self::fulfillmentId($order);
        self::locked($fulfillmentId, function () use ($order, $action, $fulfillmentId): void {
            $fulfillment = $action($fulfillmentId);
            $this->follow(wc_get_order($order->get_id()), $fulfillment);
        });
    }

    public function document(string $shipmentId, string $type): StreamInterface
    {
        return (new LogisticsApi($this->client))->document($shipmentId, $type);
    }

    public static function fulfillmentId(WC_Order $order): string
    {
        return (string) $order->get_meta(self::FULFILLMENT_META);
    }

    private function follow(WC_Order $order, FulfillmentResponseDto $fulfillment): void
    {
        $status = $fulfillment->status;
        $changed = $order->get_meta(self::STATUS_META) !== $status;
        if ($status !== self::CANCELLED) {
            if ($changed) {
                $this->apply($order, $status);
            }
            $this->refund($order, $fulfillment);
            $this->restock($order, $fulfillment);
        } elseif ($changed) {
            $this->restock($order, $fulfillment);
            $order->get_data_store()->set_stock_reduced($order, false);
            $this->apply($order, $status);
        }
    }

    private function apply(WC_Order $order, string $status): void
    {
        $order->update_meta_data(self::STATUS_META, $status);
        $order->set_status(
            self::STATUSES[$status] ?? self::ACTIVE_STATUS,
            /* translators: %s: OPOTOPO order status */
            sprintf(__('OPOTOPO status: %s', 'opotopo-seller-api'), self::status($status)),
        );
        $order->save();
    }

    public static function method(string $method): string
    {
        return match ($method) {
            'COURIER' => __('Seller delivery', 'opotopo-seller-api'),
            'SELLER_PICKUP' => __('Pickup', 'opotopo-seller-api'),
            'CARRIER_DELIVERY' => __('Carrier delivery to the address', 'opotopo-seller-api'),
            'CARRIER_POINT' => __('Carrier pickup point', 'opotopo-seller-api'),
            default => __('Digital delivery', 'opotopo-seller-api'),
        };
    }

    public static function status(string $status): string
    {
        return match ($status) {
            'PENDING' => __('awaiting shipment', 'opotopo-seller-api'),
            'SHIPPED' => __('shipped', 'opotopo-seller-api'),
            'READY_FOR_PICKUP' => __('ready for pickup', 'opotopo-seller-api'),
            'DELIVERED' => __('delivered', 'opotopo-seller-api'),
            'RECEIVED' => __('received by the buyer', 'opotopo-seller-api'),
            'CANCELLED' => __('cancelled', 'opotopo-seller-api'),
            default => $status,
        };
    }
}
