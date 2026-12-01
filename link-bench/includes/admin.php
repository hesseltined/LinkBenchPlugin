<?php
/**
 * Link Bench — Tools screen.
 *
 * Purpose: Counts, filters, one-batch check, ignore, search, and one-URL replace.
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
 * Tools → Link Bench.
 */
function link_bench_admin_menu() {
	$hook = add_management_page(
		__( 'Link Bench', 'link-bench' ),
		__( 'Link Bench', 'link-bench' ),
		'manage_options',
		'link-bench',
		'link_bench_render_admin'
	);
	add_action( 'load-' . $hook, 'link_bench_handle_post' );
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
 * Codes from the current request.
 *
 * @return array<int,int>
 */
function link_bench_request_codes() {
	if ( ! isset( $_GET['codes'] ) ) {
		return array();
	}
	$raw = wp_unslash( $_GET['codes'] );
	if ( is_array( $raw ) ) {
		$raw = implode( ',', $raw );
	}
	return link_bench_clean_codes( explode( ',', (string) $raw ) );
}

/**
 * Admin URL for a filter.
 *
 * @param string     $view  Filter slug.
 * @param array<int> $codes HTTP codes to keep. Empty shows every code.
 * @return string
 */
function link_bench_filter_url( $view, $codes = array() ) {
	$args = array(
		'page'   => 'link-bench',
		'status' => $view,
	);
	$codes = link_bench_clean_codes( $codes );
	if ( $codes ) {
		$args['codes'] = implode( ',', $codes );
	}
	$search = link_bench_request_search();
	if ( '' !== $search && ! in_array( $view, array( 'settings', 'help' ), true ) ) {
		$args['q'] = $search;
	}
	return add_query_arg( $args, admin_url( 'tools.php' ) );
}

/**
 * Search text for the link list.
 *
 * @return string
 */
function link_bench_request_search() {
	if ( ! isset( $_GET['q'] ) ) {
		return '';
	}
	return mb_substr( sanitize_text_field( wp_unslash( $_GET['q'] ) ), 0, 200 );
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
	if ( 'redirect' === $status ) {
		return array(
			'icon'  => 'dashicons-randomize',
			'class' => 'link-bench-redirect',
			'label' => __( 'Moved', 'link-bench' ),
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
 * Form posts. Runs before the admin page is drawn, so a redirect can land.
 */
function link_bench_handle_post() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$view  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'attention';
	$codes = link_bench_request_codes();

	if ( isset( $_POST['link_bench_ignore'] ) ) {
		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'link_bench_ignore_' . $id );
		link_bench_ignore( $id );
		wp_safe_redirect( link_bench_filter_url( $view, $codes ) );
		exit;
	}

	if ( isset( $_POST['link_bench_unignore'] ) ) {
		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'link_bench_unignore_' . $id );
		if ( link_bench_unignore( $id ) ) {
			link_bench_flash( __( 'That URL is back in the queue. Check now will request it again.', 'link-bench' ), 'updated' );
		}
		wp_safe_redirect( link_bench_filter_url( 'ignored' ) );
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
				wp_safe_redirect( link_bench_filter_url( $view, $codes ) );
				exit;
			}
			$raw = $permalink;
		} elseif ( isset( $_POST['new_url'] ) ) {
			$raw = (string) wp_unslash( $_POST['new_url'] );
		}
		if ( '' === trim( $raw ) ) {
			link_bench_flash( __( 'Pick a page on this site or paste a URL.', 'link-bench' ), 'error' );
			wp_safe_redirect( link_bench_filter_url( $view, $codes ) );
			exit;
		}
		$result = link_bench_replace_link( $id, $raw );
		link_bench_flash( $result['message'], $result['ok'] ? 'updated' : 'error' );
		wp_safe_redirect( link_bench_filter_url( $view, $codes ) );
		exit;
	}

	if ( isset( $_POST['link_bench_mail'] ) ) {
		check_admin_referer( 'link_bench_mail' );
		try {
			$sent = link_bench_send_broken_mail( link_bench_current_broken() );
		} catch ( Throwable $error ) {
			$sent = -1;
		}
		if ( $sent > 0 ) {
			link_bench_flash(
				sprintf(
					/* translators: %d: number of broken links mailed */
					_n( 'Mailed the report. %d broken link.', 'Mailed the report. %d broken links.', $sent, 'link-bench' ),
					$sent
				),
				'updated'
			);
		} elseif ( 0 === $sent ) {
			link_bench_flash( __( 'No broken links to mail.', 'link-bench' ), 'updated' );
		} else {
			link_bench_flash( __( 'The report did not send. Check the admin email address.', 'link-bench' ), 'error' );
		}
		wp_safe_redirect( link_bench_filter_url( 'settings' ) );
		exit;
	}

	if ( isset( $_POST['link_bench_recheck'] ) ) {
		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		check_admin_referer( 'link_bench_recheck_' . $id );
		$row = link_bench_get_link( $id );
		if ( ! $row ) {
			link_bench_flash( __( 'That row is gone.', 'link-bench' ), 'error' );
		} elseif ( link_bench_host_skipped( (string) wp_parse_url( $row->url, PHP_URL_HOST ) ) ) {
			link_bench_flash( __( 'That host is skipped. It stays out of the report.', 'link-bench' ), 'updated' );
		} else {
			$result = link_bench_classify( $row->url );
			link_bench_save_result( $id, $result['status'], $result['code'], $result['detail'], $result['final'] );
			$note = $result['detail'];
			if ( 'redirect' === $result['status'] && '' !== $result['final'] ) {
				$note .= ' ' . $result['final'];
			}
			link_bench_flash( $note, 'broken' === $result['status'] ? 'error' : 'updated' );
		}
		wp_safe_redirect( link_bench_filter_url( $view, $codes ) );
		exit;
	}

	if ( isset( $_POST['link_bench_settings'] ) ) {
		check_admin_referer( 'link_bench_settings' );
		$hosts = link_bench_clean_hosts( isset( $_POST['skip_hosts'] ) ? wp_unslash( $_POST['skip_hosts'] ) : '' );
		$days  = isset( $_POST['log_days'] ) ? max( 0, (int) $_POST['log_days'] ) : 0;
		$max   = isset( $_POST['log_max'] ) ? max( 0, (int) $_POST['log_max'] ) : 0;
		update_option( 'link_bench_skip_hosts', $hosts, false );
		update_option( 'link_bench_log_days', $days, false );
		update_option( 'link_bench_log_max', $max, false );
		$dropped = link_bench_drop_skipped();
		$purged  = link_bench_purge_log();
		link_bench_flash(
			sprintf(
				/* translators: 1: skipped hosts, 2: URLs removed, 3: log rows removed */
				__( 'Saved. %1$d skipped host(s). Removed %2$d queued URL(s). Purged %3$d log row(s).', 'link-bench' ),
				count( $hosts ),
				(int) $dropped,
				(int) $purged
			),
			'updated'
		);
		wp_safe_redirect( link_bench_filter_url( 'settings' ) );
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
}

