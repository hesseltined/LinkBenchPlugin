<?php
/**
 * Link Bench — Tools screen.
 *
 * Purpose: Counts, filters, one-batch check, ignore, search, and one-URL replace.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.4.0
 *
 * @package Link_Bench
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tools → Link Bench.
 */
function link_bench_admin_menu() {
	add_management_page(
		__( 'Link Bench', 'link-bench' ),
		__( 'Link Bench', 'link-bench' ),
		'manage_options',
		'link-bench',
		'link_bench_render_admin'
	);
}
add_action( 'admin_menu', 'link_bench_admin_menu' );

/**
 * Hidden screen the bookmarklet opens with the address of the page you found.
 */
function link_bench_capture_menu() {
	add_submenu_page(
		null,
		__( 'Link Bench capture', 'link-bench' ),
		__( 'Link Bench capture', 'link-bench' ),
		'manage_options',
		'link-bench-capture',
		'link_bench_render_capture'
	);
}
add_action( 'admin_menu', 'link_bench_capture_menu' );

/**
 * Stable token so the bookmarklet can send a URL back to this admin.
 *
 * @return string
 */
function link_bench_capture_token() {
	$token = get_user_meta( get_current_user_id(), 'link_bench_capture_token', true );
	if ( ! is_string( $token ) || '' === $token ) {
		$token = wp_generate_password( 24, false, false );
		update_user_meta( get_current_user_id(), 'link_bench_capture_token', $token );
	}
	return $token;
}

/**
 * Bookmarklet href. Drag it to the bookmark bar once.
 *
 * @return string
 */
function link_bench_bookmarklet() {
	$capture = admin_url( 'tools.php?page=link-bench-capture' );
	$token   = link_bench_capture_token();
	return 'javascript:(function(){var u=encodeURIComponent(location.href);window.open('
		. wp_json_encode( $capture )
		. "+'&url='+u+'&token='+"
		. wp_json_encode( $token )
		. ",'lbcap','width=420,height=160');})();";
}

/**
 * Receive a URL from the bookmarklet and hand it to the open Link Bench tab.
 */
function link_bench_render_capture() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$url   = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
	$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
	$known = link_bench_capture_token();
	$match = is_string( $token ) && '' !== $token && hash_equals( $known, $token );
	echo '<div class="wrap"><h1>' . esc_html__( 'Link Bench', 'link-bench' ) . '</h1>';
	if ( ! $match || '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
		echo '<p>' . esc_html__( 'Link Bench could not read that address.', 'link-bench' ) . '</p></div>';
		return;
	}
	echo '<p>' . esc_html__( 'Sent this address to Link Bench.', 'link-bench' ) . '</p>';
	echo '<p><code>' . esc_html( $url ) . '</code></p></div>';
	echo '<script>try{localStorage.setItem("linkBenchCapture",' . wp_json_encode( $url ) . ');}catch(e){}window.close();</script>';
}

/**
 * Admin script on the Link Bench screen.
 *
 * @param string $hook Current admin page hook.
 */
function link_bench_admin_assets( $hook ) {
	if ( 'tools_page_link-bench' !== $hook ) {
		return;
	}
	wp_enqueue_style(
		'link-bench-admin',
		plugins_url( 'assets/admin.css', LINK_BENCH_FILE ),
		array(),
		LINK_BENCH_VERSION
	);
	wp_enqueue_script(
		'link-bench-admin',
		plugins_url( 'assets/admin.js', LINK_BENCH_FILE ),
		array(),
		LINK_BENCH_VERSION,
		true
	);
	wp_localize_script(
		'link-bench-admin',
		'linkBench',
		array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'link_bench_ajax' ),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'link_bench_admin_assets' );

/**
 * Admin URL for a filter.
 *
 * @param string $view Filter slug.
 * @return string
 */
function link_bench_filter_url( $view ) {
	return add_query_arg(
		array(
			'page'   => 'link-bench',
			'status' => $view,
		),
		admin_url( 'tools.php' )
	);
}

/**
 * Edit URL for a place row.
 *
 * @param object $place Place row.
 * @return string
 */
function link_bench_place_edit_url( $place ) {
	if ( 'menu' === $place->source_type ) {
		return admin_url( 'nav-menus.php?action=edit&menu=' . (int) $place->source_id );
	}
	$link = get_edit_post_link( (int) $place->source_id, 'raw' );
	return $link ? $link : '';
}

