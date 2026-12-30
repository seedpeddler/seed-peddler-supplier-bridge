<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Inventory-only sales: no supplier order, customer identity or address is transmitted. */
final class SharedInventory {
	public static function boot(): void {
		add_action('woocommerce_payment_complete', array(self::class, 'paid'));
		add_action('woocommerce_order_status_changed', function($id, $from, $to) {
			// Offline payments require an explicit manager transition to Processing.
			if ($to === 'processing' && $from !== $to && current_user_can('manage_woocommerce') && (is_admin() || (defined('REST_REQUEST') && REST_REQUEST))) self::paid((int)$id);
		}, 25, 3);
		add_action('spcb_shared_sale', array(self::class, 'send'), 10, 3);
		add_action('spcb_tick', array(self::class, 'tick'), 25);
		add_action('woocommerce_admin_order_data_after_shipping_address', array(self::class, 'panel'));
		add_filter('woocommerce_order_actions', function($actions, $order) {
			if ($order && current_user_can('manage_woocommerce')) foreach ((array)($order->get_meta('_spcb_shared_suppliers') ?: array()) as $sid) {
				$actions['spcb_shared_retry_'.$sid] = 'Retry inventory-only deduction: '.(Multi::records()[$sid]['name'] ?? $sid);
			}
			return $actions;
		}, 45, 2);
		foreach (Multi::records() as $sid => $s) add_action('woocommerce_order_action_spcb_shared_retry_'.$sid, function($order) use ($sid) {
			if (!current_user_can('manage_woocommerce')) return;
			$c=Multi::connection($sid);
			$c->locked('shared-sale-'.$order->get_id(), function() use ($c,$order) {
				$g=$c->load_order($order->get_id());
				if ($g && $g->get_meta('_spcb_shared_state')==='attention') { $g->update_meta_data('_spcb_shared_state','queued'); $g->save(); }
			});
			self::send($order->get_id(), $sid);
		});
		add_action('woocommerce_order_status_changed', function($id, $from, $to, $order) {
			if (!in_array($to, array('refunded','cancelled','failed'), true) || !$order->get_meta('_spcb_shared_suppliers') || $order->get_meta('_spcb_shared_review_'.$to)) return;
			$order->update_meta_data('_spcb_shared_review_'.$to, time());
			$order->add_order_note('Shared inventory: review the supplier deduction before manually restoring stock. No automatic supplier restock or refund was performed.'); $order->save();
		}, 26, 4);
	}
	public static function eligible(Connection $c): bool {
		$s = $c->settings();
		return $s['active'] && $s['mode'] === 'catalog' && !empty($s['shared_inventory']) && !empty($s['shared_inventory_since']);
	}
	public static function paid(int $id): void {
		if (!Multi::enabled()) return;
		try { Bridge::locked('shared-capture-'.$id, function() use ($id) {
			$o = wc_get_order($id); if (!$o || !$o->is_paid()) return;
			$ids = (array)($o->get_meta('_spcb_shared_suppliers') ?: array());
			foreach (Multi::records() as $sid => $s) {
				$c = Multi::connection($sid); if (!self::eligible($c)) continue;
				// Turning on a connection never debits previously placed orders.
				if (!$o->get_date_created() || $o->get_date_created()->getTimestamp() < (int)$s['shared_inventory_since']) continue;
				$g = $c->wrap($o);
				if (!$g->get_meta('_spcb_shared_payload')) {
					$lines = array();
					foreach ($o->get_items() as $item) {
						$p = $item->get_product(); if (!$p || Multi::product_supplier($p) !== $sid) continue;
						$lines[] = array('id'=>(int)$p->get_meta('_spcb_remote_id'), 'quantity'=>(int)$item->get_quantity());
					}
					if (!$lines) continue;
					$key = hash('sha256', $sid.'|'.$o->get_id().'|'.$o->get_order_key().'|shared-sale');
					$g->update_meta_data('_spcb_shared_payload', array('key'=>$key, 'items'=>$lines));
					$g->update_meta_data('_spcb_shared_state', 'queued');
					$ids[] = $sid;
				}
				if (in_array($g->get_meta('_spcb_shared_state'), array('queued','retry'), true)) Bridge::queue('spcb_shared_sale', array($id,$sid,0));
			}
			$o->update_meta_data('_spcb_shared_suppliers', array_values(array_unique($ids))); $o->save();
		}); } catch (\Throwable $e) { Bridge::log('Inventory-only payment capture needs review for order '.absint($id).'.'); }
	}
	public static function send(int $id, string $sid, int $attempt = 0): void {
		if (!Multi::enabled()) return;
		try { $c = Multi::connection($sid); if (!self::eligible($c)) return;
			$c->locked('shared-sale-'.$id, function() use ($c,$id) {
				$o = $c->load_order($id); if (!$o || !$o->is_paid()) return;
				$payload = $o->get_meta('_spcb_shared_payload'); if (!$payload || in_array($o->get_meta('_spcb_shared_state'),array('deducted','attention'),true)) return;
				$r = $c->request('stock_sale', $payload);
				if (($r['state'] ?? '') !== 'deducted' || ($r['key'] ?? '') !== $payload['key']) throw new \RuntimeException('Unconfirmed inventory debit.');
				$o->update_meta_data('_spcb_shared_state', 'deducted'); $o->update_meta_data('_spcb_shared_error', '');
				$o->update_meta_data('_spcb_shared_receipt', array('time'=>time(),'items'=>$r['items'] ?? array()));
				$o->add_order_note('['.$c->id.'] Supplier inventory deducted. Seed Peddler fulfills this order; no supplier fulfillment order or customer address was sent.'); $o->save();
				$c->request_sync();
			});
		} catch (\Throwable $e) {
			if (!isset($c)) return; $o = $c->load_order($id); if (!$o || $o->get_meta('_spcb_shared_state') === 'deducted') return;
			$o->update_meta_data('_spcb_shared_state', $attempt >= 5 ? 'attention' : 'retry');
			$o->update_meta_data('_spcb_shared_error', 'Supplier inventory not confirmed. Check supplier version, shared inventory permission, stock counts and connection; retry the same deduction after resolving.');
			if ($attempt >= 5 && !$o->get_meta('_spcb_shared_notice')) { $o->update_meta_data('_spcb_shared_notice', time()); $o->add_order_note('['.$sid.'] Inventory-only deduction requires attention. No fulfillment order was created.'); }
			$o->save(); if ($attempt < 5) Bridge::queue('spcb_shared_sale', array($id,$sid,$attempt+1), min(300, 15*2**$attempt));
		}
	}
	public static function tick(): void {
		if (!Multi::enabled()) return;
		foreach (Multi::records() as $sid => $s) {
			$c = Multi::connection($sid); if (!self::eligible($c)) continue;
			$orders = $c->query_orders(array('limit'=>25,'status'=>array('processing','completed')), '_spcb_shared_state', array('queued','retry'), 'IN');
			foreach ($orders as $o) Bridge::queue('spcb_shared_sale', array($o->get_id(),$sid,0));
		}
	}
	public static function panel($o): void {
		if (!current_user_can('manage_woocommerce') || !Multi::enabled()) return;
		foreach ((array)($o->get_meta('_spcb_shared_suppliers') ?: array()) as $sid) {
			if (!isset(Multi::records()[$sid])) continue; $g=Multi::connection($sid)->wrap($o);
			echo '<p><strong>'.esc_html(Multi::records()[$sid]['name']).' Â· inventory only</strong><br>'.esc_html($g->get_meta('_spcb_shared_state')).'<br>'.esc_html($g->get_meta('_spcb_shared_error')).'</p>';
		}
	}
	/** Supplier-side receipt is committed in the SAME InnoDB transaction as the stock change. */
	public static function supplier(array $payload): array {
		if (empty(Bridge::settings()['shared_inventory'])) throw new \RuntimeException('Shared inventory is not enabled by the supplier.');
		$key = $payload['key'] ?? ''; if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) throw new \InvalidArgumentException('Invalid inventory key.');
		$items = $payload['items'] ?? null; if (!is_array($items) || !$items || count($items)>100) throw new \InvalidArgumentException('Invalid inventory lines.');
		$lines = array(); foreach ($items as $line) {
			if (!is_array($line) || !is_int($line['id'] ?? null) || $line['id']<1 || !is_int($line['quantity'] ?? null) || $line['quantity']<1 || $line['quantity']>10000) throw new \InvalidArgumentException('Invalid inventory quantity.');
			$lines[$line['id']] = ($lines[$line['id']] ?? 0)+$line['quantity'];
		} ksort($lines); $hash=hash('sha256', wp_json_encode($lines));
		return Bridge::locked('shared-inventory', function() use ($key,$lines,$hash) {
			global $wpdb; $table=$wpdb->prefix.'spcb_stock_receipts'; self::table();
			// Stock metadata and the durable receipt must support transactional rollback.
			foreach (array($table,$wpdb->posts,$wpdb->postmeta,$wpdb->options,$wpdb->prefix.'wc_product_meta_lookup',$wpdb->prefix.'wc_reserved_stock') as $name) {
				$row=$wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s',$name));
				if (!$row || strtoupper($row->Engine)!=='INNODB') throw new \RuntimeException('Transactional stock storage is required.');
			}
			// Fresh reads see holds committed before our stock-row lock; native Woo reservations lock that same row.
			// SET TRANSACTION also refuses an already active transaction instead of implicitly committing it.
			if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Inventory transaction unavailable.');
			$owners=array(); $allow_backorders=array(); $before_stock=array();
			try {
				$old=$wpdb->get_row($wpdb->prepare("SELECT payload_hash,response FROM $table WHERE receipt_key=%s FOR UPDATE",$key));
				if ($old) { if (!hash_equals($old->payload_hash,$hash)) throw new \RuntimeException('Inventory key cannot be reused for different items.'); $wpdb->query('COMMIT'); return json_decode($old->response,true); }
				foreach ($lines as $id=>$qty) {
					$p=wc_get_product($id); if (!Bridge::allowed($p) || !$p->is_type(array('simple','variation'))) throw new \RuntimeException('Product is outside the supplier export.');
					$owner=wc_get_product($p->get_stock_managed_by_id());
					if (!$owner || !$owner->managing_stock()) throw new \RuntimeException('Numeric stock tracking is required for inventory deduction.');
					$oid=$owner->get_id(); $owners[$oid]=($owners[$oid]??0)+$qty;
					$allow_backorders[$oid]=($allow_backorders[$oid]??true) && $p->backorders_allowed();
					if (!$p->is_in_stock()) throw new \RuntimeException('Supplier product is not available.');
				} ksort($owners);
				foreach ($owners as $oid=>$qty) {
					$stock=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_stock' FOR UPDATE",$oid));
					wp_cache_delete($oid,'post_meta'); $owner=wc_get_product($oid);
					if ($stock===null || (!$allow_backorders[$oid] && (float)$stock - wc_get_held_stock_quantity($owner) < $qty)) throw new \RuntimeException('Insufficient unreserved supplier stock.');
					$before_stock[$oid]=(float)$stock;
				}
				$result=array(); foreach ($owners as $oid=>$qty) {
					$value=wc_update_product_stock($oid,$qty,'decrease'); if (!is_numeric($value)) throw new \RuntimeException('Stock deduction failed.');
					$actual=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_stock' FOR UPDATE",$oid));
					if (!is_numeric($actual) || abs((float)$actual-($before_stock[$oid]-$qty))>0.000001) throw new \RuntimeException('Native stock change could not be verified.');
					$result[]=array('stock_owner_id'=>$oid,'quantity'=>$qty,'remaining'=>(float)$value);
				}
				$response=array('ok'=>true,'key'=>$key,'state'=>'deducted','items'=>$result);
				if (!$wpdb->insert($table,array('receipt_key'=>$key,'payload_hash'=>$hash,'response'=>wp_json_encode($response),'created_at'=>gmdate('Y-m-d H:i:s')))) throw new \RuntimeException('Stock receipt could not be saved.');
				if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Stock receipt commit failed.');
				Bridge::changed(0); return $response;
			} catch (\Throwable $e) {
				$wpdb->query('ROLLBACK'); foreach (array_keys($owners) as $oid) { clean_post_cache($oid); wc_delete_product_transients($oid); }
				throw $e;
			}
		});
	}
	private static function table(): void {
		global $wpdb; $table=$wpdb->prefix.'spcb_stock_receipts';
		if (get_option('spcb_stock_receipts_schema')==='1') return;
		require_once ABSPATH.'wp-admin/includes/upgrade.php';
		dbDelta("CREATE TABLE $table (receipt_key char(64) NOT NULL, payload_hash char(64) NOT NULL, response longtext NOT NULL, created_at datetime NOT NULL, PRIMARY KEY  (receipt_key)) ENGINE=InnoDB ".$wpdb->get_charset_collate().';');
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) throw new \RuntimeException('Stock receipt table unavailable.');
		update_option('spcb_stock_receipts_schema','1',false);
	}
}