/**
 * Admin screen.
 */
function link_bench_render_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$view  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'attention';
	$codes = link_bench_request_codes();

	$counts  = link_bench_counts();
	$help    = ( 'help' === $view );
	$settings = ( 'settings' === $view );
	$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
	$search  = link_bench_request_search();
	$list    = ( $help || $settings ) ? array( 'rows' => array(), 'total' => 0, 'view' => $view ) : link_bench_list( $view, $paged, 40, $codes, $search );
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
	echo '<p>' . esc_html__( 'Published posts, pages, images in that content, and the menu items a visitor sees. Preview tries a replacement. Replace writes that one address into the posts on that card.', 'link-bench' ) . '</p>';
	echo '</div></header>';
	link_bench_show_flash();
	settings_errors( 'link_bench' );
	link_bench_render_stats( $counts, $view );
	if ( in_array( $view, array( 'attention', 'broken', 'redirect', 'inconclusive' ), true ) ) {
		link_bench_render_code_filters( $view, $codes );
	}
	echo '<div class="lb-toolbar">';
	echo '<form method="post" style="margin:0">';
	wp_nonce_field( 'link_bench_check' );
	submit_button( __( 'Check now', 'link-bench' ), 'primary', 'link_bench_check', false );
	echo '</form>';
	if ( $help || $settings ) {
		echo '<p class="lb-note">' . esc_html__( 'A red card is gone or silent. A slate card redirected somewhere else. An amber card blocked the checker. Check now requests 15 URLs.', 'link-bench' ) . '</p>';
		echo '</div>';
	} else {
	echo '<form method="get" class="lb-find">';
	echo '<input type="hidden" name="page" value="link-bench">';
	echo '<input type="hidden" name="status" value="' . esc_attr( $view ) . '">';
	if ( $codes ) {
		echo '<input type="hidden" name="codes" value="' . esc_attr( implode( ',', $codes ) ) . '">';
	}
	echo '<label class="screen-reader-text" for="link-bench-q">' . esc_html__( 'Search URLs', 'link-bench' ) . '</label>';
	echo '<input id="link-bench-q" type="search" name="q" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search URLs', 'link-bench' ) . '">';
	submit_button( __( 'Search', 'link-bench' ), 'secondary', '', false );
	if ( '' !== $search ) {
		echo ' <a href="' . esc_url( add_query_arg( array( 'page' => 'link-bench', 'status' => $view ), admin_url( 'tools.php' ) ) ) . '">' . esc_html__( 'Clear search', 'link-bench' ) . '</a>';
	}
	echo '</form>';
	echo '<p class="lb-note">' . esc_html__( 'A red card is gone or silent. A slate card redirected somewhere else. An amber card blocked the checker. Check now requests 15 URLs. Drag Send to Link Bench to the bookmark bar, then click it on the page you want.', 'link-bench' ) . ' ';
	echo '<a href="' . esc_attr( link_bench_bookmarklet() ) . '">' . esc_html__( 'Send to Link Bench', 'link-bench' ) . '</a></p>';
	echo '</div>';
	}

	if ( 'settings' === $view ) {
		link_bench_render_settings();
		echo '</div>';
		return;
	}

	if ( 'help' === $view ) {
		link_bench_render_guide();
		echo '</div>';
		return;
	}

	if ( '' !== $search && ! $list['total'] ) {
		echo '<p>' . esc_html__( 'Nothing in this list matches that search.', 'link-bench' ) . '</p>';
	} elseif ( $codes && ! $list['total'] ) {
		echo '<p>' . esc_html__( 'No links for the codes you picked.', 'link-bench' ) . '</p>';
	} elseif ( 'attention' === $view && ! $list['total'] ) {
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
		link_bench_render_pager( $list['total'], 40, $paged, $view, $codes );
	}
	echo '</div>';
}