/**
 * Mark icon for a status.
 *
 * @param string $status Status slug.
 * @return array{icon:string,class:string,label:string}
 */
function link_bench_mark( $status ) {
	if ( 'ok' === $status ) {
		return array(
			'icon'  => 'dashicons-yes',
			'class' => 'link-bench-ok',
			'label' => __( 'OK', 'link-bench' ),
		);
	}
	if ( 'broken' === $status ) {
		return array(
			'icon'  => 'dashicons-no',
			'class' => 'link-bench-broken',
			'label' => __( 'Broken', 'link-bench' ),
		);
	}
	if ( 'inconclusive' === $status ) {
		return array(
			'icon'  => 'dashicons-warning',
			'class' => 'link-bench-inconclusive',
			'label' => __( 'Inconclusive', 'link-bench' ),
		);
	}
	if ( 'ignored' === $status ) {
		return array(
			'icon'  => 'dashicons-hidden',
			'class' => 'link-bench-ignored',
			'label' => __( 'Ignored', 'link-bench' ),
		);
	}
	return array(
		'icon'  => 'dashicons-minus',
		'class' => 'link-bench-unchecked',
		'label' => __( 'Unchecked', 'link-bench' ),
	);
}

/**
 * Admin screen.
 */
function link_bench_render_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$view = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'attention';

	if ( isset( $_POST['link_bench_ignore'] ) ) {
		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'link_bench_ignore_' . $id );
		link_bench_ignore( $id );
		wp_safe_redirect( link_bench_filter_url( $view ) );
		exit;
	}

	if ( isset( $_POST['link_bench_replace'] ) ) {
		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'link_bench_replace_' . $id );
		$raw       = '';
		$site_post = isset( $_POST['site_post'] ) ? (int) $_POST['site_post'] : 0;
		if ( $site_post ) {
			$permalink = get_permalink( $site_post );
			if ( 'publish' !== get_post_status( $site_post ) || ! $permalink ) {
				link_bench_flash( __( 'That page is not published.', 'link-bench' ), 'error' );
				wp_safe_redirect( link_bench_filter_url( $view ) );
				exit;
			}
			$raw = $permalink;
		} elseif ( isset( $_POST['new_url'] ) ) {
			$raw = (string) wp_unslash( $_POST['new_url'] );
		}
		if ( '' === trim( $raw ) ) {
			link_bench_flash( __( 'Pick a page on this site or paste a URL.', 'link-bench' ), 'error' );
			wp_safe_redirect( link_bench_filter_url( $view ) );
			exit;
		}
		$result = link_bench_replace_link( $id, $raw );
		link_bench_flash( $result['message'], $result['ok'] ? 'updated' : 'error' );
		wp_safe_redirect( link_bench_filter_url( $view ) );
		exit;
	}

	if ( isset( $_POST['link_bench_check'] ) ) {
		check_admin_referer( 'link_bench_check' );
		$sync    = link_bench_discover();
		$checked = link_bench_check_batch();
		$mailed  = link_bench_notify();
		add_settings_error(
			'link_bench',
			'link_bench_checked',
			sprintf(
				/* translators: 1: links found in content, 2: URLs requested this batch, 3: newly broken URLs mailed */
				__( 'Found %1$d links in content. Checked %2$d URLs. Mailed %3$d newly broken.', 'link-bench' ),
				(int) $sync['found'],
				(int) $checked,
				(int) $mailed
			),
			'updated'
		);
	}

	$counts = link_bench_counts();
	$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
	$list   = link_bench_list( $view, $paged, 40 );
	$view   = $list['view'];
	$ids    = array();
	foreach ( $list['rows'] as $row ) {
		$ids[] = (int) $row->id;
	}
	$places = link_bench_places_for( $ids );

	$logo = plugins_url( 'assets/logo.jpg', LINK_BENCH_FILE );
	echo '<div class="wrap lb">';
	echo '<header class="lb-hero">';
	echo '<img class="lb-logo" src="' . esc_url( $logo ) . '" alt="">';
	echo '<div><h1><span>Link</span> Bench</h1>';
	echo '<p>' . esc_html__( 'Published posts, pages, and menus. Preview tries a replacement. Replace writes that one address into the posts on that card.', 'link-bench' ) . '</p>';
	echo '</div></header>';
	link_bench_show_flash();
	settings_errors( 'link_bench' );
	link_bench_render_stats( $counts, $view );
	echo '<div class="lb-toolbar">';
	echo '<form method="post" style="margin:0">';
	wp_nonce_field( 'link_bench_check' );
	submit_button( __( 'Check now', 'link-bench' ), 'primary', 'link_bench_check', false );
	echo '</form>';
	echo '<p class="lb-note">' . esc_html__( 'A red card is gone or silent. An amber card blocked the checker. Check now requests 15 URLs. Drag Send to Link Bench to the bookmark bar, then click it on the page you want.', 'link-bench' ) . ' ';
	echo '<a href="' . esc_attr( link_bench_bookmarklet() ) . '">' . esc_html__( 'Send to Link Bench', 'link-bench' ) . '</a></p>';
	echo '</div>';

	if ( 'attention' === $view && ! $list['total'] ) {
		echo '<p>' . esc_html__( 'No broken or blocked links.', 'link-bench' ) . '</p>';
		if ( $counts['ok'] ) {
			echo '<p><a href="' . esc_url( link_bench_filter_url( 'ok' ) ) . '">' . esc_html(
				sprintf(
					/* translators: %d: number of OK links */
					__( 'View %d OK links.', 'link-bench' ),
					$counts['ok']
				)
			) . '</a></p>';
		} elseif ( $counts['unchecked'] ) {
			echo '<p>' . esc_html__( 'Unchecked links are still in the queue. Check now takes the next 15.', 'link-bench' ) . '</p>';
		}
	}

	if ( $list['rows'] ) {
		link_bench_render_table( $list['rows'], $places, $view );
		link_bench_render_pager( $list['total'], 40, $paged, $view );
	}
	echo '</div>';
}

