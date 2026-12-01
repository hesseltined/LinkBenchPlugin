<?php
/**
 * Link Bench — queue tables.
 *
 * Purpose: Store each URL once, plus the posts and menus where it appears.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.3.0
 *
 * @package Link_Bench
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Links table name.
 *
 * @return string
 */
function link_bench_links_table() {
	global $wpdb;
	return $wpdb->prefix . 'link_bench_links';
}

/**
 * Places table name.
 *
 * @return string
 */
function link_bench_places_table() {
	global $wpdb;
	return $wpdb->prefix . 'link_bench_places';
}

/**
 * Create or update the queue tables.
 */
function link_bench_install_tables() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$links   = link_bench_links_table();
	$places  = link_bench_places_table();

	$sql_links = "CREATE TABLE $links (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		url_hash char(32) NOT NULL,
		url text NOT NULL,
		status varchar(20) NOT NULL DEFAULT 'unchecked',
		http_code smallint(6) NOT NULL DEFAULT 0,
		detail text NOT NULL,
		checked_at datetime DEFAULT NULL,
		mailed tinyint(1) NOT NULL DEFAULT 0,
		valid_parent text NULL,
		tail_words varchar(255) NULL,
		parent_log text NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY url_hash (url_hash),
		KEY status_checked (status, checked_at)
	) $charset;";

	$sql_places = "CREATE TABLE $places (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		link_id bigint(20) unsigned NOT NULL,
		source_type varchar(20) NOT NULL,
		source_id bigint(20) unsigned NOT NULL,
		source_label varchar(255) NOT NULL,
		PRIMARY KEY  (id),
		KEY link_id (link_id)
	) $charset;";

	dbDelta( $sql_links );
	dbDelta( $sql_places );
	update_option( 'link_bench_db_version', LINK_BENCH_DB_VERSION, false );
}

/**
 * Counts by status.
 *
 * @return array<string,int>
 */
function link_bench_counts() {
	global $wpdb;

	$counts = array(
		'ok'           => 0,
		'broken'       => 0,
		'inconclusive' => 0,
		'ignored'      => 0,
		'unchecked'    => 0,
	);
	$table  = link_bench_links_table();
	$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM $table GROUP BY status", ARRAY_A );
	if ( ! is_array( $rows ) ) {
		return $counts;
	}
	foreach ( $rows as $row ) {
		$status = isset( $row['status'] ) ? $row['status'] : '';
		if ( isset( $counts[ $status ] ) ) {
			$counts[ $status ] = (int) $row['total'];
		}
	}
	return $counts;
}

/**
 * Replace every place row for one link.
 *
 * @param int   $link_id Link id.
 * @param array $places  Place rows.
 */
function link_bench_set_places( $link_id, $places ) {
	global $wpdb;

	$table = link_bench_places_table();
	$wpdb->delete( $table, array( 'link_id' => (int) $link_id ), array( '%d' ) );
	foreach ( $places as $place ) {
		$wpdb->insert(
			$table,
			array(
				'link_id'      => (int) $link_id,
				'source_type'  => $place['source_type'],
				'source_id'    => (int) $place['source_id'],
				'source_label' => $place['source_label'],
			),
			array( '%d', '%s', '%d', '%s' )
		);
	}
}

/**
 * Sync the queue to the links just found in content.
 *
 * Ignored URLs stay ignored while they are still in the content. A URL that
 * leaves the content is deleted, so a later return starts unchecked.
 *
 * @param array $found Hash => array{url:string,places:array}.
 * @return array{found:int,added:int,removed:int}
 */
function link_bench_sync( $found ) {
	global $wpdb;

	$table    = link_bench_links_table();
	$existing = $wpdb->get_results( "SELECT url_hash, id, status FROM $table", OBJECT_K );
	if ( ! is_array( $existing ) ) {
		$existing = array();
	}

	$added = 0;
	$seen  = array();
	foreach ( $found as $hash => $item ) {
		$seen[ $hash ] = true;
		if ( isset( $existing[ $hash ] ) ) {
			$link_id = (int) $existing[ $hash ]->id;
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $table (url_hash, url, status, http_code, detail, checked_at, mailed) VALUES (%s, %s, 'unchecked', 0, '', NULL, 0)",
					$hash,
					$item['url']
				)
			);
			$link_id = (int) $wpdb->insert_id;
			$added++;
		}
		link_bench_set_places( $link_id, $item['places'] );
	}

	$removed = 0;
	foreach ( $existing as $hash => $row ) {
		if ( isset( $seen[ $hash ] ) ) {
			continue;
		}
		$wpdb->delete( link_bench_places_table(), array( 'link_id' => (int) $row->id ), array( '%d' ) );
		$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );
		$removed++;
	}

	return array(
		'found'   => count( $found ),
		'added'   => $added,
		'removed' => $removed,
	);
}

/**
 * Next URLs to request. Ignored rows stay out.
 *
 * @param int $limit Batch size.
 * @return array<int,object>
 */
