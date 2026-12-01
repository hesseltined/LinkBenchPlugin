<?php
/**
 * Link Bench — queue tables.
 *
 * Purpose: Store each URL once, plus the posts and menus where it appears.
 * Created: 2026-11-30
 * Modified: 2026-12-01
 * Author: Doug Hesseltine
 * Version: 1.11.0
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
 * Change log table name.
 *
 * @return string
 */
function link_bench_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'link_bench_log';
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
	$log     = link_bench_log_table();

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
		final_url text NULL,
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

	$sql_log = "CREATE TABLE $log (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		created_at datetime NOT NULL,
		user_id bigint(20) unsigned NOT NULL DEFAULT 0,
		action varchar(20) NOT NULL,
		outcome varchar(20) NOT NULL,
		old_url text NOT NULL,
		new_url text NOT NULL,
		http_code smallint(6) NOT NULL DEFAULT 0,
		message text NOT NULL,
		PRIMARY KEY  (id),
		KEY action_created (action, created_at),
		KEY outcome_created (outcome, created_at)
	) $charset;";

	dbDelta( $sql_links );
	dbDelta( $sql_places );
	dbDelta( $sql_log );
	update_option( 'link_bench_db_version', LINK_BENCH_DB_VERSION, false );
}

/**
 * Record one change or check.
 *
 * @param string $action   replace, ignore, unignore, or check.
 * @param string $outcome  ok, error, or blocked.
 * @param string $old_url  URL before the change, or the URL that was checked.
 * @param string $new_url  Replacement URL. Empty when there is none.
 * @param int    $code     HTTP code, or 0.
 * @param string $message  What happened.
 */