/**
 * Count chips. Each chip opens that filter.
 *
 * @param array  $counts  Status counts.
 * @param string $current Current view.
 */
function link_bench_render_stats( $counts, $current ) {
	$stats = array(
		'attention'    => array(
			'label' => __( 'Needs a look', 'link-bench' ),
			'count' => (int) $counts['broken'] + (int) $counts['inconclusive'],
			'class' => 'lb-stat-broken',
		),
		'broken'       => array(
			'label' => __( 'Broken', 'link-bench' ),
			'count' => (int) $counts['broken'],
			'class' => 'lb-stat-broken',
		),
		'inconclusive' => array(
			'label' => __( 'Blocked', 'link-bench' ),
			'count' => (int) $counts['inconclusive'],
			'class' => 'lb-stat-inconclusive',
		),
		'ok'           => array(
			'label' => __( 'OK', 'link-bench' ),
			'count' => (int) $counts['ok'],
			'class' => 'lb-stat-ok',
		),
		'unchecked'    => array(
			'label' => __( 'Unchecked', 'link-bench' ),
			'count' => (int) $counts['unchecked'],
			'class' => '',
		),
		'ignored'      => array(
			'label' => __( 'Ignored', 'link-bench' ),
			'count' => (int) $counts['ignored'],
			'class' => '',
		),
	);
	echo '<nav class="lb-stats">';
	foreach ( $stats as $slug => $stat ) {
		$class = 'lb-stat ' . $stat['class'];
		if ( $slug === $current ) {
			$class .= ' is-current';
		}
		echo '<a class="' . esc_attr( trim( $class ) ) . '" href="' . esc_url( link_bench_filter_url( $slug ) ) . '">';
		echo '<strong>' . (int) $stat['count'] . '</strong>';
		echo '<span>' . esc_html( $stat['label'] ) . '</span>';
		echo '</a>';
	}
	echo '</nav>';
}

/**
 * Results table.
 *
 * @param array  $rows   Link rows.
 * @param array  $places Places grouped by link id.
 * @param string $view   Current filter, kept on ignore redirect.
 */
