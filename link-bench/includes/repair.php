<?php
/**
 * Link Bench — replace one URL, and build a search query for it.
 *
 * Purpose: Swap one stored URL in the posts and menus that contain it.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.11.0
 *
 * @package Link_Bench
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Search engines. AI-assisted rows set ai true.
 *
 * Gemini's site ignores a query in the URL, so that row opens Google AI Mode.
 *
 * @return array<int,array{label:string,prefix:string,ai:bool,note:string}>
 */
function link_bench_search_engines() {
	return array(
		array(
			'label'  => 'Google',
			'prefix' => 'https://www.google.com/search?q=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'Bing',
			'prefix' => 'https://www.bing.com/search?q=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'DuckDuckGo',
			'prefix' => 'https://duckduckgo.com/?q=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'Brave Search',
			'prefix' => 'https://search.brave.com/search?q=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'Startpage',
			'prefix' => 'https://www.startpage.com/sp/search?query=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'Mojeek',
			'prefix' => 'https://www.mojeek.com/search?q=',
			'ai'     => false,
			'note'   => '',
		),
		array(
			'label'  => 'Perplexity (AI)',
			'prefix' => 'https://www.perplexity.ai/search?q=',
			'ai'     => true,
			'note'   => '',
		),
		array(
			'label'  => 'ChatGPT (AI)',
			'prefix' => 'https://chatgpt.com/?hints=search&q=',
			'ai'     => true,
			'note'   => '',
		),
		array(
			'label'  => 'Gemini (AI)',
			'prefix' => 'https://www.google.com/search?udm=50&q=',
			'ai'     => true,
			'note'   => 'Opens Google AI Mode. gemini.google.com drops a query passed in the URL.',
		),
		array(
			'label'  => 'Claude (AI)',
			'prefix' => 'https://claude.ai/new?q=',
			'ai'     => true,
			'note'   => '',
		),
		array(
			'label'  => 'Grok (AI)',
			'prefix' => 'https://grok.com/?q=',
			'ai'     => true,
			'note'   => '',
		),
	);
}

/**
 * True when the URL host is this site, ignoring a leading www.
 *
 * @param string $url Absolute URL.
 * @return bool
 */
function link_bench_is_internal( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$host = preg_replace( '/^www\./', '', $host );
	$home = preg_replace( '/^www\./', '', $home );
	return '' !== $host && $host === $home;
}

/**
 * Published posts and pages on this site.
 *
 * @return array<int,array{id:int,title:string,url:string}>
 */
function link_bench_internal_targets() {
	static $targets = null;
	if ( null !== $targets ) {
		return $targets;
	}
	$types = get_post_types( array( 'public' => true ), 'names' );
	unset( $types['attachment'] );
	$posts = get_posts(
		array(
			'post_type'        => array_values( $types ),
			'post_status'      => 'publish',
			'posts_per_page'   => 200,
			'orderby'          => 'title',
			'order'            => 'ASC',
			'suppress_filters' => true,
		)
	);
	$targets = array();
	foreach ( $posts as $post ) {
		$permalink = get_permalink( $post );
		if ( ! $permalink ) {
			continue;
		}
		$targets[] = array(
			'id'    => (int) $post->ID,
			'title' => $post->post_title ? $post->post_title : ( '#' . (int) $post->ID ),
			'url'   => $permalink,
		);
	}
	return $targets;
}

/**
 * One link row.
 *
 * @param int $id Link id.
 * @return object|null
 */
function link_bench_get_link( $id ) {
	global $wpdb;

	$table = link_bench_links_table();
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", (int) $id ) );
	return $row ? $row : null;
}

/**
 * Collapse whitespace.
 *
 * @param string $text Raw text.
 * @return string
 */
function link_bench_plain( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = preg_replace( '/\s+/u', ' ', $text );
	return trim( (string) $text );
}

/**
 * Link text and a short nearby sentence for one URL.
 *
 * @param string $url    Stored URL.
 * @param array  $places Place rows.
 * @return array{anchors:string[],titles:string[],snippet:string}
 */
function link_bench_link_context( $url, $places ) {
	$home    = home_url( '/' );
	$anchors = array();
	$titles  = array();
	$snippet = '';

	foreach ( (array) $places as $place ) {
		$label = isset( $place->source_label ) ? (string) $place->source_label : '';
		if ( '' !== $label ) {
			$titles[] = $label;
		}
		if ( 'menu' === $place->source_type ) {
			$parts = explode( ': ', $label, 2 );
			$text  = isset( $parts[1] ) ? $parts[1] : $label;
			if ( '' !== $text ) {
				$anchors[] = $text;
			}
			continue;
		}
		$post = get_post( (int) $place->source_id );
		if ( ! $post ) {
			continue;
		}
		$found = link_bench_anchor_context( $post->post_content, $url, $home );
		foreach ( $found['anchors'] as $anchor ) {
			$anchors[] = $anchor;
		}
		if ( '' === $snippet && '' !== $found['snippet'] ) {
			$snippet = $found['snippet'];
		}
	}

	return array(
		'anchors' => array_values( array_unique( array_filter( $anchors ) ) ),
		'titles'  => array_values( array_unique( array_filter( $titles ) ) ),
		'snippet' => $snippet,
	);
}

/**
 * Anchor text and nearby words inside one HTML blob.
 *
 * @param string $html HTML.
 * @param string $url  Stored URL.
 * @param string $home Site home URL.
 * @return array{anchors:string[],snippet:string}
 */
