<?php
namespace Opencart\Admin\Controller\Extension\Auxoraship\Module;

class Auxoraship extends \Opencart\System\Engine\Controller {
	private const CANCELLED = ['canceled', 'cancelled', 'denied', 'failed', 'refunded', 'reversed', 'chargeback', 'expired', 'voided'];

	public function index(): void {
		$this->load->language('extension/auxoraship/module/auxoraship');
		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/auxoraship/module/auxoraship', $token)]
		];

		$data['save'] = $this->url->link('extension/auxoraship/module/auxoraship.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');

		$this->load->model('localisation/order_status');
		$data['statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		foreach (['status', 'key', 'shipped', 'notify'] as $name) {
			$data[$name] = $this->config->get('module_auxoraship_' . $name);
		}

		$data['cancelled'] = (array)$this->config->get('module_auxoraship_cancelled');
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/auxoraship/module/auxoraship', $data));
	}

	public function save(): void {
		$this->load->language('extension/auxoraship/module/auxoraship');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/auxoraship/module/auxoraship')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$post = $this->request->post;

			$this->store([
				'module_auxoraship_status'    => !empty($post['status']) ? 1 : 0,
				'module_auxoraship_key'       => !empty($post['new_key']) ? bin2hex(random_bytes(24)) : $this->config->get('module_auxoraship_key'),
				'module_auxoraship_shipped'   => (int)($post['shipped'] ?? 0),
				'module_auxoraship_cancelled' => array_map('intval', (array)($post['cancelled'] ?? [])),
				'module_auxoraship_notify'    => !empty($post['notify']) ? 1 : 0,
				'module_auxoraship_hook'      => $this->config->get('module_auxoraship_hook'),
				'module_auxoraship_secret'    => $this->config->get('module_auxoraship_secret')
			]);

			$json['success'] = $this->language->get('text_success');
			$json['redirect'] = str_replace('&amp;', '&', $this->url->link('extension/auxoraship/module/auxoraship', 'user_token=' . $this->session->data['user_token']));
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		$this->load->model('localisation/order_status');

		$cancelled = [];
		$shipped = 0;

		foreach ($this->model_localisation_order_status->getOrderStatuses() as $status) {
			$name = strtolower($status['name']);

			if (in_array($name, self::CANCELLED)) {
				$cancelled[] = (int)$status['order_status_id'];
			} elseif ($name == 'shipped') {
				$shipped = (int)$status['order_status_id'];
			}
		}

		$this->store(['module_auxoraship_status' => 1, 'module_auxoraship_key' => bin2hex(random_bytes(24)), 'module_auxoraship_shipped' => $shipped, 'module_auxoraship_cancelled' => $cancelled, 'module_auxoraship_notify' => 1, 'module_auxoraship_hook' => '', 'module_auxoraship_secret' => '']);

		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode('auxoraship');
		$this->model_setting_event->addEvent(['code' => 'auxoraship', 'description' => 'Tells Auxoraship when an order changes', 'trigger' => 'catalog/model/checkout/order.addHistory/after', 'action' => 'extension/auxoraship/module/auxoraship.changed', 'status' => true, 'sort_order' => 100]);
	}

	public function uninstall(): void {
		$this->load->model('setting/event');
		$this->model_setting_event->deleteEventByCode('auxoraship');
	}

	private function store(array $data): void {
		$this->load->model('setting/setting');
		$this->model_setting_setting->editSetting('module_auxoraship', $data);
	}
}