function link_bench_render_table( $rows, $places, $view ) {
	echo '<div class="lb-list">';
	foreach ( $rows as $row ) {
		$mark  = link_bench_mark( $row->status );
		$when  = $row->checked_at ? wp_date( 'M j, Y g:i a', strtotime( $row->checked_at . ' UTC' ) ) : __( 'Not yet', 'link-bench' );
		$class = 'lb-card lb-card-' . sanitize_html_class( $row->status );
		echo '<article class="' . esc_attr( $class ) . '">';
		echo '<div class="lb-card-head">';
		echo '<div class="lb-card-title">';
		echo '<div class="lb-badge">' . esc_html( $mark['label'] ) . '</div>';
		echo '<a class="lb-url" href="' . esc_url( $row->url ) . '">' . esc_html( $row->url ) . '</a>';
		echo '</div>';
		if ( 'ignored' !== $row->status ) {
			echo '<form method="post">';
			wp_nonce_field( 'link_bench_ignore_' . (int) $row->id );
			echo '<input type="hidden" name="link_id" value="' . (int) $row->id . '">';
			submit_button( __( 'Ignore', 'link-bench' ), 'secondary', 'link_bench_ignore', false );
			echo '</form>';
		}
		echo '</div>';
		echo '<div class="lb-meta">';
		echo '<span class="lb-chip">' . esc_html( $when ) . '</span>';
		if ( $row->detail ) {
			echo '<span class="lb-chip">' . esc_html( $row->detail ) . '</span>';
		}
		echo '<span class="lb-chip">';
		link_bench_render_places( isset( $places[ (int) $row->id ] ) ? $places[ (int) $row->id ] : array() );
		echo '</span>';
		echo '</div>';
		if ( 'broken' === $row->status || 'inconclusive' === $row->status ) {
			$row_places = isset( $places[ (int) $row->id ] ) ? $places[ (int) $row->id ] : array();
			echo '<div class="lb-work">';
			link_bench_render_fix( $row, $row_places );
			echo '</div>';
		}
		echo '</article>';
	}
	echo '</div>';
	link_bench_render_search_script();
}

/**
 * Where a URL appears.
 *
 * @param array $places Place rows.
 */