function link_bench_anchor_context( $html, $url, $home ) {
	$anchors = array();
	$snippet = '';
	if ( ! preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))[^>]*>(.*?)<\/a>/is', (string) $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		return array(
			'anchors' => $anchors,
			'snippet' => $snippet,
		);
	}
	foreach ( $matches as $match ) {
		$raw = '';
		if ( '' !== $match[1][0] ) {
			$raw = $match[1][0];
		} elseif ( '' !== $match[2][0] ) {
			$raw = $match[2][0];
		} else {
			$raw = $match[3][0];
		}
		$normal = link_bench_normalize( $raw, $home );
		if ( ! $normal || $normal[0] !== $url ) {
			continue;
		}
		$text = link_bench_plain( $match[4][0] );
		if ( '' !== $text ) {
			$anchors[] = $text;
		}
		if ( '' === $snippet ) {
			$start  = max( 0, (int) $match[0][1] - 180 );
			$window = substr( $html, $start, strlen( $match[0][0] ) + 360 );
			$snippet = link_bench_plain( $window );
			if ( strlen( $snippet ) > 220 ) {
				$snippet = substr( $snippet, 0, 217 ) . '...';
			}
		}
	}
	return array(
		'anchors' => $anchors,
		'snippet' => $snippet,
	);
}

/**
 * Queries for a traditional engine and for an AI assistant.
 *
 * @param string $url     Stored URL.
 * @param array  $context Context from link_bench_link_context().
 * @return array{web:string,ai:string}
 */
function link_bench_search_queries( $url, $context ) {
	$anchors = array_slice( $context['anchors'], 0, 3 );
	$titles  = array_slice( $context['titles'], 0, 2 );
	$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$host    = preg_replace( '/^www\./', '', $host );
	$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
	$words   = str_replace( array( '-', '_' ), ' ', trim( $path, '/' ) );
	$words   = preg_replace( '/\s+/', ' ', $words );

	$parent = isset( $context['parent'] ) ? (string) $context['parent'] : '';
	$tail   = isset( $context['tail'] ) ? trim( (string) $context['tail'] ) : '';

	if ( $parent && $tail ) {
		$site = preg_replace( '#^https?://#i', '', $parent );
		$site = rtrim( (string) $site, '/' );
		$web  = 'site:' . $site . ' ' . $tail;
		if ( $anchors ) {
			$anchor_words = implode( ' ', $anchors );
			if ( false === stripos( $web, $anchor_words ) ) {
				$web .= ' ' . $anchor_words;
			}
		}
		$ai  = 'This link is broken: ' . $url . '.';
		$ai .= ' ' . $parent . ' still loads.';
		$ai .= ' The missing part is "' . $tail . '".';
		if ( $anchors ) {
			$ai .= ' The link text was "' . implode( ' / ', $anchors ) . '".';
		}
		if ( $titles ) {
			$ai .= ' It is on the page "' . implode( ' / ', $titles ) . '".';
		}
		$ai .= ' What is the current URL for that page?';
		return array(
			'web' => $web,
			'ai'  => $ai,
		);
	}

	$web_parts = array();
	if ( $anchors ) {
		$web_parts[] = implode( ' ', $anchors );
	}
	if ( $host ) {
		$web_parts[] = $host;
	}
	if ( $words ) {
		$web_parts[] = $words;
	}
	$web_parts[] = $url;
	if ( $titles ) {
		$web_parts[] = $titles[0];
	}

	$ai = 'This link is broken: ' . $url . '.';
	if ( $anchors ) {
		$ai .= ' The link text was "' . implode( ' / ', $anchors ) . '".';
	}
	if ( $titles ) {
		$ai .= ' It is on the page "' . implode( ' / ', $titles ) . '".';
	}
	if ( ! empty( $context['snippet'] ) ) {
		$ai .= ' Nearby text: "' . $context['snippet'] . '".';
	}
	$ai .= ' What is the current URL for that page?';

	return array(
		'web' => implode( ' ', $web_parts ),
		'ai'  => $ai,
	);
}

/**
 * Replace href values that normalize to the old URL.
 *
 * @param string $html    HTML.
 * @param string $old_url Stored URL.
 * @param string $new_url Replacement URL.
 * @param string $home    Site home URL.
 * @return array{0:string,1:int}
 */