function link_bench_next_batch( $limit ) {
	global $wpdb;

	$table = link_bench_links_table();
	$limit = max( 1, (int) $limit );
	return $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, url, status, mailed FROM $table WHERE status <> 'ignored' ORDER BY CASE WHEN status = 'unchecked' THEN 0 ELSE 1 END, checked_at ASC, id ASC LIMIT %d",
			$limit
		)
	);
}

/**
 * Save a check. A URL that leaves the broken state can mail again later.
 *
 * @param int    $id     Link id.
 * @param string $status ok, broken, or inconclusive.
 * @param int    $code   HTTP code, or 0.
 * @param string $detail Sentence for the screen.
 */
function link_bench_save_result( $id, $status, $code, $detail ) {
	global $wpdb;

	$table = link_bench_links_table();
	$old   = $wpdb->get_row( $wpdb->prepare( "SELECT status, mailed FROM $table WHERE id = %d", (int) $id ) );
	$mailed = 0;
	if ( 'broken' === $status && $old && 'broken' === $old->status ) {
		$mailed = (int) $old->mailed;
	}
	$wpdb->update(
		$table,
		array(
			'status'     => $status,
			'http_code'  => (int) $code,
			'detail'     => $detail,
			'checked_at' => current_time( 'mysql', true ),
			'mailed'     => $mailed,
		),
		array( 'id' => (int) $id ),
		array( '%s', '%d', '%s', '%s', '%d' ),
		array( '%d' )
	);
}

/**
 * Skip this URL until it disappears from the content and comes back.
 *
 * @param int $id Link id.
 */
function link_bench_ignore( $id ) {
	global $wpdb;

	$wpdb->update(
		link_bench_links_table(),
		array(
			'status' => 'ignored',
			'detail' => 'Ignored. Link Bench skips this URL until it leaves the site and comes back.',
			'mailed' => 0,
		),
		array( 'id' => (int) $id ),
		array( '%s', '%s', '%d' ),
		array( '%d' )
	);
}

/**
 * Broken URLs that have not been mailed.
 *
 * @return array<int,object>
 */
function link_bench_unmailed_broken() {
	global $wpdb;

	$table = link_bench_links_table();
	return $wpdb->get_results( "SELECT id, url, detail FROM $table WHERE status = 'broken' AND mailed = 0 ORDER BY id ASC" );
}

/**
 * Mark broken rows as mailed.
 *
 * @param array<int,int> $ids Link ids.
 */
function link_bench_mark_mailed( $ids ) {
	global $wpdb;

	$ids = array_map( 'intval', $ids );
	$ids = array_filter( $ids );
	if ( ! $ids ) {
		return;
	}
	$table = link_bench_links_table();
	$in    = implode( ',', $ids );
	$wpdb->query( "UPDATE $table SET mailed = 1 WHERE id IN ($in)" );
}

/**
 * One page of results.
 *
 * @param string $view   attention, ok, broken, inconclusive, ignored, or unchecked.
 * @param int    $paged  Page number.
 * @param int    $per    Rows per page.
 * @return array{rows:array,total:int}
 */
function link_bench_list( $view, $paged, $per ) {
	global $wpdb;

	$table = link_bench_links_table();
	$views = array( 'ok', 'broken', 'inconclusive', 'ignored', 'unchecked' );
	if ( in_array( $view, $views, true ) ) {
		$where = $wpdb->prepare( 'status = %s', $view );
	} else {
		$where = "status IN ('broken','inconclusive')";
		$view  = 'attention';
	}
	$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" );
	$paged  = max( 1, (int) $paged );
	$per    = max( 1, (int) $per );
	$offset = ( $paged - 1 ) * $per;
	$rows   = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM $table WHERE $where ORDER BY FIELD(status, 'broken', 'inconclusive', 'unchecked', 'ok', 'ignored'), checked_at DESC, id DESC LIMIT %d OFFSET %d",
			$per,
			$offset
		)
	);
	if ( ! is_array( $rows ) ) {
		$rows = array();
	}
	return array(
		'rows'  => $rows,
		'total' => $total,
		'view'  => $view,
	);
}

/**
 * Places grouped by link id.
 *
 * @param array<int,int> $ids Link ids.
 * @return array<int,array<int,object>>
 */
function link_bench_places_for( $ids ) {
	global $wpdb;

	$ids = array_filter( array_map( 'intval', $ids ) );
	if ( ! $ids ) {
		return array();
	}
	$table   = link_bench_places_table();
	$in      = implode( ',', $ids );
	$rows    = $wpdb->get_results( "SELECT * FROM $table WHERE link_id IN ($in) ORDER BY id ASC" );
	$grouped = array();
	if ( ! is_array( $rows ) ) {
		return $grouped;
	}
	foreach ( $rows as $row ) {
		$grouped[ (int) $row->link_id ][] = $row;
	}
	return $grouped;
}