function link_bench_render_places( $places ) {
	if ( ! $places ) {
		echo esc_html__( 'No longer in content.', 'link-bench' );
		return;
	}
	$shown = array_slice( $places, 0, 4 );
	$bits  = array();
	foreach ( $shown as $place ) {
		$url = link_bench_place_edit_url( $place );
		$text = $place->source_label ? $place->source_label : ( '#' . (int) $place->source_id );
		if ( $url ) {
			$bits[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>';
		} else {
			$bits[] = esc_html( $text );
		}
	}
	echo implode( '<br>', $bits );
	$extra = count( $places ) - count( $shown );
	if ( $extra > 0 ) {
		echo '<br>' . esc_html(
			sprintf(
				/* translators: %d: additional places */
				__( 'and %d more', 'link-bench' ),
				$extra
			)
		);
	}
}

/**
 * Store a one-request notice for the current user.
 *
 * @param string $message Notice text.
 * @param string $type    updated or error.
 */
function link_bench_flash( $message, $type ) {
	set_transient(
		'link_bench_flash_' . get_current_user_id(),
		array(
			'message' => $message,
			'type'    => $type,
		),
		MINUTE_IN_SECONDS
	);
}

/**
 * Show and clear the stored notice.
 */
function link_bench_show_flash() {
	$key   = 'link_bench_flash_' . get_current_user_id();
	$flash = get_transient( $key );
	if ( ! is_array( $flash ) || empty( $flash['message'] ) ) {
		return;
	}
	delete_transient( $key );
	add_settings_error(
		'link_bench',
		'link_bench_flash',
		(string) $flash['message'],
		( isset( $flash['type'] ) && 'error' === $flash['type'] ) ? 'error' : 'updated'
	);
}

/**
 * One line from the parent walk.
 *
 * @param array $step url, status, detail, final.
 */
function link_bench_render_parent_step( $step ) {
	$status = isset( $step['status'] ) ? $step['status'] : 'broken';
	$icon   = 'dashicons-no';
	$class  = 'link-bench-broken';
	if ( 'ok' === $status ) {
		$icon  = 'dashicons-yes';
		$class = 'link-bench-ok';
	} elseif ( 'inconclusive' === $status ) {
		$icon  = 'dashicons-warning';
		$class = 'link-bench-inconclusive';
	} elseif ( 'checking' === $status ) {
		$icon  = 'dashicons-update';
		$class = 'link-bench-unchecked';
	}
	$url    = isset( $step['url'] ) ? (string) $step['url'] : '';
	$detail = isset( $step['detail'] ) ? (string) $step['detail'] : '';
	$final  = isset( $step['final'] ) ? (string) $step['final'] : '';
	$line   = $url;
	if ( $detail ) {
		$line .= ': ' . $detail;
	}
	if ( 'ok' === $status && $final && rtrim( $final, '/' ) !== rtrim( $url, '/' ) ) {
		$line .= ' Loaded ' . $final . '.';
	}
	echo '<li style="margin:2px 0"><span class="dashicons link-bench-mark ' . esc_attr( $icon . ' ' . $class ) . '" aria-hidden="true"></span> ';
	echo esc_html( $line ) . '</li>';
}

/**
 * Search dropdown and the one-URL replace form.
 *
 * @param object $row    Link row.
 * @param array  $places Place rows.
 */
function link_bench_render_fix( $row, $places ) {
	$context = link_bench_link_context( $row->url, $places );
	$parent = isset( $row->valid_parent ) ? (string) $row->valid_parent : '';
	$tail   = isset( $row->tail_words ) ? (string) $row->tail_words : '';
	$log    = isset( $row->parent_log ) ? $row->parent_log : null;
	$known  = is_string( $log ) && '' !== $log;
	$steps  = $known ? json_decode( $log, true ) : array();
	if ( ! is_array( $steps ) ) {
		$steps = array();
	}
	$context['parent'] = $parent;
	$context['tail']   = $tail;
	$queries = link_bench_search_queries( $row->url, $context );
	$engines = link_bench_search_engines();
	$host    = strtolower( (string) wp_parse_url( $row->url, PHP_URL_HOST ) );

	echo '<div class="link-bench-tools" data-id="' . (int) $row->id . '" data-old-url="' . esc_attr( $row->url ) . '" data-old-host="' . esc_attr( $host ) . '" data-web-query="' . esc_attr( $queries['web'] ) . '" data-ai-query="' . esc_attr( $queries['ai'] ) . '" data-parent-known="' . ( $known ? '1' : '0' ) . '">';
	echo '<p style="margin:0 0 8px">';
	echo '<label>' . esc_html__( 'Search', 'link-bench' ) . ' ';
	echo '<select class="link-bench-engine">';
	echo '<optgroup label="' . esc_attr__( 'Search engines', 'link-bench' ) . '">';
	foreach ( $engines as $engine ) {
		if ( $engine['ai'] ) {
			continue;
		}
		echo '<option value="' . esc_attr( $engine['prefix'] ) . '">' . esc_html( $engine['label'] ) . '</option>';
	}
	echo '</optgroup>';
	echo '<optgroup label="' . esc_attr__( 'AI assisted', 'link-bench' ) . '">';
	foreach ( $engines as $engine ) {
		if ( ! $engine['ai'] ) {
			continue;
		}
		$title = $engine['note'] ? ' title="' . esc_attr( $engine['note'] ) . '"' : '';
		echo '<option value="' . esc_attr( $engine['prefix'] ) . '" data-ai="1"' . $title . '>' . esc_html( $engine['label'] ) . '</option>';
	}
	echo '</optgroup>';
	echo '</select></label> ';
	echo '<button type="button" class="button link-bench-search">' . esc_html__( 'Open search', 'link-bench' ) . '</button>';
	echo '</p>';
	echo '<p class="description link-bench-query" style="margin:0 0 8px"></p>';
	echo '<p class="link-bench-steps-label" style="margin:0 0 4px">' . esc_html__( 'Shorter addresses', 'link-bench' ) . '</p>';
	echo '<ul class="link-bench-steps" style="margin:0 0 8px;list-style:none">';
	foreach ( $steps as $step ) {
		link_bench_render_parent_step( $step );
	}
	echo '</ul>';

	$internal = link_bench_is_internal( $row->url );
	echo '<form method="post" style="margin:0" data-confirm="' . esc_attr__( 'Replace this URL in the posts and menus listed above?', 'link-bench' ) . '">';
	wp_nonce_field( 'link_bench_replace_' . (int) $row->id );
	echo '<input type="hidden" name="link_id" value="' . (int) $row->id . '">';
	if ( $internal ) {
		$targets = link_bench_internal_targets();
		echo '<p style="margin:0 0 8px"><label>' . esc_html__( 'Point this link at a page on this site', 'link-bench' ) . '<br>';
		echo '<select name="site_post" class="link-bench-site-post">';
		echo '<option value="0">' . esc_html__( 'Choose a page', 'link-bench' ) . '</option>';
		foreach ( $targets as $target ) {
			$path = (string) wp_parse_url( $target['url'], PHP_URL_PATH );
			echo '<option value="' . (int) $target['id'] . '" data-url="' . esc_url( $target['url'] ) . '">' . esc_html( $target['title'] . ' (' . $path . ')' ) . '</option>';
		}
		echo '</select></label></p>';
	}
	$paste_label = $internal
		? __( 'Or paste a URL', 'link-bench' )
		: __( 'Paste a replacement URL', 'link-bench' );
	echo '<p class="link-bench-fields" style="margin:0;display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end">';
	echo '<label class="link-bench-full">' . esc_html( $paste_label ) . '<br>';
	echo '<input type="text" name="new_url" class="regular-text link-bench-new-url" style="max-width:36em" placeholder="https://">';
	echo '</label>';
	echo '<label class="link-bench-base-label" hidden>' . esc_html__( 'Site', 'link-bench' ) . '<br>';
	echo '<input type="text" class="regular-text link-bench-base" style="max-width:22em">';
	echo '</label>';
	echo '<label class="link-bench-path-label" hidden>' . esc_html__( 'Path', 'link-bench' ) . '<br>';
	echo '<input type="text" class="regular-text link-bench-path" style="max-width:22em">';
	echo '</label>';
	echo '<span class="dashicons link-bench-live-mark" aria-hidden="true"></span>';
	echo '<button type="button" class="button link-bench-preview">' . esc_html__( 'Preview', 'link-bench' ) . '</button> ';
	submit_button(
		__( 'Replace this URL', 'link-bench' ),
		'secondary',
		'link_bench_replace',
		false,
		array(
			'onclick' => 'return confirm(this.form.getAttribute("data-confirm"));',
		)
	);
	echo '</p>';
	echo '<p class="description link-bench-live" style="margin:6px 0 0"></p>';
	$help = $internal
		? __( 'This writes the new address into the posts and menus listed above. When a page is chosen, Link Bench uses that page.', 'link-bench' )
		: __( 'This writes the new address into the posts and menus listed above.', 'link-bench' );
	echo '<p class="description" style="margin:6px 0 0">' . esc_html( $help ) . '</p>';
	echo '</form>';
	echo '</div>';
}

/**
 * Preview window markup. The script that drives it is assets/admin.js.
 */
function link_bench_render_search_script() {
	echo '<div id="link-bench-modal" hidden style="position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;overflow:auto">';
	echo '<div style="background:#fff;max-width:960px;margin:4vh auto;padding:16px 20px 20px;border:1px solid #c3c4c7">';
	echo '<p style="margin:0 0 8px;text-align:right"><button type="button" class="button link-bench-modal-close">' . esc_html__( 'Close', 'link-bench' ) . '</button></p>';
	echo '<p class="link-bench-modal-status" style="margin:0 0 8px"></p>';
	echo '<h2 class="link-bench-modal-title" style="margin:0 0 8px"></h2>';
	echo '<p class="link-bench-modal-excerpt" style="margin:0 0 12px"></p>';
	echo '<iframe class="link-bench-modal-frame" title="' . esc_attr__( 'Page preview', 'link-bench' ) . '" sandbox="allow-scripts allow-popups allow-forms" referrerpolicy="no-referrer" style="width:100%;height:60vh;border:1px solid #dcdcde;background:#fff"></iframe>';
	echo '<p class="description" style="margin:8px 0 0">' . esc_html__( 'The title and text come from a direct request. The frame shows the page when the site allows it.', 'link-bench' ) . '</p>';
	echo '</div></div>';
}

/**
 * Page links.
 *
 * @param int    $total Total rows.
 * @param int    $per   Page size.
 * @param int    $paged Current page.
 * @param string $view  Filter.
 */
function link_bench_render_pager( $total, $per, $paged, $view ) {
	$pages = (int) ceil( $total / $per );
	if ( $pages < 2 ) {
		return;
	}
	echo '<div class="tablenav"><div class="tablenav-pages">';
	echo paginate_links(
		array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $paged,
			'total'     => $pages,
			'add_args'  => array(
				'page'   => 'link-bench',
				'status' => $view,
			),
		)
	);
	echo '</div></div>';
}