function link_bench_swap_hrefs( $html, $old_url, $new_url, $home ) {
	$count = 0;
	$html  = preg_replace_callback(
		'/<a\b[^>]*\bhref\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)/i',
		function ( $match ) use ( $old_url, $new_url, $home, &$count ) {
			if ( ! preg_match( '/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $match[0], $href ) ) {
				return $match[0];
			}
			$raw = '';
			if ( '' !== $href[1] ) {
				$raw   = $href[1];
				$quote = '"';
			} elseif ( '' !== $href[2] ) {
				$raw   = $href[2];
				$quote = "'";
			} else {
				$raw   = $href[3];
				$quote = '"';
			}
			$normal = link_bench_normalize( $raw, $home );
			if ( ! $normal || $normal[0] !== $old_url ) {
				return $match[0];
			}
			$count++;
			$written = esc_attr( $new_url );
			return preg_replace(
				'/\bhref\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)/i',
				'href=' . $quote . $written . $quote,
				$match[0],
				1
			);
		},
		(string) $html
	);
	if ( ! is_string( $html ) ) {
		return array( '', 0 );
	}
	return array( $html, $count );
}

/**
 * Replace img src and srcset values that normalize to the old URL.
 *
 * @param string $html    HTML.
 * @param string $old_url Stored URL.
 * @param string $new_url Replacement URL.
 * @param string $home    Site home URL.
 * @return array{0:string,1:int}
 */
function link_bench_swap_images( $html, $old_url, $new_url, $home ) {
	$count = 0;
	$next  = preg_replace_callback(
		'/<img\b[^>]*>/i',
		function ( $match ) use ( $old_url, $new_url, $home, &$count ) {
			$tag = link_bench_swap_attr( $match[0], 'src', $old_url, $new_url, $home, $count );
			return link_bench_swap_srcset( $tag, $old_url, $new_url, $home, $count );
		},
		(string) $html
	);
	if ( ! is_string( $next ) ) {
		return array( (string) $html, 0 );
	}
	return array( $next, $count );
}

/**
 * Replace one attribute when its URL matches.
 *
 * @param string $tag     HTML tag.
 * @param string $attr    Attribute name.
 * @param string $old_url Stored URL.
 * @param string $new_url Replacement URL.
 * @param string $home    Site home URL.
 * @param int    $count   Running count.
 * @return string
 */
function link_bench_swap_attr( $tag, $attr, $old_url, $new_url, $home, &$count ) {
	$pattern = '/\b' . preg_quote( $attr, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
	if ( ! preg_match( $pattern, $tag, $found ) ) {
		return $tag;
	}
	$raw   = '';
	$quote = '"';
	if ( preg_match( '/=\s*"([^"]*)"/', $found[0], $quoted ) ) {
		$raw = $quoted[1];
	} elseif ( preg_match( "/=\s*'([^']*)'/", $found[0], $quoted ) ) {
		$raw   = $quoted[1];
		$quote = "'";
	} elseif ( isset( $found[3] ) ) {
		$raw = $found[3];
	}
	$normal = link_bench_normalize( $raw, $home );
	if ( ! $normal || $normal[0] !== $old_url ) {
		return $tag;
	}
	$count++;
	$next = preg_replace(
		$pattern,
		$attr . '=' . $quote . esc_attr( $new_url ) . $quote,
		$tag,
		1
	);
	return is_string( $next ) ? $next : $tag;
}

/**
 * Replace matching URLs inside a srcset list.
 *
 * @param string $tag     HTML tag.
 * @param string $old_url Stored URL.
 * @param string $new_url Replacement URL.
 * @param string $home    Site home URL.
 * @param int    $count   Running count.
 * @return string
 */
function link_bench_swap_srcset( $tag, $old_url, $new_url, $home, &$count ) {
	if ( ! preg_match( '/\bsrcset\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $found ) ) {
		return $tag;
	}
	$list  = '' !== $found[1] ? $found[1] : $found[2];
	$quote = '' !== $found[1] ? '"' : "'";
	$parts = explode( ',', $list );
	$any   = false;
	foreach ( $parts as $index => $part ) {
		$trimmed = trim( $part );
		if ( '' === $trimmed ) {
			continue;
		}
		$bits   = preg_split( '/\s+/', $trimmed );
		$normal = link_bench_normalize( $bits[0], $home );
		if ( ! $normal || $normal[0] !== $old_url ) {
			continue;
		}
		$bits[0]       = $new_url;
		$parts[ $index ] = ' ' . implode( ' ', $bits );
		$count++;
		$any = true;
	}
	if ( ! $any ) {
		return $tag;
	}
	$written = esc_attr( trim( implode( ',', $parts ) ) );
	return preg_replace( '/\bsrcset\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', 'srcset=' . $quote . $written . $quote, $tag, 1 );
}

/**
 * Point one menu item at the new URL.
 *
 * @param int    $item_id Menu item post id.
 * @param string $new_url Absolute URL.
 */
function link_bench_point_menu_item( $item_id, $new_url ) {
	$post_id = url_to_postid( $new_url );
	if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
		update_post_meta( $item_id, '_menu_item_type', 'post_type' );
		update_post_meta( $item_id, '_menu_item_object', get_post_type( $post_id ) );
		update_post_meta( $item_id, '_menu_item_object_id', (string) $post_id );
		update_post_meta( $item_id, '_menu_item_url', '' );
		return;
	}
	update_post_meta( $item_id, '_menu_item_type', 'custom' );
	update_post_meta( $item_id, '_menu_item_object', 'custom' );
	update_post_meta( $item_id, '_menu_item_object_id', '0' );
	update_post_meta( $item_id, '_menu_item_url', $new_url );
}

/**
 * Replace one queued URL in its posts and menus, then check the new address.
 *
 * @param int    $link_id Link id.
 * @param string $raw_url URL or root-relative path.
 * @return array{ok:bool,message:string}
 */
function link_bench_replace_link( $link_id, $raw_url ) {
	$row = link_bench_get_link( $link_id );
	if ( ! $row ) {
		$message = 'That row is gone. Run Check now and try the current list.';
		link_bench_log( 'replace', 'error', '', trim( (string) $raw_url ), 0, $message );
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	$home   = home_url( '/' );
	$normal = link_bench_loose_url( $raw_url, $home );
	if ( ! $normal ) {
		$message = 'Paste a full URL, or a path on this site.';
		link_bench_log( 'replace', 'error', $row->url, trim( (string) $raw_url ), 0, $message );
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}
	$new_url = $normal[0];
	if ( $new_url === $row->url ) {
		$message = 'That URL is the same as the one on this row.';
		link_bench_log( 'replace', 'error', $row->url, $new_url, 0, $message );
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	$places = link_bench_places_for( array( (int) $row->id ) );
	$places = isset( $places[ (int) $row->id ] ) ? $places[ (int) $row->id ] : array();
	$hrefs  = 0;
	$menus  = 0;
	$seen_menu = array();

	foreach ( $places as $place ) {
		if ( 'menu' === $place->source_type ) {
			$term_id = (int) $place->source_id;
			if ( isset( $seen_menu[ $term_id ] ) ) {
				continue;
			}
			$seen_menu[ $term_id ] = true;
			$items = wp_get_nav_menu_items( $term_id );
			if ( ! is_array( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$item_url = link_bench_normalize( $item->url, $home );
				if ( ! $item_url || $item_url[0] !== $row->url ) {
					continue;
				}
				link_bench_point_menu_item( (int) $item->ID, $new_url );
				$menus++;
			}
			continue;
		}

		$post_id = (int) $place->source_id;
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			continue;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			continue;
		}
		$swapped = link_bench_swap_hrefs( $post->post_content, $row->url, $new_url, $home );
		$images  = link_bench_swap_images( $swapped[0], $row->url, $new_url, $home );
		$changed_here = (int) $swapped[1] + (int) $images[1];
		if ( $changed_here < 1 || $images[0] === $post->post_content ) {
			continue;
		}
		wp_save_post_revision( $post_id );
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_content'      => $images[0],
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $post_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		clean_post_cache( $post_id );
		$hrefs += $changed_here;
	}

	$changed = $hrefs + $menus;
	if ( $changed < 1 ) {
		$message = 'Link Bench could not find that address in the listed posts or menus.';
		link_bench_log( 'replace', 'error', $row->url, $new_url, 0, $message );
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	link_bench_discover();
	$fresh = link_bench_link_by_hash( $normal[1] );
	$detail = '';
	if ( $fresh ) {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 60 );
		}
		$result = link_bench_classify( $fresh->url );
		link_bench_save_result( (int) $fresh->id, $result['status'], $result['code'], $result['detail'], $result['final'] );
		$detail = $result['detail'];
	}

	$where = sprintf(
		/* translators: %d: number of hrefs and menu items updated */
		_n( 'Updated %d link.', 'Updated %d links.', $changed, 'link-bench' ),
		$changed
	);
	if ( $detail ) {
		$message = $where . ' ' . $detail;
	} else {
		$message = $where;
	}
	link_bench_log( 'replace', 'ok', $row->url, $new_url, 0, $message );
	return array(
		'ok'      => true,
		'message' => $message,
	);
}

/**
 * Link row by URL hash.
 *
 * @param string $hash md5 of the stored URL.
 * @return object|null
 */
function link_bench_link_by_hash( $hash ) {
	global $wpdb;

	$table = link_bench_links_table();
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE url_hash = %s", $hash ) );
	return $row ? $row : null;
}

/**
 * Accept a host without a scheme, then normalize.
 *
 * @param string $raw  Typed URL, host, or root-relative path.
 * @param string $home Site home URL.
 * @return array{0:string,1:string}|array{}
 */
function link_bench_loose_url( $raw, $home ) {
	$raw = trim( (string) $raw );
	$raw = link_bench_unwrap_url( $raw );
	if ( preg_match( '#^[a-z0-9.-]+\.[a-z]{2,}([/:?\#].*)?$#i', $raw ) ) {
		$raw = 'https://' . $raw;
	}
	return link_bench_normalize( $raw, $home );
}

/**
 * Turn a search-engine tracking link into the page it points at.
 *
 * Google Copy Link uses /url?url= or /url?q=. DuckDuckGo uses uddg.
 * Bing hides the address in a base64 u parameter.
 *
 * @param string $url Pasted or captured URL.
 * @return string
 */
function link_bench_unwrap_url( $url ) {
	$current = trim( (string) $url );
	for ( $hop = 0; $hop < 4; $hop++ ) {
		$next = link_bench_unwrap_url_once( $current );
		if ( '' === $next || $next === $current ) {
			return $current;
		}
		$current = $next;
	}
	return $current;
}

/**
 * One tracking-link unwrap.
 *
 * @param string $url Absolute URL.
 * @return string
 */
function link_bench_unwrap_url_once( $url ) {
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) ) {
		return $url;
	}
	$host  = strtolower( $parts['host'] );
	$path  = isset( $parts['path'] ) ? $parts['path'] : '';
	$query = array();
	if ( ! empty( $parts['query'] ) ) {
		parse_str( $parts['query'], $query );
	}

	$google = (bool) preg_match( '/(^|\.)google\./', $host );
	if ( $google && 0 === strpos( $path, '/url' ) ) {
		foreach ( array( 'url', 'q', 'u' ) as $key ) {
			if ( empty( $query[ $key ] ) || ! is_string( $query[ $key ] ) ) {
				continue;
			}
			$target = trim( $query[ $key ] );
			if ( preg_match( '#^https?://#i', $target ) ) {
				return $target;
			}
		}
	}

	if ( 'duckduckgo.com' === $host || substr( $host, -15 ) === '.duckduckgo.com' ) {
		if ( ! empty( $query['uddg'] ) && is_string( $query['uddg'] ) && preg_match( '#^https?://#i', $query['uddg'] ) ) {
			return $query['uddg'];
		}
	}

	if ( 'bing.com' === $host || substr( $host, -9 ) === '.bing.com' ) {
		if ( ! empty( $query['u'] ) && is_string( $query['u'] ) ) {
			$decoded = link_bench_bing_target( $query['u'] );
			if ( $decoded ) {
				return $decoded;
			}
		}
	}

	return $url;
}

/**
 * Decode Bing's u= tracking value.
 *
 * @param string $value Raw u parameter.
 * @return string
 */
function link_bench_bing_target( $value ) {
	$value = preg_replace( '/^a1/', '', $value );
	$value = strtr( $value, '-_', '+/' );
	$pad   = strlen( $value ) % 4;
	if ( 0 !== $pad ) {
		$value .= str_repeat( '=', 4 - $pad );
	}
	$raw = base64_decode( $value, true );
	if ( ! is_string( $raw ) || ! preg_match( '#^https?://#i', $raw ) ) {
		return '';
	}
	return $raw;
}

/**
 * scheme://host[:port] with no path.
 *
 * @param string $url Absolute URL.
 * @return string
 */
function link_bench_origin( $url ) {
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
		return '';
	}
	$scheme = strtolower( $parts['scheme'] );
	$host   = strtolower( $parts['host'] );
	$port   = '';
	if ( isset( $parts['port'] ) ) {
		$default = ( 'https' === $scheme ) ? 443 : 80;
		if ( (int) $parts['port'] !== $default ) {
			$port = ':' . (int) $parts['port'];
		}
	}
	return $scheme . '://' . $host . $port;
}

