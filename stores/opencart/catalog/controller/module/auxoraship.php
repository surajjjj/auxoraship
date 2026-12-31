<?php
namespace Opencart\Catalog\Controller\Extension\Auxoraship\Module;

/** The small API that Auxoraship calls. Every call needs the key from the module page in the X-Auxoraship-Key header. */
class Auxoraship extends \Opencart\System\Engine\Controller {
	public function check(): void {
		if ($this->allowed()) {
			$this->answer(['ok' => true, 'store' => $this->config->get('config_name'), 'opencart' => VERSION]);
		}
	}

	/** Orders changed at or after "since" (unix time), oldest first. */
	public function orders(): void {
		if (!$this->allowed()) {
			return;
		}

		$since = (int)($this->request->get['since'] ?? 0);
		$after = (int)($this->request->get['after'] ?? 0);
		$limit = max(1, min(50, (int)($this->request->get['limit'] ?? 50)));

		$query = $this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "order` WHERE `order_status_id` > 0 AND (`date_modified` > FROM_UNIXTIME(" . $since . ") OR (`date_modified` = FROM_UNIXTIME(" . $since . ") AND `order_id` > " . $after . ")) ORDER BY `date_modified` ASC, `order_id` ASC LIMIT " . $limit);

		$orders = [];

		foreach ($query->rows as $row) {
			$orders[] = $this->read((int)$row['order_id']);
		}

		$this->answer(['orders' => $orders, 'more' => count($orders) == $limit]);
	}

	public function order(): void {
		if (!$this->allowed()) {
			return;
		}

		$order = $this->read((int)($this->request->get['order_id'] ?? 0));

		$order ? $this->answer(['order' => $order]) : $this->answer(['error' => 'No such order'], 404);
	}

	/** Where to report changes. Auxoraship calls this once when the store is connected. */
	public function connect(): void {
		if (!$this->allowed(true)) {
			return;
		}

		$in = $this->input();

		foreach (['hook' => (string)($in['url'] ?? ''), 'secret' => (string)($in['secret'] ?? '')] as $name => $value) {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = 'module_auxoraship_" . $name . "'");
			$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = 'module_auxoraship', `key` = 'module_auxoraship_" . $name . "', `value` = '" . $this->db->escape($value) . "', `serialized` = '0'");
		}

		$this->answer(['ok' => true]);
	}

	/** Adds the tracking number to the order history. The same number is written only once. */
	public function ship(): void {
		if (!$this->allowed(true)) {
			return;
		}

		$in = $this->input();
		$order_id = (int)($in['order_id'] ?? 0);
		$number = trim((string)($in['tracking_number'] ?? ''));

		$this->load->model('checkout/order');
		$order = $this->model_checkout_order->getOrder($order_id);

		if (!$order || $number === '') {
			$this->answer(['error' => 'No such order, or no tracking number'], 422);

			return;
		}

		$comment = trim(($in['courier'] ?? '') . ' ' . $number);
		$url = (string)($in['tracking_url'] ?? '');

		if (preg_match('#^https://#', $url)) {
			$comment .= "\n" . $url;
		}

		$comment = htmlspecialchars($comment, ENT_COMPAT, 'UTF-8');
		$done = $this->db->query("SELECT `order_history_id` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . $order_id . "' AND `comment` = '" . $this->db->escape($comment) . "'");

		if (!$done->num_rows) {
			$shipped = (int)$this->config->get('module_auxoraship_shipped');
			$status = !empty($in['complete']) && $shipped ? $shipped : (int)$order['order_status_id'];
			$this->model_checkout_order->addHistory($order_id, $status, $comment, (bool)$this->config->get('module_auxoraship_notify'), true);
		}

		$this->answer(['ok' => true, 'already' => (bool)$done->num_rows]);
	}

	/** Runs after an order changed. A store must never wait long for us, so the call is short and errors are ignored: the next poll finds the order. */
	public function changed(string &$route = '', array &$args = [], mixed &$output = null): void {
		$url = html_entity_decode((string)$this->config->get('module_auxoraship_hook'), ENT_QUOTES, 'UTF-8');
		$secret = (string)$this->config->get('module_auxoraship_secret');

		if (!$this->config->get('module_auxoraship_status') || !$url || !$secret || empty($args[0])) {
			return;
		}

		$body = json_encode(['order_id' => (int)$args[0], 'at' => time(), 'id' => bin2hex(random_bytes(8))]);

		$curl = curl_init($url);
		curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Auxoraship-Signature: ' . hash_hmac('sha256', $body, $secret)]]);
		curl_exec($curl);
	}

	private function allowed(bool $write = false): bool {
		$key = (string)$this->config->get('module_auxoraship_key');

		if (!$this->config->get('module_auxoraship_status') || !$key || !hash_equals($key, (string)($this->request->server['HTTP_X_AUXORASHIP_KEY'] ?? ''))) {
			$this->answer(['error' => 'The key is wrong or the module is switched off'], 401);

			return false;
		}

		if ($write && $this->request->server['REQUEST_METHOD'] != 'POST') {
			$this->answer(['error' => 'Use POST'], 405);

			return false;
		}

		return true;
	}

	private function input(): array {
		return (array)json_decode((string)file_get_contents('php://input'), true);
	}

	private function answer(array $data, int $status = 200): void {
		if ($status != 200) {
			$this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' ' . $status . ' Error');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($data));
	}

	private function read(int $order_id): array {
		$this->load->model('checkout/order');
		$order = $this->model_checkout_order->getOrder($order_id);

		if (!$order || !(int)$order['order_status_id']) {
			return [];
		}

		$time = $this->db->query("SELECT UNIX_TIMESTAMP(`date_added`) AS `added`, UNIX_TIMESTAMP(`date_modified`) AS `modified` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $order_id . "'")->row;

		$out = ['order_id' => $order_id, 'added' => (int)$time['added'], 'modified' => (int)$time['modified'], 'order_status_id' => (int)$order['order_status_id'], 'cancelled' => in_array((int)$order['order_status_id'], (array)$this->config->get('module_auxoraship_cancelled'))];

		foreach (['order_status', 'email', 'telephone', 'comment', 'currency_code', 'currency_value', 'total', 'payment_method', 'shipping_method'] as $name) {
			$out[$name] = $order[$name] ?? null;
		}

		foreach (['payment', 'shipping'] as $type) {
			foreach (['firstname', 'lastname', 'company', 'address_1', 'address_2', 'city', 'postcode', 'zone', 'iso_code_2'] as $name) {
				$out[$type . '_' . $name] = $order[$type . '_' . $name] ?? '';
			}
		}

		$out['pending'] = (int)$order['order_status_id'] == (int)$this->config->get('config_order_status_id');
		$out['products'] = [];

		foreach ($this->model_checkout_order->getProducts($order_id) as $product) {
			$options = [];

			foreach ($this->model_checkout_order->getOptions($order_id, (int)$product['order_product_id']) as $option) {
				$options[] = $option['name'] . ': ' . $option['value'];
			}

			$out['products'][] = ['order_product_id' => (int)$product['order_product_id'], 'product_id' => (int)$product['product_id'], 'name' => $product['name'], 'model' => $product['model'], 'options' => $options, 'quantity' => (int)$product['quantity'], 'price' => $product['price'], 'tax' => $product['tax']];
		}

		$out['totals'] = [];

		foreach ($this->model_checkout_order->getTotals($order_id) as $total) {
			$out['totals'][] = ['code' => $total['code'], 'value' => $total['value']];
		}

		return $out;
	}
}
