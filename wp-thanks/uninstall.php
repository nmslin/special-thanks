<?php
/**
 * Uninstall handler for Sponsor Ledger.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'sl_public_settings', array() );
if ( ! empty( $settings['delete_on_uninstall'] ) ) {
	global $wpdb;
	$orders_table = $wpdb->prefix . 'sponsor_ledger_orders';
	$logs_table   = $wpdb->prefix . 'sponsor_ledger_audit_logs';

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$orders_table}" );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$logs_table}" );

	delete_option( 'sl_public_settings' );
	delete_option( 'sl_vault_encrypted' );
	delete_option( 'sl_vault_meta' );
	delete_option( 'sl_db_version' );
}
