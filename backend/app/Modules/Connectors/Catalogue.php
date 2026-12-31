<?php

namespace App\Modules\Connectors;

use App\Modules\Platform\Access;
use Illuminate\Support\Facades\DB;

/** The list of providers with what each one really supports, and where that is documented. Written by the owner role at deploy. */
final class Catalogue
{
    public const CAPABILITIES = [
        'connection_test' => 'Connection test', 'orders_read' => 'Read orders', 'fulfilment_write' => 'Send tracking to the store', 'webhooks' => 'Instant updates (webhooks)', 'rates' => 'Live prices',
        'serviceability' => 'Pincode check', 'booking' => 'Booking and AWB', 'return_booking' => 'Return pickup booking', 'labels' => 'Courier label', 'pickup' => 'Pickup request', 'manifest' => 'Courier manifest', 'cancel' => 'Cancellation',
        'tracking' => 'Tracking', 'ndr' => 'NDR actions', 'wallet' => 'Wallet balance', 'cod_remittance' => 'COD remittance', 'invoices' => 'Courier bills',
        'messages' => 'Send messages', 'message_status' => 'Delivered and read status', 'irn' => 'IRN and QR code', 'irn_cancel' => 'Cancel an IRN', 'files' => 'Read files',
    ];

    private const DELHIVERY = 'https://delhivery-express-api-doc.readme.io/reference/introduction-1';

    private const SHADOWFAX = 'https://developer.shadowfax.in';

    private const AMAZON = 'https://github.com/amzn/selling-partner-api-models/blob/main/models/shipping-api-model/shippingV2.json';

    private const SHOPIFY = 'https://shopify.dev/docs/api/admin-graphql/2026-10';

    private const WOO = 'https://woocommerce.github.io/woocommerce-rest-api-docs/';

    private const MAGENTO = 'https://developer.adobe.com/commerce/webapi/rest/quick-reference/';

    private const BIGCOMMERCE = 'https://docs.bigcommerce.com/docs/rest-management/orders';

    private const PRESTASHOP = 'https://devdocs.prestashop-project.org/9/webservice/';

    private const WIX = 'https://dev.wix.com/docs/api-reference/business-solutions/e-commerce/orders/introduction';

    private const AMAZON_ORDERS = 'https://github.com/amzn/selling-partner-api-models/blob/main/models/orders-api-model/orders_2026-01-01.json';

    private const FLIPKART = 'https://seller.flipkart.com/api-docs/order-api-docs/OMAPIOverview.html';

    private const OPENCART = 'https://github.com/opencart/opencart';

    private const SFTP = 'https://datatracker.ietf.org/doc/html/draft-ietf-secsh-filexfer-02';

    private const MSG91 = 'https://docs.msg91.com/sms/send-sms';

    private const WHATSAPP = 'https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-message-templates';

    private const CLEARTAX = 'https://docs.cleartax.in/cleartax-docs/e-invoicing-api/e-invoicing-api-reference';

