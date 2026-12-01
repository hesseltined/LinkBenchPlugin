<?php
/**
 * Link Bench — drop the queue tables and the hourly event.
 *
 * Purpose: Clean uninstall.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.8.0
 *
 * @package Link_Bench
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}link_bench_log" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}link_bench_places" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}link_bench_links" );

delete_option( 'link_bench_db_version' );
wp_clear_scheduled_hook( 'link_bench_hourly' );
