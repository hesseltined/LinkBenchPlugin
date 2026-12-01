<?php
/**
 * Link Bench — find links in published content and menus.
 *
 * Purpose: Collect http and https URLs. Skip mailto, tel, and bare anchors.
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
 * Turn an href into a stored URL and hash, or empty when it is not a link we check.
 *
 * @param string $href Raw href.
 * @param string $home Site home URL.
 * @return array{0:string,1:string}|array{}
 */
function link_bench_normalize( $href, $home ) {
	$href = trim( html_entity_decode( (string) $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( '' === $href || '#' === $href[0] ) {
		return array();
	}
	$lower = strtolower( $href );
	if ( 0 === strpos( $lower, 'mailto:' ) || 0 === strpos( $lower, 'tel:' ) || 0 === strpos( $lower, 'javascript:' ) ) {
		return array();
	}
	if ( 0 === strpos( $href, '//' ) ) {
		$href = 'https:' . $href;
	} elseif ( '/' === $href[0] ) {
		$href = untrailingslashit( $home ) . $href;
	}
	if ( ! preg_match( '#^https?://#i', $href ) ) {
		return array();
	}

	$parts = wp_parse_url( $href );
	if ( empty( $parts['host'] ) ) {
		return array();
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( 'http' !== $scheme && 'https' !== $scheme ) {
		return array();
	}
	$host = strtolower( $parts['host'] );
	$port = '';
	if ( isset( $parts['port'] ) ) {
		$default = ( 'https' === $scheme ) ? 443 : 80;
		if ( (int) $parts['port'] !== $default ) {
			$port = ':' . (int) $parts['port'];
		}
	}
	$path = isset( $parts['path'] ) ? $parts['path'] : '/';
	if ( '' === $path ) {
		$path = '/';
	}
	if ( '/' !== $path ) {
		$path = rtrim( $path, '/' );
	}
	$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
	$url   = $scheme . '://' . $host . $port . $path . $query;
	return array( $url, md5( $url ) );
}

/**
 * Href values from anchor tags. Image sources are left alone.
 *
 * @param string $html HTML or post content.
 * @param string $home Site home URL.
 * @return string[] Absolute URLs.
 */
function link_bench_extract( $html, $home ) {
	$urls = array();
	if ( ! preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s"\'>]+))/i', (string) $html, $matches, PREG_SET_ORDER ) ) {
		return $urls;
	}
	foreach ( $matches as $match ) {
		$href = '';
		if ( ! empty( $match[1] ) ) {
			$href = $match[1];
		} elseif ( ! empty( $match[2] ) ) {
			$href = $match[2];
		} elseif ( ! empty( $match[3] ) ) {
			$href = $match[3];
		}
		$normal = link_bench_normalize( $href, $home );
		if ( ! $normal ) {
			continue;
		}
		$urls[ $normal[1] ] = $normal[0];
	}
	return $urls;
}

/**
 * Image addresses from img src and srcset.
 *
 * @param string $html HTML or post content.
 * @param string $home Site home URL.
 * @return string[] Absolute URLs keyed by hash.
 */
function link_bench_extract_images( $html, $home ) {
	$urls = array();
	if ( ! preg_match_all( '/<img\b[^>]*>/i', (string) $html, $tags ) ) {
		return $urls;
	}
	foreach ( $tags[0] as $tag ) {
		if ( preg_match( '/\bsrc\s*=\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s"\'>]+))/i', $tag, $match ) ) {
			$raw = '';
			if ( '' !== $match[1] ) {
				$raw = $match[1];
			} elseif ( '' !== $match[2] ) {
				$raw = $match[2];
			} else {
				$raw = $match[3];
			}
			link_bench_keep_url( $urls, $raw, $home );
		}
		if ( ! preg_match( '/\bsrcset\s*=\s*(?:"([^"]+)"|\'([^\']+)\')/i', $tag, $set ) ) {
			continue;
		}
		$list = '' !== $set[1] ? $set[1] : $set[2];
		foreach ( explode( ',', $list ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$bits = preg_split( '/\s+/', $part );
			link_bench_keep_url( $urls, $bits[0], $home );
		}
	}
	return $urls;
}

/**
 * Store one normalized URL unless its host is skipped.
 *
 * @param array  $urls Accumulator keyed by hash.
 * @param string $raw  Raw address.
 * @param string $home Site home URL.
 */
function link_bench_keep_url( &$urls, $raw, $home ) {
	$normal = link_bench_normalize( $raw, $home );
	if ( ! $normal ) {
		return;
	}
	$host = strtolower( (string) wp_parse_url( $normal[0], PHP_URL_HOST ) );
	if ( link_bench_host_skipped( $host ) ) {
		return;
	}
	$urls[ $normal[1] ] = $normal[0];
}

/**
 * Add one place under a URL key.
 *
 * @param array  $found        Accumulator.
 * @param string $url          Stored URL.
 * @param string $hash         URL hash.
 * @param string $source_type  post or menu.
 * @param int    $source_id    Post id or menu term id.
 * @param string $source_label Human label.
 */
function link_bench_add_place( &$found, $url, $hash, $source_type, $source_id, $source_label ) {
	if ( ! isset( $found[ $hash ] ) ) {
		$found[ $hash ] = array(
			'url'    => $url,
			'places' => array(),
		);
	}
	$key = $source_type . ':' . (int) $source_id . ':' . $source_label;
	$found[ $hash ]['places'][ $key ] = array(
		'source_type'  => $source_type,
		'source_id'    => (int) $source_id,
		'source_label' => mb_substr( $source_label, 0, 250 ),
	);
}

/**
 * Read published posts, pages, and menus, then sync the queue.
 *
 * @return array{found:int,added:int,removed:int}
 */
function link_bench_discover() {
	link_bench_drop_skipped();
	$home  = home_url( '/' );
	$found = array();
	$paged = 1;

	do {
		$query = new WP_Query(
			array(
				'post_type'              => array( 'post', 'page' ),
				'post_status'            => 'publish',
				'posts_per_page'         => 100,
				'paged'                  => $paged,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);
		foreach ( $query->posts as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post ) {
				continue;
			}
			$urls = link_bench_extract( $post->post_content, $home );
			foreach ( $urls as $hash => $url ) {
				if ( link_bench_host_skipped( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
					continue;
				}
				link_bench_add_place( $found, $url, $hash, 'post', (int) $post->ID, $post->post_title );
			}
			$images = link_bench_extract_images( $post->post_content, $home );
			foreach ( $images as $hash => $url ) {
				link_bench_add_place( $found, $url, $hash, 'image', (int) $post->ID, $post->post_title );
			}
		}
		$max = (int) $query->max_num_pages;
		$paged++;
		wp_reset_postdata();
	} while ( $paged <= $max );

	$locations = get_nav_menu_locations();
	$assigned  = array();
	if ( is_array( $locations ) ) {
		foreach ( $locations as $location => $menu_id ) {
			$menu_id = (int) $menu_id;
			if ( $menu_id ) {
				$assigned[ $menu_id ][] = (string) $location;
			}
		}
	}

	$menus = wp_get_nav_menus();
	foreach ( $menus as $menu ) {
		$menu_locations = isset( $assigned[ (int) $menu->term_id ] ) ? $assigned[ (int) $menu->term_id ] : array( '' );
		$visible        = array();
		foreach ( $menu_locations as $location ) {
			foreach ( link_bench_guest_menu_items( (int) $menu->term_id, $location ) as $item ) {
				$visible[ (int) $item->ID ] = $item;
			}
		}
		foreach ( $visible as $item ) {
			$normal = link_bench_normalize( $item->url, $home );
			if ( ! $normal || link_bench_host_skipped( (string) wp_parse_url( $normal[0], PHP_URL_HOST ) ) ) {
				continue;
			}
			$label = $menu->name . ': ' . $item->title;
			link_bench_add_place( $found, $normal[0], $normal[1], 'menu', (int) $menu->term_id, $label );
		}
	}

	foreach ( $found as $hash => $item ) {
		$found[ $hash ]['places'] = array_values( $item['places'] );
	}

	return link_bench_sync( $found );
}

/**
 * Menu items a logged-out visitor actually sees.
 *
 * Themes hide private and member pages with the wp_nav_menu_objects filter.
 * Check now runs while an admin is logged in, so this steps down to a guest
 * for that filter and then restores the user.
 *
 * @param int    $menu_id  Menu term id.
 * @param string $location Theme location, or empty for an unassigned menu.
 * @return object[]
 */
function link_bench_guest_menu_items( $menu_id, $location ) {
	$items = wp_get_nav_menu_items( $menu_id );
	if ( ! is_array( $items ) ) {
		return array();
	}
	$args = (object) array(
		'theme_location' => $location,
		'menu'           => $menu_id,
	);
	$user_id = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		$visible = apply_filters( 'wp_nav_menu_objects', $items, $args );
	} finally {
		wp_set_current_user( $user_id );
	}
	return is_array( $visible ) ? $visible : array();
}