    /** code => [name, kind, status, docs, access note, courier code, capabilities: s supported, p partial, m manual, n not available, u unverified] */
    public static function all(): array
    {
        $files = ['cod_remittance' => ['m', null, 'Import the courier file under Money, COD.'], 'invoices' => ['m', null, 'Import the courier bill under Money, Courier bills.']];
        $s = fn (string $url, array $keys, string $level = 's') => array_fill_keys($keys, [$level, $url, null]);
        $planned = array_fill_keys(['booking', 'tracking'], ['u', null, 'Not built yet.']);
        $poll = 'Changed orders are read every 5 minutes.';
        $closed = array_fill_keys(['rates', 'booking', 'labels', 'cancel', 'tracking', 'ndr'], ['u', null, 'The API document is given only to account holders. Add it in the integration builder.']);

        return [
            'delhivery' => ['Delhivery', 'courier', 'beta', self::DELHIVERY, 'Needs an API token and the registered client name. The adapter follows the official document and still has to be checked with a real account.', 'delhivery',
                $s(self::DELHIVERY, ['connection_test', 'rates', 'serviceability', 'booking', 'return_booking', 'labels', 'pickup', 'cancel', 'tracking']) + ['ndr' => ['p', self::DELHIVERY, 'New attempt, new date, address and phone. Return to origin is asked for in Delhivery One.'],
                    'webhooks' => ['p', self::DELHIVERY, 'Delhivery switches it on by hand in 5 to 6 working days.'], 'manifest' => ['n', null, 'Auxoraship prints the manifest.'], 'wallet' => ['n', null, null]] + $files],
            'shadowfax' => ['Shadowfax', 'courier', 'beta', self::SHADOWFAX, 'Needs an API token from Shadowfax 360. Still has to be checked with a real account.', 'shadowfax',
                $s(self::SHADOWFAX, ['connection_test', 'serviceability', 'booking', 'return_booking', 'cancel', 'tracking']) + ['rates' => ['p', self::SHADOWFAX, 'Estimate only. Add your contract as a rate card for exact prices.'], 'labels' => ['p', self::SHADOWFAX, 'If the courier label is not available, Auxoraship prints its own.'],
                    'ndr' => ['p', self::SHADOWFAX, 'New attempt, address, phone and return. A new delivery date is not documented.'], 'webhooks' => ['p', self::SHADOWFAX, 'Used only as a signal; the status is read from the tracking API.'],
                    'pickup' => ['n', null, 'Pickups follow the booking automatically.'], 'manifest' => ['n', null, 'Auxoraship prints the manifest.'], 'wallet' => ['n', null, null]] + $files],
            'amazon_shipping' => ['Amazon Shipping', 'courier', 'beta', self::AMAZON, 'Needs an Amazon developer app with the Amazon Shipping role, and a refresh token from your Amazon Shipping account.', 'amazon_shipping',
                $s(self::AMAZON, ['connection_test', 'rates', 'booking', 'labels', 'cancel', 'tracking']) + ['serviceability' => ['p', self::AMAZON, 'Shown through the price request.'], 'ndr' => ['p', self::AMAZON, 'New attempt, new date and return. A phone change is not documented.'],
                    'webhooks' => ['p', self::AMAZON, 'Amazon support has to switch it on.'], 'return_booking' => ['n', null, 'Not built, because the India return flow is not documented.'], 'pickup' => ['n', null, 'Pickup is planned in the Amazon Shipping panel.'], 'manifest' => ['n', null, 'Auxoraship prints the manifest.'], 'wallet' => ['n', null, null]] + $files],
            'ekart' => ['Ekart', 'courier', config('auxoraship.ekart_enabled') ? 'beta' : 'planned', null, 'Waiting for the official API document, which Ekart gives only to account holders. An adapter based on a public open-source client is ready but switched off until it is checked against that document.', 'ekart', $closed + $files],
            'dtdc' => ['DTDC', 'courier', 'planned', null, 'DTDC gives its API document only to account holders. Ask DTDC for the document and key, then connect it in the integration builder.', 'dtdc', $closed + $files],
            'xpressbees' => ['XpressBees', 'courier', 'planned', null, 'XpressBees gives its API document only to account holders. Ask XpressBees for the document and login, then connect it in the integration builder.', 'xpressbees', $closed + $files],
            'shopify' => ['Shopify', 'channel', 'beta', self::SHOPIFY, 'Needs an app from the Shopify Dev Dashboard, installed on your store. Orders older than 60 days need extra permission from Shopify.', null, $s(self::SHOPIFY, ['connection_test', 'orders_read', 'fulfilment_write', 'webhooks'])],
            'woocommerce' => ['WooCommerce', 'channel', 'beta', self::WOO, 'Needs a REST API key with Read/Write access.', null, $s(self::WOO, ['connection_test', 'orders_read', 'webhooks']) + ['fulfilment_write' => ['p', self::WOO, 'WooCommerce has no tracking field, so the AWB goes into the order data and a note to the buyer.']]],
            'magento' => ['Magento / Adobe Commerce', 'channel', 'beta', self::MAGENTO, 'Needs an integration access token with access to Sales.', null, $s(self::MAGENTO, ['connection_test', 'orders_read', 'fulfilment_write']) + ['webhooks' => ['n', null, $poll]]],
            'bigcommerce' => ['BigCommerce', 'channel', 'beta', self::BIGCOMMERCE, 'Needs a store-level API account with Orders: modify.', null, $s(self::BIGCOMMERCE, ['connection_test', 'orders_read', 'fulfilment_write', 'webhooks'])],
            'prestashop' => ['PrestaShop', 'channel', 'beta', self::PRESTASHOP, 'Needs a webservice key. Works with version 8 and 9.', null, $s(self::PRESTASHOP, ['connection_test', 'orders_read', 'fulfilment_write']) + ['webhooks' => ['n', null, $poll]]],
            'opencart' => ['OpenCart', 'channel', 'beta', self::OPENCART, 'Needs version 4.1 or later and our extension: download it from /downloads/auxoraship.ocmod.zip on this panel. Tried on a real OpenCart 4.1.0.4.', null, $s(self::OPENCART, ['connection_test', 'orders_read', 'fulfilment_write', 'webhooks'])],
            'wix' => ['Wix', 'channel', 'beta', self::WIX, 'Needs an API key with Manage Orders, and the site ID.', null, $s(self::WIX, ['connection_test', 'fulfilment_write']) + ['orders_read' => ['p', self::WIX, 'Wix does not name the payment method. An unpaid order waits on hold until you confirm cash on delivery.'], 'webhooks' => ['n', null, $poll]]],
            'amazon_seller' => ['Amazon marketplace orders', 'channel', 'beta', self::AMAZON_ORDERS, 'Needs an Amazon developer app that is authorised for your seller account. Only orders that you ship yourself are read.', null, $s(self::AMAZON_ORDERS, ['connection_test', 'orders_read']) + ['fulfilment_write' => ['p', self::AMAZON_ORDERS, 'One tracking number for each shipment, with the courier as "Other".'], 'webhooks' => ['n', null, $poll]]],
            'flipkart' => ['Flipkart marketplace orders', 'channel', 'beta', self::FLIPKART, 'Needs a self-access application. Only Self Ship shipments are read, because Flipkart couriers carry all others.', null, $s(self::FLIPKART, ['connection_test']) + ['orders_read' => ['p', self::FLIPKART, 'Flipkart does not always say if an order is cash on delivery. Such an order waits on hold until you confirm it.'],
                'fulfilment_write' => ['p', self::FLIPKART, 'Only with a courier from the Self Ship list of Flipkart.'], 'webhooks' => ['n', null, $poll]]],
            'msg91' => ['MSG91 (SMS)', 'service', 'beta', self::MSG91, 'Needs an MSG91 account with a DLT-approved sender ID and templates. Then add each approved text under Settings, Messages.', null, $s(self::MSG91, ['connection_test', 'messages']) + ['message_status' => ['n', null, 'Not built. See the MSG91 panel for delivery reports.']]],
            'whatsapp_cloud' => ['WhatsApp Business', 'service', 'beta', self::WHATSAPP, 'Uses the WhatsApp Cloud API of Meta. Needs a phone number, a permanent token and templates approved by Meta.', null, $s(self::WHATSAPP, ['connection_test', 'messages', 'message_status'])],
            'cleartax' => ['ClearTax e-invoice', 'service', 'beta', self::CLEARTAX, 'Registers GST invoices to businesses and exports. ClearTax gives you the API address and the token; ask for access to the government-format API.', null, $s(self::CLEARTAX, ['irn', 'irn_cancel']) + ['connection_test' => ['p', self::CLEARTAX, 'Asks for an invoice that does not exist, which proves the login.']]],
            'sftp' => ['SFTP folder', 'service', 'beta', self::SFTP, 'Reads order, product or stock files from a folder on your server every 5 minutes.', null, $s(self::SFTP, ['connection_test', 'files'])],
            'test_courier' => ['Test courier', 'courier', 'live', null, 'For trying the panel. It contacts nobody, moves no parcel and every number starts with TEST.', null, array_fill_keys(['connection_test', 'rates', 'serviceability', 'booking', 'return_booking', 'pickup', 'cancel', 'ndr'], ['m', null, 'Test only.'])],
            'bluedart' => ['Blue Dart', 'courier', 'planned', null, 'Can be connected in the integration builder once you have the API document.', 'bluedart', $planned],
            'india_post' => ['India Post', 'courier', 'planned', null, 'Can be connected in the integration builder once you have the API document.', 'india_post', $planned],
            'meesho' => ['Meesho marketplace orders', 'channel', 'planned', null, 'Meesho has no public API document. Import the order file from the Meesho panel under Orders, Import.', null, ['orders_read' => ['u', null, 'No official document found.']]],
            'dhl' => ['DHL', 'courier', 'planned', null, 'Can be connected in the integration builder.', 'dhl', $planned],
            'fedex' => ['FedEx', 'courier', 'planned', null, 'Can be connected in the integration builder.', 'fedex', $planned],
            'aramex' => ['Aramex', 'courier', 'planned', null, 'Can be connected in the integration builder.', 'aramex', $planned],
            'shiprocket' => ['Shiprocket (aggregator)', 'courier', 'planned', null, 'Can be connected in the integration builder.', 'shiprocket', $planned],
            'shipway' => ['Shipway (aggregator)', 'courier', 'planned', null, 'Can be connected in the integration builder.', 'shipway', $planned],
        ];
    }

