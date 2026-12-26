<?php

namespace Opotopo\SellerApi\WooCommerce\Admin;

use Opotopo\SellerApi\WooCommerce\Orders\PlatformOrders;
use Opotopo\SellerApi\WooCommerce\Plugin;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Api\Model\FulfillmentResponseDto;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\CourierDay;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\DispatchForm;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\InvalidPlace;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Orders\MissingTrackingNumber;
use OpotopoSellerApiVendor\Opotopo\SellerApi\Problem;
use OpotopoSellerApiVendor\Psr\Http\Message\StreamInterface;
use Throwable;
use WC_Admin_Meta_Boxes;
use WC_Order;
use WP_Post;

final class OrderPanel
{
    public const ACTION = 'opotopo_action';

    public const DISPATCH = 'dispatch';

    public const HAND_OVER = 'hand_over';

    public const CANCEL = 'cancel';

    public const CARRIER_NAME = 'opotopo_carrier_name';

    public const TRACKING_NUMBER = 'opotopo_tracking_number';

    public const TRACKING_URL = 'opotopo_tracking_url';

    public const DROP_OFF_POINT = 'opotopo_drop_off_point';

    public const COURIER_DATE = 'opotopo_courier_date';

    public const COURIER_DAYS = 'opotopo_courier_days';

    public const PLACES = 'opotopo_places';

    public const PICKUP_CODE = 'opotopo_pickup_code';

    public const CANCEL_REASON = 'opotopo_cancel_reason';

    public const DOCUMENT_REQUEST = 'opotopo_seller_api_document';

    public const NONCE = 'opotopo_order_nonce';

    public const NONCE_ACTION = 'opotopo_seller_api_order';

    private const BOX = 'opotopo-fulfillment';

    private const SCRIPT = 'opotopo-seller-api-order';

    private const SCRIPT_PATH = 'vendor-prefixed/vendor/opotopo/seller-api/assets/dispatch-form.js';

    private const CAPABILITY = 'edit_shop_orders';

    private const SAVE_PRIORITY = 60;

    private const WEIGHT_UNIT = 'g';

    private const DIMENSION_UNIT = 'cm';

    private const INDEX = '__index__';

    private const NUMBER = '__number__';

    private const CHUNK = 8192;

    private array $fulfillments = [];

    private array $failures = [];