function link_bench_log( $action, $outcome, $old_url, $new_url, $code, $message ) {
	global $wpdb;

	$wpdb->insert(
		link_bench_log_table(),
		array(
			'created_at' => current_time( 'mysql', true ),
			'user_id'    => (int) get_current_user_id(),
			'action'     => $action,
			'outcome'    => $outcome,
			'old_url'    => (string) $old_url,
			'new_url'    => (string) $new_url,
			'http_code'  => (int) $code,
			'message'    => mb_substr( (string) $message, 0, 500 ),
		),
		array( '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
	);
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
		'redirect'     => 0,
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
 * How many problem links returned each HTTP code, fullest first.
 *
 * @param string $view attention, broken, or inconclusive.
 * @return array<int,array{code:int,total:int}>
 */
function link_bench_code_counts( $view ) {
	global $wpdb;

	$table = link_bench_links_table();
	if ( 'broken' === $view || 'inconclusive' === $view || 'redirect' === $view ) {
		$where = $wpdb->prepare( 'status = %s', $view );
	} else {
		$where = "status IN ('broken','redirect','inconclusive')";
	}
	$rows = $wpdb->get_results(
		"SELECT http_code AS code, COUNT(*) AS total FROM $table WHERE $where GROUP BY http_code ORDER BY total DESC, http_code ASC",
		ARRAY_A
	);
	if ( ! is_array( $rows ) ) {
		return array();
	}
	$out = array();
	foreach ( $rows as $row ) {
		$out[] = array(
			'code'  => (int) $row['code'],
			'total' => (int) $row['total'],
		);
	}
	return $out;
}

/**
 * Keep only real HTTP codes, plus 0 for a host that never answered.
 *
 * @param array<int|string> $codes Raw codes.
 * @return array<int,int>
 */
function link_bench_clean_codes( $codes ) {
	$out = array();
	foreach ( (array) $codes as $code ) {
		if ( ! is_scalar( $code ) || ! preg_match( '/^\d{1,3}$/', (string) $code ) ) {
			continue;
		}
		$code = (int) $code;
		if ( $code > 599 ) {
			continue;
		}
		$out[ $code ] = $code;
	}
	$out = array_values( $out );
	sort( $out, SORT_NUMERIC );
	return $out;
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
 * @param string $status ok, broken, redirect, or inconclusive.
 * @param int    $code   HTTP code, or 0.
 * @param string $detail Sentence for the screen.
 * @param string $final  Address after redirects. Empty when it did not move.
 */
function link_bench_save_result( $id, $status, $code, $detail, $final = '' ) {
	global $wpdb;

	$table = link_bench_links_table();
	$old   = $wpdb->get_row( $wpdb->prepare( "SELECT status, mailed, url FROM $table WHERE id = %d", (int) $id ) );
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
			'final_url'  => mb_substr( (string) $final, 0, 2000 ),
		),
		array( 'id' => (int) $id ),
		array( '%s', '%d', '%s', '%s', '%d', '%s' ),
		array( '%d' )
	);
	if ( ! $old ) {
		return;
	}
	$outcome = 'ok';
	if ( 'inconclusive' === $status ) {
		$outcome = 'blocked';
	} elseif ( 'redirect' === $status ) {
		$outcome = 'moved';
	} elseif ( 'ok' !== $status ) {
		$outcome = 'error';
	}
	link_bench_log( 'check', $outcome, $old->url, (string) $final, $code, $detail );
}

/**
 * Skip this URL until someone chooses Un-ignore.
 *
 * @param int $id Link id.
 */
function link_bench_ignore( $id ) {
	global $wpdb;

	$row = link_bench_get_link( $id );
	if ( ! $row || 'ignored' === $row->status ) {
		return;
	}
	$wpdb->update(
		link_bench_links_table(),
		array(
			'status' => 'ignored',
			'detail' => 'Ignored. Open Ignored and choose Un-ignore to check this URL again.',
			'mailed' => 0,
		),
		array( 'id' => (int) $id ),
		array( '%s', '%s', '%d' ),
		array( '%d' )
	);
	link_bench_log( 'ignore', 'ok', $row->url, '', (int) $row->http_code, 'Ignored.' );
}

/**
 * Put an ignored URL back in the check queue.
 *
 * @param int $id Link id.
 * @return bool True when a row was waiting and is now unchecked.
 */
function link_bench_unignore( $id ) {
	global $wpdb;

	$row = link_bench_get_link( $id );
	if ( ! $row || 'ignored' !== $row->status ) {
		return false;
	}
	$table = link_bench_links_table();
	$done  = $wpdb->query(
		$wpdb->prepare(
			"UPDATE $table SET status = 'unchecked', http_code = 0, detail = '', checked_at = NULL, mailed = 0 WHERE id = %d AND status = 'ignored'",
			(int) $id
		)
	);
	if ( (int) $done < 1 ) {
		return false;
	}
	link_bench_log( 'unignore', 'ok', $row->url, '', 0, 'Back in the queue.' );
	return true;
}

/**
 * Broken URLs that have not been mailed.
 *
 * @return array<int,object>
 */
function link_bench_unmailed_broken() {
	global $wpdb;

	$table = link_bench_links_table();
	return $wpdb->get_results( "SELECT id, url, detail, http_code, checked_at FROM $table WHERE status = 'broken' AND mailed = 0 ORDER BY id ASC" );
}

/**
 * Every broken URL, mailed or not.
 *
 * @return array<int,object>
 */
function link_bench_current_broken() {
	global $wpdb;

	$table = link_bench_links_table();
	return $wpdb->get_results( "SELECT id, url, detail, http_code, checked_at FROM $table WHERE status = 'broken' ORDER BY id ASC" );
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
 * @param string     $view   attention, ok, broken, redirect, inconclusive, ignored, or unchecked.
 * @param int        $paged  Page number.
 * @param int        $per    Rows per page.
 * @param array<int> $codes  HTTP codes to keep. Empty means every code in the view.
 * @param string     $search URL or detail text. Empty shows the whole view.
 * @return array{rows:array,total:int,view:string}
 */
function link_bench_list( $view, $paged, $per, $codes = array(), $search = '' ) {
	global $wpdb;

	$table = link_bench_links_table();
	$views = array( 'ok', 'broken', 'redirect', 'inconclusive', 'ignored', 'unchecked' );
	if ( in_array( $view, $views, true ) ) {
		$where = $wpdb->prepare( 'status = %s', $view );
	} else {
		$where = "status IN ('broken','redirect','inconclusive')";
		$view  = 'attention';
	}
	$codes = link_bench_clean_codes( $codes );
	if ( $codes ) {
		$where .= ' AND http_code IN (' . implode( ',', $codes ) . ')';
	}
	$search = trim( (string) $search );
	if ( '' !== $search ) {
		$like   = '%' . $wpdb->esc_like( $search ) . '%';
		$where .= $wpdb->prepare( ' AND (url LIKE %s OR detail LIKE %s OR final_url LIKE %s)', $like, $like, $like );
	}
	$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" );
	$paged  = max( 1, (int) $paged );
	$per    = max( 1, (int) $per );
	$offset = ( $paged - 1 ) * $per;
	$rows   = $wpdb->get_results(
		"SELECT * FROM $table WHERE $where ORDER BY FIELD(status, 'broken', 'redirect', 'inconclusive', 'unchecked', 'ok', 'ignored'), checked_at DESC, id DESC LIMIT $per OFFSET $offset"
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

/**
 * Hosts the checker should leave alone.
 *
 * @return string[]
 */
function link_bench_skip_hosts() {
	$stored = get_option( 'link_bench_skip_hosts', array() );
	if ( ! is_array( $stored ) ) {
		return array();
	}
	return array_values( $stored );
}

/**
 * Turn a textarea into host names.
 *
 * @param string $raw One host per line, or a pasted URL.
 * @return string[]
 */
function link_bench_clean_hosts( $raw ) {
	$out  = array();
	$bits = preg_split( '/[\s,]+/', strtolower( (string) $raw ) );
	if ( ! is_array( $bits ) ) {
		return array();
	}
	foreach ( $bits as $bit ) {
		$bit = preg_replace( '#^https?://#', '', $bit );
		$bit = preg_replace( '#/.*$#', '', (string) $bit );
		$bit = trim( (string) $bit, '.' );
		if ( ! preg_match( '/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/', $bit ) ) {
			continue;
		}
		$out[ $bit ] = $bit;
	}
	return array_values( $out );
}

/**
 * Whether this host, or a parent that was skipped, should stay out of the queue.
 *
 * @param string $host Hostname.
 * @return bool
 */
function link_bench_host_skipped( $host ) {
	$host = strtolower( (string) $host );
	if ( '' === $host ) {
		return false;
	}
	foreach ( link_bench_skip_hosts() as $skip ) {
		if ( $host === $skip || substr( $host, -1 * ( strlen( $skip ) + 1 ) ) === '.' . $skip ) {
			return true;
		}
	}
	return false;
}

/**
 * Remove queued URLs on skipped hosts so they are not mailed again.
 *
 * @return int Rows removed.
 */
function link_bench_drop_skipped() {
	global $wpdb;

	if ( ! link_bench_skip_hosts() ) {
		return 0;
	}
	$table = link_bench_links_table();
	$rows  = $wpdb->get_results( "SELECT id, url FROM $table" );
	if ( ! is_array( $rows ) ) {
		return 0;
	}
	$removed = 0;
	foreach ( $rows as $row ) {
		$host = strtolower( (string) wp_parse_url( $row->url, PHP_URL_HOST ) );
		if ( ! link_bench_host_skipped( $host ) ) {
			continue;
		}
		$wpdb->delete( link_bench_places_table(), array( 'link_id' => (int) $row->id ), array( '%d' ) );
		$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );
		$removed++;
	}
	return $removed;
}

/**
 * Delete log rows past the age or the row cap from Settings.
 *
 * Zero means that limit is off.
 *
 * @return int Rows removed.
 */
function link_bench_purge_log() {
	global $wpdb;

	$days = max( 0, (int) get_option( 'link_bench_log_days', 0 ) );
	$max  = max( 0, (int) get_option( 'link_bench_log_max', 0 ) );
	if ( $days < 1 && $max < 1 ) {
		return 0;
	}
	$table   = link_bench_log_table();
	$removed = 0;
	if ( $days > 0 ) {
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %s", $cutoff ) );
	}
	if ( $max > 0 ) {
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		$extra = $count - $max;
		if ( $extra > 0 ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table ORDER BY id ASC LIMIT %d", $extra ) );
			$ids = array_filter( array_map( 'intval', (array) $ids ) );
			if ( $ids ) {
				$removed += (int) $wpdb->query( 'DELETE FROM ' . $table . ' WHERE id IN (' . implode( ',', $ids ) . ')' );
			}
		}
	}
	return $removed;
}
