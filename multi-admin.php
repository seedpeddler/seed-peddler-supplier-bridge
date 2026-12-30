<?php
namespace SeedPeddler\Bridge;
defined('ABSPATH')||exit;

final class MultiAdmin {
	public static function boot(): void {
		add_action('admin_post_spcb_multi',array(self::class,'save'));
		add_filter('manage_edit-product_columns',function($cols){$cols['spcb_supplier']='Supplier';return $cols;});
		add_action('manage_product_posts_custom_column',function($column,$id){if($column==='spcb_supplier'){$sid=Multi::product_supplier(wc_get_product($id));$s=Multi::records();echo esc_html($s[$sid]['name']??'â€”');}},10,2);
		add_action('restrict_manage_posts',function($type){if($type!=='product'||!Multi::enabled())return;echo '<label class="screen-reader-text" for="spcb-filter">Supplier</label><select id="spcb-filter" name="spcb_supplier"><option value="">All suppliers</option>';foreach(Multi::records() as $id=>$s)echo '<option value="'.esc_attr($id).'" '.selected(sanitize_key($_GET['spcb_supplier']??''),$id,false).'>'.esc_html($s['name']).'</option>';echo '</select>';});
		add_action('pre_get_posts',function($q){if(!is_admin()||!$q->is_main_query())return;$filter=sanitize_key($_GET['spcb_supplier']??'');if($q->get('post_type')==='shop_order'&&isset(Multi::records()[$filter])){$mq=(array)$q->get('meta_query');$mq[]=array('key'=>'_spcb_g_'.$filter.'_state','compare'=>'EXISTS');$q->set('meta_query',$mq);return;}if($q->get('post_type')!=='product')return;$id=sanitize_key($_GET['spcb_supplier']??'');if(!isset(Multi::records()[$id]))return;$s=Multi::records()[$id];$mq=(array)$q->get('meta_query');$mq[]=array('relation'=>'OR',array('key'=>'_spcb_supplier','value'=>$id),array('relation'=>'AND',array('key'=>'_spcb_supplier','compare'=>'NOT EXISTS'),array('key'=>'_spcb_peer','value'=>$s['peer'])));$q->set('meta_query',$mq);});
		add_action('woocommerce_product_options_general_product_data',function(){global $product_object;if(!$product_object||!Multi::enabled())return;$sid=Multi::product_supplier($product_object);if(!$sid)return;$s=Multi::connection($sid)->settings();echo '<div class="options_group"><p class="form-field"><strong>Supplier Bridge</strong><br>'.esc_html($s['name'].' Â· '.$s['mode'].' Â· inventory: '.($s['inventory']?'supplier':'local')).'<br>Remote product: '.esc_html($product_object->get_meta('_spcb_remote_id')).'<br>Last sync: '.esc_html($product_object->get_meta('_spcb_seen')?wp_date('Y-m-d H:i:s',(int)$product_object->get_meta('_spcb_seen')):'Never').'</p></div>';});
		add_action('woocommerce_admin_order_data_after_shipping_address',array(self::class,'order_panel'));
		add_filter('woocommerce_order_actions',function($actions,$order){
			if(!Multi::enabled()||!current_user_can('manage_woocommerce')||!$order)return $actions;
			unset($actions['spcb_prepare_manual'],$actions['spcb_approve_reviewed'],$actions['spcb_prepare_reviewed']);
			foreach(Multi::records() as $sid=>$s){if($s['mode']!=='full')continue;foreach(array('forward'=>'Refresh / retry supplier handoff','prepare_manual'=>'Prepare paid manual handoff','approve_reviewed'=>'Approve repeat (verify payment first)','prepare_reviewed'=>'Retry approved repeat','resolve'=>'Mark manually reconciled (no remote changes)') as $method=>$label)$actions['spcb_multi_'.$sid.'_'.$method]=$s['name'].': '.$label;}
			return $actions;
		},40,2);
		foreach(Multi::records() as $sid=>$s)foreach(array('forward','prepare_manual','approve_reviewed','prepare_reviewed','resolve') as $method)add_action('woocommerce_order_action_spcb_multi_'.$sid.'_'.$method,function($o)use($sid,$method){Multi::admin_order($method,$o,$sid);});
		// Native WooCommerce order-list filtering supports both datastores.
		add_filter('woocommerce_order_list_table_prepare_items_query_args',array(self::class,'order_filter'));
		add_filter('woocommerce_order_data_store_cpt_get_orders_query',function($query,$vars){if(!empty($vars['spcb_supplier'])&&isset(Multi::records()[$vars['spcb_supplier']])){$query['meta_query'][]=array('key'=>'_spcb_g_'.$vars['spcb_supplier'].'_state','compare'=>'EXISTS');}return $query;},10,2);
		add_filter('woocommerce_order_query_args',function($args){if(!empty($args['spcb_supplier'])&&isset(Multi::records()[$args['spcb_supplier']])&&class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')&&\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled())$args['meta_query'][]=array('key'=>'_spcb_g_'.$args['spcb_supplier'].'_state','compare'=>'EXISTS');return $args;});
	}
	public static function order_filter($args){$id=sanitize_key($_GET['spcb_supplier']??'');if(isset(Multi::records()[$id]))$args['spcb_supplier']=$id;return $args;}
	public static function form(string $op,string $sid='',string $label='Submit'): void {
		echo '<form style="display:inline-block;margin:2px" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_multi');echo '<input type="hidden" name="action" value="spcb_multi"><input type="hidden" name="operation" value="'.esc_attr($op).'"><input type="hidden" name="supplier" value="'.esc_attr($sid).'"><button class="button">'.esc_html($label).'</button></form>';
	}
	public static function save(): void {
		if(!current_user_can('manage_woocommerce')||!Multi::enabled())wp_die('Not allowed.');check_admin_referer('spcb_multi');
		$id=sanitize_key($_POST['supplier']??'');$op=sanitize_key($_POST['operation']??'');
		try {
			Bridge::locked('supplier-settings',function()use(&$id,$op){
				$r=Multi::records();
				if($op==='sync_all'){foreach($r as $sid=>$s)if($s['active'])Multi::connection($sid)->request_sync();return;}
				if($op==='save') {
					$new=!$id;if($id&&!isset($r[$id]))throw new \RuntimeException('Supplier not found.');
					if($new)$id='s'.str_replace('-','',wp_generate_uuid4());
					$old=$r[$id]??Multi::defaults();$s=$old;
					$s['name']=sanitize_text_field(wp_unslash($_POST['name']??''));
					$s['peer']=untrailingslashit(esc_url_raw(wp_unslash($_POST['peer']??'')));$parts=wp_parse_url($s['peer']);
					if(!$s['name']||($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!wp_http_validate_url($s['peer'])||$s['peer']===untrailingslashit(home_url()))throw new \RuntimeException('Use a supplier name and public HTTPS store URL without credentials, query or fragment.');
					$secret=trim((string)wp_unslash($_POST['secret']??''));if($secret&&(strlen($secret)<32||strlen($secret)>256))throw new \RuntimeException('Use a 32â€“256 character shared secret.');
					if($secret)$s['secret']=$secret;
					$s['mode']=($_POST['mode']??'full')==='catalog'?'catalog':'full';
					foreach(array('active','auto','imports','auto_publish','pricing','backorders','sales','reservations','forwarding','status_sync','tracking_sync','shared_inventory') as $key)$s[$key]=!empty($_POST[$key]);
					$s['inventory']=$s['mode']==='full'&&!empty($_POST['inventory']);
					if($s['mode']==='catalog'){
						$s['inventory_mode']=($_POST['inventory_mode']??'local')==='availability'?'availability':'local';
						foreach(array('sales','reservations','forwarding','status_sync','tracking_sync','backorders') as $key)$s[$key]=false;
					}
					if($s['mode']!=='catalog')$s['shared_inventory']=false;
					if($s['shared_inventory']&&empty($old['shared_inventory']))$s['shared_inventory_since']=time();
					if($new)$s['sales']=false;
					if($s['sales']&&(!$s['reservations']||!$s['forwarding']))throw new \RuntimeException('Full checkout requires reservations and forwarding together.');
					$s['interval']=max(5,min(240,absint($_POST['interval']??60)));$s['stale']=max(15,min(1440,absint($_POST['stale']??180)));$s['buffer']=max(0,min(10000,absint($_POST['buffer']??2)));$s['duplicate_hours']=max(1,min(24,absint($_POST['duplicate_hours']??24)));
					$s['retailer_categories']=!empty($_POST['category_assignment'])?Admin::valid_categories($_POST['retailer_categories']??array()):($s['legacy']?null:array());
					$s['category_map']=array();$cache=get_option('spcb_source_categories_'.$id,array());foreach(($cache['categories']??array()) as $source)$s['category_map'][absint($source['id'])]=Admin::valid_categories($_POST['category_map'][$source['id']]??array());
					if(!$new&&($s['peer']!==$old['peer']||$secret||$s['mode']!==$old['mode'])&&Multi::outstanding($id))throw new \RuntimeException('Reconcile outstanding supplier orders and reservations before changing URL, credentials or mode.');
					if(!$new&&$s['peer']!==$old['peer'])throw new \RuntimeException('A supplier URL is a source identity. Add a new supplier instead.');
					$effective=$s['legacy']&&defined('SPCB_SHARED_SECRET')?(string)SPCB_SHARED_SECRET:$s['secret'];
					if(strlen($effective)<32)throw new \RuntimeException('Configure an independent shared secret.');
					foreach($r as $sid=>$other){if($sid===$id)continue;if($other['peer']===$s['peer']||Multi::connection($sid)->secret()===$effective)throw new \RuntimeException('Each supplier must have a unique website and independent credential.');}
					$persist=function()use($id,$s,$old,$new,$secret,&$r){if(!$new&&($s['peer']!==$old['peer']||$secret||$s['mode']!==$old['mode'])&&Multi::outstanding($id))throw new \RuntimeException('Reconcile outstanding work before changing this supplier connection.');$r[$id]=$s;update_option('spcb_suppliers',$r,false);};
					if($new)$persist();else Multi::connection($id)->locked('configuration',$persist);return;
				}
				if(!isset($r[$id]))throw new \RuntimeException('Supplier not found.');$c=Multi::connection($id);
				if($op==='toggle'){$c->locked('configuration',function()use(&$r,$id){$r[$id]['active']=!$r[$id]['active'];update_option('spcb_suppliers',$r,false);});}
				elseif($op==='sync')$c->request_sync();
				elseif($op==='inspect'){ $d=$c->request('catalog',array('page'=>1));$rows=array();foreach(($d['items']??array()) as $row)$rows[]=array_intersect_key($row,array_flip(array('id','name','quantity','stock_status','manage_stock','quantity_raw','held','buffer')));update_option($c->option('spcb_inspection'),array('time'=>time(),'pages'=>$d['pages']??0,'categories'=>$d['categories']??array(),'items'=>$rows),false); }
				elseif($op==='ping'){$reply=$c->request('ping');if(($reply['role']??'')!=='supplier'||($reply['currency']??'')!==get_woocommerce_currency())throw new \RuntimeException('Supplier role or currency mismatch.');update_option('spcb_connection_'.$id,array('time'=>time(),'ok'=>true),false);}
				else throw new \RuntimeException('Unknown action.');
			});
			set_transient('spcb_notice_'.get_current_user_id(),'Supplier operation saved or queued.',60);
		}catch(\Throwable $e){if($id&&isset(Multi::records()[$id])&&$op==='ping')Multi::connection($id)->connection_status(false,$e->getMessage());set_transient('spcb_notice_'.get_current_user_id(),$e->getMessage(),60);}
		wp_safe_redirect(admin_url('admin.php?page=spcb'));exit;
	}
	public static function page(): void {
		if(!current_user_can('manage_woocommerce'))return;
		$notice=get_transient('spcb_notice_'.get_current_user_id());delete_transient('spcb_notice_'.get_current_user_id());
		echo '<div class="wrap"><h1>Supplier Bridge <small>0.4.0</small></h1>';if($notice)echo '<div class="notice notice-info"><p>'.esc_html($notice).'</p></div>';
		echo '<p>Independent suppliers Â· One customer checkout Â· Full Integration or Catalog Only</p><p><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=spcb&supplier=new')).'">Add Supplier</a></p>';self::form('sync_all','','Sync All Active Suppliers');
		echo '<table class="widefat striped"><thead><tr>';foreach(array('Supplier / website','Mode','Connection','Linked products','Last sync / next due','Order integration','Active','Actions') as $col)echo '<th>'.esc_html($col).'</th>';echo '</tr></thead><tbody>';
		foreach(Multi::records() as $id=>$s){$c=Multi::connection($id);$connection=get_option('spcb_connection_'.$id,array());$last=(int)get_option($c->option('spcb_last_complete'),0);$event=get_option($c->option('spcb_last_event'),array());
			echo '<tr><td><strong>'.esc_html($s['name']).'</strong><br>'.esc_html($s['peer']).'</td><td>'.esc_html($s['mode']==='full'?'Full Integration':'Catalog Only').'</td><td>'.esc_html(empty($connection)?'Not tested':(!empty($connection['ok'])?'Verified '.wp_date('Y-m-d H:i',$connection['time']):$connection['error'])).'<br>'.esc_html($event['message']??'').'<br>Supplier plugin: '.esc_html(get_option($c->option('spcb_remote_version'),'Not checked')).'</td><td>'.self::product_count($s['peer']).'</td><td>'.esc_html($last?wp_date('Y-m-d H:i',$last):'Never').'<br>'.esc_html($s['auto']&&$s['active']?wp_date('Y-m-d H:i',max(time(),$last+$s['interval']*60)).' (heartbeat)':'Automatic sync disabled').'</td><td>'.esc_html($s['mode']==='full'&&$s['sales']?'Enabled':'Disabled').'</td><td>'.($s['active']?'Yes':'No').'</td><td><a class="button" href="'.esc_url(admin_url('admin.php?page=spcb&supplier='.$id)).'">Edit</a> <a class="button" href="'.esc_url(admin_url('edit.php?post_type=product&spcb_supplier='.$id)).'">View Products</a> <a class="button" href="'.esc_url(admin_url((class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil')&&\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'admin.php?page=wc-orders&':'edit.php?post_type=shop_order&').'spcb_supplier='.$id)).'">View Orders</a>';
			self::form('ping',$id,'Test Connection');self::form('inspect',$id,'Inspect Export');self::form('sync',$id,'Sync Now');self::form('toggle',$id,$s['active']?'Disable':'Enable');echo '</td></tr>';
		}echo '</tbody></table>';
		$id=sanitize_key($_GET['supplier']??'');if(!$id){echo '</div>';return;}$new=$id==='new';$s=$new?Multi::defaults():(Multi::records()[$id]??null);if(!$s){echo '</div>';return;}
		if(!$new){$inspection=get_option('spcb_inspection_'.$id,array());if($inspection)echo '<details><summary>Last read-only export inspection</summary><pre>'.esc_html(wp_json_encode($inspection,JSON_PRETTY_PRINT)).'</pre></details>';}
		echo '<h2>'.($new?'Add supplier':esc_html($s['name'])).'</h2><p>Internal ID: <code>'.esc_html($new?'Assigned on save':$id).'</code></p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('spcb_multi');echo '<input type="hidden" name="action" value="spcb_multi"><input type="hidden" name="operation" value="save"><input type="hidden" name="supplier" value="'.esc_attr($new?'':$id).'"><table class="form-table">';
		foreach(array('name'=>'Supplier name','peer'=>'Website URL','secret'=>'Shared secret') as $key=>$label){echo '<tr><th><label for="spcb-'.$key.'">'.esc_html($label).'</label></th><td><input class="regular-text" id="spcb-'.$key.'" name="'.$key.'" type="'.($key==='secret'?'password':($key==='peer'?'url':'text')).'" value="'.esc_attr($key==='secret'?'':$s[$key]).'" '.($key==='secret'?'autocomplete="new-password" placeholder="Leave blank to keep current secret"':'required').'></td></tr>';}
		echo '<tr><th><label for="spcb-mode">Integration mode</label></th><td><select id="spcb-mode" name="mode"><option value="full" '.selected($s['mode'],'full',false).'>Full Integration</option><option value="catalog" '.selected($s['mode'],'catalog',false).'>Catalog Only</option></select></td></tr><tr><th>Catalog Only inventory</th><td><select name="inventory_mode"><option value="local" '.selected($s['inventory_mode']??'local','local',false).'>Locally managed (safe default)</option><option value="availability" '.selected($s['inventory_mode']??'local','availability',false).'>Mirror supplier availability (no quantities)</option></select><p>Availability mode mirrors In Stock, Out of Stock and Back Order even without a quantity. Local sales deduct supplier stock only when the separate inventory-only sales setting below is enabled on both sites. This does not reserve stock before payment. Locally managed mode preserves your own quantities.</p></td></tr>';
		foreach(array('active'=>'Active connection','auto'=>'Automatic synchronization','imports'=>'Import new products','auto_publish'=>'Publish available imported drafts automatically','pricing'=>'Synchronize subsequent prices') as $key=>$label)self::checkbox($key,$label,$s[$key]??($key==='auto_publish'));
		foreach(array('interval'=>array('Sync interval (minutes)',5,240),'stale'=>array('Inventory freshness (minutes)',15,1440),'buffer'=>array('Stock safety buffer',0,10000),'duplicate_hours'=>array('Repeat review window (hours)',1,24)) as $key=>$a)echo '<tr><th><label for="spcb-'.$key.'">'.esc_html($a[0]).'</label></th><td><input id="spcb-'.$key.'" type="number" name="'.$key.'" min="'.$a[1].'" max="'.$a[2].'" value="'.esc_attr($s[$key]).'"></td></tr>';
		$terms=get_terms(array('taxonomy'=>'product_cat','hide_empty'=>false));if(!is_wp_error($terms)){
			self::checkbox('category_assignment','Manage bridge category assignments',$s['retailer_categories']!==null);echo '<tr><th>Default local categories</th><td>';self::categories('retailer_categories',(array)$s['retailer_categories'],$terms);echo '</td></tr>';
			$cache=$new?array():get_option('spcb_source_categories_'.$id,array());foreach(($cache['categories']??array()) as $source){echo '<tr><th>'.esc_html($source['name']).' â†’ local categories</th><td>';self::categories('category_map['.absint($source['id']).']',(array)($s['category_map'][$source['id']]??array()),$terms);echo '</td></tr>';}
		}
		self::checkbox('shared_inventory','Catalog Only: deduct supplier stock for new paid orders (no fulfillment order or customer details)',!empty($s['shared_inventory']));
		foreach(array('inventory'=>'Synchronize inventory quantities','sales'=>'Enable order integration (new connections require a second explicit save)','reservations'=>'Stock reservations','forwarding'=>'Order forwarding / supplier fulfillment','status_sync'=>'Automatic order status synchronization','tracking_sync'=>'Shipment tracking synchronization','backorders'=>'Synchronize supplier backorder availability') as $key=>$label)self::checkbox($key,$label,$s[$key],true,$s['mode']==='catalog');
		echo '</table>';submit_button('Save supplier');echo '</form><p>Mode, URL and credential changes are blocked while supplier work remains unresolved. No customer data is sent to Catalog Only suppliers.</p><script>document.getElementById("spcb-mode").addEventListener("change",function(){document.querySelectorAll(".spcb-order-setting").forEach(function(input){input.disabled=document.getElementById("spcb-mode").value==="catalog";});});</script>';do_action('spcb_supplier_configuration_after',$id);echo '</div>';
	}
	private static function product_count(string $peer): int { $q=new \WP_Query(array('post_type'=>'product','post_status'=>array('publish','draft','pending','private','future'),'posts_per_page'=>1,'fields'=>'ids','no_found_rows'=>false,'meta_key'=>'_spcb_peer','meta_value'=>$peer));return (int)$q->found_posts; }
	private static function checkbox($key,$label,$value,$order=false,$disabled=false): void {echo '<tr><th>'.esc_html($label).'</th><td><label><input type="checkbox" name="'.esc_attr($key).'" value="1" '.checked((bool)$value,true,false).' '.($order?'class="spcb-order-setting" ':'').($disabled?'disabled':'').'> '.esc_html($label).'</label></td></tr>';}
	private static function categories($name,$selected,$terms): void {foreach($terms as $term)echo '<label style="display:block"><input type="checkbox" name="'.esc_attr($name).'[]" value="'.absint($term->term_id).'" '.checked(in_array((int)$term->term_id,$selected,true),true,false).'> '.esc_html($term->name).'</label>';}
	public static function order_panel($order): void {
		if(!Multi::enabled()||!current_user_can('manage_woocommerce'))return;
		foreach(Multi::groups($order) as $sid){$c=Multi::connection($sid);$g=new GroupOrder($order,$c);$s=$c->settings();echo '<div style="border:1px solid #ccc;padding:10px;margin:10px 0"><strong>'.esc_html($s['name']).'</strong> Â· Full Integration<br>';
			foreach(array('supplier_order'=>'Remote order','state'=>'Submission / fulfillment state','expires'=>'Reservation expiry (Unix)','remote_status'=>'Supplier status','tracking'=>'Tracking','tracking_error'=>'Tracking email status','last_contact'=>'Last contact (Unix)','error'=>'Last error') as $key=>$label)echo esc_html($label).': '.esc_html((string)$g->get_meta('_spcb_'.$key)).'<br>';
			foreach((array)$g->get_meta('_spcb_lines') as $line)echo 'Local product #'.absint($line['local_id']).' / remote #'.absint($line['id']).' Ã— '.absint($line['quantity']).'<br>';echo '<small>Use this supplierâ€™s scoped Order actions to refresh, retry, prepare or approve. Verify payment before approval.</small></div>';
		}
	}
}
