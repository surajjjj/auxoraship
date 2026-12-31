<?php
// Lets the Auxoraship panel read orders and products, and take over single orders that have not gone to Shipway yet.
// Taking over marks the order with ship_status 'Auxoraship'; ship_order in app/shop.php must leave such orders alone (see docs/connectors.md).
// Safe to delete: the store works the same without it. The key itself is not stored here, only its hash.
const AUX_HASH = '__HASH__';
$k = $_SERVER['HTTP_X_API_KEY'] ?? '';
if (strlen(AUX_HASH) !== 64 || !hash_equals(AUX_HASH, hash('sha256', $k))) { http_response_code(404); exit; }
define('SKY', 1); require __DIR__ . '/app/core.php';
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
try {
    if (!cfg()) throw new RuntimeException('Not set up');
    $P = fn($r) => (int) round((float) $r * 100); $iso = fn($t) => $t ? date('c', strtotime($t)) : null; $n = 100; $at = (max(1, (int) ($_GET['page'] ?? 1)) - 1) * $n;
    if (($_GET['what'] ?? '') === 'products') {
        $L = all("SELECT id,title,sku,weight_g,cost,price,active FROM products ORDER BY id LIMIT $n OFFSET $at");
        exit(j(['products' => array_map(fn($p) => ['sku' => $p['sku'] ?: 'P' . $p['id'], 'name' => $p['title'], 'weight_g' => (int) $p['weight_g'], 'active' => (int) $p['active']], $L)]));
    }
    if (in_array($_GET['what'] ?? '', ['take', 'courier'], true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit(j(['error' => 'Use POST.'])); }
        require_once __DIR__ . '/app/shop.php';
        if (!str_contains((string) file_get_contents(__DIR__ . '/app/shop.php'), "=== 'Auxoraship'")) { http_response_code(409); exit(j(['error' => 'The store is not ready to hand over orders yet.'])); }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: []; $id = (int) ($in['id'] ?? 0);
        $no = tx(function () use ($id, $in) {
            $o = lockrow('orders', $id); if (!$o || $o['source'] === 'shopify') return 'The store does not know this order.';
            $mine = $o['ship_status'] === 'Auxoraship';
            if ($_GET['what'] === 'courier') { // Only the number: the store moves the status itself, so no customer message goes out from here.
                if (!$mine) return 'This order was not handed over.';
                upd('orders', $id, ['awb' => mb_substr(trim((string) ($in['awb'] ?? '')), 0, 60), 'courier' => mb_substr((string) ($in['courier'] ?? ''), 0, 75), 'updated_at' => now()]); return null;
            }
            if ($mine) return null;
            if (!in_array($o['status'], ['new', 'confirmed', 'packing', 'ready'], true)) return 'In the store it is already ' . $o['status'] . '.';
            if ($o['awb'] || $o['ship_status'] || $o['ship_error']) return 'It has already been sent to Shipway.';
            // A try that is running, or that failed halfway, may have reached Shipway. Only an untouched one is safe.
            foreach (all("SELECT * FROM jobs WHERE kind='ship'") as $x) if ((int) (uj($x['data'])['order'] ?? 0) === $id) {
                if ($x['status'] !== 'waiting' || $x['tries'] > 0 || !q("DELETE FROM jobs WHERE id=? AND status='waiting' AND tries=0", [$x['id']])->rowCount()) return 'It may already be at Shipway. Check it there first.';
            }
            upd('orders', $id, ['ship_status' => 'Auxoraship', 'updated_at' => now()]); event($id, $o['status'], 'Handed over to Auxoraship for the courier'); return null;
        });
        if ($no) { http_response_code(409); exit(j(['error' => $no])); }
        exit(j($_GET['what'] === 'take' ? ['taken' => true] : ['saved' => true]));
    }
    // What changed since then, and everything still on its way, because a new AWB does not change updated_at.
    $since = date('Y-m-d H:i:s', strtotime($_GET['since'] ?? '-1 day') ?: time() - 86400); $far = now(-60 * 86400);
    $O = all("SELECT * FROM orders WHERE source<>'shopify' AND status<>'unpaid' AND NOT (status='cancelled' AND stock_done=0) AND (updated_at>=? OR (created_at>=? AND status NOT IN ('delivered','returned','cancelled'))) ORDER BY id LIMIT $n OFFSET $at", [$since, $far]);
    $I = []; if ($O) foreach (all('SELECT * FROM order_items WHERE order_id IN (' . implode(',', array_map(fn($o) => (int) $o['id'], $O)) . ') ORDER BY id') as $i) $I[$i['order_id']][] = $i;
    $out = [];
    foreach ($O as $o) {
        $total = $P($o['total']); $cod = min($total, $P($o['cod_due'])); $st = $o['status'];
        $r = ['external_order_id' => (string) $o['id'], 'order_number' => $o['no'], 'placed_at' => $iso($o['created_at']), 'source_updated_at' => $iso($o['updated_at']), 'cancelled_at' => $st === 'cancelled' ? $iso($o['updated_at']) : null,
            'payment_method' => $cod <= 0 ? 'prepaid' : ($cod < $total ? 'partial_cod' : 'cod'), 'payment_status' => $o['pay_status'] === 'paid' || $total === 0 ? 'paid' : ($o['paid'] > 0 ? 'partially_paid' : 'pending'),
            'subtotal_minor' => $P($o['subtotal']), 'discount_minor' => $P($o['coupon_off'] + $o['new_off'] + $o['prepaid_off'] + $o['gems_off'] + $o['wallet_used']), 'shipping_minor' => $P($o['ship_fee'] + $o['speed_fee'] + $o['cod_fee']), 'total_minor' => $total, 'cod_amount_minor' => $cod,
            'notes' => $o['note'] ?: null, 'tags' => $o['kind'] === 'customer' ? [] : [$o['kind']],
            'shipping_address' => ['name' => $o['name'] ?: 'Customer', 'phone' => $o['phone'] ?: null, 'email' => $o['email'] ?: null, 'line1' => $o['line1'] ?: '-', 'line2' => $o['line2'] ?: null, 'city' => $o['city'], 'state' => $o['state'], 'postal_code' => $o['pincode'], 'country' => 'IN'],
            'store_shipment' => $o['ship_status'] === 'Auxoraship' ? null : ['state' => in_array($st, ['shipped', 'out', 'delivered', 'returning', 'returned'], true) ? $st : 'waiting', 'by' => 'Shipway', 'courier' => $o['courier'] ?: null, 'awb' => $o['awb'] ?: null, 'url' => rtrim((string) cfg('url', ''), '/') . '/track/' . $o['token'], 'note' => mb_substr($o['ship_error'] ?: $o['ship_status'], 0, 290) ?: null],
            'items' => array_map(fn($i) => ['external_item_id' => (string) $i['id'], 'sku' => $i['sku'] ?: 'P' . $i['product_id'], 'name' => $i['title'], 'quantity' => (int) $i['qty'], 'unit_price_minor' => $P($i['price'])], $I[$o['id']] ?? [])];
        if ($r['store_shipment'] && !str_starts_with((string) $r['store_shipment']['url'], 'https://')) $r['store_shipment']['url'] = null;
        $r['source_version'] = substr(hash('sha256', j($r)), 0, 32); $out[] = $r;
    }
    echo j(['orders' => $out]);
} catch (Throwable $e) { error_log('[sky auxoraship] ' . $e->getMessage()); http_response_code(500); echo '{"error":"The store could not read its orders."}'; }