/**
 * One request, no second try. Used for previews and parent walks.
 *
 * @param string $url     Absolute URL.
 * @param int    $timeout Seconds.
 * @return array{status:string,code:int,detail:string,final:string,title:string,excerpt:string}
 */
function link_bench_quick_result( $url, $timeout = 8 ) {
	$got = link_bench_follow( $url, $timeout );
	$out = array(
		'status'  => 'broken',
		'code'    => 0,
		'detail'  => 'The host did not answer.',
		'final'   => $url,
		'title'   => '',
		'excerpt' => '',
	);
	if ( ! empty( $got['loop'] ) ) {
		$out['detail'] = 'This URL redirects in a circle.';
		$out['final']  = $got['final'];
		return $out;
	}
	if ( ! empty( $got['transport'] ) ) {
		$out['final'] = $got['final'];
		return $out;
	}

	$code = (int) $got['code'];
	$body = isset( $got['body'] ) ? $got['body'] : '';
	$out['code']    = $code;
	$out['final']   = $got['final'] ? $got['final'] : $url;
	$out['title']   = link_bench_title_from_html( $body );
	$out['excerpt'] = link_bench_excerpt_from_html( $body );

	if ( 404 === $code || 410 === $code ) {
		$out['status'] = 'broken';
		$out['detail'] = 'HTTP ' . $code . '.';
		return $out;
	}
	if ( 401 === $code || 403 === $code || 429 === $code || ( $code >= 200 && $code < 400 && link_bench_bot_wall( $got ) ) ) {
		$out['status'] = 'inconclusive';
		$out['detail'] = 'HTTP ' . $code . '. The host blocked the checker.';
		return $out;
	}
	if ( $code >= 200 && $code < 400 ) {
		$out['status'] = 'ok';
		$out['detail'] = 'HTTP ' . $code . '.';
		return $out;
	}
	if ( $code >= 500 ) {
		$out['status'] = 'broken';
		$out['detail'] = 'HTTP ' . $code . '.';
		return $out;
	}
	$out['status'] = 'inconclusive';
	$out['detail'] = $code ? 'HTTP ' . $code . '.' : 'The host did not answer.';
	return $out;
}

