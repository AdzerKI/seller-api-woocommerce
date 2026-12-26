=== OPOTOPO Seller API ===
Contributors: masstech
Tags: marketplace, catalog sync, product export, orders, stock
Tested up to: 7.2
Stable tag: 1.6.0
License: MIT
License URI: https://opensource.org/license/mit

Publishes the WooCommerce catalog on the OPOTOPO marketplace and turns marketplace purchases into WooCommerce orders.

== Description ==

The plugin keeps WooCommerce products listed on the OPOTOPO marketplace through the Seller API:

* creates and updates listings from simple and variable products, variations and stock
* withdraws listings of products that left the catalog
* syncs on every product and stock change and runs a full sync hourly
* turns marketplace purchases into paid WooCommerce orders and follows the marketplace order status
* fulfills marketplace orders from the WooCommerce order screen: handover with a tracking number, pickup readiness, cancellation, shipment by a marketplace carrier
* refunds accepted returns and withdrawn purchases, restocks the goods that came back

Setup and field reference: [WooCommerce client guide](https://opotopo.com/en/knowledge/developers/klient-dlya-woocommerce). Source code: [github.com/AdzerKI/seller-api-woocommerce](https://github.com/AdzerKI/seller-api-woocommerce).

== Installation ==

1. Install and activate the plugin; WooCommerce must be active.
2. WooCommerce → Settings → OPOTOPO: enter the API key of the OPOTOPO account and, for an organization, its ID.
3. Add the webhook address shown on the same tab to the OPOTOPO API section with its signing secret to receive orders.

== External services ==

The plugin connects to the OPOTOPO marketplace API (`https://api.opotopo.com` by default, the "Platform address" setting) of OOO MASSTECH, the marketplace operator, using the API key entered in the settings.

* On product, variation and stock changes and on the hourly sync it sends published products: titles, descriptions, prices, SKUs, GTINs, TN VED or OKPD 2 codes, brands, visible attributes, category paths, weights, dimensions, stock quantities, image addresses and downloadable files.
* On opening and saving a marketplace order in WooCommerce it reads the marketplace order with its drop-off points and courier pickup days and sends the chosen fulfillment action with its fields: tracking number, courier pickup time, parcels, cancellation reason.
* The marketplace sends purchase, withdrawal, order status and return status webhooks with order lines and the recipient name, phone and delivery address to the store webhook address.

Terms of use: https://opotopo.com/en/terms. Privacy policy: https://opotopo.com/en/privacy.

== Changelog ==

Release notes: [GitHub releases](https://github.com/AdzerKI/seller-api-woocommerce/releases).
