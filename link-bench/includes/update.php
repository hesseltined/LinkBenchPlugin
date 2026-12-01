<?php
/**
 * Link Bench — check the house update file and install newer builds.
 *
 * Purpose: These copies are not on wordpress.org. WordPress asks this file
 * when the plugin header Update URI points at technologist.services.
 * Created: 2026-12-01
 * Modified: 2026-12-01
 * Author: Doug Hesseltine
 * Version: 1.10.0
 *
 * @package Link_Bench
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'update_plugins_www.technologist.services', 'link_bench_update_offer', 10, 4 );
add_filter( 'auto_update_plugin', 'link_bench_auto_update', 10, 2 );

/**
 * Offer a newer build from the hosted version file.
 *
 * @param array|false $update      Existing offer.
 * @param array       $plugin_data Plugin headers.
 * @param string      $plugin_file Plugin file.
 * @param array       $locales     Installed locales. Unused.
 * @return array|false
 */
function link_bench_update_offer( $update, $plugin_data, $plugin_file, $locales ) {
	unset( $locales );
	if ( 'link-bench/link-bench.php' !== $plugin_file ) {
		return $update;
	}
	$remote = link_bench_remote_release();
	if ( ! $remote ) {
		return $update;
	}
	return array(
		'slug'        => 'link-bench',
		'version'     => $remote['version'],
		'url'         => $remote['homepage'],
		'package'     => $remote['download_url'],
		'tested'      => $remote['tested'],
		'requires_php'=> $remote['requires_php'],
		'autoupdate'  => true,
	);
}

/**
 * Install Link Bench updates without a click on the Plugins screen.
 *
 * @param bool|null $update Whether WordPress would update this plugin.
 * @param object    $item   Update offer.
 * @return bool|null
 */
function link_bench_auto_update( $update, $item ) {
	$plugin = is_object( $item ) && isset( $item->plugin ) ? $item->plugin : '';
	if ( 'link-bench/link-bench.php' === $plugin ) {
		return true;
	}
	return $update;
}

/**
 * Cached contents of the version file.
 *
 * @return array{version:string,homepage:string,download_url:string,tested:string,requires_php:string}|null
 */
function link_bench_remote_release() {
	$cached = get_site_transient( 'link_bench_remote_release' );
	if ( is_array( $cached ) && isset( $cached['version'], $cached['download_url'] ) ) {
		return $cached;
	}
	if ( 'miss' === $cached ) {
		return null;
	}

	$response = wp_remote_get(
		LINK_BENCH_UPDATE_URL,
		array(
			'timeout' => 10,
			'headers' => array( 'Accept' => 'application/json' ),
		)
	);
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		set_site_transient( 'link_bench_remote_release', 'miss', HOUR_IN_SECONDS );
		return null;
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['version'] ) || empty( $data['download_url'] ) ) {
		set_site_transient( 'link_bench_remote_release', 'miss', HOUR_IN_SECONDS );
		return null;
	}
	$host = strtolower( (string) wp_parse_url( $data['download_url'], PHP_URL_HOST ) );
	if ( ! in_array( $host, array( 'www.technologist.services', 'technologist.services' ), true ) ) {
		return null;
	}
	if ( 0 !== strpos( $data['download_url'], 'https://' ) ) {
		return null;
	}
	$release = array(
		'version'      => (string) $data['version'],
		'homepage'     => isset( $data['homepage'] ) ? (string) $data['homepage'] : 'https://github.com/hesseltined/LinkBenchPlugin',
		'download_url' => (string) $data['download_url'],
		'tested'       => isset( $data['tested'] ) ? (string) $data['tested'] : '',
		'requires_php' => isset( $data['requires_php'] ) ? (string) $data['requires_php'] : '7.4',
	);
	set_site_transient( 'link_bench_remote_release', $release, 12 * HOUR_IN_SECONDS );
	return $release;
}