    public static function sync(string $connection = 'owner'): void
    {
        $db = DB::connection($connection);
        $db->transaction(function () use ($db) {
            foreach (Access::SCOPES as $code => $text) {
                $db->table('permissions')->updateOrInsert(['code' => $code], ['module' => strtok($code, ':'), 'description' => $text]);
            }
            foreach (self::all() as $code => [$name, $kind, $status, $docs, $note, $courier, $caps]) {
                $db->table('connectors')->updateOrInsert(['code' => $code], ['name' => $name, 'kind' => $kind, 'status' => $status, 'docs_url' => $docs, 'access_note' => $note]);
                $id = $db->table('connectors')->where('code', $code)->value('id');
                $class = Registry::classFor($code);
                $db->table('connector_versions')->updateOrInsert(['connector_id' => $id, 'version' => '1.0'], ['adapter_class' => $class ?? 'none', 'config_schema' => json_encode(['fields' => $class ? $class::fields() : []]), 'released_at' => $class ? '2026-12-31' : null]);
                $version = $db->table('connector_versions')->where('connector_id', $id)->value('id');
                foreach ($caps as $cap => [$level, $url, $notes]) {
                    $db->table('connector_capabilities')->updateOrInsert(['connector_version_id' => $version, 'capability' => $cap], [
                        'support' => ['s' => 'supported', 'p' => 'partial', 'm' => 'manual', 'n' => 'not_available', 'u' => 'unverified'][$level], 'evidence_url' => $url, 'verified_at' => $url ? '2026-12-31' : null, 'notes' => $notes]);
                }
                if ($courier) {
                    $db->table('couriers')->updateOrInsert(['code' => $courier], ['name' => $name]);
                }
            }
            if (! $db->table('postal_codes')->exists()) {
                $rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), explode("\n", trim(gzdecode(file_get_contents(database_path('data/postal_codes_in.csv.gz'))))));
                foreach (array_chunk(array_filter($rows, fn ($r) => preg_match('/^\d{6}$/', $r[0])), 1000) as $part) {
                    $db->table('postal_codes')->insert(array_map(fn ($r) => ['country' => 'IN', 'code' => $r[0], 'city' => $r[1] ?: null, 'district' => $r[2] ?: null, 'state' => $r[3] ?: null, 'is_metro' => in_array(strtolower($r[4]), ['1', 't', 'true'], true), 'is_remote' => in_array(strtolower($r[5]), ['1', 't', 'true'], true)], $part));
                }
            }
        });
    }
}
