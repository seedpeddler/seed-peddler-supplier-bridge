<?php
namespace SeedPeddler\Bridge;
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/catalog-dates.php';

/** Per-connection worker. No globally mutable active supplier or credential context. */
final class Connection {
	public function __construct( public readonly string $id, private readonly array $config ) {}
	public function settings(): array { return $this->config; }
	/** Persist change requests; a notification during a running export needs a follow-up pass. */
	public function request_sync(): void {
		$this->locked('configuration', function() {
			$generation = (int)get_option($this->option('spcb_requested'), 0) + 1;
			update_option($this->option('spcb_requested'), $generation, false);
			$current=(array)get_option($this->option('spcb_run'), array());
			if (!$current || time()-(int)$current['started'] >= 600) $this->queue('spcb_sync_page', array(1, '', $generation));
		});
	}
	/** Allocate once under a global lock; routing continues to use supplier/remote IDs. */
	private function short_sku($product, array $row): void {
		$current = $product->get_sku();
		if ($current && !str_starts_with($current, 'SPCB-')) return;
		Bridge::locked('short-sku', function() use ($product, $row) {
			$initials = static function($text) {
				$words = preg_split('/[^A-Za-z0-9]+/', remove_accents($text), -1, PREG_SPLIT_NO_EMPTY);
				return strtoupper(implode('', array_map(static fn($word) => substr($word, 0, 1), $words)));
			};
			$prefix = substr($initials($this->config['name']), 0, 6) ?: 'SP';
			$stem = $prefix . (substr($initials($row['name'] ?? $product->get_name()), 0, 10) ?: 'P');
			$next = max(1, (int)get_option('spcb_sku_sequence_'.$stem, 1));
			do { $sku = $stem . str_pad((string)$next++, 3, '0', STR_PAD_LEFT); } while (wc_get_product_id_by_sku($sku));
			update_option('spcb_sku_sequence_'.$stem, $next, false);
			$product->set_sku($sku);
		});
	}
	public function secret(): string { return $this->config['legacy'] && defined('SPCB_SHARED_SECRET') ? (string) SPCB_SHARED_SECRET : $this->config['secret']; }
	public function option(string $key): string { return $key . '_' . $this->id; }
	public function meta_key(string $key): string { return '_spcb_g_' . $this->id . '_' . substr($key,6); }
	public function wrap($order) { if($order instanceof GroupOrder){if($order->connection->id!==$this->id)throw new \RuntimeException('Supplier group context mismatch.');return $order;} return $order ? new GroupOrder($order,$this) : null; }
	public function load_order(int $id) { return $this->wrap(wc_get_order($id)); }
	public function queue(string $hook,array $args=array(),int $delay=0): void { Multi::enqueue($this->id,$hook==='spcb_image'?'import_image':substr($hook,5),$args,$delay); }
	public function payment_confirmed($order): bool { return (bool)$order->get_meta('_spcb_payment_verified'); }
	public function order_lines($order): array { return Multi::lines($this->wrap($order),$this); }