/**
 * Page title.
 *
 * @param string $html HTML.
 * @return string
 */
function link_bench_title_from_html( $html ) {
	if ( ! preg_match( '/<title[^>]*>(.*?)<\/title>/is', (string) $html, $match ) ) {
		return '';
	}
	return mb_substr( link_bench_plain( $match[1] ), 0, 180 );
}

/**
 * Readable text from a response body.
 *
 * @param string $html HTML.
 * @return string
 */
function link_bench_excerpt_from_html( $html, $limit = 500 ) {
	$html  = preg_replace( '/<script\b[^>]*>.*?<\/script>/is', ' ', (string) $html );
	$html  = preg_replace( '/<style\b[^>]*>.*?<\/style>/is', ' ', (string) $html );
	$text  = link_bench_plain( $html );
	$limit = max( 40, (int) $limit );
	if ( strlen( $text ) > $limit ) {
		$text = substr( $text, 0, $limit - 3 ) . '...';
	}
	return $text;
}

/**
 * One meta content value. Attribute is name or property.
 *
 * @param string $html  HTML.
 * @param string $attr  name or property.
 * @param string $value Attribute value to match.
 * @return string
 */
function link_bench_meta_value( $html, $attr, $value ) {
	if ( ! preg_match_all( '/<meta\b[^>]*>/i', (string) $html, $tags ) ) {
		return '';
	}
	$wanted = strtolower( $value );
	foreach ( $tags[0] as $tag ) {
		if ( ! preg_match( '/\b' . preg_quote( $attr, '/' ) . '\s*=\s*(["\'])([^"\']*)\1/i', $tag, $key ) ) {
			continue;
		}
		if ( strtolower( $key[2] ) !== $wanted ) {
			continue;
		}
		if ( ! preg_match( '/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $content ) ) {
			continue;
		}
		return mb_substr( link_bench_plain( $content[2] ), 0, 240 );
	}
	return '';
}

/**
 * Title, description, site name, and first heading from a response body.
 *
 * @param string $html HTML.
 * @return array{title:string,description:string,site:string,heading:string}
 */
function link_bench_page_meta( $html ) {
	$heading = '';
	if ( preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', (string) $html, $match ) ) {
		$heading = mb_substr( link_bench_plain( $match[1] ), 0, 180 );
	}
	$site = link_bench_meta_value( $html, 'property', 'og:site_name' );
	if ( '' === $site ) {
		$site = link_bench_meta_value( $html, 'name', 'application-name' );
	}
	return array(
		'title'       => link_bench_title_from_html( $html ),
		'description' => link_bench_meta_value( $html, 'name', 'description' ),
		'site'        => $site,
		'heading'     => $heading,
	);
}

/**
 * Headers that name a firewall, a login, or a rate limit.
 *
 * @param array $headers Lowercase header map.
 * @return array<int,array{name:string,value:string}>
 */
function link_bench_public_headers( $headers ) {
	$keep = array( 'content-type', 'server', 'cf-ray', 'cf-mitigated', 'location', 'www-authenticate', 'retry-after' );
	$out  = array();
	foreach ( $keep as $name ) {
		if ( empty( $headers[ $name ] ) ) {
			continue;
		}
		$out[] = array(
			'name'  => $name,
			'value' => mb_substr( (string) $headers[ $name ], 0, 180 ),
		);
	}
	return $out;
}

/**
 * One sentence for the response this server just received.
 *
 * @param array $got Follow result.
 * @return string
 */
function link_bench_refusal_reason( $got ) {
	if ( ! empty( $got['loop'] ) ) {
		return 'The address kept redirecting to a URL the checker had already requested.';
	}
	if ( ! empty( $got['transport'] ) ) {
		$error = ! empty( $got['error'] ) ? $got['error'] : 'The host did not answer.';
		return 'The host did not answer. ' . $error;
	}
	$code = (int) $got['code'];
	if ( 404 === $code ) {
		return 'The server answered 404. It has no page at the final address.';
	}
	if ( 410 === $code ) {
		return 'The server answered 410. That page was removed on purpose.';
	}
	if ( 401 === $code ) {
		return 'The server answered 401. It wants a login. The checker has no session.';
	}
	if ( 403 === $code ) {
		return 'The server answered 403. It found the request and refused to send the page. If this address opens in your browser, the site is blocking this server.';
	}
	if ( 429 === $code ) {
		return 'The server answered 429. It is limiting requests. The page may be fine a minute later.';
	}
	if ( $code >= 200 && $code < 400 && link_bench_bot_wall( $got ) ) {
		return 'The server answered ' . $code . ', but the body is a challenge or almost empty. That is a block, not the article.';
	}
	if ( $code >= 200 && $code < 400 ) {
		return 'The server answered ' . $code . ' and sent a page. The title and heading below are what came back.';
	}
	if ( $code >= 500 ) {
		return 'The server answered ' . $code . '. The site failed this request.';
	}
	if ( $code >= 300 ) {
		return 'The server answered ' . $code . ' and did not send a page.';
	}
	return 'The host did not answer.';
}

/**
 * Fetch the stored URL and read identity plus the refusal.
 *
 * @param string $url Stored URL.
 * @return array{code:int,final:string,why:string,title:string,description:string,site:string,heading:string,headers:array,excerpt:string}
 */
function link_bench_server_report( $url ) {
	$got  = link_bench_follow( $url, 10 );
	$body = isset( $got['body'] ) ? $got['body'] : '';
	$meta = link_bench_page_meta( $body );
	return array(
		'code'        => (int) $got['code'],
		'final'       => ! empty( $got['final'] ) ? $got['final'] : $url,
		'why'         => link_bench_refusal_reason( $got ),
		'title'       => $meta['title'],
		'description' => $meta['description'],
		'site'        => $meta['site'],
		'heading'     => $meta['heading'],
		'headers'     => link_bench_public_headers( isset( $got['headers'] ) ? $got['headers'] : array() ),
		'excerpt'     => link_bench_excerpt_from_html( $body, 700 ),
	);
}

/**
 * Path guesses for a moved child page. .html becomes a trailing slash.
 *
 * @param string $old_url Stored URL.
 * @return string[] Paths beginning with /.
 */
function link_bench_candidate_paths( $old_url ) {
	$path  = (string) wp_parse_url( $old_url, PHP_URL_PATH );
	$query = (string) wp_parse_url( $old_url, PHP_URL_QUERY );
	if ( '' === $path ) {
		$path = '/';
	}
	$stripped = preg_replace( '#/(index)\.(html?|php)$#i', '/', $path );
	$stripped = preg_replace( '#\.(html?|php)$#i', '', (string) $stripped );
	$stripped = rtrim( (string) $stripped, '/' );
	$slash    = ( '' === $stripped ) ? '/' : $stripped . '/';

	$paths = array( $slash, $path );
	if ( '' !== $stripped ) {
		$paths[] = $stripped;
	}
	$out = array();
	foreach ( $paths as $one ) {
		if ( '' === $one ) {
			$one = '/';
		}
		if ( '/' !== $one[0] ) {
			$one = '/' . $one;
		}
		if ( '' !== $query && false === strpos( $one, '?' ) ) {
			$one .= '?' . $query;
		}
		$out[ $one ] = $one;
	}
	return array_values( $out );
}

/**
 * Try child paths on a new origin and keep the first one that loads.
 *
 * @param string $old_url Stored URL.
 * @param string $origin  scheme://host from a replacement that already loaded.
 * @return array{url:string,status:string,code:int,detail:string,title:string}
 */
function link_bench_best_child( $old_url, $origin ) {
	$origin = link_bench_origin( $origin );
	$paths  = link_bench_candidate_paths( $old_url );
	$first  = null;
	foreach ( $paths as $path ) {
		$candidate = rtrim( $origin, '/' ) . $path;
		$result    = link_bench_quick_result( $candidate, 8 );
		$packed    = array(
			'url'    => $candidate,
			'status' => $result['status'],
			'code'   => $result['code'],
			'detail' => $result['detail'],
			'title'  => $result['title'],
		);
		if ( null === $first ) {
			$first = $packed;
		}
		if ( 'ok' === $result['status'] ) {
			$packed['url'] = $result['final'] ? $result['final'] : $candidate;
			return $packed;
		}
	}
	if ( null === $first ) {
		return array(
			'url'    => $origin . '/',
			'status' => 'broken',
			'code'   => 0,
			'detail' => 'The host did not answer.',
			'title'  => '',
		);
	}
	return $first;
}

/**
 * Drop path segments until a parent answers.
 *
 * @param string $url Broken URL.
 * @return array{parent:string,tail:string,parent_status:string}
 */
function link_bench_deepest_parent( $url ) {
	$parts = wp_parse_url( $url );
	$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
	$segs  = array_values( array_filter( explode( '/', trim( (string) $path, '/' ) ), 'strlen' ) );
	$empty = array(
		'parent'        => '',
		'tail'          => '',
		'parent_status' => '',
		'steps'         => array(),
	);
	if ( ! $segs || empty( $parts['host'] ) ) {
		return $empty;
	}
	$origin = link_bench_origin( $url );
	$steps  = array();
	for ( $len = count( $segs ) - 1; $len >= 0; $len-- ) {
		$prefix    = array_slice( $segs, 0, $len );
		$drop      = array_slice( $segs, $len );
		$candidate = $origin . ( $prefix ? '/' . implode( '/', $prefix ) . '/' : '/' );
		$result    = link_bench_quick_result( $candidate, 6 );
		$steps[]   = array(
			'url'    => $candidate,
			'status' => $result['status'],
			'detail' => $result['detail'],
			'final'  => $result['final'] ? $result['final'] : $candidate,
		);
		if ( 'ok' !== $result['status'] ) {
			continue;
		}
		$words  = str_replace( array( '-', '_' ), ' ', implode( ' ', $drop ) );
		$words  = preg_replace( '/\s+/', ' ', $words );
		$parent = $result['final'] ? $result['final'] : $candidate;
		$same   = strtolower( (string) wp_parse_url( $parent, PHP_URL_HOST ) ) === strtolower( (string) $parts['host'] );
		if ( ! $same ) {
			$parent = $candidate;
		}
		return array(
			'parent'        => $parent,
			'tail'          => trim( (string) $words ),
			'parent_status' => 'ok',
			'steps'         => $steps,
		);
	}
	$words = str_replace( array( '-', '_' ), ' ', implode( ' ', $segs ) );
	return array(
		'parent'        => '',
		'tail'          => trim( preg_replace( '/\s+/', ' ', $words ) ),
		'parent_status' => 'broken',
		'steps'         => $steps,
	);
}

/**
 * Store the parent walk on a link row.
 *
 * @param int    $id     Link id.
 * @param string $parent Deepest URL that loaded, or empty.
 * @param string $tail   Words from the path that did not load.
 */
function link_bench_save_parent( $id, $parent, $tail, $steps ) {
	global $wpdb;

	$wpdb->update(
		link_bench_links_table(),
		array(
			'valid_parent' => $parent,
			'tail_words'   => mb_substr( $tail, 0, 250 ),
			'parent_log'   => wp_json_encode( array_values( $steps ) ),
		),
		array( 'id' => (int) $id ),
		array( '%s', '%s', '%s' ),
		array( '%d' )
	);
}

/**
 * Ajax nonce and capability gate.
 */
function link_bench_ajax_guard() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'You cannot check links.' ), 403 );
	}
	check_ajax_referer( 'link_bench_ajax' );
}