/**
 * Why a live page can still show up as blocked or broken.
 */
function link_bench_render_guide() {
	echo '<section class="lb-guide">';
	echo '<h2>' . esc_html__( 'Why a good link can look bad', 'link-bench' ) . '</h2>';
	echo '<div class="lb-guide-body">';
	echo '<p>' . esc_html__( 'An HTTP 403 means the server found the page and refused to give it to this requester. When that address opens in your browser, the site is blocking Link Bench. The card stays amber.', 'link-bench' ) . '</p>';
	echo '<h3>' . esc_html__( 'Filter by code', 'link-bench' ) . '</h3>';
	echo '<p>' . esc_html__( 'Needs a look has a Filter row under the counts. Each box is a code the checker got back. The number under the code is how many links returned it. The fullest box is on the left. The rest step down toward the right.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'A grey box is off. Click it and it lights up. The list then shows only the lit codes. Click a lit box to turn it off. Several boxes can be lit at once.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'Clear sits at the right, in line with Help. It turns every box off and shows the full list again.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'Settings, just left of Help, holds the log. Each replacement stores the old URL and the new one. Ignores, un-ignores, and checks are there too, including failures. Filter by action, result, or a piece of a URL. The counts above the list follow that filter. Search on the link list looks through the stored address, the check note, and the page a redirect landed on, so you do not have to page.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'Recheck asks for that one address again and updates the card. A slate Moved card means the address answered, then sent the checker to a different page. Images in published posts are checked too. A missing image is a red card labeled Missing image.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'Skip a host on Settings to stop those addresses from being checked or mailed. The log purge runs on the hourly check, and when you save Settings. Leave a box at 0 to keep that limit off.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'When the codes do not fit, More sits on the right edge of that row. Scroll the row sideways. More means codes are still off the screen. After you scroll, the same hint can show on the left.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'A box labeled None is not an HTTP code. The host never answered, or the address kept redirecting in a circle.', 'link-bench' ) . '</p>';
	echo '<h3>' . esc_html__( 'Why a host blocks the checker', 'link-bench' ) . '</h3>';
	echo '<ul>';
	echo '<li>' . esc_html__( 'Firewalls such as Cloudflare, Akamai, and AWS WAF flag traffic that does not look like a person browsing: a strange agent, a burst of requests, or a data-center address.', 'link-bench' ) . '</li>';
	echo '<li>' . esc_html__( 'Some rules block a User-Agent they do not know. Link Bench sends a Chrome agent. A rule can still refuse this server’s address.', 'link-bench' ) . '</li>';
	echo '<li>' . esc_html__( 'A browser sends Accept, Accept-Language, a Referer, cookies, and sometimes finishes a JavaScript challenge. The checker skips those.', 'link-bench' ) . '</li>';
	echo '<li>' . esc_html__( 'The host may refuse this server’s network, a hosting range, or a whole region.', 'link-bench' ) . '</li>';
	echo '<li>' . esc_html__( 'The page may need a login or a token. Link Bench does not sign in.', 'link-bench' ) . '</li>';
	echo '</ul>';
	echo '<h3>' . esc_html__( 'What the server sees', 'link-bench' ) . '</h3>';
	echo '<p>' . esc_html__( 'On a broken or blocked card, What the server sees asks this server to open the stored URL and reads the answer. That is not the page your browser loads.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'The title, description, site name, and heading say which page came back. A title such as Sign in, Just a moment, or Attention Required is the wall, not the article you linked. A normal title on a 404 or 410 is a missing page.', 'link-bench' ) . '</p>';
	echo '<p>' . esc_html__( 'The status and a few headers say who refused it. server, cf-ray, and cf-mitigated point at a firewall. www-authenticate means a login. retry-after means a rate limit. The text under those fields is the body this server received.', 'link-bench' ) . '</p>';
	echo '<h3>' . esc_html__( 'Read a 403', 'link-bench' ) . '</h3>';
	echo '<table class="lb-guide-table"><thead><tr>';
	echo '<th>' . esc_html__( 'What you see', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Likely cause', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'What to do', 'link-bench' ) . '</th>';
	echo '</tr></thead><tbody>';
	echo '<tr><td>' . esc_html__( 'Opens in your browser. Amber here.', 'link-bench' ) . '</td><td>' . esc_html__( 'Bot filter, missing browser signals, or this server’s IP is blocked.', 'link-bench' ) . '</td><td>' . esc_html__( 'Open the page yourself. A cf-ray or server header usually means a firewall.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( 'Fails in your browser too.', 'link-bench' ) . '</td><td>' . esc_html__( 'Permission, paywall, or a region block.', 'link-bench' ) . '</td><td>' . esc_html__( 'Check whether the public can open it without signing in.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( 'Fails only while many links are checked.', 'link-bench' ) . '</td><td>' . esc_html__( 'Rate limit or a strict bot rule.', 'link-bench' ) . '</td><td>' . esc_html__( 'Check now already pauses between hosts. Run it again later.', 'link-bench' ) . '</td></tr>';
	echo '</tbody></table>';
	echo '<h3>' . esc_html__( 'Codes on the cards', 'link-bench' ) . '</h3>';
	echo '<table class="lb-guide-table"><thead><tr>';
	echo '<th>' . esc_html__( 'Code', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Card', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Meaning', 'link-bench' ) . '</th>';
	echo '</tr></thead><tbody>';
	echo '<tr><td>401</td><td>' . esc_html__( 'Amber', 'link-bench' ) . '</td><td>' . esc_html__( 'The page wants a login. The checker has no session.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>403</td><td>' . esc_html__( 'Amber', 'link-bench' ) . '</td><td>' . esc_html__( 'The page is there. This request was refused.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>429</td><td>' . esc_html__( 'Amber', 'link-bench' ) . '</td><td>' . esc_html__( 'Too many requests. The page may be fine a minute later.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( '200 that is a challenge', 'link-bench' ) . '</td><td>' . esc_html__( 'Amber', 'link-bench' ) . '</td><td>' . esc_html__( 'A bot wall, often Cloudflare. The body is a challenge, not the article.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( '200 after a hop', 'link-bench' ) . '</td><td>' . esc_html__( 'Slate', 'link-bench' ) . '</td><td>' . esc_html__( 'The stored address redirected to a different page. The card shows where it landed.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>404</td><td>' . esc_html__( 'Red', 'link-bench' ) . '</td><td>' . esc_html__( 'The server has no page at that address. A missing image uses the same code.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>410</td><td>' . esc_html__( 'Red', 'link-bench' ) . '</td><td>' . esc_html__( 'The page was removed on purpose.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( 'Redirect loop', 'link-bench' ) . '</td><td>' . esc_html__( 'Red', 'link-bench' ) . '</td><td>' . esc_html__( 'The address keeps sending the checker back to a URL it already tried.', 'link-bench' ) . '</td></tr>';
	echo '<tr><td>' . esc_html__( 'No answer, or 5xx twice', 'link-bench' ) . '</td><td>' . esc_html__( 'Red', 'link-bench' ) . '</td><td>' . esc_html__( 'The host never answered, or it failed a second time. DNS failures land here too.', 'link-bench' ) . '</td></tr>';
	echo '</tbody></table>';
	echo '</div></section>';
}

/**
 * Log filters from the query string.
 *
 * @return array{action:string,outcome:string,q:string}
 */
function link_bench_log_request() {
	$actions  = array( 'replace', 'ignore', 'unignore', 'check' );
	$outcomes = array( 'ok', 'error', 'blocked', 'moved' );
	$action   = isset( $_GET['log_action'] ) ? sanitize_key( wp_unslash( $_GET['log_action'] ) ) : '';
	$outcome  = isset( $_GET['log_result'] ) ? sanitize_key( wp_unslash( $_GET['log_result'] ) ) : '';
	$q        = isset( $_GET['log_q'] ) ? sanitize_text_field( wp_unslash( $_GET['log_q'] ) ) : '';
	if ( ! in_array( $action, $actions, true ) ) {
		$action = '';
	}
	if ( ! in_array( $outcome, $outcomes, true ) ) {
		$outcome = '';
	}
	return array(
		'action'  => $action,
		'outcome' => $outcome,
		'q'       => mb_substr( $q, 0, 200 ),
	);
}

/**
 * SQL WHERE for the current log filter. Values are already whitelisted or escaped.
 *
 * @param array{action:string,outcome:string,q:string} $filters Filters.
 * @return string
 */
function link_bench_log_where( $filters ) {
	global $wpdb;

	$where = array( '1=1' );
	if ( $filters['action'] ) {
		$where[] = $wpdb->prepare( 'action = %s', $filters['action'] );
	}
	if ( $filters['outcome'] ) {
		$where[] = $wpdb->prepare( 'outcome = %s', $filters['outcome'] );
	}
	if ( '' !== $filters['q'] ) {
		$like    = '%' . $wpdb->esc_like( $filters['q'] ) . '%';
		$where[] = $wpdb->prepare( '(old_url LIKE %s OR new_url LIKE %s OR message LIKE %s)', $like, $like, $like );
	}
	return implode( ' AND ', $where );
}

/**
 * Settings page. The log is the record of replacements, ignores, and checks.
 */
function link_bench_render_settings() {
	global $wpdb;

	$filters = link_bench_log_request();
	$where   = link_bench_log_where( $filters );
	$table   = link_bench_log_table();
	$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
	$per     = 40;
	$offset  = ( $paged - 1 ) * $per;
	$total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" );
	$rows    = $wpdb->get_results(
		"SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT " . (int) $per . ' OFFSET ' . (int) $offset
	);
	if ( ! is_array( $rows ) ) {
		$rows = array();
	}
	$groups = $wpdb->get_results( "SELECT action, outcome, COUNT(*) AS total FROM $table WHERE $where GROUP BY action, outcome", ARRAY_A );
	$tally  = array();
	if ( is_array( $groups ) ) {
		foreach ( $groups as $group ) {
			$tally[ $group['action'] . ':' . $group['outcome'] ] = (int) $group['total'];
		}
	}
	$trends = array(
		'replace:ok'      => __( 'Replaced', 'link-bench' ),
		'replace:error'   => __( 'Replace failed', 'link-bench' ),
		'ignore:ok'       => __( 'Ignored', 'link-bench' ),
		'unignore:ok'     => __( 'Un-ignored', 'link-bench' ),
		'check:ok'        => __( 'Checked OK', 'link-bench' ),
		'check:blocked'   => __( 'Checked, blocked', 'link-bench' ),
		'check:error'     => __( 'Checked, failed', 'link-bench' ),
		'check:moved'     => __( 'Checked, moved', 'link-bench' ),
	);

	echo '<section class="lb-guide lb-settings">';
	echo '<h2>' . esc_html__( 'Settings', 'link-bench' ) . '</h2>';
	$log_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
	$days      = max( 0, (int) get_option( 'link_bench_log_days', 0 ) );
	$max_rows  = max( 0, (int) get_option( 'link_bench_log_max', 0 ) );
	echo '<p>' . esc_html__( 'The log below records each replacement, ignore, un-ignore, and check from this version on. Earlier edits are not listed.', 'link-bench' ) . '</p>';
	echo '<form method="post" action="' . esc_url( link_bench_filter_url( 'settings' ) ) . '" class="lb-settings-form">';
	wp_nonce_field( 'link_bench_settings' );
	echo '<label>' . esc_html__( 'Skip these hosts', 'link-bench' ) . '<br>';
	echo '<textarea name="skip_hosts" rows="5" cols="50">' . esc_textarea( implode( "\n", link_bench_skip_hosts() ) ) . '</textarea></label>';
	echo '<p class="description">' . esc_html__( 'One host per line. www and subdomains of that host are skipped too. Those URLs leave the queue and are not mailed.', 'link-bench' ) . '</p>';
	echo '<label>' . esc_html__( 'Drop log rows older than this many days', 'link-bench' ) . ' ';
	echo '<input type="number" name="log_days" min="0" step="1" value="' . (int) $days . '"></label>';
	echo '<label>' . esc_html__( 'Keep at most this many log rows', 'link-bench' ) . ' ';
	echo '<input type="number" name="log_max" min="0" step="1" value="' . (int) $max_rows . '"></label>';
	echo '<p class="description">' . sprintf(
		/* translators: %d: current log rows */
		esc_html__( 'The log has %d rows. 0 turns that limit off. Saving applies both limits now. The hourly check applies them again.', 'link-bench' ),
		$log_count
	) . '</p>';
	submit_button( __( 'Save settings', 'link-bench' ), 'secondary', 'link_bench_settings', false );
	echo '</form>';
	echo '<form method="post" action="' . esc_url( link_bench_filter_url( 'settings' ) ) . '" style="margin:0 0 14px">';
	wp_nonce_field( 'link_bench_mail' );
	submit_button( __( 'Email report now', 'link-bench' ), 'primary', 'link_bench_mail', false );
	echo '</form>';
	echo '<div class="lb-trends">';
	foreach ( $trends as $key => $label ) {
		$count = isset( $tally[ $key ] ) ? $tally[ $key ] : 0;
		echo '<span class="lb-trend"><strong>' . (int) $count . '</strong><span>' . esc_html( $label ) . '</span></span>';
	}
	echo '</div>';

	echo '<form method="get" class="lb-log-filters">';
	echo '<input type="hidden" name="page" value="link-bench">';
	echo '<input type="hidden" name="status" value="settings">';
	echo '<label>' . esc_html__( 'Action', 'link-bench' ) . ' ';
	echo '<select name="log_action">';
	$action_labels = array(
		''          => __( 'All actions', 'link-bench' ),
		'replace'   => __( 'Replace', 'link-bench' ),
		'ignore'    => __( 'Ignore', 'link-bench' ),
		'unignore'  => __( 'Un-ignore', 'link-bench' ),
		'check'     => __( 'Check', 'link-bench' ),
	);
	foreach ( $action_labels as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $filters['action'], $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></label>';
	echo '<label>' . esc_html__( 'Result', 'link-bench' ) . ' ';
	echo '<select name="log_result">';
	$result_labels = array(
		''        => __( 'All results', 'link-bench' ),
		'ok'      => __( 'OK', 'link-bench' ),
		'error'   => __( 'Error', 'link-bench' ),
		'blocked' => __( 'Blocked', 'link-bench' ),
		'moved'   => __( 'Moved', 'link-bench' ),
	);
	foreach ( $result_labels as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $filters['outcome'], $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></label>';
	echo '<label>' . esc_html__( 'URL', 'link-bench' ) . ' ';
	echo '<input type="search" name="log_q" value="' . esc_attr( $filters['q'] ) . '" placeholder="' . esc_attr__( 'Old or new URL', 'link-bench' ) . '">';
	echo '</label>';
	submit_button( __( 'Filter log', 'link-bench' ), 'secondary', '', false );
	if ( $filters['action'] || $filters['outcome'] || '' !== $filters['q'] ) {
		echo ' <a href="' . esc_url( link_bench_filter_url( 'settings' ) ) . '">' . esc_html__( 'Clear filter', 'link-bench' ) . '</a>';
	}
	echo '</form>';

	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'Nothing in the log matches this filter.', 'link-bench' ) . '</p>';
		echo '</section>';
		return;
	}

	echo '<table class="lb-guide-table lb-log"><thead><tr>';
	echo '<th>' . esc_html__( 'When', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Who', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Action', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Result', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Original URL', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'New URL', 'link-bench' ) . '</th>';
	echo '<th>' . esc_html__( 'Detail', 'link-bench' ) . '</th>';
	echo '</tr></thead><tbody>';
	$names = array();
	foreach ( $rows as $row ) {
		$when = $row->created_at ? wp_date( 'M j, Y g:i a', strtotime( $row->created_at . ' UTC' ) ) : '';
		$uid  = (int) $row->user_id;
		if ( ! isset( $names[ $uid ] ) ) {
			if ( 0 === $uid ) {
				$names[ $uid ] = __( 'Hourly check', 'link-bench' );
			} else {
				$user          = get_userdata( $uid );
				$names[ $uid ] = $user ? $user->display_name : __( 'Unknown', 'link-bench' );
			}
		}
		$action = isset( $action_labels[ $row->action ] ) ? $action_labels[ $row->action ] : $row->action;
		$result = isset( $result_labels[ $row->outcome ] ) ? $result_labels[ $row->outcome ] : $row->outcome;
		echo '<tr>';
		echo '<td>' . esc_html( $when ) . '</td>';
		echo '<td>' . esc_html( $names[ $uid ] ) . '</td>';
		echo '<td>' . esc_html( $action ) . '</td>';
		echo '<td>' . esc_html( $result ) . '</td>';
		echo '<td>' . link_bench_log_url( $row->old_url ) . '</td>';
		echo '<td>' . link_bench_log_url( $row->new_url ) . '</td>';
		echo '<td>' . esc_html( $row->message ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
	$pages = (int) ceil( $total / $per );
	if ( $pages > 1 ) {
		$args = array(
			'page'       => 'link-bench',
			'status'     => 'settings',
			'log_action' => $filters['action'],
			'log_result' => $filters['outcome'],
			'log_q'      => $filters['q'],
		);
		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo paginate_links(
			array(
				'base'     => add_query_arg( 'paged', '%#%' ),
				'format'   => '',
				'current'  => $paged,
				'total'    => $pages,
				'add_args' => $args,
			)
		);
		echo '</div></div>';
	}
	echo '</section>';
}

/**
 * A URL cell. Empty stays blank.
 *
 * @param string $url Stored URL.
 * @return string
 */
function link_bench_log_url( $url ) {
	$url = (string) $url;
	if ( '' === $url ) {
		return '';
	}
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		return esc_html( $url );
	}
	return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $url ) . '</a>';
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
			'count' => (int) $counts['broken'] + (int) $counts['redirect'] + (int) $counts['inconclusive'],
			'class' => 'lb-stat-broken',
		),
		'broken'       => array(
			'label' => __( 'Broken', 'link-bench' ),
			'count' => (int) $counts['broken'],
			'class' => 'lb-stat-broken',
		),
		'redirect'     => array(
			'label' => __( 'Moved', 'link-bench' ),
			'count' => (int) $counts['redirect'],
			'class' => 'lb-stat-redirect',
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
	echo '<div class="lb-stats-main">';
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
	echo '</div>';
	echo '<div class="lb-side">';
	$class = 'lb-stat lb-stat-settings';
	if ( 'settings' === $current ) {
		$class .= ' is-current';
	}
	echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( link_bench_filter_url( 'settings' ) ) . '">';
	echo '<strong>' . esc_html__( 'Settings', 'link-bench' ) . '</strong>';
	echo '</a>';
	$class = 'lb-stat lb-stat-help';
	if ( 'help' === $current ) {
		$class .= ' is-current';
	}
	echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( link_bench_filter_url( 'help' ) ) . '">';
	echo '<strong>' . esc_html__( 'Help', 'link-bench' ) . '</strong>';
	echo '</a>';
	echo '</div></nav>';
}

/**
 * Code boxes for the problem list. Grey until selected.
 *
 * @param string     $view     Current problem view.
 * @param array<int> $selected Lit codes.
 */
function link_bench_render_code_filters( $view, $selected ) {
	$counts = link_bench_code_counts( $view );
	if ( ! $counts ) {
		return;
	}
	$selected = link_bench_clean_codes( $selected );
	echo '<div class="lb-filters">';
	echo '<span class="lb-filter-label">' . esc_html__( 'Filter', 'link-bench' ) . '</span>';
	echo '<div class="lb-filter-track">';
	echo '<span class="lb-filter-more lb-filter-more-left" hidden>' . esc_html__( 'More', 'link-bench' ) . '</span>';
	echo '<div class="lb-filter-scroll">';
	foreach ( $counts as $row ) {
		$code = (int) $row['code'];
		$on   = in_array( $code, $selected, true );
		$next = $on ? array_values( array_diff( $selected, array( $code ) ) ) : array_merge( $selected, array( $code ) );
		$next = link_bench_clean_codes( $next );
		$label = 0 === $code ? __( 'None', 'link-bench' ) : (string) $code;
		echo '<a class="lb-code' . ( $on ? ' is-on' : '' ) . '" href="' . esc_url( link_bench_filter_url( $view, $next ) ) . '">';
		echo '<strong>' . esc_html( $label ) . '</strong>';
		echo '<span>' . (int) $row['total'] . '</span>';
		echo '</a>';
	}
	echo '</div>';
	echo '<span class="lb-filter-more lb-filter-more-right" hidden>' . esc_html__( 'More', 'link-bench' ) . '</span>';
	echo '</div>';
	echo '<div class="lb-filter-side">';
	echo '<a class="lb-filter-clear' . ( $selected ? ' is-ready' : '' ) . '" href="' . esc_url( link_bench_filter_url( $view ) ) . '">';
	echo '<strong>' . esc_html__( 'Clear', 'link-bench' ) . '</strong>';
	echo '</a>';
	echo '</div></div>';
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
		$row_places = isset( $places[ (int) $row->id ] ) ? $places[ (int) $row->id ] : array();
		$image_only = $row_places && ! array_filter(
			$row_places,
			function ( $place ) {
				return 'image' !== $place->source_type;
			}
		);
		$mark  = link_bench_mark( $row->status );
		if ( $image_only && 'broken' === $row->status ) {
			$mark['label'] = __( 'Missing image', 'link-bench' );
		}
		$when  = $row->checked_at ? wp_date( 'M j, Y g:i a', strtotime( $row->checked_at . ' UTC' ) ) : __( 'Not yet', 'link-bench' );
		$class = 'lb-card lb-card-' . sanitize_html_class( $row->status );
		echo '<article class="' . esc_attr( $class ) . '">';
		echo '<div class="lb-card-head">';
		echo '<div class="lb-card-title">';
		echo '<div class="lb-badge">' . esc_html( $mark['label'] ) . '</div>';
		echo '<div class="lb-url-row">';
		echo '<a class="lb-url" href="' . esc_url( $row->url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $row->url ) . '</a>';
		if ( in_array( $row->status, array( 'broken', 'inconclusive', 'redirect' ), true ) ) {
			echo '<button type="button" class="button lb-server" data-id="' . (int) $row->id . '">' . esc_html__( 'What the server sees', 'link-bench' ) . '</button>';
		}
		echo '</div></div>';
		echo '<div class="lb-card-actions">';
		if ( 'ignored' !== $row->status ) {
			echo '<form method="post">';
			echo '<input type="hidden" name="link_id" value="' . (int) $row->id . '">';
			wp_nonce_field( 'link_bench_recheck_' . (int) $row->id );
			submit_button( __( 'Recheck', 'link-bench' ), 'secondary', 'link_bench_recheck', false );
			echo '</form>';
		}
		echo '<form method="post">';
		echo '<input type="hidden" name="link_id" value="' . (int) $row->id . '">';
		if ( 'ignored' === $row->status ) {
			wp_nonce_field( 'link_bench_unignore_' . (int) $row->id );
			submit_button( __( 'Un-ignore', 'link-bench' ), 'secondary', 'link_bench_unignore', false );
		} else {
			wp_nonce_field( 'link_bench_ignore_' . (int) $row->id );
			submit_button( __( 'Ignore', 'link-bench' ), 'secondary', 'link_bench_ignore', false );
		}
		echo '</form>';
		echo '</div></div>';
		echo '<div class="lb-meta">';
		echo '<span class="lb-chip">' . esc_html( $when ) . '</span>';
		if ( $row->detail ) {
			echo '<span class="lb-chip">' . esc_html( $row->detail ) . '</span>';
		}
		if ( 'redirect' === $row->status && ! empty( $row->final_url ) ) {
			echo '<span class="lb-chip">' . esc_html__( 'Lands on', 'link-bench' ) . ' <a href="' . esc_url( $row->final_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $row->final_url ) . '</a></span>';
		}
		echo '<span class="lb-chip">';
		link_bench_render_places( $row_places );
		echo '</span>';
		echo '</div>';
		if ( in_array( $row->status, array( 'broken', 'inconclusive', 'redirect' ), true ) ) {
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
		$url  = link_bench_place_edit_url( $place );
		$text = $place->source_label ? $place->source_label : ( '#' . (int) $place->source_id );
		if ( 'image' === $place->source_type ) {
			$text = sprintf(
				/* translators: %s: post or page title */
				__( 'Image on %s', 'link-bench' ),
				$text
			);
		}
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
	echo '<button type="button" class="button link-bench-fill">' . esc_html__( 'Fill from original', 'link-bench' ) . '</button> ';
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
	echo '<div class="link-bench-modal-server" hidden>';
	echo '<dl class="lb-meta-list"></dl>';
	echo '<h3>' . esc_html__( 'Headers', 'link-bench' ) . '</h3>';
	echo '<pre class="lb-meta-headers"></pre>';
	echo '<h3>' . esc_html__( 'Body this server received', 'link-bench' ) . '</h3>';
	echo '<pre class="lb-meta-body"></pre>';
	echo '</div>';
	echo '<iframe class="link-bench-modal-frame" title="' . esc_attr__( 'Page preview', 'link-bench' ) . '" sandbox="allow-scripts allow-popups allow-forms" referrerpolicy="no-referrer" style="width:100%;height:60vh;border:1px solid #dcdcde;background:#fff"></iframe>';
	echo '<p class="description link-bench-modal-note" style="margin:8px 0 0">' . esc_html__( 'The title and text come from a direct request. The frame shows the page when the site allows it.', 'link-bench' ) . '</p>';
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
function link_bench_render_pager( $total, $per, $paged, $view, $codes = array() ) {
	$pages = (int) ceil( $total / $per );
	if ( $pages < 2 ) {
		return;
	}
	$args = array(
		'page'   => 'link-bench',
		'status' => $view,
	);
	$codes = link_bench_clean_codes( $codes );
	if ( $codes ) {
		$args['codes'] = implode( ',', $codes );
	}
	$search = link_bench_request_search();
	if ( '' !== $search ) {
		$args['q'] = $search;
	}
	echo '<div class="tablenav"><div class="tablenav-pages">';
	echo paginate_links(
		array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $paged,
			'total'     => $pages,
			'add_args'  => $args,
		)
	);
	echo '</div></div>';
}
