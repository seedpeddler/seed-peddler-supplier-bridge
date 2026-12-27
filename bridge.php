<?php
namespace SeedPeddler\Bridge;
defined( 'ABSPATH' ) || exit;

final class Bridge {
	const GROUP = 'spcb';
	public static function settings(): array {
		$s = wp_parse_args( get_option( 'spcb_settings', array() ), array( 'role' => 'disabled', 'peer' => '', 'secret' => '', 'category' => 0, 'categories' => null, 'retailer_categories' => null, 'category_map' => array(), 'interval' => 60, 'stale' => 180, 'buffer' => 2, 'sales' => false ) );
		$s['duplicate_hours'] = max( 1, min( 24, (int) ( $s['duplicate_hours'] ?? 24 ) ) );
		$s['categories'] = self::category_ids( null === $s['categories'] ? array( $s['category'] ) : $s['categories'] );
		return $s;
	}
	public static function category_ids( $ids ): array { return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) ); }
	public static function supplier_categories(): array {
		$terms = array();
		foreach ( self::export_category_ids() as $id ) { $t = get_term( $id, 'product_cat' ); if ( $t && ! is_wp_error( $t ) ) { $terms[] = array( 'id' => $id, 'name' => $t->name, 'slug' => $t->slug ); } }
		return $terms;
	}
	public static function export_category_ids(): array {
		$ids=self::settings()['categories'];foreach($ids as $id){$children=get_term_children($id,'product_cat');if(!is_wp_error($children))$ids=array_merge($ids,$children);}return self::category_ids($ids);
	}
	public static function assign_categories( $product, array $row ): void {
		$s = self::settings();
		if ( null === $s['retailer_categories'] ) { return; } // Preserve legacy/manual assignments until explicitly configured.
		$desired = self::category_ids( $s['retailer_categories'] );
		foreach ( self::category_ids( $row['category_ids'] ?? array() ) as $source ) { $desired = array_merge( $desired, self::category_ids( $s['category_map'][ $source ] ?? array() ) ); }
		$desired = array_values( array_unique( array_filter( $desired, function ( $id ) { $t = get_term( $id, 'product_cat' ); return $t && ! is_wp_error( $t ); } ) ) );
		$previous = self::category_ids( $product->get_meta( '_spcb_managed_categories' ) );
		$manual = array_diff( self::category_ids( $product->get_category_ids() ), $previous );
		$product->set_category_ids( array_values( array_unique( array_merge( $manual, $desired ) ) ) );
		// Do not take ownership of a category already assigned manually.
		$product->update_meta_data( '_spcb_managed_categories', array_values( array_diff( $desired, $manual ) ) );
	}
	public static function secret(): string { return defined( 'SPCB_SHARED_SECRET' ) ? (string) SPCB_SHARED_SECRET : (string) self::settings()['secret']; }
	public static function boot(): void {
		add_filter('rest_post_dispatch',function($response,$server,$request){if($request->get_route()==='/spcb/v1/message'&&is_object($response)&&method_exists($response,'header')){$response->header('Cache-Control','no-store, private, max-age=0');}return $response;},10,3);
		add_action( 'rest_api_init', function () {
			register_rest_route( 'spcb/v1', '/message', array( 'methods' => 'POST', 'permission_callback' => array( self::class, 'authorize' ), 'callback' => array( self::class, 'receive' ) ) );
		} );
		add_action( 'init', array( self::class, 'schedule' ), 30 );
		add_action( 'spcb_tick', array( self::class, 'tick' ) );
		add_action( 'spcb_sync_page', array( self::class, 'sync_page' ), 10, 2 );
		add_action( 'spcb_push', array( self::class, 'push' ), 10, 2 );
		add_action( 'spcb_forward', array( self::class, 'forward' ), 10, 2 );
		add_action( 'spcb_prepare_manual', array( self::class, 'prepare_manual' ) );
		add_action( 'spcb_prepare_reviewed', array( self::class, 'prepare_reviewed' ) );
		add_action( 'spcb_expire', array( self::class, 'expire' ) );
		add_action( 'spcb_image', array( self::class, 'import_image' ), 10, 3 );
		add_action( 'spcb_nonce_cleanup', function ( $key ) { delete_option( $key ); } );
		foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_new_product', 'woocommerce_new_product_variation' ) as $hook ) { add_action( $hook, array( self::class, 'changed' ) ); }
		add_action( 'woocommerce_update_product', array( self::class, 'changed' ) );
		add_action( 'woocommerce_update_product_variation', array( self::class, 'changed' ) );
		add_action( 'woocommerce_trash_product', array( self::class, 'changed' ) );
		// Native supplier checkouts create/release holds without editing the product's stock field.
		add_action( 'woocommerce_checkout_order_created', function () { self::changed( 0 ); }, 30 );
		add_action( 'woocommerce_store_api_checkout_order_processed', function () { self::changed( 0 ); }, 30 );
		add_action( 'woocommerce_order_status_changed', function () { self::changed( 0 ); }, 30 );
		add_action( 'before_delete_post', function ( $id ) { if ( in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) { self::changed( $id ); } } );
		add_filter( 'woocommerce_is_purchasable', array( self::class, 'purchasable' ), 30, 2 );
		add_action( 'woocommerce_checkout_order_processed', function ( $id, $data, $order ) { self::reserve_checkout( $order ); }, 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'reserve_checkout' ), 20 );
		add_action( 'woocommerce_before_pay_action', array( self::class, 'reserve_checkout' ) );
		// A direct order-pay URL must also recheck the hold before handing off to a gateway.
		add_action( 'woocommerce_payment_complete', function($id){ if(class_exists(Multi::class)&&Multi::enabled()){ Multi::paid((int)$id,true); }else{ self::paid((int)$id); } } );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'paid' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'paid' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'review_status_change' ), 20, 4 );
		foreach ( array( 'cancelled', 'failed' ) as $status ) { add_action( 'woocommerce_order_status_' . $status, array( self::class, 'cancel_local' ) ); }
	}
	public static function queue( string $hook, array $args = array(), int $delay = 0 ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) { as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP, true ); }
		elseif ( ! wp_next_scheduled( $hook, $args ) ) { wp_schedule_single_event( time() + max( 1, $delay ), $hook, $args ); }
	}
	public static function schedule(): void {
		if ( 'disabled' === self::settings()['role'] ) { return; }
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( 'spcb_tick', array(), self::GROUP ) ) { as_schedule_recurring_action( time() + 60, 300, 'spcb_tick', array(), self::GROUP, true ); }
		} elseif ( ! wp_next_scheduled( 'spcb_tick' ) ) { wp_schedule_event( time() + 60, 'hourly', 'spcb_tick' ); }
	}
	public static function log( string $message ): void {
		// Never log request bodies, shared secrets, or customer addresses.
		update_option( 'spcb_last_event', array( 'time' => time(), 'message' => sanitize_text_field( $message ) ), false );
		wc_get_logger()->info( $message, array( 'source' => 'sp-supplier-bridge' ) );
	}
	public static function locked( string $key, callable $callback ) {
		global $wpdb;
		$name = 'spcb_' . substr( hash( 'sha256', ABSPATH . $key ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) { throw new \RuntimeException( 'Supplier operation is busy. Retry shortly.' ); }
		try { return $callback(); } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); }
	}
	public static function authorize( \WP_REST_Request $request ) {
		if ( class_exists(Multi::class) && Multi::enabled() ) { return Multi::authorize($request); }
		$s = self::settings();
		if ( 'disabled' === $s['role'] || strlen( $request->get_body() ) > 1024 * 1024 || ! is_ssl() ) { return new \WP_Error( 'spcb_disabled', 'Bridge unavailable.', array( 'status' => 403 ) ); }
		if ( ! valid_signature( $request->get_body(), $request->get_header( 'x-spcb-time' ), $request->get_header( 'x-spcb-nonce' ), $request->get_header( 'x-spcb-signature' ), self::secret(), time() ) ) { return new \WP_Error( 'spcb_auth', 'Invalid authentication.', array( 'status' => 401 ) ); }
		$key = '_spcb_nonce_' . hash( 'sha256', $request->get_header( 'x-spcb-nonce' ) );
		if ( ! add_option( $key, time(), '', false ) ) { return new \WP_Error( 'spcb_replay', 'Request already received.', array( 'status' => 409 ) ); }
		self::queue( 'spcb_nonce_cleanup', array( $key ), 660 );
		return true;
	}
	/** Deliberately report only status codes, never remote messages, bodies or credentials. */
	public static function response_data( $response ): array {
		if ( is_wp_error( $response ) ) {
			$detail = ''; if ( preg_match('/cURL error ([0-9]+)/', $response->get_error_message(), $match) ) { $detail = ' (cURL ' . (int)$match[1] . ')'; }
			throw new \RuntimeException( 'Supplier transport failed' . $detail . '. Check server connectivity and TLS.' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $data ) || true !== ( $data['ok'] ?? false ) ) {
			$code = is_array($data) ? ($data['code'] ?? '') : '';
			$known = array('spcb_auth','spcb_disabled','spcb_replay','spcb_role','spcb_request','rest_no_route','rest_forbidden','rest_not_logged_in','rest_cookie_invalid_nonce');
			throw new \RuntimeException( 'Supplier response HTTP ' . $status . ' / ' . (in_array($code,$known,true)?$code:'unexpected_response') . '. Check the supplier bridge configuration.' );
		}
		return $data;
	}
	public static function request( string $op, array $payload = array() ): array {
		$s = self::settings();
		$url = rtrim( $s['peer'], '/' );
		if ( ! str_starts_with( $url, 'https://' ) || strlen( self::secret() ) < 32 ) { throw new \RuntimeException( 'Bridge connection is not configured.' ); }
		$body = wp_json_encode( array( 'op' => $op, 'payload' => $payload ) );
		$t = (string) time(); $nonce = bin2hex( random_bytes( 16 ) );
		// rest_route works with both plain and pretty permalinks. Credentials never enter the URL.
		$response = wp_safe_remote_post( $url . '/?rest_route=/spcb/v1/message&spcb_request=' . rawurlencode($nonce), array( 'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 2 * MB_IN_BYTES, 'headers' => array( 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store, no-cache, max-age=0', 'Pragma' => 'no-cache', 'X-SPCB-Time' => $t, 'X-SPCB-Nonce' => $nonce, 'X-SPCB-Signature' => signature( $body, $t, $nonce, self::secret() ) ), 'body' => $body ) );
		return self::response_data( $response );
	}
	public static function receive( \WP_REST_Request $request ) {
		if ( class_exists(Multi::class) && Multi::enabled() ) { return Multi::receive($request); }
		try {
			$data = $request->get_json_params();
			$op = $data['op'] ?? ''; $p = $data['payload'] ?? array();
			if ( ! is_array( $p ) ) { throw new \InvalidArgumentException( 'Invalid payload.' ); }
			$role = self::settings()['role'];
			if ( 'ping' === $op ) { return array( 'ok' => true, 'role' => $role, 'currency' => get_woocommerce_currency(), 'version' => '0.2.0', 'reservations' => 'supplier' === $role ); }
			if ( 'retailer' === $role && 'changed' === $op ) {
				// Ignore pushed stock values: re-read authoritative state, so delayed events cannot roll stock back.
			self::queue( 'spcb_sync_page', array( 1, '' ) );
				return array( 'ok' => true, 'queued' => true );
			}
			if ( 'supplier' !== $role ) { return new \WP_Error( 'spcb_role', 'Operation unavailable.', array( 'status' => 403 ) ); }
			if ( 'catalog' === $op ) { return self::catalog( max( 1, min( 10000, (int) ( $p['page'] ?? 1 ) ) ) ); }
			if ( ! self::settings()['sales'] ) { throw new \RuntimeException( 'Supplier order handoff is disabled.' ); }
			if ( ! in_array( $op, array( 'reserve', 'commit', 'cancel', 'status' ), true ) ) { throw new \InvalidArgumentException( 'Unknown operation.' ); }
			$key = (string) ( $p['key'] ?? '' );
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) { throw new \InvalidArgumentException( 'Invalid order key.' ); }
			return self::locked( 'order-' . $key, function () use ( $op, $p, $key ) { return self::supplier_order( $op, $p, $key ); } );
		} catch ( \Throwable $e ) {
			self::log( 'Request failed: ' . $e->getMessage() );
			return new \WP_Error( 'spcb_request', 'Supplier operation could not be completed.', array( 'status' => 409 ) );
		}
	}
	public static function allowed( $product ): bool {
		if ( ! $product ) { return false; }
		$id = $product->get_parent_id() ?: $product->get_id();
		$matches = false;
		foreach ( self::export_category_ids() as $category ) { if ( has_term( $category, 'product_cat', $id ) ) { $matches = true; break; } }
		return $matches && 'publish' === get_post_status( $id ) && 'publish' === $product->get_status();
	}
	/** Explicit authenticated export scope, independent of visitor/storefront query filters. */
	public static function export_parents(array $categories,array $types,int $page): object {
		global $wpdb;
		$categories=self::category_ids($categories);$types=array_values(array_filter(array_map('sanitize_key',$types)));
		if(!$categories||!$types)throw new \RuntimeException('Export categories and supported product types are required.');
		$category_slots=implode(',',array_fill(0,count($categories),'%d'));$type_slots=implode(',',array_fill(0,count($types),'%s'));
		$from=" FROM {$wpdb->posts} p INNER JOIN {$wpdb->term_relationships} cr ON p.ID=cr.object_id INNER JOIN {$wpdb->term_taxonomy} cc ON cr.term_taxonomy_id=cc.term_taxonomy_id INNER JOIN {$wpdb->term_relationships} tr ON p.ID=tr.object_id INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id=tt.term_taxonomy_id INNER JOIN {$wpdb->terms} t ON tt.term_id=t.term_id WHERE p.post_type='product' AND p.post_status='publish' AND p.post_password='' AND cc.taxonomy='product_cat' AND cc.term_id IN ($category_slots) AND tt.taxonomy='product_type' AND t.slug IN ($type_slots)";
		$values=array_merge($categories,$types);
		$total=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT p.ID)'.$from,...$values));
		$ids=$wpdb->get_col($wpdb->prepare('SELECT DISTINCT p.ID'.$from.' ORDER BY p.ID ASC LIMIT %d OFFSET %d',...array_merge($values,array(20,(max(1,$page)-1)*20))));
		if($wpdb->last_error)throw new \RuntimeException('Catalog export query failed.');
		return (object)array('products'=>array_values(array_filter(array_map('wc_get_product',$ids))),'total'=>$total,'max_num_pages'=>(int)ceil($total/20));
	}
	public static function catalog( int $page ): array {
		$s = self::settings();
		$categories = self::supplier_categories();
		if ( ! $categories ) { throw new \RuntimeException( 'Select at least one existing supplier category first.' ); }
		$query = self::export_parents(array_column($categories,'id'),apply_filters('spcb_supported_product_types',array('simple','variable')),$page);
		$rows = array();
		foreach ( $query->products as $parent ) {
			$products = $parent->is_type( 'variable' ) ? array_map( 'wc_get_product', $parent->get_children() ) : array( $parent );
			foreach ( $products as $product ) {
				if ( ! self::allowed( $product ) ) { continue; }
				$owner = wc_get_product( $product->get_stock_managed_by_id() );
				$held = (int) wc_get_held_stock_quantity( $owner );
				$source_categories = array_values( array_intersect( $parent->get_category_ids(), array_column( $categories, 'id' ) ) );
				$rows[] = array( 'id' => $product->get_id(), 'parent_id' => $product->get_parent_id(), 'variation_id' => $product->is_type('variation') ? $product->get_id() : 0, 'name' => $product->get_name(), 'sku' => $product->get_sku(), 'description' => $product->get_description() ?: $parent->get_description(), 'short_description' => $product->get_short_description() ?: $parent->get_short_description(), 'price' => $product->get_price(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->is_on_sale() ? $product->get_sale_price() : '', 'quantity_raw' => $owner->get_stock_quantity(), 'held' => $held, 'buffer' => (int)$s['buffer'], 'manage_stock' => $owner->managing_stock(), 'published_at' => $parent->get_date_created('edit') ? gmdate('Y-m-d\TH:i:s\Z', $parent->get_date_created('edit')->getTimestamp()) : '', 'quantity' => $owner->managing_stock() ? sellable_quantity( $owner->get_stock_quantity(), $held, (int) $s['buffer'], $product->is_in_stock(), $owner->backorders_allowed() ) : 0, 'image' => wp_get_attachment_url( $product->get_image_id() ?: $parent->get_image_id() ), 'source_url' => $product->get_permalink(), 'attributes' => $product->is_type( 'variation' ) ? $product->get_variation_attributes() : array(), 'weight' => $product->get_weight(), 'dimensions' => $product->get_dimensions( false ) );
				$rows[ array_key_last( $rows ) ]['category_ids'] = $source_categories;
				$rows[ array_key_last( $rows ) ]['backorders'] = $owner->managing_stock() && $product->is_in_stock() ? $owner->get_backorders() : 'no';
				$rows[ array_key_last( $rows ) ]['stock_status'] = $product->get_stock_status();
				$rows[ array_key_last( $rows ) ] = apply_filters( 'spcb_catalog_row', $rows[ array_key_last( $rows ) ], $product );
			}
		}
		update_option('spcb_export_status',array('time'=>time(),'page'=>$page,'queried'=>count($query->products),'exported'=>count($rows),'pages'=>(int)$query->max_num_pages,'total'=>(int)($query->total??0)),false);
		return array( 'ok' => true, 'categories' => $categories, 'currency' => get_woocommerce_currency(), 'weight_unit' => get_option( 'woocommerce_weight_unit' ), 'dimension_unit' => get_option( 'woocommerce_dimension_unit' ), 'items' => $rows, 'pages' => (int) $query->max_num_pages );
	}
	public static function changed( $product ): void {
		if ( 'supplier' !== self::settings()['role'] ) { return; }
		$id = is_object( $product ) ? $product->get_id() : (int) $product;
		// A removal may no longer match the allowlist. Notify without relying on current membership.
		self::queue( 'spcb_push', array( $id, 0 ), 2 );
	}
	public static function push( int $id, int $attempt = 0 ): void {
		if ( 'supplier' !== self::settings()['role'] ) { return; }
		try { self::request( 'changed', array( 'id' => $id ) ); }
		catch ( \Throwable $e ) { self::log( 'Stock notification failed; reconciliation remains scheduled.' ); if ( $attempt < 5 ) { self::queue( 'spcb_push', array( $id, $attempt + 1 ), min( 3600, 30 * 2 ** $attempt ) ); } }
	}
	public static function tick(): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::tick(); return; }
		$s = self::settings();
		if ( 'retailer' !== $s['role'] ) { return; }
		if ( time() - (int) get_option( 'spcb_last_complete', 0 ) >= (int) $s['interval'] * 60 ) { self::queue( 'spcb_sync_page', array( 1, '' ) ); }
		// Persisted orders, not browser state, drive retries after process or network failures.
		$page = max( 1, (int) get_option( 'spcb_poll_page', 1 ) );
		$orders = self::query_orders( array( 'limit' => 25, 'page' => $page, 'paginate' => true, 'status' => array( 'processing', 'completed' ), 'orderby' => 'date', 'order' => 'ASC' ), '_spcb_state', array( 'reserved', 'retry', 'committed' ), 'IN' );
		foreach ( $orders->orders as $order ) { self::queue( 'spcb_forward', array( $order->get_id(), 0 ) ); }
		update_option( 'spcb_poll_page', $page < (int) $orders->max_num_pages ? $page + 1 : 1, false );
		$reviewed = self::query_orders( array( 'limit' => 25, 'status' => array( 'processing' ) ), '_spcb_state', 'duplicate_ready' );
		foreach ( $reviewed as $order ) { self::queue( 'spcb_prepare_reviewed', array( $order->get_id() ) ); }
	}
	public static function query_orders( array $args, string $key, $value, string $compare = '=' ) {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['meta_query'] = array( array( 'key' => $key, 'value' => $value, 'compare' => $compare ) );
		} else { $args['meta_key'] = $key; $args['meta_value'] = $value; $args['meta_compare'] = $compare; }
		return wc_get_orders( $args );
	}
	public static function sync_page( int $page = 1, string $run = '' ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::legacy('sync_page',array($page,$run)); return; }
		if ( 'retailer' !== self::settings()['role'] ) { return; }
		try {
			self::locked( 'sync', function () use ( $page, $run ) {
				$current = get_option( 'spcb_run', array() );
				if ( 1 === $page && '' === $run ) {
					if ( $current && time() - $current['started'] < 600 ) { return; }
					$run = wp_generate_uuid4();
					update_option( 'spcb_run', array( 'id' => $run, 'started' => time() ), false );
				} elseif ( ( $current['id'] ?? '' ) !== $run ) { return; }
				$data = self::request( 'catalog', array( 'page' => $page ) );
				if ( ( $data['currency'] ?? '' ) !== get_woocommerce_currency() || ! isset( $data['items'], $data['pages'] ) || ! is_array( $data['items'] ) ) { throw new \RuntimeException( 'Supplier currency or catalog format does not match.' ); }
				if ( isset( $data['categories'] ) && is_array( $data['categories'] ) ) {
					$categories = array(); foreach ( $data['categories'] as $category ) { if ( is_array( $category ) && ! empty( $category['id'] ) ) { $categories[] = array( 'id' => absint( $category['id'] ), 'name' => sanitize_text_field( $category['name'] ?? '' ) ); } }
					update_option( 'spcb_source_categories', array( 'peer' => self::settings()['peer'], 'categories' => $categories ), false );
				}
				foreach ( $data['items'] as $row ) { self::upsert( $row, $run, $data ); }
				if ( $page < (int) $data['pages'] ) { self::queue( 'spcb_sync_page', array( $page + 1, $run ), 1 ); }
				else {
					// Missing/removed products fail closed, but drafts and local editorial data are preserved.
					foreach ( self::mapped() as $id ) {
						$p = wc_get_product( $id );
						if ( $p && $p->get_meta( '_spcb_seen_run' ) !== $run ) { $p->set_backorders( 'no' ); $p->set_stock_quantity( 0 ); $p->set_stock_status( 'outofstock' ); $p->update_meta_data( '_spcb_seen', 0 ); $p->save(); }
					}
					update_option( 'spcb_last_complete', time(), false ); delete_option( 'spcb_run' ); self::log( 'Catalog reconciliation completed.' );
				}
			} );
		} catch ( \Throwable $e ) { delete_option( 'spcb_run' ); self::log( 'Catalog reconciliation failed: ' . $e->getMessage() ); }
	}
	public static function mapped(): array {
		return get_posts( array( 'post_type' => 'product', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ), 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_spcb_peer', 'meta_value' => self::settings()['peer'] ) );
	}
	public static function upsert( array $row, string $run, array $units ): void {
		$id = absint( $row['id'] ?? 0 );
		if ( ! $id || ! is_numeric( $row['quantity'] ?? null ) || ! is_numeric( $row['price'] ?? null ) || (float) $row['price'] < 0 ) { throw new \RuntimeException( 'Invalid supplier product data.' ); }
		$peer = self::settings()['peer'];
		$ids = get_posts( array( 'post_type' => 'product', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ), 'numberposts' => 1, 'fields' => 'ids', 'meta_query' => array( array( 'key' => '_spcb_peer', 'value' => $peer ), array( 'key' => '_spcb_remote_id', 'value' => $id ) ) ) );
		$p = $ids ? wc_get_product( $ids[0] ) : new \WC_Product_Simple();
		if ( ! $p->get_id() ) {
			$p->set_name( sanitize_text_field( $row['name'] ?? '' ) ); $p->set_status( 'publish' ); $p->set_catalog_visibility( 'visible' );
			$p->set_description( wp_kses_post( $row['description'] ?? '' ) ); $p->set_short_description( wp_kses_post( $row['short_description'] ?? '' ) );
			$p->set_sku( 'SPCB-' . substr( hash( 'sha256', $peer ), 0, 8 ) . '-' . $id );
			if ( null === self::settings()['retailer_categories'] ) {
				$term = term_exists( 'clones', 'product_cat' ); if ( ! $term ) { $term = wp_insert_term( 'Clones', 'product_cat', array( 'slug' => 'clones' ) ); }
				if ( ! is_wp_error( $term ) ) { $p->set_category_ids( array( (int) ( is_array( $term ) ? $term['term_id'] : $term ) ) ); }
			}
			$attrs = array();
			foreach ( (array) ( $row['attributes'] ?? array() ) as $name => $value ) { $a = new \WC_Product_Attribute(); $a->set_name( sanitize_text_field( str_replace( 'attribute_', '', $name ) ) ); $a->set_options( array( sanitize_text_field( $value ) ) ); $a->set_visible( true ); $attrs[] = $a; }
			$p->set_attributes( $attrs );
		}
		self::assign_categories( $p, $row );
		do_action( 'spcb_import_product', $p, $row, $peer );
		$p->set_regular_price( wc_format_decimal( $row['regular_price'] ?: $row['price'] ) ); $p->set_sale_price( wc_format_decimal( $row['sale_price'] ?? '' ) ); $p->set_price( wc_format_decimal( $row['price'] ) );
		$stock = imported_stock( $row );
		$p->set_manage_stock( true ); $p->set_backorders( $stock['backorders'] ); $p->set_stock_quantity( $stock['quantity'] ); $p->set_stock_status( $stock['status'] );
		if ( is_numeric( $row['weight'] ?? null ) && ! empty( $units['weight_unit'] ) ) { $p->set_weight( wc_get_weight( $row['weight'], get_option( 'woocommerce_weight_unit' ), $units['weight_unit'] ) ); }
		foreach ( array( 'length', 'width', 'height' ) as $dimension ) { if ( is_numeric( $row['dimensions'][ $dimension ] ?? null ) && ! empty( $units['dimension_unit'] ) ) { $p->{'set_' . $dimension}( wc_get_dimension( $row['dimensions'][ $dimension ], get_option( 'woocommerce_dimension_unit' ), $units['dimension_unit'] ) ); } }
		$p->update_meta_data( '_spcb_peer', $peer ); $p->update_meta_data( '_spcb_remote_id', $id ); $p->update_meta_data( '_spcb_source_sku', sanitize_text_field( $row['sku'] ?? '' ) );
		$p->update_meta_data( '_spcb_source_url', esc_url_raw( $row['source_url'] ?? '' ) ); $p->update_meta_data( '_spcb_seen_run', $run ); $p->update_meta_data( '_spcb_seen', time() ); $p->save();
		$image = (string) ( $row['image'] ?? '' );
		if ( $image && ! $p->get_image_id() ) { self::queue( 'spcb_image', array( $p->get_id(), $image, 0 ) ); }
	}
	public static function import_image( int $id, string $image, int $attempt = 0 ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::legacy('import_image',array($id,$image,$attempt)); return; }
		if ( 'retailer' !== self::settings()['role'] ) { return; }
		$p = wc_get_product( $id ); $peer = self::settings()['peer'];
		if ( ! $p || $p->get_meta( '_spcb_peer' ) !== $peer || $p->get_image_id() ) { return; }
		if ( $image && ! $p->get_image_id() && wp_parse_url( $image, PHP_URL_HOST ) === wp_parse_url( $peer, PHP_URL_HOST ) && str_starts_with( $image, 'https://' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; require_once ABSPATH . 'wp-admin/includes/media.php'; require_once ABSPATH . 'wp-admin/includes/image.php';
			// Safe HTTP, no redirects to another host; capped download, then native media validation.
			$response = wp_safe_remote_get( $image, array( 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 8 * MB_IN_BYTES ) );
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				$temp = wp_tempnam( 'spcb-image' );
				if ( $temp && false !== file_put_contents( $temp, wp_remote_retrieve_body( $response ) ) ) {
					$attachment = media_handle_sideload( array( 'name' => sanitize_file_name( basename( wp_parse_url( $image, PHP_URL_PATH ) ) ), 'tmp_name' => $temp ), $p->get_id() );
					if ( ! is_wp_error( $attachment ) ) { $p->set_image_id( $attachment ); $p->save(); return; } else { @unlink( $temp ); self::log( 'Product image validation failed for local ID ' . $id ); }
				}
			} else { self::log( 'Product image download failed for local ID ' . $id ); }
			if ( $attempt < 3 ) { self::queue( 'spcb_image', array( $id, $image, $attempt + 1 ), 60 * 2 ** $attempt ); }
		}
	}
	public static function purchasable( bool $allowed, $product ): bool {
		if ( class_exists(Multi::class) && Multi::enabled() ) { return Multi::purchasable($allowed,$product); }
		if ( ! $product->get_meta( '_spcb_peer' ) ) { return $allowed; }
		$s = self::settings();
		return $allowed && 'retailer' === $s['role'] && $s['sales'] && $product->get_meta( '_spcb_peer' ) === $s['peer'] && fresh( (int) $product->get_meta( '_spcb_seen' ), time(), (int) $s['stale'] );
	}
	public static function order_lines( $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$p = $item->get_product();
			if ( $p && $p->get_meta( '_spcb_peer' ) ) {
				if ( $p->get_meta( '_spcb_peer' ) !== self::settings()['peer'] ) { throw new \RuntimeException( 'Supplier connection changed; remove old supplier items.' ); }
				$lines[] = array( 'id' => (int) $p->get_meta( '_spcb_remote_id' ), 'quantity' => $item->get_quantity(), 'unit_price' => wc_format_decimal( apply_filters( 'spcb_order_unit_price', $p->get_price(), $item, $p ) ) );
			}
		}
		return $lines;
	}
	/** Native WC queries work with both HPOS and legacy orders. Never transmit customer identity. */
	public static function earlier_customer_order( $order ): int {
		$created = $order->get_date_created(); if ( ! $created ) { return 0; }
		$timestamp = $created->getTimestamp();
		$identities = array();
		if ( $order->get_customer_id() ) { $identities[] = array( 'customer_id' => $order->get_customer_id() ); }
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( is_email( $email ) ) { $identities[] = array( 'billing_email' => $email ); }
		foreach ( $identities as $identity ) {
			$page = 1;
			do {
				$result = wc_get_orders( array_merge( $identity, array( 'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ), 'date_created' => ( $timestamp - self::settings()['duplicate_hours'] * 3600 ) . '...' . $timestamp, 'orderby' => 'ID', 'order' => 'ASC', 'limit' => 25, 'page' => $page, 'paginate' => true ) ) );
				foreach ( $result->orders as $previous ) {
					if ( $previous->get_id() === $order->get_id() ) { continue; }
					$date = $previous->get_date_created(); if ( ! $date ) { continue; }
					if ( $date->getTimestamp() > $timestamp || ( $date->getTimestamp() === $timestamp && $previous->get_id() >= $order->get_id() ) ) { continue; }
					if ( $previous->has_status( 'checkout-draft' ) || $previous->has_status( 'trash' ) ) { continue; }
					if ( $previous->get_meta( '_spcb_key' ) || $previous->get_meta( '_spcb_duplicate_prior' ) ) { return $previous->get_id(); }
					foreach ( $previous->get_items() as $item ) {
						$product = $item->get_product();
						if ( $product && $product->get_meta( '_spcb_peer' ) === self::settings()['peer'] ) { return $previous->get_id(); }
					}
				}
				$page++;
			} while ( $page <= (int) $result->max_num_pages );
		}
		return 0;
	}
	/** A sticky review gate: elapsed time, payment callbacks and cron cannot release it. */
	public static function duplicate_review( $order ): bool {
		if ( 'retailer' !== self::settings()['role'] || ! self::settings()['sales'] || ! $order || ! self::order_lines( $order ) ) { return false; }
		// Preserve fulfillment/recovery of orders already accepted by the supplier.
		if ( $order->get_meta( '_spcb_supplier_order' ) || $order->get_meta( '_spcb_commit_attempted' ) || in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { return false; }
		if ( $order->get_meta( '_spcb_duplicate_approved' ) ) { return false; }
		$previous = (int) $order->get_meta( '_spcb_duplicate_prior' );
		if ( ! $previous ) { $previous = self::earlier_customer_order( $order ); }
		if ( ! $previous ) { return false; }
		if ( ! $order->get_meta( '_spcb_duplicate_prior' ) ) {
			$order->update_meta_data( '_spcb_duplicate_prior', $previous );
			$order->update_meta_data( '_spcb_duplicate_window', self::settings()['duplicate_hours'] );
			if ( ! $order->get_meta( '_spcb_fingerprint' ) ) { $order->update_meta_data( '_spcb_duplicate_deferred', 'yes' ); }
			$order->add_order_note( 'Supplier Bridge: repeat supplier order within ' . self::settings()['duplicate_hours'] . ' hours of order #' . $previous . '. No new supplier reservation or fulfillment will be sent until this order is moved to Processing. Verify payment first.' );
		}
		$order->update_meta_data( '_spcb_state', 'duplicate_review' ); $order->save();
		return true;
	}
	public static function approve_reviewed( $order ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::admin_order('approve_reviewed',$order); return; }
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $order || ! $order->has_status( 'processing' ) || 'retailer' !== self::settings()['role'] || ! self::duplicate_review( $order ) ) { return; }
		$order->update_meta_data( '_spcb_duplicate_approved', time() );
		$order->update_meta_data( '_spcb_duplicate_approved_by', get_current_user_id() );
		$order->add_order_note( 'Supplier Bridge: manager approved this repeat order in Processing. Supplier availability will be checked before handoff.' ); $order->save();
		self::paid( $order->get_id() );
	}
	public static function review_status_change( int $id, string $from, string $to, $order ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::status($id,$from,$to,$order); return; }
		if ( 'processing' === $to && 'processing' !== $from && ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) ) { self::approve_reviewed( $order ); }
	}
	/** Intentionally deferred duplicates need their first reservation only after Processing approval. */
	public static function prepare_reviewed( int $id ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::legacy('prepare_reviewed',array($id)); return; }
		if ( 'retailer' !== self::settings()['role'] || ! self::settings()['sales'] ) { return; }
		try {
			self::locked( 'review-' . $id, function () use ( $id ) {
				$order = wc_get_order( $id );
				if ( ! $order || ! $order->has_status( 'processing' ) || ! $order->is_paid() || ! $order->get_meta( '_spcb_duplicate_deferred' ) || self::duplicate_review( $order ) ) { return; }
				if ( $order->get_meta( '_spcb_key' ) && $order->get_meta( '_spcb_fingerprint' ) ) { self::queue( 'spcb_forward', array( $id, 0 ) ); return; }
				$address = $order->get_address( 'shipping' );
				if ( empty( $address['country'] ) || empty( $address['address_1'] ) || empty( $address['last_name'] ) ) { throw new \RuntimeException( 'Complete the shipping address before approved supplier handoff.' ); }
				self::reserve_checkout( $order );
				$order->add_order_note( 'Supplier Bridge: approved repeat order reserved with supplier; fulfillment handoff queued.' ); $order->save();
				self::queue( 'spcb_forward', array( $id, 0 ) );
			} );
		} catch ( \Throwable $e ) {
			$order = wc_get_order( $id );
			if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Supplier Bridge: approved repeat order requires attention. Check current supplier stock, prices and shipping address; no fulfillment was confirmed.' ); $order->save(); }
			self::log( 'Approved repeat order ' . $id . ' needs supplier preparation review.' );
		}
	}
	public static function fulfillment_address( array $address ): array {
		$clean = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) { $clean[ $field ] = sanitize_text_field( $address[ $field ] ?? '' ); }
		if ( ! $clean['country'] || ! $clean['address_1'] || ! $clean['last_name'] ) { throw new \RuntimeException( 'Complete the shipping country, street and last name before supplier handoff.' ); }
		return $clean;
	}
	public static function reserve_checkout( $order ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::reserve($order); return; }
		$lines = self::order_lines( $order ); if ( ! $lines ) { return; }
		if ( 'retailer' !== self::settings()['role'] || ! self::settings()['sales'] ) { throw new \Exception( 'Supplier checkout is not enabled.' ); }
		if ( self::duplicate_review( $order ) ) { return; }
		$key = $order->get_meta( '_spcb_key' ) ?: hash( 'sha256', wp_generate_uuid4() . ':' . $order->get_id() );
		$order->update_meta_data( '_spcb_key', $key ); $order->save();
		try {
			$result = self::request( 'reserve', array( 'key' => $key, 'lines' => $lines, 'currency' => $order->get_currency(), 'shipping' => self::fulfillment_address( $order->get_address( 'shipping' ) ), 'reference' => $order->get_order_number() ) );
			if ( 'reserved' !== ( $result['state'] ?? '' ) || (int) ( $result['id'] ?? 0 ) < 1 || (int) ( $result['expires'] ?? 0 ) < time() + 30 ) { throw new \RuntimeException( 'Supplier did not confirm an active reservation.' ); }
			$order->update_meta_data( '_spcb_state', 'reserved' ); $order->update_meta_data( '_spcb_expires', $result['expires'] ); $order->update_meta_data( '_spcb_fingerprint', fingerprint( $lines ) ); $order->save();
		} catch ( \Throwable $e ) { throw new \Exception( 'Supplier availability could not be reserved. No payment has been requested. Please try again.' ); }
	}
	public static function supplier_order( string $op, array $p, string $key ): array {
		if ( 'yes' !== get_option( 'woocommerce_manage_stock', 'yes' ) || ! apply_filters( 'woocommerce_hold_stock_for_checkout', true ) || (int) get_option( 'woocommerce_schema_version', 0 ) < 430 ) { throw new \RuntimeException( 'Native WooCommerce stock reservations must be enabled and installed.' ); }
		$orders = self::query_orders( array( 'limit' => 1, 'return' => 'objects', 'status' => array_keys( wc_get_order_statuses() ) ), '_spcb_key', $key );
		$order = $orders ? $orders[0] : null;
		if ( 'reserve' === $op ) {
			// Optional for compatibility with older retailers; all new retailers include it.
			$address = isset( $p['shipping'] ) ? self::fulfillment_address( (array) $p['shipping'] ) : null;
			$lines = normalize_lines( (array) ( $p['lines'] ?? array() ) );
			$fp = fingerprint( $p['lines'] );
			$quotes = array(); foreach ( $p['lines'] as $line ) { $quotes[ (int) $line['id'] ] = wc_format_decimal( $line['unit_price'] ?? '' ); } ksort( $quotes, SORT_NUMERIC ); $quote_hash = hash( 'sha256', wp_json_encode( $quotes ) );
			if ( ( $p['currency'] ?? '' ) !== get_woocommerce_currency() ) { throw new \RuntimeException( 'Currency mismatch.' ); }
			if ( $order && $order->get_meta( '_spcb_fingerprint' ) !== $fp ) { throw new \RuntimeException( 'Reservation lines changed. Create a new order.' ); }
			if ( $order && $order->get_meta( '_spcb_quote_hash' ) !== $quote_hash ) { throw new \RuntimeException( 'Reservation quote changed. Create a new order.' ); }
			if ( $order && $order->get_meta( '_spcb_committed' ) ) { return array( 'ok' => true, 'id' => $order->get_id(), 'expires' => 0, 'state' => 'committed' ); }
			if ( $order && ! $order->has_status( 'pending' ) ) { throw new \RuntimeException( 'Reservation is no longer active. Create a new order.' ); }
			// Serialize bridge reservations/commits; WooCommerce's SQL reservation also arbitrates with native checkout.
			return self::locked( 'inventory', function () use ( $p, $key, $lines, $fp, $quote_hash, $order, $address ) {
				$products = array(); $grouped = array(); $backorder_owners = array();
				foreach ( $lines as $id => $quantity ) {
					$product = wc_get_product( $id );
					if ( ! self::allowed( $product ) || ! $product->is_in_stock() || ! in_array( $product->get_type(), apply_filters( 'spcb_supported_product_types', array( 'simple', 'variation' ) ), true ) || '' === $product->get_price() ) { throw new \RuntimeException( 'Product no longer available.' ); }
					$owner = wc_get_product( $product->get_stock_managed_by_id() );
					if ( ! $owner->managing_stock() ) { throw new \RuntimeException( 'Tracked stock is required.' ); }
					if ( $owner->backorders_allowed() ) { $backorder_owners[] = $owner->get_id(); }
					else { $grouped[ $owner->get_id() ] = ( $grouped[ $owner->get_id() ] ?? 0 ) + $quantity; }
					$products[ $id ] = $product;
				}
				$backorder_owners = array_values( array_unique( $backorder_owners ) ); sort( $backorder_owners, SORT_NUMERIC );
				if ( $order && (array) ( $order->get_meta( '_spcb_backorder_owners' ) ?: array() ) !== $backorder_owners ) { throw new \RuntimeException( 'Supplier backorder policy changed. Create a new reservation.' ); }
				foreach ( $grouped as $id => $qty ) {
					$owner = wc_get_product( $id );
					$available = sellable_quantity( $owner->get_stock_quantity(), (int) wc_get_held_stock_quantity( $owner, $order ? $order->get_id() : 0 ), (int) self::settings()['buffer'], true, false );
					if ( $qty > $available ) { throw new \RuntimeException( 'Insufficient supplier stock.' ); }
				}
				$unit_prices = array(); foreach ( $products as $id => $product ) { $unit_prices[ $id ] = $product->get_price(); }
				$unit_prices = apply_filters( 'spcb_supplier_unit_prices', $unit_prices, $products, $lines );
				foreach ( $p['lines'] as $line ) { if ( ! isset( $unit_prices[ $line['id'] ] ) || wc_format_decimal( $unit_prices[ $line['id'] ] ) !== wc_format_decimal( $line['unit_price'] ?? '' ) ) { throw new \RuntimeException( 'Supplier price changed. Reconcile the catalog before retrying.' ); } }
				if ( $order && null !== $address ) { $order->set_address( $address, 'shipping' ); $order->update_meta_data( '_spcb_retailer_reference', sanitize_text_field( $p['reference'] ?? '' ) ); $order->save(); }
				// Reuse a verified hold on an identical retry. Rewriting the same native hold
				// within one second can report zero affected rows and falsely fail stock validation.
				if ( $order && (int) $order->get_meta( '_spcb_expires' ) > time() + 30 ) {
					try { $remaining = self::held_seconds( $order, $grouped ); return array( 'ok' => true, 'id' => $order->get_id(), 'expires' => min( (int) $order->get_meta( '_spcb_expires' ), time() + $remaining ), 'state' => 'reserved' ); }
					catch ( \RuntimeException $e ) { /* Missing/expired holds must go through native reservation again. */ }
				}
				if ( ! $order ) {
					$order = wc_create_order( array( 'status' => 'pending', 'created_via' => 'spcb' ) );
					if ( is_wp_error( $order ) ) { throw new \RuntimeException( 'Could not create supplier reservation.' ); }
					if ( null !== $address ) { $order->set_address( $address, 'shipping' ); $order->update_meta_data( '_spcb_retailer_reference', sanitize_text_field( $p['reference'] ?? '' ) ); }
					$order->update_meta_data( '_spcb_key', $key ); $order->update_meta_data( '_spcb_fingerprint', $fp ); $order->update_meta_data( '_spcb_quote_hash', $quote_hash ); $order->set_currency( get_woocommerce_currency() ); $order->save();
					$order->update_meta_data( '_spcb_backorder_owners', $backorder_owners ); $order->save();
					foreach ( $lines as $id => $qty ) { $quoted = clone $products[ $id ]; if ( wc_format_decimal( $unit_prices[ $id ] ) !== wc_format_decimal( $quoted->get_price() ) ) { $quoted->set_price( $unit_prices[ $id ] ); } $order->add_product( $quoted, $qty ); }
					$order->calculate_totals( false ); $order->save();
				}
				try {
					$reserve = new \Automattic\WooCommerce\Checkout\Helpers\ReserveStock();
					$reserve->reserve_stock_for_order( $order, 15 );
					// Filters can disable or shorten native holds. Verify the actual rows, never assume success.
					$seconds = self::held_seconds( $order, $grouped );
				} catch ( \Throwable $e ) { $order->update_status( 'cancelled', 'Supplier stock reservation failed.' ); throw $e; }
				$expires = time() + min( 900, $seconds ); $order->update_meta_data( '_spcb_expires', $expires ); $order->save();
				self::queue( 'spcb_expire', array( $order->get_id() ), 905 ); self::changed( 0 );
				return array( 'ok' => true, 'id' => $order->get_id(), 'expires' => $expires, 'state' => 'reserved' );
			} );
		}
		if ( ! $order ) { throw new \RuntimeException( 'Reservation not found.' ); }
		if ( 'status' === $op ) { return array( 'ok' => true, 'id' => $order->get_id(), 'status' => $order->get_status(), 'committed' => (bool) $order->get_meta( '_spcb_committed' ), 'tracking' => sanitize_text_field( $order->get_meta( '_spcb_tracking' ) ) ); }
		if ( 'cancel' === $op ) {
			if ( $order->get_meta( '_spcb_committed' ) || $order->get_meta( '_spcb_commit_started' ) ) { throw new \RuntimeException( 'Committed or interrupted orders require manual supplier cancellation.' ); }
			if ( $order->has_status( 'pending' ) ) { wc_release_stock_for_order( $order ); $order->update_status( 'cancelled', 'Retailer released reservation.' ); self::changed( 0 ); }
			return array( 'ok' => true );
		}
		if ( $order->get_meta( '_spcb_committed' ) ) { return array( 'ok' => true, 'id' => $order->get_id(), 'state' => 'committed' ); }
		return self::locked( 'inventory', function () use ( $order, $p ) {
			if ( ! $order->has_status( 'pending' ) || time() >= (int) $order->get_meta( '_spcb_expires' ) ) { throw new \RuntimeException( 'Reservation expired. Manual resolution required; do not automatically charge again.' ); }
			if ( $order->get_meta( '_spcb_commit_started' ) ) { throw new \RuntimeException( 'An interrupted commit requires manual stock and order review.' ); }
			$grouped = array();
			$backorder_owners = (array) ( $order->get_meta( '_spcb_backorder_owners' ) ?: array() );
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product(); if ( ! self::allowed( $product ) || ! $product->is_in_stock() ) { throw new \RuntimeException( 'Reserved product is no longer available.' ); }
				$id = $product->get_stock_managed_by_id(); $owner = wc_get_product( $id );
				if ( ! $owner || ! $owner->managing_stock() ) { throw new \RuntimeException( 'Supplier stock tracking changed.' ); }
				if ( in_array( $id, $backorder_owners, true ) ) { if ( ! $owner->backorders_allowed() ) { throw new \RuntimeException( 'Supplier no longer accepts backorders. Manual resolution required.' ); } }
				else { $grouped[ $id ] = ( $grouped[ $id ] ?? 0 ) + $item->get_quantity(); }
			}
			self::held_seconds( $order, $grouped );
			$address = self::fulfillment_address( (array) ( $p['shipping'] ?? array() ) );
			$order->set_address( $address, 'shipping' );
			$order->update_meta_data( '_spcb_retailer_reference', sanitize_text_field( $p['reference'] ?? '' ) );
			// An interrupted stock/status transition is explicit manual recovery, never a false success or blind duplicate reduction.
			$order->update_meta_data( '_spcb_commit_started', time() ); $order->save();
			wc_maybe_reduce_stock_levels( $order->get_id() ); wc_release_stock_for_order( $order );
			if ( ! $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) { throw new \RuntimeException( 'Supplier stock reduction was not confirmed. Manual review required.' ); }
			$order->update_status( 'processing', 'Retailer confirmed payment. Fulfill shipping items; supplier settlement is handled separately.' );
			$order->update_meta_data( '_spcb_committed', 'yes' ); $order->save(); self::changed( 0 );
			return array( 'ok' => true, 'id' => $order->get_id(), 'state' => 'committed' );
		} );
	}
	public static function held_seconds( $order, array $quantities ): int {
		global $wpdb;
		$minimum = 900;
		foreach ( $quantities as $id => $quantity ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT stock_quantity, TIMESTAMPDIFF(SECOND, NOW(), expires) AS remaining FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d AND product_id = %d", $order->get_id(), $id ), ARRAY_A );
			if ( ! $row || (int) $row['stock_quantity'] < $quantity || (int) $row['remaining'] < 30 ) { throw new \RuntimeException( 'Native stock hold could not be verified.' ); }
			$minimum = min( $minimum, (int) $row['remaining'] );
		}
		return $minimum;
	}
	public static function expire( int $id ): void {
		if ( 'supplier' !== self::settings()['role'] ) { return; }
		$order = wc_get_order( $id ); if ( ! $order || ! $order->get_meta( '_spcb_key' ) ) { return; }
		self::locked( 'order-' . $order->get_meta( '_spcb_key' ), function () use ( $order ) {
			$order = wc_get_order( $order->get_id() );
			if ( $order->has_status( 'pending' ) && ! $order->get_meta( '_spcb_committed' ) && ! $order->get_meta( '_spcb_commit_started' ) ) {
				$remaining = (int) $order->get_meta( '_spcb_expires' ) - time();
				if ( $remaining > 0 ) { self::queue( 'spcb_expire', array( $order->get_id() ), $remaining + 5 ); return; }
				wc_release_stock_for_order( $order ); $order->update_status( 'cancelled', 'Supplier stock reservation expired.' ); self::changed( 0 );
			}
		} );
	}
	public static function paid( int $id ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::paid($id); return; }
		if ( 'retailer' !== self::settings()['role'] ) { return; }
		$order = wc_get_order( $id );
		try { if ( $order && self::order_lines( $order ) && self::duplicate_review( $order ) ) { return; } }
		catch ( \Throwable $e ) { if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Supplier Bridge: connection or product mapping requires review before handoff.' ); $order->save(); } return; }
		if ( $order && $order->has_status( 'processing' ) && $order->get_meta( '_spcb_duplicate_deferred' ) && ! in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { $order->update_meta_data( '_spcb_state', 'duplicate_ready' ); $order->save(); self::queue( 'spcb_prepare_reviewed', array( $id ) ); return; }
		if ( $order && $order->is_paid() && $order->get_meta( '_spcb_key' ) ) { self::queue( 'spcb_forward', array( $id, 0 ) ); }
		elseif ( $order && $order->is_paid() && 'admin' === $order->get_created_via() && $order->get_date_paid() && self::order_lines( $order ) ) { self::queue( 'spcb_prepare_manual', array( $id ) ); }
	}
	/** Admin-created paid orders did not pass through storefront reservations. */
	public static function prepare_manual( int $id ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::legacy('prepare_manual',array($id)); return; }
		if ( 'retailer' !== self::settings()['role'] || ! self::settings()['sales'] ) { return; }
		try {
			self::locked( 'manual-' . $id, function () use ( $id ) {
				$order = wc_get_order( $id );
				if ( $order && self::duplicate_review( $order ) ) { return; }
				if ( ! $order || ! $order->is_paid() || ! $order->get_date_paid() || 'admin' !== $order->get_created_via() ) { throw new \RuntimeException( 'Only paid admin-created orders are eligible for manual preparation.' ); }
				if ( ! self::order_lines( $order ) ) { throw new \RuntimeException( 'Order contains no products mapped to this supplier.' ); }
				if ( $order->get_meta( '_spcb_key' ) && ! $order->get_meta( '_spcb_manual_preparation' ) ) { self::queue( 'spcb_forward', array( $id, 0 ) ); return; }
				if ( in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { return; }
				if ( $order->get_meta( '_spcb_commit_attempted' ) ) { self::queue( 'spcb_forward', array( $id, 0 ) ); return; }
				$address = $order->get_address( 'shipping' );
				if ( empty( $address['country'] ) || empty( $address['address_1'] ) || empty( $address['last_name'] ) ) { throw new \RuntimeException( 'Complete the shipping country, street and last name before supplier handoff.' ); }
				if ( ! $order->get_meta( '_spcb_manual_preparation' ) ) { $order->update_meta_data( '_spcb_manual_preparation', time() ); $order->save(); }
				self::reserve_checkout( $order );
				$order->add_order_note( 'Supplier reservation confirmed for paid admin-created order. Fulfillment handoff queued.' );
				self::queue( 'spcb_forward', array( $id, 0 ) );
			} );
		} catch ( \Throwable $e ) {
			$order = wc_get_order( $id );
			if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Manual supplier handoff was not prepared. Check mapped items, supplier availability/prices and shipping address, then use Prepare manual supplier handoff. No new payment was taken.' ); $order->save(); }
			self::log( 'Manual order ' . $id . ' requires supplier preparation review.' );
		}
	}
	public static function forward( int $id, int $attempt = 0 ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::legacy('forward',array($id,$attempt)); return; }
		if ( 'retailer' !== self::settings()['role'] || ! self::settings()['sales'] ) { return; }
		try {
			self::locked( 'forward-' . $id, function () use ( $id ) {
				$order = wc_get_order( $id ); if ( ! $order ) { return; }
				if ( self::duplicate_review( $order ) || ! $order->is_paid() || ! $order->get_meta( '_spcb_key' ) ) { return; }
				$state = $order->get_meta( '_spcb_state' ); if ( in_array( $state, array( 'attention', 'fulfilled' ), true ) ) { return; }
				if ( 'committed' === $state ) {
					$r = self::request( 'status', array( 'key' => $order->get_meta( '_spcb_key' ) ) );
					if ( ! empty( $r['tracking'] ) ) { $order->update_meta_data( '_spcb_tracking', sanitize_text_field( $r['tracking'] ) ); }
					if ( 'completed' === $r['status'] ) { $order->update_meta_data( '_spcb_state', 'fulfilled' ); $order->add_order_note( 'Supplier marked its shipment complete. Review mixed-cart items before completing this order.' ); }
					elseif ( in_array( $r['status'], array( 'cancelled', 'failed', 'refunded' ), true ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Supplier shipment requires attention: ' . sanitize_key( $r['status'] ) . '. Customer refunds are not automatic.' ); }
					$order->save(); return;
				}
				// Do not re-reserve after payment. A late payment must never silently acquire new stock.
				if ( fingerprint( self::order_lines( $order ) ) !== $order->get_meta( '_spcb_fingerprint' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Supplier line items changed after reservation. Manual review required.' ); $order->save(); return; }
				if ( $order->get_meta( '_spcb_commit_attempted' ) ) {
					// A response may have been lost after supplier acceptance. Recover that fact even after the hold deadline.
					$status = self::request( 'status', array( 'key' => $order->get_meta( '_spcb_key' ) ) );
					if ( true === ( $status['committed'] ?? false ) && (int) ( $status['id'] ?? 0 ) > 0 ) { self::acknowledge( $order, (int) $status['id'] ); return; }
					if ( 'pending' !== ( $status['status'] ?? '' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Supplier reservation is no longer pending. Review the paid order before retrying.' ); $order->save(); return; }
				}
				if ( time() >= (int) $order->get_meta( '_spcb_expires' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( 'Paid order has an expired supplier hold. Contact supplier or refund; no fulfillment was assumed.' ); $order->save(); return; }
				$shipping = self::fulfillment_address( $order->get_address( 'shipping' ) );
				$order->update_meta_data( '_spcb_commit_attempted', time() ); $order->save();
				$result = self::request( 'commit', array( 'key' => $order->get_meta( '_spcb_key' ), 'reference' => $order->get_order_number(), 'shipping' => $shipping ) );
				if ( 'committed' !== ( $result['state'] ?? '' ) || (int) ( $result['id'] ?? 0 ) < 1 ) { throw new \RuntimeException( 'Supplier did not confirm fulfillment.' ); }
				self::acknowledge( $order, (int) $result['id'] );
			} );
		} catch ( \Throwable $e ) {
			$order = wc_get_order( $id );
			if ( $order && 'committed' !== $order->get_meta( '_spcb_state' ) ) { $order->update_meta_data( '_spcb_state', $attempt >= 5 ? 'attention' : 'retry' ); $order->save(); }
			self::log( 'Order ' . $id . ': supplier handoff/status failed. Review order and scheduled actions.' );
			if ( $attempt < 5 ) { self::queue( 'spcb_forward', array( $id, $attempt + 1 ), min( 240, 15 * 2 ** $attempt ) ); }
		}
	}
	public static function acknowledge( $order, int $supplier_id ): void {
		$order->update_meta_data( '_spcb_supplier_order', $supplier_id ); $order->update_meta_data( '_spcb_state', 'committed' ); $order->add_order_note( 'Supplier accepted fulfillment order #' . $supplier_id . '.' ); $order->save();
	}
	public static function cancel_local( int $id ): void {
		if ( class_exists(Multi::class) && Multi::enabled() ) { Multi::cancel($id); return; }
		if ( 'retailer' !== self::settings()['role'] ) { return; }
		$order = wc_get_order( $id ); if ( ! $order || ! $order->get_meta( '_spcb_key' ) ) { return; }
		try { self::request( 'cancel', array( 'key' => $order->get_meta( '_spcb_key' ) ) ); }
		catch ( \Throwable $e ) { $order->add_order_note( 'Supplier cancellation not confirmed. Uncommitted holds expire automatically; committed shipments require manual cancellation.' ); }
	}
}

