<?php
namespace SeedPeddler\Bridge;
defined( 'ABSPATH' ) || exit;

final class Admin {
	public static function valid_categories( $ids ): array {
		$result = Bridge::category_ids( $ids );
		foreach ( $result as $id ) { $term = get_term( $id, 'product_cat' ); if ( ! $term || is_wp_error( $term ) ) { throw new \RuntimeException( 'A selected local category no longer exists. Reload the settings and select it again.' ); } }
		return $result;
	}
	public static function category_controls( array $s ): void {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) ) { echo '<tr><td colspan="2">Categories could not be loaded. Reload before saving.</td></tr>'; return; }
		if ( 'retailer' !== $s['role'] ) {
		echo '<tr><th>Supplier export categories</th><td><input type="hidden" name="categories_present" value="1"><fieldset><legend class="screen-reader-text">Supplier export categories</legend>';
		foreach ( $terms as $term ) { echo '<label style="display:block"><input type="checkbox" name="categories[]" value="' . absint( $term->term_id ) . '" ' . checked( in_array( (int) $term->term_id, $s['categories'], true ), true, false ) . '> ' . esc_html( $term->name ) . '</label>'; }
		echo '</fieldset><p class="description">Supplier only: export products assigned directly to any selected category. Select child categories separately. Products in multiple selected categories import once.</p></td></tr>';
		}
		if ( 'supplier' === $s['role'] ) { return; }
		echo '<tr><th>Retailer category assignment</th><td><label><input type="checkbox" name="category_assignment" value="1" ' . checked( null !== $s['retailer_categories'], true, false ) . '> Manage imported product categories through the bridge</label><p class="description">Retailer only. When enabled, the following categories are added to every synced supplier product. Per-source mappings below add more categories. Changes apply on the next catalog sync. Unrelated manual categories are preserved.</p><fieldset><legend>Categories for all supplier products</legend>';
		foreach ( $terms as $term ) { echo '<label style="display:block"><input type="checkbox" name="retailer_categories[]" value="' . absint( $term->term_id ) . '" ' . checked( in_array( (int) $term->term_id, (array) $s['retailer_categories'], true ), true, false ) . '> ' . esc_html( $term->name ) . '</label>'; }
		echo '</fieldset>';
		$cache = get_option( 'spcb_source_categories', array() );
		if ( ( $cache['peer'] ?? '' ) === $s['peer'] && ! empty( $cache['categories'] ) ) {
			echo '<h3>Supplier category → categories in this store</h3>';
			foreach ( $cache['categories'] as $source ) {
				echo '<fieldset style="margin-bottom:16px"><legend><strong>' . esc_html( $source['name'] ) . '</strong></legend>';
				foreach ( $terms as $term ) { echo '<label style="display:block"><input type="checkbox" name="category_map[' . absint( $source['id'] ) . '][]" value="' . absint( $term->term_id ) . '" ' . checked( in_array( (int) $term->term_id, (array) ( $s['category_map'][ $source['id'] ] ?? array() ), true ), true, false ) . '> ' . esc_html( $term->name ) . '</label>'; }
				echo '</fieldset>';
			}
		} else { echo '<p>Run Sync catalog now against an updated supplier, then reload this page to see its category mappings. General retailer categories also work with the older supplier version.</p>'; }
		echo '<p class="description">Create destination categories in Products → Categories first. No supplier category IDs are used as local category IDs. Leaving management unchecked preserves existing categories and the legacy Clones default for new imports.</p></td></tr>';
	}
	public static function boot(): void {
		add_filter( 'woocommerce_order_actions', function ( $actions, $order ) {
			if ( current_user_can( 'manage_woocommerce' ) && 'retailer' === Bridge::settings()['role'] && $order && 'admin' === $order->get_created_via() && $order->is_paid() && ! in_array( $order->get_meta( '_spcb_state' ), array( 'committed', 'fulfilled' ), true ) ) { $actions['spcb_prepare_manual'] = 'Prepare manual supplier handoff'; }
			if(current_user_can('manage_woocommerce')&&'retailer'===Bridge::settings()['role']&&$order&&$order->has_status('processing')&&$order->get_meta('_spcb_duplicate_prior')&&!$order->get_meta('_spcb_duplicate_approved')){$actions['spcb_approve_reviewed']='Approve repeat supplier order (verify payment first)';}
			if ( current_user_can( 'manage_woocommerce' ) && 'retailer' === Bridge::settings()['role'] && $order && $order->has_status('processing') && $order->get_meta('_spcb_duplicate_deferred') && ! in_array($order->get_meta('_spcb_state'),array('committed','fulfilled'),true) ) { $actions['spcb_prepare_reviewed']='Retry approved repeat supplier order'; }
			return $actions;
		}, 20, 2 );
		add_action( 'woocommerce_order_action_spcb_prepare_manual', function ( $order ) { if ( current_user_can( 'manage_woocommerce' ) ) { Bridge::prepare_manual( $order->get_id() ); } } );
		add_action('woocommerce_order_action_spcb_approve_reviewed',function($order){Bridge::approve_reviewed($order);});
		add_action('woocommerce_order_action_spcb_prepare_reviewed', function($order){if(current_user_can('manage_woocommerce')){Bridge::prepare_reviewed($order->get_id());}});
		add_action( 'admin_menu', function () { add_submenu_page( 'woocommerce', 'Supplier Bridge', 'Supplier Bridge', 'manage_woocommerce', 'spcb', array( self::class, 'page' ) ); } );
		add_action( 'admin_post_spcb', array( self::class, 'save' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', function ( $order ) {
			if ( class_exists(Multi::class) && Multi::enabled() ) { return; }
			if ( ! $order->get_meta( '_spcb_key' ) && ! $order->get_meta( '_spcb_duplicate_prior' ) ) { return; }
			echo '<p><strong>Supplier Bridge</strong><br>' . esc_html( $order->get_meta( '_spcb_state' ) ?: ( $order->get_meta( '_spcb_committed' ) ? 'Supplier fulfillment' : 'Stock reservation' ) ) . '</p>';
			if ( 'supplier' === Bridge::settings()['role'] ) { woocommerce_wp_text_input( array( 'id' => '_spcb_tracking', 'label' => 'Supplier tracking / carrier', 'value' => $order->get_meta( '_spcb_tracking' ), 'wrapper_class' => 'form-field-wide' ) ); }
			elseif ( $order->get_meta( '_spcb_tracking' ) ) { echo '<p>Supplier tracking: ' . esc_html( $order->get_meta( '_spcb_tracking' ) ) . '</p>'; }
		} );
		add_action( 'woocommerce_process_shop_order_meta', function ( $id ) {
			if ( 'supplier' !== Bridge::settings()['role'] || ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['_spcb_tracking'] ) ) { return; }
			$order = wc_get_order( $id );
			if ( $order && $order->get_meta( '_spcb_key' ) ) { $order->update_meta_data( '_spcb_tracking', sanitize_text_field( wp_unslash( $_POST['_spcb_tracking'] ) ) ); $order->save(); }
		} );
	}
	public static function save(): void {
		if(class_exists(Multi::class)&&Multi::enabled()){wp_die('Use the supplier-specific settings and actions.');}
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Not allowed.' ); }
		check_admin_referer( 'spcb' );
		$action = sanitize_key( $_POST['operation'] ?? '' );
		try {
			if ( 'save' === $action ) {
				$old = Bridge::settings();
				$role = sanitize_key( $_POST['role'] ?? 'disabled' );
				$peer = untrailingslashit( esc_url_raw( wp_unslash( $_POST['peer'] ?? '' ) ) );
				$parts = wp_parse_url( $peer );
				if ( $peer && ( 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ! wp_http_validate_url( $peer ) || untrailingslashit( home_url() ) === $peer ) ) { throw new \RuntimeException( 'Use the other store’s public HTTPS base URL, without credentials, query, or fragment.' ); }
				$secret = trim( (string) wp_unslash( $_POST['secret'] ?? '' ) );
				if ( $secret && ( strlen( $secret ) < 32 || strlen( $secret ) > 256 ) ) { throw new \RuntimeException( 'The shared secret must contain 32–256 characters.' ); }
				$s = array( 'role' => in_array( $role, array( 'retailer', 'supplier' ), true ) ? $role : 'disabled', 'peer' => $peer, 'secret' => $secret ?: $old['secret'], 'category' => absint( $_POST['category'] ?? 0 ), 'interval' => max( 15, min( 240, absint( $_POST['interval'] ?? 60 ) ) ), 'stale' => max( 15, min( 1440, absint( $_POST['stale'] ?? 180 ) ) ), 'buffer' => max( 0, min( 10000, absint( $_POST['buffer'] ?? 2 ) ) ), 'sales' => ! empty( $_POST['sales'] ), 'shared_inventory' => !empty($_POST['shared_inventory']) );
				$s['duplicate_hours'] = max(1,min(24,absint($_POST['duplicate_hours']??$old['duplicate_hours'])));
				$s['categories'] = isset( $_POST['categories_present'] ) ? self::valid_categories( $_POST['categories'] ?? array() ) : $old['categories'];
				$s['category'] = $s['categories'][0] ?? 0; // Compatibility with the previous single-category option.
				$s['retailer_categories'] = ! empty( $_POST['category_assignment'] ) ? self::valid_categories( $_POST['retailer_categories'] ?? array() ) : null;
				$s['category_map'] = array();
				$cache = get_option( 'spcb_source_categories', array() );
				if ( ( $cache['peer'] ?? '' ) === $peer && $peer === $old['peer'] ) {
					foreach ( (array) ( $cache['categories'] ?? array() ) as $source ) { $key = absint( $source['id'] ); $s['category_map'][ $key ] = self::valid_categories( $_POST['category_map'][ $key ] ?? array() ); }
				}
				if ( $s['sales'] && ( 'disabled' === $s['role'] || ! $peer || strlen( defined( 'SPCB_SHARED_SECRET' ) ? SPCB_SHARED_SECRET : $s['secret'] ) < 32 ) ) { throw new \RuntimeException( 'Configure the role, peer, and shared secret before enabling checkout/handoff.' ); }
				if ( $s['role'] !== $old['role'] || $peer !== $old['peer'] ) { $s['sales'] = false; $s['shared_inventory'] = false; delete_option( 'spcb_last_complete' ); delete_option( 'spcb_run' ); }
				update_option( 'spcb_settings', $s, false ); $notice = 'Settings saved. New connections keep checkout/handoff disabled.';
			} elseif ( 'ping' === $action ) {
				$r = Bridge::request( 'ping' ); $expected = 'retailer' === Bridge::settings()['role'] ? 'supplier' : 'retailer';
				if ( $r['role'] !== $expected || $r['currency'] !== get_woocommerce_currency() ) { throw new \RuntimeException( 'Peer role or currency does not match.' ); }
				$notice = 'Connection verified: ' . $r['role'] . ', ' . $r['currency'] . '. This does not certify checkout readiness.';
			} elseif ( 'inspect_catalog' === $action && 'supplier' === Bridge::settings()['role'] ) { $preview=Bridge::catalog(1);$notice='Catalog inspected: '.count($preview['items']).' export rows, '.(int)$preview['pages'].' pages.';
			} elseif ( 'sync' === $action && 'retailer' === Bridge::settings()['role'] ) { Bridge::queue( 'spcb_sync_page', array( 1, '' ) ); $notice = 'Reconciliation queued. Check WooCommerce → Status → Scheduled Actions.'; }
			elseif ( 'retry' === $action && 'retailer' === Bridge::settings()['role'] ) {
				$id = absint( $_POST['order_id'] ?? 0 ); $order = wc_get_order( $id );
				if ( ! $order || ! $order->get_meta( '_spcb_key' ) || ! $order->is_paid() ) { throw new \RuntimeException( 'Select a paid bridge order.' ); }
				$order->update_meta_data( '_spcb_state', $order->get_meta( '_spcb_supplier_order' ) ? 'committed' : 'retry' ); $order->save(); Bridge::queue( 'spcb_forward', array( $id, 0 ) ); $notice = 'Order handoff/status retry queued. Expired reservations still require manual resolution.';
			} else { throw new \RuntimeException( 'Unknown operation.' ); }
			set_transient( 'spcb_notice_' . get_current_user_id(), $notice, 60 );
		} catch ( \Throwable $e ) { set_transient( 'spcb_notice_' . get_current_user_id(), $e->getMessage(), 60 ); }
		wp_safe_redirect( admin_url( 'admin.php?page=spcb' ) ); exit;
	}
	public static function page(): void {
		if(class_exists(Multi::class)&&Multi::enabled()){MultiAdmin::page();return;}
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		$s = Bridge::settings(); $event = get_option( 'spcb_last_event', array() );
		$notice = get_transient( 'spcb_notice_' . get_current_user_id() ); delete_transient( 'spcb_notice_' . get_current_user_id() );
		?><div class="wrap"><h1>Seed Peddler Supplier Bridge</h1>
		<p>Build 0.2.0 · One supplier connection · Multiple categories · Supplier listed prices and supported quantity tiers · New listings are published automatically.</p>
		<?php if ( $notice ) { echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>'; } ?>
		<p><strong>Credential source:</strong> <?php echo defined('SPCB_SHARED_SECRET') ? 'SPCB_SHARED_SECRET in wp-config.php (overrides this form)' : 'Saved bridge settings'; ?> · <strong>Configured:</strong> <?php echo strlen(Bridge::secret()) >= 32 ? 'Yes' : 'No'; ?> · <strong>Server UTC:</strong> <?php echo esc_html(gmdate('Y-m-d H:i:s')); ?></p>
		<?php $export=get_option('spcb_export_status',array()); if($export&&$s['role']==='supplier'){echo '<p><strong>Last catalog export:</strong> '.esc_html(wp_json_encode($export)).'</p>';} ?>
		<p><strong>Connection:</strong> <?php echo esc_html( $s['role'] ); ?> · <strong>Checkout/handoff:</strong> <?php echo $s['sales'] ? 'enabled' : 'disabled'; ?></p>
		<p>Last complete catalog reconciliation: <?php echo get_option( 'spcb_last_complete' ) ? esc_html( wp_date( 'Y-m-d H:i:s', get_option( 'spcb_last_complete' ) ) ) : 'Never'; ?><br>Last event: <?php echo esc_html( $event['message'] ?? 'No activity' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'spcb' ); ?><input type="hidden" name="action" value="spcb"><input type="hidden" name="operation" value="save">
		<table class="form-table"><tr><th><label for="spcb-duplicate-hours">Repeat-order review window</label></th><td><input type="number" id="spcb-duplicate-hours" name="duplicate_hours" min="1" max="24" value="<?php echo esc_attr($s['duplicate_hours']); ?>"> hours (1–24). Retailer only: a second or later supplier order from the same customer account or billing email is held locally until a shop manager moves it to Processing. Automatic payment/status callbacks cannot release a held repeat order. If already Processing, use the order action “Approve repeat supplier order”. Held orders do not auto-release when time passes. Review payment first.</td></tr><tr><th><label for="spcb-role">This site’s role</label></th><td><select name="role" id="spcb-role"><?php foreach ( array( 'disabled' => 'Disabled', 'retailer' => 'Retailer (Seed Peddler)', 'supplier' => 'Supplier (fulfillment store)' ) as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '" ' . selected( $s['role'], $key, false ) . '>' . esc_html( $label ) . '</option>'; } ?></select></td></tr>
		<tr><th><label for="spcb-peer">Other store base URL</label></th><td><input class="regular-text" type="url" id="spcb-peer" name="peer" value="<?php echo esc_attr( $s['peer'] ); ?>" placeholder="https://supplier.example"><p class="description">Include its WordPress subdirectory if applicable. Never enter API credentials in the URL.</p></td></tr>
		<tr><th><label for="spcb-secret">Shared secret</label></th><td><input class="regular-text" type="password" id="spcb-secret" name="secret" value="" autocomplete="new-password" placeholder="Leave blank to keep current secret"><p class="description">Use the same randomly generated secret on both sites (at least 32 characters). Prefer SPCB_SHARED_SECRET in wp-config.php. Saved option values are not encrypted; they are never printed here.</p></td></tr>
		<?php self::category_controls( $s ); ?>
		<tr><th><label for="spcb-interval">Reconcile every (minutes)</label></th><td><input type="number" min="15" max="240" id="spcb-interval" name="interval" value="<?php echo esc_attr( $s['interval'] ); ?>"></td></tr>
		<tr><th><label for="spcb-stale">Stop purchases after stale data (minutes)</label></th><td><input type="number" min="15" max="1440" id="spcb-stale" name="stale" value="<?php echo esc_attr( $s['stale'] ); ?>"></td></tr>
		<tr><th><label for="spcb-buffer">Supplier stock safety buffer</label></th><td><input type="number" min="0" max="10000" id="spcb-buffer" name="buffer" value="<?php echo esc_attr( $s['buffer'] ); ?>"><p class="description">Supplier units withheld from advertised availability. Products require managed stock. Supplier-authorized backorders are mirrored as Allow, but notify customer; the buffer reduces physical availability.</p></td></tr>
		<tr><th>Allow inventory-only sales</th><td><label><input type="checkbox" name="shared_inventory" value="1" <?php checked(!empty($s['shared_inventory'])); ?>> Allow the paired retailer to deduct tracked stock for paid sales it fulfills itself</label><p class="description">Supplier only. No supplier order or customer details are created. Requires numeric stock management; untracked availability is not a quantity. Enable only for an agreed shared inventory connection.</p></td></tr><tr><th>Enable checkout / supplier handoff</th><td><label><input type="checkbox" name="sales" value="1" <?php checked( $s['sales'] ); ?>> Enable after two-site checkout testing</label><p class="description">Enable on both sites. A paid retailer order sends shipping name/address and ordered supplier SKUs to the configured supplier. Billing details, customer email, payment credentials, and unrelated cart items are not sent. Settlement, shipping rates, refunds, and tax agreements are separate.</p></td></tr></table><?php submit_button( 'Save settings' ); ?></form>
		<h2>Connection and recovery</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'spcb' ); ?><input type="hidden" name="action" value="spcb"><button class="button" name="operation" value="ping">Test connection</button> <button class="button" name="operation" value="sync">Sync catalog now</button><?php if($s['role']==='supplier'){echo ' <button class="button" name="operation" value="inspect_catalog">Inspect catalog export</button>';} ?><p><label>Paid bridge order ID <input type="number" name="order_id" min="1"></label> <button class="button" name="operation" value="retry">Retry handoff / refresh status</button></p></form>
		<p>Run a real server cron for reliable background work. See Scheduled Actions and the <code>sp-supplier-bridge</code> WooCommerce log. Keep checkout disabled until concurrency, timeouts, late payments, shipping and tax behavior pass on both staging sites.</p></div><?php
	}
}

