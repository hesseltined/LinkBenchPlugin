<?php
/**
 * Link Bench — find broken links and replace one URL at a time.
 *
 * Purpose: Local checker for links in posts, pages, and menus. A bot block
 * stays inconclusive. A replacement writes that one URL into the listed posts
 * and menu items.
 *
 * Created: 2026-11-30
 * Modified: 2026-12-01
 * Author: Doug Hesseltine
 * Version: 1.11.0
 *
 * Plugin Name: Link Bench
 * Description: Checks links in published posts, pages, and the menu items a visitor sees. A 403 stays inconclusive. You preview and replace one URL at a time.
 * Version: 1.11.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Doug Hesseltine
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://www.technologist.services/link-bench-update/link-bench.json
 * Text Domain: link-bench
 *
 * @package Link_Bench
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LINK_BENCH_VERSION', '1.11.0' );
define( 'LINK_BENCH_UPDATE_URL', 'https://www.technologist.services/link-bench-update/link-bench.json' );
define( 'LINK_BENCH_DB_VERSION', '5' );
define( 'LINK_BENCH_FILE', __FILE__ );
define( 'LINK_BENCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'LINK_BENCH_BATCH', 15 );

require_once LINK_BENCH_DIR . 'includes/install.php';
require_once LINK_BENCH_DIR . 'includes/discover.php';
require_once LINK_BENCH_DIR . 'includes/check.php';
require_once LINK_BENCH_DIR . 'includes/repair.php';
require_once LINK_BENCH_DIR . 'includes/admin.php';
require_once LINK_BENCH_DIR . 'includes/update.php';

/**
 * Create tables and schedule the hourly batch.
 */
function link_bench_activate() {
	link_bench_install_tables();
	if ( ! wp_next_scheduled( 'link_bench_hourly' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'link_bench_hourly' );
	}
}
register_activation_hook( __FILE__, 'link_bench_activate' );

/**
 * Stop the hourly batch when the plugin is off.
 */
function link_bench_deactivate() {
	wp_clear_scheduled_hook( 'link_bench_hourly' );
}
register_deactivation_hook( __FILE__, 'link_bench_deactivate' );

/**
 * Keep the table and the schedule present after a copy-in activate.
 */
function link_bench_ensure_ready() {
	if ( get_option( 'link_bench_db_version' ) !== LINK_BENCH_DB_VERSION ) {
		link_bench_install_tables();
	}
	if ( ! wp_next_scheduled( 'link_bench_hourly' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'link_bench_hourly' );
	}
}
add_action( 'init', 'link_bench_ensure_ready' );

/**
 * Discover, check one batch, then mail only new broken URLs.
 */
function link_bench_cron() {
	link_bench_discover();
	link_bench_check_batch();
	link_bench_notify();
	link_bench_purge_log();
}
add_action( 'link_bench_hourly', 'link_bench_cron' );