/**
 * Check the URL typed into a row.
 */
function link_bench_ajax_probe() {
	link_bench_ajax_guard();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 30 );
	}
	$raw    = isset( $_POST['url'] ) ? (string) wp_unslash( $_POST['url'] ) : '';
	$normal = link_bench_loose_url( $raw, home_url( '/' ) );
	if ( ! $normal ) {
		wp_send_json_error( array( 'message' => 'Paste a full URL, or a path on this site.' ) );
	}
	$result = link_bench_quick_result( $normal[0], 8 );
	$shown  = $normal[0];
	if ( 'ok' === $result['status'] && ! empty( $result['final'] ) ) {
		$shown = $result['final'];
	}
	wp_send_json_success(
		array(
			'url'    => $shown,
			'status' => $result['status'],
			'code'   => $result['code'],
			'detail' => $result['detail'],
			'title'  => $result['title'],
		)
	);
}
add_action( 'wp_ajax_link_bench_probe', 'link_bench_ajax_probe' );

/**
 * Preview payload: status, title, and readable text.
 */
function link_bench_ajax_preview() {
	link_bench_ajax_guard();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 30 );
	}
	$raw    = isset( $_POST['url'] ) ? (string) wp_unslash( $_POST['url'] ) : '';
	$normal = link_bench_loose_url( $raw, home_url( '/' ) );
	if ( ! $normal ) {
		wp_send_json_error( array( 'message' => 'Paste a full URL, or a path on this site.' ) );
	}
	$result = link_bench_quick_result( $normal[0], 8 );
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_link_bench_preview', 'link_bench_ajax_preview' );

