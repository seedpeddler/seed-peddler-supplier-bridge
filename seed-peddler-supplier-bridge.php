<?php
/**
 * Plugin Name: Seed Peddler Supplier Bridge
 * Description: Paired supplier catalog, live inventory, stock holds, and fulfillment handoff. Disabled until configured.
 * Version: 0.4.1
 * Requires PHP: 8.2
 * Requires at least: 6.6
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/seedpeddler/seed-peddler-supplier-bridge
 */
namespace SeedPeddler\Bridge;
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/updater.php';
Updater::boot(__FILE__);
require_once __DIR__ . '/protocol.php';
require_once __DIR__ . '/bridge.php';
require_once __DIR__ . '/connection.php';
require_once __DIR__ . '/multi.php';
require_once __DIR__ . '/shared-inventory.php';
require_once __DIR__ . '/shipment-tracking.php';
require_once __DIR__ . '/multi-admin.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/retail-linking.php';
require_once __DIR__ . '/retail-admin.php';

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );
add_action( 'plugins_loaded', function () {
	if ( ! class_exists( '\\WooCommerce' ) ) { return; }
	try { Multi::migrate(); }
	catch ( \Throwable $e ) { update_option('spcb_migration_error','Migration could not be verified. Legacy connection remains active.',false); }
	Bridge::boot();
	SharedInventory::boot();
	ShipmentTracking::boot();
	Admin::boot();
	MultiAdmin::boot();
	CatalogDates::boot();
	RetailLinking::boot();
	add_action('spcb_connection_job',array(Multi::class,'job'),10,3);
	add_action('spcb_migration_batch',array(Multi::class,'migration_batch'));
	if(Multi::enabled()&&!get_option('spcb_migration_complete',false)){ Bridge::queue('spcb_migration_batch'); }
	add_action('admin_notices',function(){
		if(current_user_can('manage_woocommerce')&&!Multi::enabled()&&get_option('spcb_migration_error')){
			echo '<div class="notice notice-error"><p>'.esc_html(get_option('spcb_migration_error')).'</p></div>';
		}
	});
} );
register_deactivation_hook( __FILE__, function () {
	RetailLinking::stop();
	wp_clear_scheduled_hook( 'spcb_tick' );
	foreach ( array( 'spcb_shared_sale', 'spcb_sync_page', 'spcb_push', 'spcb_forward', 'spcb_prepare_manual', 'spcb_prepare_reviewed', 'spcb_expire', 'spcb_image', 'spcb_connection_job', 'spcb_migration_batch' ) as $hook ) { wp_unschedule_hook( $hook ); }
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'spcb_tick', 'spcb_shared_sale', 'spcb_sync_page', 'spcb_push', 'spcb_forward', 'spcb_prepare_manual', 'spcb_prepare_reviewed', 'spcb_expire', 'spcb_image', 'spcb_connection_job', 'spcb_migration_batch' ) as $hook ) { as_unschedule_all_actions( $hook, null, 'spcb' ); }
	}
} );