    public function __construct(private readonly Plugin $plugin) {}

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'box'], 10, 2);
        add_action('woocommerce_process_shop_order_meta', [$this, 'save'], self::SAVE_PRIORITY);
        add_action('admin_post_'.self::DOCUMENT_REQUEST, [$this, 'download']);
    }

    public function box(string $screen, mixed $object): void
    {
        $order = $object instanceof WP_Post ? wc_get_order($object->ID) : $object;
        if ($order instanceof WC_Order && PlatformOrders::fulfillmentId($order) !== '') {
            add_meta_box(self::BOX, __('OPOTOPO', 'opotopo-seller-api'), fn () => $this->render($order), $screen, 'normal', 'high');
        }
    }

    public function save(int $orderId): void
    {
        if (! wp_verify_nonce(sanitize_key(wp_unslash($_POST[self::NONCE] ?? '')), self::NONCE_ACTION)) {
            return;
        }
        $input = (array) wp_unslash($_POST);
        $action = sanitize_key($input[self::ACTION] ?? '');
        $order = wc_get_order($orderId);
        if (! $order instanceof WC_Order || PlatformOrders::fulfillmentId($order) === '' || ! current_user_can(self::CAPABILITY)) {
            return;
        }
        try {
            match ($action) {
                self::DISPATCH => $this->dispatch($order, $input),
                self::HAND_OVER => $this->plugin->orders()->handOver($order, (string) self::field($input, self::PICKUP_CODE)),
                self::CANCEL => $this->plugin->orders()->cancel($order, self::field($input, self::CANCEL_REASON)),
                default => null,
            };
        } catch (Throwable $failure) {
            /* translators: %s: reason OPOTOPO gave for the refusal */
            WC_Admin_Meta_Boxes::add_error(sprintf(__('OPOTOPO refused the action: %s', 'opotopo-seller-api'), Problem::message($failure)));
        }
    }

    public function document(WC_Order $order, string $type): ?StreamInterface
    {
        $shipmentId = in_array($type, DispatchForm::DOCUMENTS, true) ? $this->read($order)['shipmentId'] ?? null : null;

        return $shipmentId === null ? null : $this->plugin->orders()->document($shipmentId, $type);
    }

    public function download(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to download shipment documents.', 'opotopo-seller-api'), 403);
        }
        check_admin_referer(self::DOCUMENT_REQUEST);
        $order = wc_get_order(absint($_GET['order'] ?? 0));
        $type = sanitize_text_field(wp_unslash($_GET['type'] ?? ''));
        try {
            $document = $order instanceof WC_Order ? $this->document($order, $type) : null;
        } catch (Throwable $failure) {
            wp_die(esc_html(Problem::message($failure)), 502);
        }
        if ($document === null) {
            wp_die(esc_html__('The order has no such shipment document.', 'opotopo-seller-api'), 404);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="'.strtolower($type).'-'.$order->get_order_number().'.pdf"');
        while (! $document->eof()) {
            echo $document->read(self::CHUNK); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF file body.
        }
        exit;
    }

    private function dispatch(WC_Order $order, array $input): void
    {
        $fulfillment = $this->read($order);
        if ($fulfillment === null) {
            throw $this->failures[$order->get_id()];
        }
        try {
            $request = DispatchForm::request(
                $fulfillment,
                [
                    'carrierName' => self::field($input, self::CARRIER_NAME),
                    'trackingNumber' => self::field($input, self::TRACKING_NUMBER),
                    'trackingUrl' => self::field($input, self::TRACKING_URL),
                    DispatchForm::DROP_OFF_POINT => self::field($input, self::DROP_OFF_POINT),
                    DispatchForm::COURIER_DATE => self::field($input, self::COURIER_DATE),
                    DispatchForm::COURIER_DAYS => (array) map_deep($input[self::COURIER_DAYS] ?? [], 'sanitize_text_field'),
                ],
                array_values((array) map_deep($input[self::PLACES] ?? [], 'sanitize_text_field')),
                fn (float $weight) => wc_get_weight($weight, self::WEIGHT_UNIT),
                fn (float $dimension) => wc_get_dimension($dimension, self::DIMENSION_UNIT),
            );
        } catch (InvalidPlace $place) {
            /* translators: %d: number of the shipment place */
            WC_Admin_Meta_Boxes::add_error(sprintf(__('Place %d: enter the weight and all three dimensions.', 'opotopo-seller-api'), $place->number));

            return;
        } catch (MissingTrackingNumber) {
            WC_Admin_Meta_Boxes::add_error(__('Enter the tracking number.', 'opotopo-seller-api'));

            return;
        }
        $this->plugin->orders()->dispatch($order, $request);
    }

    private function read(WC_Order $order): ?FulfillmentResponseDto
    {
        $id = $order->get_id();
        if (! array_key_exists($id, $this->fulfillments)) {
            try {
                $this->fulfillments[$id] = $this->plugin->orders()->fulfillment($order);
            } catch (Throwable $failure) {
                $this->fulfillments[$id] = null;
                $this->failures[$id] = $failure;
            }
        }

        return $this->fulfillments[$id];
    }

    private function render(WC_Order $order): void
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE, false);
        $fulfillment = $this->read($order);
        if ($fulfillment === null) {
            echo '<div class="notice notice-error inline"><p>'.esc_html(sprintf(
                /* translators: %s: reason the order could not be read */
                __('The OPOTOPO order could not be read: %s', 'opotopo-seller-api'),
                Problem::message($this->failures[$order->get_id()]),
            )).'</p></div>';

            return;
        }
        $available = $fulfillment['availableActions'];
        $method = $fulfillment['method'];
        echo '<p><strong>'.esc_html(PlatformOrders::status($fulfillment['status'])).'</strong> · '.esc_html(PlatformOrders::method($method)).'</p>';
        if (isset($fulfillment['trackingNumber'])) {
            echo '<p>'.esc_html(implode(' ', array_filter([$fulfillment['carrierName'] ?? null, $fulfillment['trackingNumber']]))).'</p>';
        }
        if (in_array('DISPATCH', $available, true) && isset($fulfillment['dispatchDueAt'])) {
            echo '<p>'.esc_html(sprintf(
                /* translators: %s: hand-over deadline date and time */
                __('Hand over by %s', 'opotopo-seller-api'),
                wp_date(get_option('date_format').' '.get_option('time_format'), strtotime($fulfillment['dispatchDueAt'])),
            )).'</p>';
        }
        if (isset($fulfillment['shipmentId'])) {
            $this->documents($order);
        }
        if (in_array('DISPATCH', $available, true)) {
            match (true) {
                $method === DispatchForm::OWN_DELIVERY => self::tracking(),
                in_array($method, DispatchForm::CARRIER, true) => $this->carrier($order, $fulfillment),
                default => null,
            };
            echo '<p><button type="submit" class="button button-primary" name="'.esc_attr(self::ACTION).'" value="'.esc_attr(self::DISPATCH).'">'
                .esc_html(self::dispatchLabel($method)).'</button></p>';
        }
        if (in_array('HAND_OVER', $available, true)) {
            echo '<p><label for="'.esc_attr(self::PICKUP_CODE).'">'.esc_html__('Buyer pickup code', 'opotopo-seller-api').'</label><br>'
                .'<input class="regular-text" type="text" inputmode="numeric" autocomplete="off" id="'.esc_attr(self::PICKUP_CODE).'" name="'.esc_attr(self::PICKUP_CODE).'"></p>'
                .'<p>'.esc_html__('Give the item only after the code is accepted: that is when the payment is charged.', 'opotopo-seller-api').'</p>'
                .'<p><button type="submit" class="button button-primary" name="'.esc_attr(self::ACTION).'" value="'.esc_attr(self::HAND_OVER).'">'
                .esc_html__('Hand over by code', 'opotopo-seller-api').'</button></p>';
        }
        if (in_array('CANCEL', $available, true)) {
            echo '<p><label for="'.esc_attr(self::CANCEL_REASON).'">'.esc_html__('Cancellation reason', 'opotopo-seller-api').'</label><br>'
                .'<textarea class="large-text" rows="2" id="'.esc_attr(self::CANCEL_REASON).'" name="'.esc_attr(self::CANCEL_REASON).'"></textarea></p>'
                .'<p><button type="submit" class="button" name="'.esc_attr(self::ACTION).'" value="'.esc_attr(self::CANCEL).'">'
                .esc_html__('Cancel the order on OPOTOPO', 'opotopo-seller-api').'</button></p>';
        }
    }

    private function documents(WC_Order $order): void
    {
        $labels = ['LABEL' => __('Label', 'opotopo-seller-api'), 'WAYBILL' => __('Waybill', 'opotopo-seller-api')];
        echo '<p>';
        foreach (DispatchForm::DOCUMENTS as $type) {
            echo '<a class="button" href="'.esc_url(wp_nonce_url(add_query_arg(
                ['action' => self::DOCUMENT_REQUEST, 'order' => $order->get_id(), 'type' => $type],
                admin_url('admin-post.php'),
            ), self::DOCUMENT_REQUEST)).'">'.esc_html($labels[$type]).'</a> ';
        }
        echo '</p>';
    }

    private static function tracking(): void
    {
        foreach ([
            self::CARRIER_NAME => [__('Delivery service', 'opotopo-seller-api'), 'text'],
            self::TRACKING_NUMBER => [__('Tracking number', 'opotopo-seller-api'), 'text'],
            self::TRACKING_URL => [__('Tracking address', 'opotopo-seller-api'), 'url'],
        ] as $name => [$label, $type]) {
            echo '<p><label for="'.esc_attr($name).'">'.esc_html($label).'</label><br>'
                .'<input class="regular-text" type="'.esc_attr($type).'" id="'.esc_attr($name).'" name="'.esc_attr($name).'"></p>';
        }
    }

    private function carrier(WC_Order $order, FulfillmentResponseDto $fulfillment): void
    {
        try {
            $points = $this->plugin->orders()->dropOffPoints($order);
        } catch (Throwable $failure) {
            $points = [];
            /* translators: %s: reason the drop-off points could not be read */
            self::warning(sprintf(__('Drop-off points could not be read: %s', 'opotopo-seller-api'), Problem::message($failure)));
        }
        try {
            $days = $this->plugin->orders()->courierDays($order);
        } catch (Throwable $failure) {
            $days = null;
            /* translators: %s: reason the courier pickup days could not be read */
            self::warning(sprintf(__('Courier pickup days could not be read, the courier will come on the nearest day: %s', 'opotopo-seller-api'), Problem::message($failure)));
        }
        if ($days === []) {
            self::warning(__('The carrier does not collect from your sender address: choose a drop-off point.', 'opotopo-seller-api'));
        }
        wp_enqueue_script(self::SCRIPT, $this->plugin->url(self::SCRIPT_PATH), [], $this->plugin->version(), true);
        echo '<div data-opotopo-dispatch><p><label for="'.esc_attr(self::DROP_OFF_POINT).'">'.esc_html__('Hand over to the carrier', 'opotopo-seller-api').'</label><br>'
            .'<select id="'.esc_attr(self::DROP_OFF_POINT).'" name="'.esc_attr(self::DROP_OFF_POINT).'" autocomplete="off" data-opotopo-drop-off>';
        if ($days !== []) {
            echo '<option value="">'.esc_html__('Carrier courier pickup', 'opotopo-seller-api').'</option>';
        }
        foreach ($points as $point) {
            echo '<option value="'.esc_attr($point['externalId']).'">'.esc_html(implode(' — ', array_filter([$point['name'] ?? null, $point['addressLine'] ?? null]))).'</option>';
        }
        echo '</select></p>';
        if ($days) {
            self::courier($days);
        }
        echo '<div data-opotopo-places><p>'.esc_html__('Without places, every unit ships as its own place with the product package.', 'opotopo-seller-api').'</p>';
        self::place($fulfillment, '0', '1');
        echo '<template>';
        self::place($fulfillment, self::INDEX, self::NUMBER);
        echo '</template></div>'
            .'<p><button type="button" class="button" data-opotopo-add-place>'.esc_html__('Add place', 'opotopo-seller-api').'</button></p></div>';
    }

    private static function warning(string $text): void
    {
        echo '<div class="notice notice-warning inline"><p>'.esc_html($text).'</p></div>';
    }

    /**
     * @param  non-empty-list<CourierDay>  $days
     */
    private static function courier(array $days): void
    {
        echo '<div data-opotopo-courier><p><label for="'.esc_attr(self::COURIER_DATE).'">'.esc_html__('Courier pickup day', 'opotopo-seller-api').'</label><br>'
            .'<select id="'.esc_attr(self::COURIER_DATE).'" name="'.esc_attr(self::COURIER_DATE).'" autocomplete="off" data-opotopo-courier-date>';
        foreach ($days as $day) {
            echo '<option value="'.esc_attr($day->date).'">'.esc_html(mysql2date(get_option('date_format'), $day->date)).'</option>';
        }
        echo '</select></p>';
        foreach ($days as $index => $day) {
            echo '<p data-opotopo-courier-day="'.esc_attr($day->date).'"'.($index === 0 ? '' : ' hidden').'>';
            foreach (DispatchForm::COURIER_HOURS as $edge) {
                echo '<label>'.esc_html($edge === DispatchForm::COURIER_FROM ? __('From', 'opotopo-seller-api') : __('To', 'opotopo-seller-api'))
                    .' <select name="'.esc_attr(self::COURIER_DAYS.'['.$day->date.']['.$edge.']').'" autocomplete="off">';
                foreach ($day->hours[$edge] as $time) {
                    echo '<option'.selected($time, $day->proposed[$edge], false).'>'.esc_html($time).'</option>';
                }
                echo '</select></label> ';
            }
            echo '</p>';
        }
        echo '</div>';
    }

    private static function place(FulfillmentResponseDto $fulfillment, string $index, string $number): void
    {
        $weightUnit = get_option('woocommerce_weight_unit');
        $dimensionUnit = get_option('woocommerce_dimension_unit');
        /* translators: %s: number of the shipment place */
        echo '<fieldset data-opotopo-place><legend>'.esc_html(sprintf(__('Place %s', 'opotopo-seller-api'), $number)).'</legend><p>';
        foreach (DispatchForm::SIZES as $size) {
            $label = match ($size) {
                /* translators: %s: weight unit */
                'weight' => sprintf(__('Weight, %s', 'opotopo-seller-api'), $weightUnit),
                /* translators: %s: dimension unit */
                'length' => sprintf(__('Length, %s', 'opotopo-seller-api'), $dimensionUnit),
                /* translators: %s: dimension unit */
                'width' => sprintf(__('Width, %s', 'opotopo-seller-api'), $dimensionUnit),
                /* translators: %s: dimension unit */
                'height' => sprintf(__('Height, %s', 'opotopo-seller-api'), $dimensionUnit),
            };
            echo '<label>'.esc_html($label).' <input class="small-text" type="number" min="0" step="any" name="'
                .esc_attr(self::PLACES.'['.$index.']['.$size.']').'"></label> ';
        }
        echo '</p>';
        foreach ($fulfillment['items'] as $line) {
            echo '<p><label>'.esc_html(implode(' — ', array_filter([$line['title'] ?? null, $line['variantName'] ?? null])))
                .' <input class="small-text" type="number" min="0" step="any" max="'.esc_attr((string) $line['quantity']).'" name="'
                .esc_attr(self::PLACES.'['.$index.']['.DispatchForm::LINES.']['.$line['id'].']').'"></label></p>';
        }
        echo '</fieldset>';
    }

    private static function dispatchLabel(string $method): string
    {
        return match (true) {
            $method === DispatchForm::OWN_DELIVERY => __('Hand over to delivery', 'opotopo-seller-api'),
            $method === DispatchForm::PICKUP => __('Ready for pickup', 'opotopo-seller-api'),
            default => __('Ship with the carrier', 'opotopo-seller-api'),
        };
    }

    private static function field(array $input, string $name): ?string
    {
        $value = trim(sanitize_text_field($input[$name] ?? ''));

        return $value === '' ? null : $value;
    }
}