/**
 * What this server received for a stored URL.
 */
function link_bench_ajax_server() {
	link_bench_ajax_guard();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 30 );
	}
	$id  = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
	$row = link_bench_get_link( $id );
	if ( ! $row ) {
		wp_send_json_error( array( 'message' => 'That row is gone.' ) );
	}
	wp_send_json_success( link_bench_server_report( $row->url ) );
}
add_action( 'wp_ajax_link_bench_server', 'link_bench_ajax_server' );

/**
 * Find the longest parent that still loads.
 */
function link_bench_ajax_parent() {
	link_bench_ajax_guard();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 60 );
	}
	$id  = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
	$row = link_bench_get_link( $id );
	if ( ! $row ) {
		wp_send_json_error( array( 'message' => 'That row is gone.' ) );
	}
	$cached = isset( $row->parent_log ) ? $row->parent_log : null;
	if ( is_string( $cached ) && '' !== $cached ) {
		$steps = json_decode( $cached, true );
		$found = array(
			'parent'        => (string) $row->valid_parent,
			'tail'          => (string) $row->tail_words,
			'parent_status' => $row->valid_parent ? 'ok' : 'broken',
			'steps'         => is_array( $steps ) ? $steps : array(),
		);
	} else {
		$found = link_bench_deepest_parent( $row->url );
		link_bench_save_parent( $id, $found['parent'], $found['tail'], $found['steps'] );
	}
	$places  = link_bench_places_for( array( $id ) );
	$plist   = isset( $places[ $id ] ) ? $places[ $id ] : array();
	$context = link_bench_link_context( $row->url, $plist );
	$context['parent'] = $found['parent'];
	$context['tail']   = $found['tail'];
	$queries = link_bench_search_queries( $row->url, $context );
	wp_send_json_success(
		array(
			'parent'        => $found['parent'],
			'tail'          => $found['tail'],
			'parent_status' => $found['parent_status'],
			'steps'         => $found['steps'],
			'web'           => $queries['web'],
			'ai'            => $queries['ai'],
		)
	);
}
add_action( 'wp_ajax_link_bench_parent', 'link_bench_ajax_parent' );

