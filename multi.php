<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH') || exit;

/** Metadata adapter: every fulfillment group has separately queryable HPOS-compatible keys. */
final class GroupOrder {
	public function __construct(public readonly object $order, public readonly Connection $connection) {}
	public function __call($method,$args) { return $this->order->$method(...$args); }
	public function get_meta($key) { $v=$this->order->get_meta($this->connection->meta_key($key));if($v===''&&$this->connection->settings()['legacy']&&!in_array($this->connection->id,(array)($this->order->get_meta('_spcb_groups')?:array()),true))return $this->order->get_meta($key);return $v; }
	public function update_meta_data($key,$value): void { $this->order->update_meta_data($this->connection->meta_key($key),$value); }
}

final class Multi {
	const SCHEMA = 108;
	private static ?\WeakMap $authenticated = null;
	const LEGACY_KEYS = array('key','state','expires','fingerprint','supplier_order','commit_attempted','tracking','duplicate_prior','duplicate_window','duplicate_deferred','duplicate_approved','duplicate_approved_by','manual_preparation');
	public static function enabled(): bool { return (int)get_option('spcb_schema',0) === self::SCHEMA && Bridge::settings()['role']==='retailer'; }
	public static function records(): array { return (array)get_option('spcb_suppliers',array()); }
	public static function connection(string $id): Connection {
		$r=self::records(); if(!isset($r[$id])) { throw new \RuntimeException('Unknown supplier connection.'); }
		return new Connection($id,array_merge(self::defaults(),$r[$id]));
	}
	public static function defaults(): array {
		return array_merge(Bridge::settings(),array('role'=>'retailer','name'=>'','peer'=>'','secret'=>'','active'=>true,'mode'=>'full','legacy'=>false,'sales'=>false,'auto'=>true,'imports'=>true,'inventory'=>true,'auto_publish'=>true,'pricing'=>true,'backorders'=>true,'retailer_categories'=>array(),'category_map'=>array(),'interval'=>60,'stale'=>180,'duplicate_hours'=>24,'reservations'=>true,'forwarding'=>true,'status_sync'=>true,'tracking_sync'=>true,'shared_inventory'=>false,'shared_inventory_since'=>0));
	}
	/** Stage record/state first, verify, then switch routing. Legacy source stays intact. */
	public static function migrate(): void {
		if(Bridge::settings()['role']!=='retailer'||self::enabled()) { return; }
		Bridge::locked('migration-108',function(){
			if(self::enabled())return;
			$s=Bridge::settings(); $records=self::records();
			if($s['peer']) {
				$id=(string)get_option('spcb_legacy_supplier','');
				if(!$id) { $id='s'.str_replace('-','',wp_generate_uuid4()); update_option('spcb_legacy_supplier',$id,false); }
				if(!isset($records[$id])) {
					$records[$id]=array_merge(self::defaults(),$s,array('name'=>'Existing clone supplier','mode'=>'full','legacy'=>true));
					update_option('spcb_suppliers',$records,false);
				}
				foreach(array('spcb_last_complete','spcb_run','spcb_source_categories','spcb_poll_page','spcb_last_event') as $key) {
					if(false===get_option($key.'_'.$id,false))update_option($key.'_'.$id,get_option($key,array()),false);
				}
				$check=self::records(); if(($check[$id]['peer']??'')!==$s['peer']||$check[$id]['secret']!==$s['secret']||$check[$id]['category_map']!==$s['category_map'])throw new \RuntimeException('Migration verification failed. Legacy data preserved.');
			}
			update_option('spcb_schema',self::SCHEMA,false);delete_option('spcb_migration_error');
		});
	}
	public static function product_supplier($p): string {
		if(!$p)return '';
		$id=(string)$p->get_meta('_spcb_supplier'); if($id)return $id;
		$peer=$p->get_meta('_spcb_peer'); if(!$peer)return '';
		$found=array(); foreach(self::records() as $sid=>$s)if($s['peer']===$peer)$found[]=$sid;
		return count($found)===1?$found[0]:'';
	}
	/** Freeze supplier and remote line identity before first reservation; never reroute history. */
	public static function groups($order,bool $create=false): array {
		$ids=(array)($order->get_meta('_spcb_groups')?:array());
		$legacy=(string)get_option('spcb_legacy_supplier','');
		if($legacy && ($order->get_meta('_spcb_key')||$order->get_meta('_spcb_duplicate_prior')) && !in_array($legacy,$ids,true)) {
			$c=self::connection($legacy); $g=new GroupOrder($order,$c);
			foreach(self::LEGACY_KEYS as $suffix) { $v=$order->get_meta('_spcb_'.$suffix); if($v!=='')$g->update_meta_data('_spcb_'.$suffix,$v); }
			$historical=array();foreach($order->get_items() as $line_id=>$item){$p=$item->get_product();if($p&&$p->get_meta('_spcb_peer')===$c->settings()['peer'])$historical[]=array('line_id'=>(int)$line_id,'local_id'=>$p->get_id(),'id'=>(int)$p->get_meta('_spcb_remote_id'),'quantity'=>(int)$item->get_quantity(),'unit_price'=>self::unit_price($p,$item));}if($historical)$g->update_meta_data('_spcb_lines',$historical);
			// Preserve recovery of already-paid legacy work. No new reservation or submission is scheduled here.
			if($order->get_date_paid()&&$order->is_paid())$g->update_meta_data('_spcb_payment_verified','legacy-recorded');
			$ids[]=$legacy; $order->update_meta_data('_spcb_groups',$ids); $order->save();
		}
		if(!$create)return $ids;
		$rows=array();$frozen=array();
		foreach($ids as $sid){$g=new GroupOrder($order,self::connection($sid));foreach((array)$g->get_meta('_spcb_lines') as $line)$frozen[(int)$line['line_id']]=$sid;}
		foreach($order->get_items() as $line_id=>$item) {
			if(isset($frozen[(int)$line_id]))continue;
			$p=$item->get_product();$sid=self::product_supplier($p);
			if(!$sid) { if($p&&$p->get_meta('_spcb_peer'))throw new \RuntimeException('Supplier product association requires review.'); continue; }
			$c=self::connection($sid);$s=$c->settings(); if($s['mode']==='catalog')continue;
			if(!$s['active']||!$s['sales']||!$s['reservations']||!$s['forwarding'])throw new \RuntimeException('A required supplier checkout connection is disabled.');
			$rows[$sid][] = array('line_id'=>(int)$line_id,'local_id'=>$p->get_id(),'id'=>(int)$p->get_meta('_spcb_remote_id'),'quantity'=>(int)$item->get_quantity(),'unit_price'=>self::unit_price($p,$item));
		}
		foreach($rows as $sid=>$lines) {
			$g=new GroupOrder($order,self::connection($sid));
			if($g->get_meta('_spcb_lines'))throw new \RuntimeException('New line added to an existing routed supplier group; reconcile the order first.');
			if(!$g->get_meta('_spcb_lines'))$g->update_meta_data('_spcb_lines',$lines);
			if(!in_array($sid,$ids,true))$ids[]=$sid;
		}
		$order->update_meta_data('_spcb_groups',$ids);$order->update_meta_data('_spcb_routing_recorded',true);$order->save();return $ids;
	}
	public static function unit_price($product,$item): string { $price=$product->get_meta('_spcb_supplier_price');if($price==='')$price=$product->get_price();return wc_format_decimal(apply_filters('spcb_order_unit_price',$price,$item,$product)); }
	public static function lines(GroupOrder $order,Connection $c): array {
		if($c->settings()['mode']!=='full')return array();
		$stored=$order->get_meta('_spcb_lines');$lines=array();
		if($stored) {
			$items=$order->get_items();
			foreach($stored as $row) {
				$item=$items[$row['line_id']]??null;
				if(!$item || (int)$item->get_quantity()!==$row['quantity'] || !$item->get_product() || $item->get_product()->get_id()!==$row['local_id'])throw new \RuntimeException('Supplier line changed after routing; review required.');
				$lines[]=array_intersect_key($row,array_flip(array('id','quantity','unit_price')));
			}
			return $lines;
		}
		foreach($order->get_items() as $item) { $p=$item->get_product();if(self::product_supplier($p)===$c->id)$lines[]=array('id'=>(int)$p->get_meta('_spcb_remote_id'),'quantity'=>$item->get_quantity(),'unit_price'=>self::unit_price($p,$item)); }
		return $lines;
	}
	public static function enqueue(string $sid,string $method,array $args=array(),int $delay=0): void { Bridge::queue('spcb_connection_job',array($sid,$method,$args),$delay); }
	public static function job(string $sid,string $method,array $args=array()): void {
		if(!self::enabled())return;
		if($method==='image')$method='import_image'; // Compatibility with image jobs queued by 0.1.8–0.2.0.
		if(!in_array($method,array('sync_page','import_image','forward','prepare_manual','prepare_reviewed'),true))return;
		try { $c=self::connection($sid);if(in_array($method,array('prepare_manual','prepare_reviewed'),true)){Bridge::locked('checkout-'.(int)($args[0]??0),function()use($c,$method,$args){$c->$method(...$args);});}else{$c->$method(...$args);} }catch(\Throwable $e){ wc_get_logger()->error('['.$sid.'] Worker failed; review connection and order state.',array('source'=>'sp-supplier-bridge')); }
	}
	/** Old queued callbacks retain the original supplier identity and arguments. */
	public static function legacy(string $method,array $args): void { $sid=(string)get_option('spcb_legacy_supplier','');if($sid){if(in_array($method,array('forward','prepare_manual','prepare_reviewed'),true)){ $o=wc_get_order((int)($args[0]??0));if($o)self::groups($o); } self::job($sid,$method,$args);} }
	/** Use the established verifier unchanged, then bind verified identity to the request object. */
	public static function authorize(\WP_REST_Request $request) {
		if(!is_ssl()||strlen($request->get_body())>1024*1024)return new \WP_Error('spcb_auth','Bridge unavailable.',array('status'=>403));
		$matches=array();
		foreach(self::records() as $sid=>$s){$c=self::connection($sid);if(valid_signature($request->get_body(),$request->get_header('x-spcb-time'),$request->get_header('x-spcb-nonce'),$request->get_header('x-spcb-signature'),$c->secret(),time()))$matches[]=$sid;}
		if(count($matches)!==1||!self::connection($matches[0])->settings()['active'])return new \WP_Error('spcb_auth','Invalid or ambiguous connection authentication.',array('status'=>401));
		$sid=$matches[0];$key='_spcb_nonce_'.hash('sha256',$sid.':'.$request->get_header('x-spcb-nonce'));
		if(!add_option($key,time(),'',false))return new \WP_Error('spcb_replay','Request already received.',array('status'=>409));
		Bridge::queue('spcb_nonce_cleanup',array($key),660);
		self::$authenticated??=new \WeakMap();self::$authenticated[$request]=$sid;return true;
	}
	public static function receive(\WP_REST_Request $request) {
		$sid=self::$authenticated[$request]??'';
		if(!$sid)return new \WP_Error('spcb_auth','Authenticated connection required.',array('status'=>401));
		$data=$request->get_json_params();$op=$data['op']??'';
		if($op==='ping')return array('ok'=>true,'role'=>'retailer','currency'=>get_woocommerce_currency(),'version'=>'0.4.0','reservations'=>false);
		if($op==='changed'){if(self::connection($sid)->settings()['auto'])self::connection($sid)->request_sync();return array('ok'=>true,'queued'=>self::connection($sid)->settings()['auto']);}
		return new \WP_Error('spcb_role','Operation unavailable.',array('status'=>403));
	}
	public static function outstanding(string $sid): bool {
		$c=self::connection($sid);
		$args=array('limit'=>1,'status'=>array_keys(wc_get_order_statuses()));
		if($c->query_orders($args,'_spcb_shared_state',array('queued','retry','attention'),'IN'))return true;
		if($c->query_orders($args,'_spcb_state',array('reserving','reserved','retry','committed','attention','duplicate_ready','duplicate_review'),'IN'))return true;
		if($c->settings()['legacy']){
			$page=1;do{$legacy=Bridge::query_orders(array_merge($args,array('limit'=>25,'page'=>$page,'paginate'=>true)),'_spcb_state',array('reserved','retry','committed','attention','duplicate_ready','duplicate_review'),'IN');foreach($legacy->orders as $o)if(!in_array($sid,(array)($o->get_meta('_spcb_groups')?:array()),true))return true;$page++;}while($page<=(int)$legacy->max_num_pages);
		}
		return false;
	}
	public static function admin_order(string $method,$order,?string $selected=null): void {
		if(!current_user_can('manage_woocommerce')||!$order)return;
		$ids=self::groups($order,$method==='prepare_manual');
		foreach($ids as $sid){if($selected&&$selected!==$sid)continue;$c=self::connection($sid);$g=new GroupOrder($order,$c);
			if($c->settings()['mode']!=='full')continue;
			if(in_array($method,array('prepare_manual','approve_reviewed'),true)&&$order->is_paid()){$g->update_meta_data('_spcb_payment_verified',time());$order->save();}
			if($method==='approve_reviewed')$c->approve_reviewed($g);
			elseif(in_array($method,array('prepare_manual','prepare_reviewed'),true))self::job($sid,$method,array($order->get_id()));
			elseif($method==='resolve'){ $g->update_meta_data('_spcb_state','reconciled');$g->update_meta_data('_spcb_error','');$order->add_order_note('['.$sid.'] Manager marked supplier work manually reconciled. No remote order, shipment, payment or stock was changed.');$order->save(); }
			elseif($method==='forward'){
				if(!$g->get_meta('_spcb_key'))continue;
				$g->update_meta_data('_spcb_state',$g->get_meta('_spcb_supplier_order')?'committed':'retry');$order->save();self::enqueue($sid,'forward',array($order->get_id(),0));
			}
		}
	}
	public static function migration_batch(): void {
		if(!self::enabled()||get_option('spcb_migration_complete',false))return;
		Bridge::locked('migration-batch-108',function(){
			$sid=(string)get_option('spcb_legacy_supplier','');if(!$sid){update_option('spcb_migration_complete',true,false);return;}
			$c=self::connection($sid);$page=max(1,(int)get_option('spcb_migration_page',1));
			$ids=get_posts(array('post_type'=>'product','post_status'=>array('publish','draft','pending','private','future','trash'),'posts_per_page'=>50,'paged'=>$page,'orderby'=>'ID','order'=>'ASC','fields'=>'ids','meta_key'=>'_spcb_peer','meta_value'=>$c->settings()['peer']));
			foreach($ids as $id){$p=wc_get_product($id);if($p&&!$p->get_meta('_spcb_supplier')){$p->update_meta_data('_spcb_supplier',$sid);$p->save();}}
			$more=false;
			foreach(array('_spcb_key','_spcb_duplicate_prior') as $meta){$orders=Bridge::query_orders(array('limit'=>50,'page'=>$page,'paginate'=>true,'status'=>array_keys(wc_get_order_statuses()),'orderby'=>'ID','order'=>'ASC'),$meta,'','EXISTS');foreach($orders->orders as $o)self::groups($o);if($page<(int)$orders->max_num_pages)$more=true;}
			if(count($ids)===50||$more){update_option('spcb_migration_page',$page+1,false);Bridge::queue('spcb_migration_batch',array(),5);}else{update_option('spcb_migration_complete',true,false);}
		});
	}
	public static function reserve($order): void {
		Bridge::locked('checkout-'.$order->get_id(),function()use($order){
			$order->read_meta_data(true);
			$ids=self::groups($order,true);$attempted=array();
			try { foreach($ids as $sid) { $c=self::connection($sid);$g=new GroupOrder($order,$c); if($g->get_meta('_spcb_supplier_order'))continue; $attempted[]=$sid;$c->reserve_checkout($g); } }
			catch(\Throwable $e) {
				foreach($attempted as $sid) { $c=self::connection($sid);$g=new GroupOrder($order,$c); if(!$g->get_meta('_spcb_key')||$g->get_meta('_spcb_commit_attempted'))continue;
					try{$c->request('cancel',array('key'=>$g->get_meta('_spcb_key')));$g->update_meta_data('_spcb_state','cancelled');$g->update_meta_data('_spcb_expires',0);$order->save();}catch(\Throwable $ignored){self::attention($order,$sid,'Checkout reservation release could not be confirmed. Existing identity retained; review supplier before retrying.');$c->log('Checkout rollback unconfirmed; existing hold will expire.');}
				}
				throw new \Exception('Supplier availability could not be reserved for every item. Payment has not been requested. Please contact the store before retrying.');
			}
		});
	}
	public static function paid(int $id,bool $verified=false): void {
		$o=wc_get_order($id);if(!$o)return;
		// Do not discover/forward old manual orders during migration or cron.
		$ids=self::groups($o,false);
		if(!$ids && $verified && $o->get_created_via()==='admin')$ids=self::groups($o,true);
		foreach($ids as $sid) { try{$c=self::connection($sid);$g=new GroupOrder($o,$c);if($verified){$g->update_meta_data('_spcb_payment_verified',time());$o->save();}$c->paid($id);}catch(\Throwable $e){self::attention($o,$sid,'Payment handoff requires review.');} }
	}
	public static function attention($order,string $sid,string $message): void {$g=new GroupOrder($order,self::connection($sid));$g->update_meta_data('_spcb_state','attention');$g->update_meta_data('_spcb_error',$message);$order->add_order_note('['.$sid.'] '.$message);$order->save();}
	public static function status(int $id,string $from,string $to,$order): void {
		$manager=current_user_can('manage_woocommerce')&&(is_admin()||(defined('REST_REQUEST')&&REST_REQUEST));
		if($to==='processing'&&$from!==$to&&$manager) {
			self::paid($id,true);
			foreach(self::groups($order) as $sid)self::connection($sid)->approve_reviewed(new GroupOrder($order,self::connection($sid)));
		}
		if($to==='refunded')foreach(self::groups($order) as $sid)self::attention($order,$sid,'Retailer refund requires manual supplier review; shipments, refunds and stock were not changed.');
	}
	public static function cancel(int $id): void { $o=wc_get_order($id);if($o)foreach(self::groups($o) as $sid)self::connection($sid)->cancel_local($id); }
	public static function purchasable(bool $allowed,$p): bool {
		if(!$p->get_meta('_spcb_peer'))return $allowed;
		$sid=self::product_supplier($p);if(!$sid)return false;$s=self::connection($sid)->settings();
		if($s['mode']==='catalog')return $allowed;
		return $allowed&&$s['active']&&$s['sales']&&fresh((int)$p->get_meta('_spcb_seen'),time(),(int)$s['stale']);
	}
	public static function tick(): void {
		foreach(self::records() as $sid=>$s) {
			try {
				$c=self::connection($sid);
				if($s['active']&&$s['auto']&&time()-(int)get_option($c->option('spcb_last_complete'),0)>=$s['interval']*60)$c->request_sync();
				if($s['mode']!=='full')continue;
				$page=max(1,(int)get_option($c->option('spcb_poll_page'),1));
				$orders=$c->query_orders(array('limit'=>25,'page'=>$page,'paginate'=>true,'status'=>array_keys(wc_get_order_statuses())),'_spcb_state',array('reserved','retry','committed','fulfilled','duplicate_ready'),'IN');
				foreach($orders->orders as $o){$g=new GroupOrder($o,$c);if($g->get_meta('_spcb_state')==='duplicate_ready')self::enqueue($sid,'prepare_reviewed',array($o->get_id()));elseif($o->is_paid()&&($s['status_sync']||$s['tracking_sync'])&&ShipmentTracking::should_poll($g))self::enqueue($sid,'forward',array($o->get_id(),0));}
				update_option($c->option('spcb_poll_page'),$page<(int)$orders->max_num_pages?$page+1:1,false);
			}catch(\Throwable $e){wc_get_logger()->error('['.$sid.'] Scheduled work needs review.',array('source'=>'sp-supplier-bridge'));}
		}
	}
}