	public function category_ids( $ids ): array { return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) ); }

	public function assign_categories( $product, array $row ): void {
		$s = $this->settings();
		if ( null === $s['retailer_categories'] ) { return; } // Preserve legacy/manual assignments until explicitly configured.
		$desired = $this->category_ids( $s['retailer_categories'] );
		foreach ( $this->category_ids( $row['category_ids'] ?? array() ) as $source ) { $desired = array_merge( $desired, $this->category_ids( $s['category_map'][ $source ] ?? array() ) ); }
		$desired = array_values( array_unique( array_filter( $desired, function ( $id ) { $t = get_term( $id, 'product_cat' ); return $t && ! is_wp_error( $t ); } ) ) );
		$previous = $this->category_ids( $product->get_meta( '_spcb_managed_categories' ) );
		$manual = array_diff( $this->category_ids( $product->get_category_ids() ), $previous );
		$product->set_category_ids( array_values( array_unique( array_merge( $manual, $desired ) ) ) );
		// Do not take ownership of a category already assigned manually.
		$product->update_meta_data( '_spcb_managed_categories', array_values( array_diff( $desired, $manual ) ) );
	}

	public function request( string $op, array $payload = array() ): array {
		return $this->locked('configuration',function()use($op,$payload){
			$current=Multi::connection($this->id);
			if($current->settings()['mode']!==$this->settings()['mode']||$current->settings()['peer']!==$this->settings()['peer']||$current->secret()!==$this->secret())throw new \RuntimeException('Connection changed while work was queued; review required.');
			try { $result=$this->request_locked($op,$payload);$this->connection_status(true);if($op==='ping')update_option($this->option('spcb_remote_version'),sanitize_text_field($result['version']??'Unknown'),false);return $result; }
			catch(\Throwable $e){$this->connection_status(false,$e->getMessage());throw $e;}
		});
	}
	public function connection_status(bool $ok,string $error='Supplier communication failed; inspect connection and order state.'): void {
		$old=(array)get_option($this->option('spcb_connection'),array());$old['ok']=$ok;$old['time']=time();$old['error']=$ok?'':sanitize_text_field($error);if($ok)$old['last_success']=time();update_option($this->option('spcb_connection'),$old,false);
	}
	private function request_locked( string $op, array $payload = array() ): array {
		$s = $this->settings();
		if ( ! in_array( $op, array( 'ping', 'catalog', 'changed' ), true ) && 'full' !== $s['mode'] ) { throw new \RuntimeException( 'Catalog Only connections cannot receive customer orders.' ); }
		$url = rtrim( $s['peer'], '/' );
		if ( ! str_starts_with( $url, 'https://' ) || strlen( $this->secret() ) < 32 ) { throw new \RuntimeException( 'Bridge connection is not configured.' ); }
		$body = wp_json_encode( array( 'op' => $op, 'payload' => $payload ) );
		$t = (string) time(); $nonce = bin2hex( random_bytes( 16 ) );
		// rest_route works with both plain and pretty permalinks. Credentials never enter the URL.
		$response = wp_safe_remote_post( $url . '/?rest_route=/spcb/v1/message&spcb_request=' . rawurlencode($nonce), array( 'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 2 * MB_IN_BYTES, 'headers' => array( 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store, no-cache, max-age=0', 'Pragma' => 'no-cache', 'X-SPCB-Time' => $t, 'X-SPCB-Nonce' => $nonce, 'X-SPCB-Signature' => signature( $body, $t, $nonce, $this->secret() ) ), 'body' => $body ) );
		return Bridge::response_data( $response );
	}

	public function log( string $message ): void {
		// Never log request bodies, shared secrets, or customer addresses.
		update_option( $this->option( 'spcb_last_event' ), array( 'time' => time(), 'message' => sanitize_text_field( $message ) ), false );
		wc_get_logger()->info( '[' . $this->id . '] ' . $message, array( 'source' => 'sp-supplier-bridge' ) );
	}

	public function locked( string $key, callable $callback ) {
		global $wpdb;
		$name = 'spcb_' . substr( hash( 'sha256', ABSPATH . $this->id . $key ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) { throw new \RuntimeException( 'Supplier operation is busy. Retry shortly.' ); }
		try { return $callback(); } finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); }
	}

	public function query_orders( array $args, string $key, $value, string $compare = '=' ) {
		$key = $this->meta_key( $key );
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['meta_query'] = array( array( 'key' => $key, 'value' => $value, 'compare' => $compare ) );
		} else { $args['meta_key'] = $key; $args['meta_value'] = $value; $args['meta_compare'] = $compare; }
		return wc_get_orders( $args );
	}

	public function sync_page( int $page = 1, string $run = '', int $request_generation = 0 ): void {
		$this->locked('configuration',function()use($page,$run){
			if(Multi::connection($this->id)->settings()!==$this->settings()){ $this->queue('spcb_sync_page',array(1,''),5);return; }
			$this->sync_page_locked($page,$run);
		});
	}
	private function sync_page_locked( int $page = 1, string $run = '' ): void {
		if ( ! $this->settings()['active'] ) { return; }
		try {
			$this->locked( 'sync', function () use ( $page, $run ) {
				$current = get_option( $this->option( 'spcb_run' ), array() );
				if ( 1 === $page && '' === $run ) {
					if ( $current && time() - $current['started'] < 600 ) { return; }
					$run = wp_generate_uuid4();
					update_option( $this->option( 'spcb_run' ), array( 'id' => $run, 'started' => time(), 'requested'=>(int)get_option($this->option('spcb_requested'),0) ), false );
				} elseif ( ( $current['id'] ?? '' ) !== $run ) { return; }
				$data = $this->request( 'catalog', array( 'page' => $page ) );
				if ( ( $data['currency'] ?? '' ) !== get_woocommerce_currency() || ! isset( $data['items'], $data['pages'] ) || ! is_array( $data['items'] ) ) { throw new \RuntimeException( 'Supplier currency or catalog format does not match.' ); }
				if ( isset( $data['categories'] ) && is_array( $data['categories'] ) ) {
					$categories = array(); foreach ( $data['categories'] as $category ) { if ( is_array( $category ) && ! empty( $category['id'] ) ) { $categories[] = array( 'id' => absint( $category['id'] ), 'name' => sanitize_text_field( $category['name'] ?? '' ) ); } }
					update_option( $this->option( 'spcb_source_categories' ), array( 'peer' => $this->settings()['peer'], 'categories' => $categories ), false );
				}
				foreach ( $data['items'] as $row ) { $this->upsert( $row, $run, $data ); }
				$this->log('Catalog page '.$page.' of '.(int)$data['pages'].': received '.count($data['items']).' products.');
				if ( $page < (int) $data['pages'] ) { $this->queue( 'spcb_sync_page', array( $page + 1, $run ), 1 ); }
				else {
					// Missing/removed products fail closed, but drafts and local editorial data are preserved.
					foreach ( $this->mapped() as $id ) {
						$p = wc_get_product( $id );
						if ( ($this->settings()['inventory'] || ($this->config['inventory_mode'] ?? 'local') === 'availability') && $p && $p->get_meta( '_spcb_seen_run' ) !== $run ) { $p->set_backorders( 'no' ); $p->set_stock_quantity( 0 ); $p->set_stock_status( 'outofstock' ); $p->update_meta_data( '_spcb_seen', 0 ); $p->save(); }
					}
					$completed=(array)get_option($this->option('spcb_run'),array());
					update_option( $this->option( 'spcb_last_complete' ), time(), false ); delete_option( $this->option( 'spcb_run' ) ); $this->log( 'Catalog reconciliation completed.' );
					$requested=(int)get_option($this->option('spcb_requested'),0);
					if($requested>(int)($completed['requested']??0))$this->queue('spcb_sync_page',array(1,'',$requested),2);
				}
			} );
		} catch ( \Throwable $e ) { delete_option( $this->option( 'spcb_run' ) ); $this->log( 'Catalog reconciliation failed; inspect connection and catalog settings.' ); $this->queue( 'spcb_sync_page', array( 1, '' ), 300 ); }
	}

	public function mapped(): array {
		return get_posts( array( 'post_type' => 'product', 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ), 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_spcb_peer', 'meta_value' => $this->settings()['peer'] ) );
	}

	public function upsert( array $row, string $run, array $units ): void {
		$this->locked('import-'.absint($row['id']??0),function()use($row,$run,$units){$this->upsert_locked($row,$run,$units);});
	}
	private function upsert_locked( array $row, string $run, array $units ): void {
		$id = absint( $row['id'] ?? 0 );
		$availability = ($this->config['inventory_mode'] ?? 'local') === 'availability' && $this->config['mode'] === 'catalog';
		if ( ! $id || (!$availability && ! is_numeric( $row['quantity'] ?? null )) || ! is_numeric( $row['price'] ?? null ) || (float) $row['price'] < 0 ) { throw new \RuntimeException( 'Invalid supplier product data.' ); }
		$peer = $this->settings()['peer'];
		// Identity lookups must not depend on storefront/admin query filters or editable SKUs.
		global $wpdb;
		$ids=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} r ON r.post_id=p.ID AND r.meta_key='_spcb_remote_id' INNER JOIN {$wpdb->postmeta} s ON s.post_id=p.ID AND s.meta_key='_spcb_peer' WHERE p.post_type='product' AND r.meta_value=%s AND s.meta_value=%s ORDER BY p.ID ASC",(string)$id,$peer));
		if($wpdb->last_error)throw new \RuntimeException('Product identity lookup failed.');
		if(count($ids)>1)throw new \RuntimeException('Duplicate supplier identity requires review; no new product created.');
		$p = $ids ? wc_get_product( $ids[0] ) : new \WC_Product_Simple();
		$new = ! $p->get_id(); if ( $new && ! $this->settings()['imports'] ) { return; }
		if ( ! $p->get_id() ) {
			$p->set_name( sanitize_text_field( $row['name'] ?? '' ) ); $p->set_status( 'publish' ); $p->set_catalog_visibility( 'visible' );
			$p->set_description( wp_kses_post( $row['description'] ?? '' ) ); $p->set_short_description( wp_kses_post( $row['short_description'] ?? '' ) );
			$p->set_sku( 'SPCB-' . $this->id . '-' . $id );
			if ( $this->settings()['legacy'] && null === $this->settings()['retailer_categories'] ) {
				$term = term_exists( 'clones', 'product_cat' ); if ( ! $term ) { $term = wp_insert_term( 'Clones', 'product_cat', array( 'slug' => 'clones' ) ); }
				if ( ! is_wp_error( $term ) ) { $p->set_category_ids( array( (int) ( is_array( $term ) ? $term['term_id'] : $term ) ) ); }
			}
			$attrs = array();
			foreach ( (array) ( $row['attributes'] ?? array() ) as $name => $value ) { $a = new \WC_Product_Attribute(); $a->set_name( sanitize_text_field( str_replace( 'attribute_', '', $name ) ) ); $a->set_options( array( sanitize_text_field( $value ) ) ); $a->set_visible( true ); $attrs[] = $a; }
			$p->set_attributes( $attrs );
		}
		$this->assign_categories( $p, $row );
		$this->short_sku($p, $row);
		if (!empty($row['published_at']) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['published_at'])) {
			$date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $row['published_at'], new \DateTimeZone('UTC'));
			if ($date && $date->format('Y-m-d\TH:i:s\Z') === $row['published_at']) { $p->set_date_created($date->getTimestamp()); $p->update_meta_data('_spcb_source_published_at', $row['published_at']); }
		}
		CatalogDates::apply_to($p);
		if (($this->config['auto_publish']??true) && in_array($row['stock_status']??'',array('instock','onbackorder'),true) && in_array($p->get_status(),array('draft','pending'),true)) {
			$p->set_status('publish'); $p->set_catalog_visibility('visible');
		}
		do_action( 'spcb_import_product', $p, $row, $peer );
		if ( $new || $this->settings()['pricing'] ) { $p->set_regular_price( wc_format_decimal( $row['regular_price'] ?: $row['price'] ) ); $p->set_sale_price( wc_format_decimal( $row['sale_price'] ?? '' ) ); $p->set_price( wc_format_decimal( $row['price'] ) ); }
		$stock = imported_stock( $row ); if ( ! $this->settings()['backorders'] ) { $stock['backorders'] = 'no'; $stock['status'] = $stock['quantity'] > 0 ? 'instock' : 'outofstock'; }
		if ($availability) {
			$status = $row['stock_status'] ?? '';
			if (!in_array($status, array('instock','outofstock','onbackorder'), true)) throw new \RuntimeException('Invalid supplier availability.');
			$p->set_manage_stock(false); $p->set_stock_quantity(null); $p->set_backorders($status === 'onbackorder' ? 'notify' : 'no'); $p->set_stock_status($status);
		} elseif ( $this->settings()['inventory'] ) { $p->set_manage_stock( true ); $p->set_backorders( $stock['backorders'] ); $p->set_stock_quantity( $stock['quantity'] ); $p->set_stock_status( $stock['status'] ); } elseif ( $new ) { $p->set_manage_stock( true ); $p->set_stock_quantity( 0 ); $p->set_backorders( 'no' ); $p->set_stock_status( 'outofstock' ); }
		if ( is_numeric( $row['weight'] ?? null ) && ! empty( $units['weight_unit'] ) ) { $p->set_weight( wc_get_weight( $row['weight'], get_option( 'woocommerce_weight_unit' ), $units['weight_unit'] ) ); }
		foreach ( array( 'length', 'width', 'height' ) as $dimension ) { if ( is_numeric( $row['dimensions'][ $dimension ] ?? null ) && ! empty( $units['dimension_unit'] ) ) { $p->{'set_' . $dimension}( wc_get_dimension( $row['dimensions'][ $dimension ], get_option( 'woocommerce_dimension_unit' ), $units['dimension_unit'] ) ); } }
		$p->update_meta_data('_spcb_supplier_price',wc_format_decimal($row['price']));$p->update_meta_data('_spcb_remote_variation',absint($row['variation_id']??0));$p->update_meta_data('_spcb_remote_parent',absint($row['parent_id']??0));$p->update_meta_data( '_spcb_supplier', $this->id ); $p->update_meta_data( '_spcb_peer', $peer ); $p->update_meta_data( '_spcb_remote_id', $id ); $p->update_meta_data( '_spcb_source_sku', sanitize_text_field( $row['sku'] ?? '' ) );
		$p->update_meta_data('_spcb_source_image',esc_url_raw((string)($row['image']??'')));
		$p->update_meta_data('_spcb_source_availability',sanitize_key($row['stock_status']??''));
		$p->update_meta_data('_spcb_exported_quantity',is_numeric($row['quantity']??null)?(int)$row['quantity']:'');
		$p->update_meta_data('_spcb_stock_diagnostics',array_intersect_key($row,array_flip(array('manage_stock','quantity_raw','held','buffer'))));
		$p->update_meta_data( '_spcb_source_url', esc_url_raw( $row['source_url'] ?? '' ) ); $p->update_meta_data( '_spcb_seen_run', $run ); $p->update_meta_data( '_spcb_seen', time() ); $p->save();
		$image = (string) ( $row['image'] ?? '' );
		if ( $image && ! $p->get_image_id() ) { $this->queue( 'spcb_image', array( $p->get_id(), $image, 0 ) ); }
	}

	public function import_image( int $id, string $image, int $attempt = 0 ): void {
		$this->locked('image-'.$id,function()use($id,$image,$attempt){$this->import_image_locked($id,$image,$attempt);});
	}
	private function import_image_locked( int $id, string $image, int $attempt = 0 ): void {
		if ( ! $this->settings()['active'] ) { return; }
		$p = wc_get_product( $id ); $peer = $this->settings()['peer'];
		if ( ! $p || $p->get_meta( '_spcb_peer' ) !== $peer || $p->get_image_id() ) { return; }
		$host=strtolower((string)wp_parse_url($image,PHP_URL_HOST));
		if ( $image && ! $p->get_image_id() && in_array($host,array(strtolower((string)wp_parse_url($peer,PHP_URL_HOST)),'imagedelivery.net'),true) && str_starts_with( $image, 'https://' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; require_once ABSPATH . 'wp-admin/includes/media.php'; require_once ABSPATH . 'wp-admin/includes/image.php';
			// Safe HTTP, no redirects to another host; capped download, then native media validation.
			$response = wp_safe_remote_get( $image, array( 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 8 * MB_IN_BYTES ) );
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				$temp = wp_tempnam( 'spcb-image' );
				if ( $temp && false !== file_put_contents( $temp, wp_remote_retrieve_body( $response ) ) ) {
					$p=wc_get_product($id);if(!$p||$p->get_image_id()||$p->get_meta('_spcb_peer')!==$peer){@unlink($temp);return;}
					$extensions=array('image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','image/avif'=>'avif');$mime=wp_get_image_mime($temp);
					if(!isset($extensions[$mime])){@unlink($temp);$this->log('Product image MIME validation failed for local ID '.$id);return;}
					// Cloudflare delivery URLs end in a variant, not a filename. Derive an extension from verified file contents.
					$name=sanitize_file_name($p->get_name().'-'.$id).'.'.$extensions[$mime];
					$attachment = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $temp ), $p->get_id() );
					if ( ! is_wp_error( $attachment ) ) { $p->set_image_id( $attachment ); $p->save();update_post_meta($attachment,'_wp_attachment_image_alt',sanitize_text_field($p->get_name())); return; } else { @unlink( $temp ); $this->log( 'Product image validation failed for local ID ' . $id ); }
				}
			} else { $this->log( 'Product image download failed for local ID ' . $id ); }
			if ( $attempt < 3 ) { $this->queue( 'spcb_image', array( $id, $image, $attempt + 1 ), 60 * 2 ** $attempt ); }
		}
	}

	public function earlier_customer_order( $order ): int {
		$created = $order->get_date_created(); if ( ! $created ) { return 0; }
		$timestamp = $created->getTimestamp();
		$identities = array();
		if ( $order->get_customer_id() ) { $identities[] = array( 'customer_id' => $order->get_customer_id() ); }
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( is_email( $email ) ) { $identities[] = array( 'billing_email' => $email ); }
		foreach ( $identities as $identity ) {
			$page = 1;
			do {
				$result = wc_get_orders( array_merge( $identity, array( 'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ), 'date_created' => ( $timestamp - $this->settings()['duplicate_hours'] * 3600 ) . '...' . $timestamp, 'orderby' => 'ID', 'order' => 'ASC', 'limit' => 25, 'page' => $page, 'paginate' => true ) ) );
				foreach ( $result->orders as $previous ) { $previous = $this->wrap( $previous );
					if ( $previous->get_id() === $order->get_id() ) { continue; }
					$date = $previous->get_date_created(); if ( ! $date ) { continue; }
					if ( $date->getTimestamp() > $timestamp || ( $date->getTimestamp() === $timestamp && $previous->get_id() >= $order->get_id() ) ) { continue; }
					if ( $previous->has_status( 'checkout-draft' ) || $previous->has_status( 'trash' ) ) { continue; }
					if ( $previous->get_meta( '_spcb_key' ) || $previous->get_meta( '_spcb_duplicate_prior' ) ) { return $previous->get_id(); }
					$prior_groups=(array)($previous->order->get_meta('_spcb_groups')?:array());
					if($previous->order->get_meta('_spcb_routing_recorded')||$prior_groups){if(in_array($this->id,$prior_groups,true))return $previous->get_id();continue;}
					foreach ( $previous->get_items() as $item ) {
						$product = $item->get_product();
						if ( $product && Multi::product_supplier( $product ) === $this->id ) { return $previous->get_id(); }
					}
				}
				$page++;
			} while ( $page <= (int) $result->max_num_pages );
		}
		return 0;
	}

	public function duplicate_review( $order ): bool {
		$order = $this->wrap( $order );
		if ( 'retailer' !== $this->settings()['role'] || ! $this->settings()['sales'] || ! $order || ! $this->order_lines( $order ) ) { return false; }
		// Preserve fulfillment/recovery of orders already accepted by the supplier.
		if ( $order->get_meta( '_spcb_supplier_order' ) || $order->get_meta( '_spcb_commit_attempted' ) || in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { return false; }
		if ( $order->get_meta( '_spcb_duplicate_approved' ) ) { return false; }
		$previous = (int) $order->get_meta( '_spcb_duplicate_prior' );
		if ( ! $previous ) { $previous = $this->earlier_customer_order( $order ); }
		if ( ! $previous ) { return false; }
		if ( ! $order->get_meta( '_spcb_duplicate_prior' ) ) {
			$order->update_meta_data( '_spcb_duplicate_prior', $previous );
			$order->update_meta_data( '_spcb_duplicate_window', $this->settings()['duplicate_hours'] );
			if ( ! $order->get_meta( '_spcb_fingerprint' ) ) { $order->update_meta_data( '_spcb_duplicate_deferred', 'yes' ); }
			$order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: repeat supplier order within ' . $this->settings()['duplicate_hours'] . ' hours of order #' . $previous . '. No new supplier reservation or fulfillment will be sent until this order is moved to Processing. Verify payment first.' );
		}
		$order->update_meta_data( '_spcb_state', 'duplicate_review' ); $order->save();
		return true;
	}

	public function approve_reviewed( $order ): void {
		$order = $this->wrap( $order );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $order || ! $order->has_status( 'processing' ) || 'retailer' !== $this->settings()['role'] || ! $this->duplicate_review( $order ) ) { return; }
		$order->update_meta_data( '_spcb_duplicate_approved', time() );
		$order->update_meta_data( '_spcb_duplicate_approved_by', get_current_user_id() );
		$order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: manager approved this repeat order in Processing. Supplier availability will be checked before handoff.' ); $order->save();
		$this->paid( $order->get_id() );
	}

	public function prepare_reviewed( int $id ): void {
		if ( 'retailer' !== $this->settings()['role'] || ! $this->settings()['sales'] ) { return; }
		try {
			$this->locked( 'review-' . $id, function () use ( $id ) {
				$order = $this->load_order( $id );
				if ( ! $order || ! $order->has_status( 'processing' ) || ! $order->is_paid() || ! $order->get_meta( '_spcb_duplicate_deferred' ) || $this->duplicate_review( $order ) ) { return; }
				if ( $order->get_meta( '_spcb_key' ) && $order->get_meta( '_spcb_fingerprint' ) ) { $this->queue( 'spcb_forward', array( $id, 0 ) ); return; }
				$address = $order->get_address( 'shipping' );
				if ( empty( $address['country'] ) || empty( $address['address_1'] ) || empty( $address['last_name'] ) ) { throw new \RuntimeException( 'Complete the shipping address before approved supplier handoff.' ); }
				$this->reserve_checkout( $order );
				$order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: approved repeat order reserved with supplier; fulfillment handoff queued.' ); $order->save();
				$this->queue( 'spcb_forward', array( $id, 0 ) );
			} );
		} catch ( \Throwable $e ) {
			$order = $this->load_order( $id );
			if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: approved repeat order requires attention. Check current supplier stock, prices and shipping address; no fulfillment was confirmed.' ); $order->save(); }
			$this->log( 'Approved repeat order ' . $id . ' needs supplier preparation review.' );
		}
	}

	public function fulfillment_address( array $address ): array {
		$clean = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) { $clean[ $field ] = sanitize_text_field( $address[ $field ] ?? '' ); }
		if ( ! $clean['country'] || ! $clean['address_1'] || ! $clean['last_name'] ) { throw new \RuntimeException( 'Complete the shipping country, street and last name before supplier handoff.' ); }
		return $clean;
	}

	public function reserve_checkout( $order ): void {
		$order = $this->wrap( $order );
		$lines = $this->order_lines( $order ); if ( ! $lines ) { return; }
		if ( 'retailer' !== $this->settings()['role'] || ! $this->settings()['sales'] ) { throw new \Exception( 'Supplier checkout is not enabled.' ); }
		if($order->get_meta('_spcb_commit_attempted')||$order->get_meta('_spcb_supplier_order'))return;
		if($order->is_paid()&&$order->get_meta('_spcb_fingerprint')&&(int)$order->get_meta('_spcb_expires')<=time())throw new \RuntimeException('Paid supplier reservation expired. Manual review required.');
		if ( $this->duplicate_review( $order ) ) { return; }
		$key = $order->get_meta( '_spcb_key' ) ?: hash( 'sha256', wp_generate_uuid4() . ':' . $order->get_id() );
		$order->update_meta_data( '_spcb_key', $key ); $order->update_meta_data('_spcb_state','reserving');$order->save();
		try {
			$result = $this->request( 'reserve', array( 'key' => $key, 'lines' => $lines, 'currency' => $order->get_currency(), 'shipping' => $this->fulfillment_address( $order->get_address( 'shipping' ) ), 'reference' => $order->get_order_number() ) );
			if ( 'reserved' !== ( $result['state'] ?? '' ) || (int) ( $result['id'] ?? 0 ) < 1 || (int) ( $result['expires'] ?? 0 ) < time() + 30 ) { throw new \RuntimeException( 'Supplier did not confirm an active reservation.' ); }
			$order->update_meta_data( '_spcb_state', 'reserved' ); $order->update_meta_data( '_spcb_expires', $result['expires'] ); $order->update_meta_data( '_spcb_fingerprint', fingerprint( $lines ) ); $order->save();
		} catch ( \Throwable $e ) { throw new \Exception( 'Supplier availability could not be reserved. No payment has been requested. Please try again.' ); }
	}

	public function paid( int $id ): void {
		if ( 'retailer' !== $this->settings()['role'] ) { return; }
		$order = $this->load_order( $id );
		if ( ! $order || ! $this->payment_confirmed( $order ) ) { return; }
		try { if ( $order && $this->order_lines( $order ) && $this->duplicate_review( $order ) ) { return; } }
		catch ( \Throwable $e ) { if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: connection or product mapping requires review before handoff.' ); $order->save(); } return; }
		if ( $order && $order->has_status( 'processing' ) && $order->get_meta( '_spcb_duplicate_deferred' ) && ! in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { $order->update_meta_data( '_spcb_state', 'duplicate_ready' ); $order->save(); $this->queue( 'spcb_prepare_reviewed', array( $id ) ); return; }
		if ( $order && $order->is_paid() && $order->get_meta( '_spcb_key' ) ) { $this->queue( 'spcb_forward', array( $id, 0 ) ); }
		elseif ( $order && $order->is_paid() && 'admin' === $order->get_created_via() && $order->get_date_paid() && $this->order_lines( $order ) ) { $this->queue( 'spcb_prepare_manual', array( $id ) ); }
	}

	public function prepare_manual( int $id ): void {
		if ( 'retailer' !== $this->settings()['role'] || ! $this->settings()['sales'] ) { return; }
		try {
			$this->locked( 'manual-' . $id, function () use ( $id ) {
				$order = $this->load_order( $id );
				if ( $order && $this->duplicate_review( $order ) ) { return; }
				if($order && !$this->payment_confirmed($order))throw new \RuntimeException('Verified payment confirmation required.');
				if ( ! $order || ! $order->is_paid() || ! $order->get_date_paid() || 'admin' !== $order->get_created_via() ) { throw new \RuntimeException( 'Only paid admin-created orders are eligible for manual preparation.' ); }
				if ( ! $this->order_lines( $order ) ) { throw new \RuntimeException( 'Order contains no products mapped to this supplier.' ); }
				if ( $order->get_meta( '_spcb_key' ) && ! $order->get_meta( '_spcb_manual_preparation' ) ) { $this->queue( 'spcb_forward', array( $id, 0 ) ); return; }
				if ( in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { return; }
				if ( $order->get_meta( '_spcb_commit_attempted' ) ) { $this->queue( 'spcb_forward', array( $id, 0 ) ); return; }
				$address = $order->get_address( 'shipping' );
				if ( empty( $address['country'] ) || empty( $address['address_1'] ) || empty( $address['last_name'] ) ) { throw new \RuntimeException( 'Complete the shipping country, street and last name before supplier handoff.' ); }
				if ( ! $order->get_meta( '_spcb_manual_preparation' ) ) { $order->update_meta_data( '_spcb_manual_preparation', time() ); $order->save(); }
				$this->reserve_checkout( $order );
				$order->add_order_note( '[' . $this->id . '] ' . 'Supplier reservation confirmed for paid admin-created order. Fulfillment handoff queued.' );
				$this->queue( 'spcb_forward', array( $id, 0 ) );
			} );
		} catch ( \Throwable $e ) {
			$order = $this->load_order( $id );
			if ( $order ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Manual supplier handoff was not prepared. Check mapped items, supplier availability/prices and shipping address, then use Prepare manual supplier handoff. No new payment was taken.' ); $order->save(); }
			$this->log( 'Manual order ' . $id . ' requires supplier preparation review.' );
		}
	}

	public function forward( int $id, int $attempt = 0 ): void {
		if ( 'retailer' !== $this->settings()['role'] || ! $this->settings()['sales'] ) { return; }
		try {
			$this->locked( 'forward-' . $id, function () use ( $id ) {
				$order = $this->load_order( $id ); if ( ! $order ) { return; }
				if ( $this->duplicate_review( $order ) || ! $this->payment_confirmed( $order ) || ! $order->is_paid() || ! $order->get_meta( '_spcb_key' ) ) { return; }
				$state = $order->get_meta( '_spcb_state' ); if ( in_array( $state, array( 'attention', 'fulfilled' ), true ) ) { return; }
				if ( 'committed' === $state ) {
					$r = $this->request( 'status', array( 'key' => $order->get_meta( '_spcb_key' ) ) );
					$order->update_meta_data('_spcb_remote_status',sanitize_key($r['status']??''));$order->update_meta_data('_spcb_last_contact',time());
					if ( $this->settings()['tracking_sync'] && ! empty( $r['tracking'] ) ) { $order->update_meta_data( '_spcb_tracking', sanitize_text_field( $r['tracking'] ) ); }
					if ( 'completed' === $r['status'] ) { $order->update_meta_data( '_spcb_state', 'fulfilled' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier marked its shipment complete. Review mixed-cart items before completing this order.' ); }
					elseif ( in_array( $r['status'], array( 'cancelled', 'failed', 'refunded' ), true ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier shipment requires attention: ' . sanitize_key( $r['status'] ) . '. Customer refunds are not automatic.' ); }
					$order->save(); return;
				}
				// Do not re-reserve after payment. A late payment must never silently acquire new stock.
				if ( fingerprint( $this->order_lines( $order ) ) !== $order->get_meta( '_spcb_fingerprint' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier line items changed after reservation. Manual review required.' ); $order->save(); return; }
				if ( $order->get_meta( '_spcb_commit_attempted' ) ) {
					// A response may have been lost after supplier acceptance. Recover that fact even after the hold deadline.
					$status = $this->request( 'status', array( 'key' => $order->get_meta( '_spcb_key' ) ) );
					if ( true === ( $status['committed'] ?? false ) && (int) ( $status['id'] ?? 0 ) > 0 ) { $this->acknowledge( $order, (int) $status['id'] ); return; }
					if ( 'pending' !== ( $status['status'] ?? '' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier reservation is no longer pending. Review the paid order before retrying.' ); $order->save(); return; }
				}
				if ( time() >= (int) $order->get_meta( '_spcb_expires' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Paid order has an expired supplier hold. Contact supplier or refund; no fulfillment was assumed.' ); $order->save(); return; }
				$shipping = $this->fulfillment_address( $order->get_address( 'shipping' ) );
				$order->update_meta_data( '_spcb_commit_attempted', time() ); $order->save();
				$result = $this->request( 'commit', array( 'key' => $order->get_meta( '_spcb_key' ), 'reference' => $order->get_order_number(), 'shipping' => $shipping ) );
				if ( 'committed' !== ( $result['state'] ?? '' ) || (int) ( $result['id'] ?? 0 ) < 1 ) { throw new \RuntimeException( 'Supplier did not confirm fulfillment.' ); }
				$this->acknowledge( $order, (int) $result['id'] );
			} );
		} catch ( \Throwable $e ) {
			$order = $this->load_order( $id );
			if ( $order && 'committed' !== $order->get_meta( '_spcb_state' ) ) { $order->update_meta_data( '_spcb_state', $attempt >= 5 ? 'attention' : 'retry' );$order->update_meta_data('_spcb_retry_attempt',$attempt);$order->update_meta_data('_spcb_error','Supplier handoff/status failed; review connection, reservation and order.'); $order->save(); }
			$this->log( 'Order ' . $id . ': supplier handoff/status failed. Review order and scheduled actions.' );
			if ( $attempt < 5 ) { $this->queue( 'spcb_forward', array( $id, $attempt + 1 ), min( 240, 15 * 2 ** $attempt ) ); }
		}
	}

	public function acknowledge( $order, int $supplier_id ): void {
		$order->update_meta_data('_spcb_last_contact',time());$order->update_meta_data('_spcb_remote_status','processing');$order->update_meta_data('_spcb_error','');
		$order->update_meta_data( '_spcb_supplier_order', $supplier_id ); $order->update_meta_data( '_spcb_state', 'committed' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier accepted fulfillment order #' . $supplier_id . '.' ); $order->save();
	}

	public function cancel_local( int $id ): void {
		if ( 'retailer' !== $this->settings()['role'] ) { return; }
		$order = $this->load_order( $id ); if ( ! $order || ! $order->get_meta( '_spcb_key' ) ) { return; }
		if ( $order->get_meta( '_spcb_commit_attempted' ) || $order->get_meta( '_spcb_supplier_order' ) ) { $order->update_meta_data( '_spcb_state', 'attention' ); $order->add_order_note( '[' . $this->id . '] ' . 'Supplier Bridge: cancellation after supplier handoff requires manual review; no shipment or stock was changed.' ); $order->save(); return; }
		try { $this->request( 'cancel', array( 'key' => $order->get_meta( '_spcb_key' ) ) ); $order->update_meta_data( '_spcb_state', 'cancelled' ); $order->save(); }
		catch ( \Throwable $e ) { $order->add_order_note( '[' . $this->id . '] ' . 'Supplier cancellation not confirmed. Uncommitted holds expire automatically; committed shipments require manual cancellation.' ); }
	}
}