/**
 * True when the candidate is this URL with one or more path segments removed.
 *
 * @param string $broken    Stored URL.
 * @param string $candidate Shorter URL.
 * @return bool
 */
function link_bench_is_shorter_url( $broken, $candidate ) {
	$broken_host = strtolower( (string) wp_parse_url( $broken, PHP_URL_HOST ) );
	$cand_host   = strtolower( (string) wp_parse_url( $candidate, PHP_URL_HOST ) );
	if ( '' === $broken_host || $broken_host !== $cand_host ) {
		return false;
	}
	$full = trim( (string) wp_parse_url( $broken, PHP_URL_PATH ), '/' );
	$short = trim( (string) wp_parse_url( $candidate, PHP_URL_PATH ), '/' );
	if ( $short === $full ) {
		return false;
	}
	if ( '' === $short ) {
		return true;
	}
	return 0 === strpos( $full, $short . '/' );
}

/**
 * Words from the path segments below a shorter URL.
 *
 * @param string $broken    Stored URL.
 * @param string $shorter   Parent that was requested.
 * @return string
 */
function link_bench_tail_words( $broken, $shorter ) {
	$full  = array_values( array_filter( explode( '/', trim( (string) wp_parse_url( $broken, PHP_URL_PATH ), '/' ) ), 'strlen' ) );
	$short = array_values( array_filter( explode( '/', trim( (string) wp_parse_url( $shorter, PHP_URL_PATH ), '/' ) ), 'strlen' ) );
	$drop  = array_slice( $full, count( $short ) );
	$words = str_replace( array( '-', '_' ), ' ', implode( ' ', $drop ) );
	return trim( (string) preg_replace( '/\s+/', ' ', $words ) );
}

/**
 * Store a parent walk the screen already displayed.
 */
function link_bench_ajax_parent_save() {
	link_bench_ajax_guard();
	$id  = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
	$row = link_bench_get_link( $id );
	if ( ! $row ) {
		wp_send_json_error( array( 'message' => 'That row is gone.' ) );
	}
	$raw   = isset( $_POST['steps'] ) ? json_decode( wp_unslash( $_POST['steps'] ), true ) : array();
	$steps = array();
	if ( is_array( $raw ) ) {
		foreach ( $raw as $step ) {
			if ( empty( $step['url'] ) || ! is_string( $step['url'] ) ) {
				continue;
			}
			if ( ! link_bench_is_shorter_url( $row->url, $step['url'] ) ) {
				continue;
			}
			$status = isset( $step['status'] ) ? $step['status'] : 'broken';
			if ( ! in_array( $status, array( 'ok', 'broken', 'inconclusive' ), true ) ) {
				$status = 'broken';
			}
			$final = isset( $step['final'] ) && is_string( $step['final'] ) ? $step['final'] : $step['url'];
			$steps[] = array(
				'url'    => esc_url_raw( $step['url'] ),
				'status' => $status,
				'detail' => isset( $step['detail'] ) ? sanitize_text_field( $step['detail'] ) : '',
				'final'  => esc_url_raw( $final ),
			);
		}
	}

	$parent = '';
	$tail   = link_bench_tail_words( $row->url, link_bench_origin( $row->url ) . '/' );
	foreach ( $steps as $step ) {
		if ( 'ok' !== $step['status'] ) {
			continue;
		}
		$final  = $step['final'] ? $step['final'] : $step['url'];
		$same   = strtolower( (string) wp_parse_url( $final, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $row->url, PHP_URL_HOST ) );
		$parent = $same ? $final : $step['url'];
		$tail   = link_bench_tail_words( $row->url, $step['url'] );
		break;
	}
	link_bench_save_parent( $id, $parent, $tail, $steps );

	$places  = link_bench_places_for( array( $id ) );
	$plist   = isset( $places[ $id ] ) ? $places[ $id ] : array();
	$context = link_bench_link_context( $row->url, $plist );
	$context['parent'] = $parent;
	$context['tail']   = $tail;
	$queries = link_bench_search_queries( $row->url, $context );
	wp_send_json_success(
		array(
			'parent' => $parent,
			'tail'   => $tail,
			'steps'  => $steps,
			'web'    => $queries['web'],
			'ai'     => $queries['ai'],
		)
	);
}
add_action( 'wp_ajax_link_bench_parent_save', 'link_bench_ajax_parent_save' );

/**
 * Place a child path on an origin that already loaded.
 */
function link_bench_ajax_child() {
	link_bench_ajax_guard();
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 40 );
	}
	$old    = isset( $_POST['old_url'] ) ? (string) wp_unslash( $_POST['old_url'] ) : '';
	$origin = isset( $_POST['origin'] ) ? (string) wp_unslash( $_POST['origin'] ) : '';
	$old_n  = link_bench_loose_url( $old, home_url( '/' ) );
	$new_n  = link_bench_loose_url( $origin, home_url( '/' ) );
	if ( ! $old_n || ! $new_n ) {
		wp_send_json_error( array( 'message' => 'Paste a full URL, or a path on this site.' ) );
	}
	wp_send_json_success( link_bench_best_child( $old_n[0], link_bench_origin( $new_n[0] ) ) );
}
add_action( 'wp_ajax_link_bench_child', 'link_bench_ajax_child' );
