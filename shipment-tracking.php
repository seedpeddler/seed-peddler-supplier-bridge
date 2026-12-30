<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Shipment snapshots and per-supplier customer notifications. Never completes mixed orders. */
final class ShipmentTracking {
	public static function boot(): void {
		add_option('spcb_tracking_live_since',time(),'',false);
		add_action('woocommerce_order_details_after_order_table', array(self::class,'customer_panel'));
	}
	public static function clean(array $items): array {
		$out=array(); foreach (array_slice($items,0,20) as $item) {
			if (!is_array($item)) continue;
			$number=substr(sanitize_text_field((string)($item['number']??'')),0,250); if (!$number) continue;
			$carrier=substr(sanitize_text_field((string)($item['carrier']??'')),0,100);
			$url=esc_url_raw((string)($item['url']??''),array('https','http')); $parts=wp_parse_url($url);
			if (!$parts || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) $url='';
			$id=hash('sha256',$carrier.'|'.$number); $out[$id]=array('number'=>$number,'carrier'=>$carrier,'url'=>$url);
		} ksort($out); return $out;
	}
	public static function supplier($order): array {
		$items=array();
		// WooCommerce Shipment Tracking and Advanced Shipment Tracking share this metadata.
		foreach ((array)($order->get_meta('_wc_shipment_tracking_items') ?: array()) as $row) {
			if (!is_array($row)) continue;
			$items[]=array('number'=>$row['tracking_number']??'', 'carrier'=>($row['custom_tracking_provider']??'')?:($row['tracking_provider']??''), 'url'=>$row['custom_tracking_link']??'');
		}
		if (!$items && $order->get_meta('_spcb_tracking')) $items[]=array('number'=>$order->get_meta('_spcb_tracking'),'carrier'=>'','url'=>'');
		return array_values(self::clean($items));
	}
	/** A shipped order remains pollable for late or corrected tracking for 30 days. */
	public static function should_poll($order): bool {
		return $order->get_meta('_spcb_state') !== 'fulfilled' || !$order->get_meta('_spcb_fulfilled_at') || time()-(int)$order->get_meta('_spcb_fulfilled_at') < 30*DAY_IN_SECONDS;
	}
	public static function receive($order, array $reply): void {
		$items=self::clean(is_array($reply['shipments']??null)?$reply['shipments']:array());
		if (!$items && !empty($reply['tracking'])) $items=self::clean(array(array('number'=>$reply['tracking'])));
		$order->update_meta_data('_spcb_shipments', $items);
		if ($items) $order->update_meta_data('_spcb_tracking', implode('; ',array_map(fn($r)=>trim($r['carrier'].' '.$r['number']),$items)));
		$sent=(array)($order->get_meta('_spcb_tracking_sent') ?: array());
		if (!$order->get_meta('_spcb_tracking_baselined')) {
			// Suppress pre-existing historical shipment emails on upgrade; future additions still notify.
			if ($order->get_date_created() && $order->get_date_created()->getTimestamp() < (int)get_option('spcb_tracking_live_since',time())) $sent=array_unique(array_merge($sent,array_keys($items)));
			$order->update_meta_data('_spcb_tracking_baselined',time()); $order->update_meta_data('_spcb_tracking_sent',$sent);
		}
		$order->save();
		if (($reply['status']??'')!=='completed' || !$items) return;
		$pending=array_diff_key($items,array_flip($sent)); if (!$pending) return;
		if (!is_email($order->get_billing_email())) { $order->update_meta_data('_spcb_tracking_error','Valid customer email required.'); $order->save(); return; }
		$html='<p>'.esc_html__('Your supplier shipment is on its way. Tracking details are below.','seed-peddler-supplier-bridge').'</p><ul>';
		foreach ($pending as $shipment) {
			$label=trim($shipment['carrier'].' '.$shipment['number']);
			$html.='<li>'.($shipment['url']?'<a href="'.esc_url($shipment['url']).'">'.esc_html($label).'</a>':esc_html($label)).'</li>';
		}
		$html.='</ul><p>'.esc_html__('Other items in your order may arrive separately.','seed-peddler-supplier-bridge').'</p>';
		$mailer=WC()->mailer(); $email=new \WC_Email(); $email->object=$order->order;
		$subject=sprintf('Shipment tracking for order #%s', $order->get_order_number());
		$message=$email->style_inline($mailer->wrap_message('Your shipment is on its way', $html));
		$ok=$mailer->send($order->get_billing_email(),$subject,$message,array('Content-Type: text/html; charset=UTF-8'));
		if (!$ok) { $order->update_meta_data('_spcb_tracking_error','Tracking email was not accepted by the mail system; polling will retry.'); $order->save(); return; }
		$order->update_meta_data('_spcb_tracking_sent',array_values(array_unique(array_merge($sent,array_keys($pending)))));
		$order->update_meta_data('_spcb_tracking_error','');
		$order->add_order_note('['.$order->connection->id.'] Shipment tracking email accepted by the mail system for '.count($pending).' shipment(s).'); $order->save();
	}
	public static function customer_panel($order): void {
		if (!Multi::enabled() || !$order || (!current_user_can('manage_woocommerce') && (!$order->get_customer_id() || (int)$order->get_customer_id()!==get_current_user_id()))) return;
		foreach ((array)($order->get_meta('_spcb_groups') ?: array()) as $sid) {
			if (!isset(Multi::records()[$sid])) continue; $items=(array)(Multi::connection($sid)->wrap($order)->get_meta('_spcb_shipments') ?: array());
			if (!$items) continue; echo '<section class="woocommerce-order-details"><h2>Shipment tracking</h2><ul>';
			foreach (self::clean(array_values($items)) as $row) echo '<li>'.($row['url']?'<a rel="noopener noreferrer" target="_blank" href="'.esc_url($row['url']).'">'.esc_html(trim($row['carrier'].' '.$row['number'])).'</a>':esc_html(trim($row['carrier'].' '.$row['number']))).'</li>';
			echo '</ul></section>';
		}
	}
}
