<?php
/**
 * Link Bench — request URLs and classify them.
 *
 * Purpose: Browser-like GET. 404 is broken. 403 and bot walls are inconclusive.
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
 * Browser user agent so a normal page is not refused for looking like a bot.
 *
 * @return string
 */
function link_bench_user_agent() {
	return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
}

/**
 * Lowercase header map.
 *
 * @param mixed $headers Header bag.
 * @return array<string,string>
 */
function link_bench_header_map( $headers ) {
	if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
		$headers = $headers->getAll();
	}
	$map = array();
	foreach ( (array) $headers as $name => $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		}
		$map[ strtolower( (string) $name ) ] = trim( (string) $value );
	}
	return $map;
}

/**
 * True for an IP in a private or loopback range.
 *
 * @param string $ip IP address.
 * @return bool
 */
function link_bench_ip_is_private( $ip ) {
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/**
 * Public A records from Cloudflare DNS.
 *
 * House DNS sends some of Doug's own hostnames to the LAN proxy. A parent
 * check has to use the address the rest of the internet uses.
 *
 * @param string $host Hostname.
 * @return string[]
 */
function link_bench_public_ips( $host ) {
	static $cache = array();

	$key = strtolower( $host );
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	$cache[ $key ] = array();
	$response = wp_remote_get(
		'https://cloudflare-dns.com/dns-query?name=' . rawurlencode( $host ) . '&type=A',
		array(
			'timeout'            => 4,
			'headers'            => array( 'Accept' => 'application/dns-json' ),
			'reject_unsafe_urls' => true,
		)
	);
	if ( is_wp_error( $response ) ) {
		return $cache[ $key ];
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $data['Answer'] ) || ! is_array( $data['Answer'] ) ) {
		return $cache[ $key ];
	}
	foreach ( $data['Answer'] as $answer ) {
		if ( empty( $answer['data'] ) ) {
			continue;
		}
		$ip = $answer['data'];
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$cache[ $key ][] = $ip;
		}
	}
	return $cache[ $key ];
}

/**
 * One GET with no redirect follow.
 *
 * @param string $url     Absolute URL.
 * @param int    $timeout Seconds to wait.
 * @return array{ok:bool,code:int,headers:array,body:string,error:string}
 */
function link_bench_http_get( $url, $timeout = 10 ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $host || link_bench_ip_is_private( $host ) ) {
		return array(
			'ok'      => false,
			'code'    => 0,
			'headers' => array(),
			'body'    => '',
			'error'   => 'A valid URL was not provided.',
		);
	}

	$system = gethostbyname( $host );
	$resolve = array();
	if ( $system === $host || link_bench_ip_is_private( $system ) ) {
		$ips = link_bench_public_ips( $host );
		if ( $ips ) {
			$resolve[] = $host . ':443:' . $ips[0];
			$resolve[] = $host . ':80:' . $ips[0];
		}
	}
	$pin = null;
	if ( $resolve ) {
		$pin = function ( $handle ) use ( $resolve ) {
			if ( is_resource( $handle ) || is_object( $handle ) ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, $resolve );
			}
		};
		add_action( 'http_api_curl', $pin );
	}

	$response = wp_remote_get(
		$url,
		array(
			'timeout'             => max( 2, (int) $timeout ),
			'redirection'         => 0,
			'limit_response_size' => 65536,
			'user-agent'          => link_bench_user_agent(),
			'cookies'             => array(),
			'sslverify'           => true,
			'reject_unsafe_urls'  => false,
		)
	);
	if ( $pin ) {
		remove_action( 'http_api_curl', $pin );
	}
	if ( is_wp_error( $response ) ) {
		return array(
			'ok'      => false,
			'code'    => 0,
			'headers' => array(),
			'body'    => '',
			'error'   => $response->get_error_message(),
		);
	}
	return array(
		'ok'      => true,
		'code'    => (int) wp_remote_retrieve_response_code( $response ),
		'headers' => link_bench_header_map( wp_remote_retrieve_headers( $response ) ),
		'body'    => (string) wp_remote_retrieve_body( $response ),
		'error'   => '',
	);
}

/**
 * Resolve a redirect target.
 *
 * @param string $base Current URL.
 * @param string $location Location header.
 * @return string
 */
function link_bench_resolve_location( $base, $location ) {
	$location = trim( $location );
	if ( '' === $location ) {
		return '';
	}
	if ( preg_match( '#^https?://#i', $location ) ) {
		return $location;
	}
	$parts  = wp_parse_url( $base );
	$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
	$host   = isset( $parts['host'] ) ? $parts['host'] : '';
	if ( '' === $host ) {
		return '';
	}
	$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	if ( 0 === strpos( $location, '//' ) ) {
		return $scheme . ':' . $location;
	}
	if ( '/' === $location[0] ) {
		return $scheme . '://' . $host . $port . $location;
	}
	$path = isset( $parts['path'] ) ? $parts['path'] : '/';
	$dir  = preg_replace( '#/[^/]*$#', '/', $path );
	return $scheme . '://' . $host . $port . $dir . $location;
}

/**
 * Follow up to five redirects.
 *
 * @param string $url     Start URL.
 * @param int    $timeout Seconds for each hop.
 * @return array{transport:bool,loop:bool,code:int,headers:array,body:string,error:string,final:string}
 */
function link_bench_follow( $url, $timeout = 10 ) {
	$current = $url;
	$seen    = array();
	$empty   = array(
		'transport' => false,
		'loop'      => false,
		'code'      => 0,
		'headers'   => array(),
		'body'      => '',
		'error'     => '',
		'final'     => $url,
	);

	for ( $hop = 0; $hop < 6; $hop++ ) {
		$key = strtolower( $current );
		if ( isset( $seen[ $key ] ) ) {
			$empty['loop']  = true;
			$empty['error'] = 'This URL redirects in a circle.';
			$empty['final'] = $current;
			return $empty;
		}
		$seen[ $key ] = true;
		$got          = link_bench_http_get( $current, $timeout );
		if ( ! $got['ok'] ) {
			$empty['transport'] = true;
			$empty['error']     = $got['error'] ? $got['error'] : 'The request failed.';
			$empty['final']     = $current;
			return $empty;
		}
		$code = $got['code'];
		if ( $code >= 300 && $code < 400 ) {
			$location = isset( $got['headers']['location'] ) ? $got['headers']['location'] : '';
			$next     = link_bench_resolve_location( $current, $location );
			if ( '' === $next ) {
				return array(
					'transport' => false,
					'loop'      => false,
					'code'      => $code,
					'headers'   => $got['headers'],
					'body'      => $got['body'],
					'error'     => '',
					'final'     => $current,
				);
			}
			$current = $next;
			continue;
		}
		return array(
			'transport' => false,
			'loop'      => false,
			'code'      => $code,
			'headers'   => $got['headers'],
			'body'      => $got['body'],
			'error'     => '',
			'final'     => $current,
		);
	}

	$empty['loop']  = true;
	$empty['error'] = 'This URL redirects in a circle.';
	$empty['final'] = $current;
	return $empty;
}

/**
 * A 200 that is really a bot wall or an empty block page.
 *
 * @param array $got Follow result.
 * @return bool
 */
function link_bench_bot_wall( $got ) {
	if ( ! empty( $got['headers']['cf-mitigated'] ) ) {
		return true;
	}
	$body = isset( $got['body'] ) ? $got['body'] : '';
	if ( strlen( $body ) < 40 ) {
		return true;
	}
	$lower = strtolower( $body );
	if ( false !== strpos( $lower, 'cf-browser-verification' ) ) {
		return true;
	}
	if ( false !== strpos( $lower, 'just a moment' ) && false !== strpos( $lower, 'cloudflare' ) ) {
		return true;
	}
	return false;
}

/**
 * Classify one URL. Transport failures and 5xx responses get a second try.
 *
 * @param string $url Absolute URL.
 * @return array{status:string,code:int,detail:string,final:string}
 */
function link_bench_classify( $url ) {
	$got = link_bench_follow( $url );
	if ( $got['loop'] ) {
		return array(
			'status' => 'broken',
			'code'   => 0,
			'detail' => $got['error'],
			'final'  => '',
		);
	}
	if ( $got['transport'] ) {
		$got = link_bench_follow( $url );
		if ( $got['transport'] || $got['loop'] ) {
			return array(
				'status' => 'broken',
				'code'   => 0,
				'detail' => 'The host did not answer after a second try.',
				'final'  => '',
			);
		}
	}

	$code = (int) $got['code'];
	if ( $code >= 500 ) {
		$again = link_bench_follow( $url );
		if ( ! $again['transport'] && ! $again['loop'] && (int) $again['code'] < 500 && (int) $again['code'] >= 200 ) {
			$got  = $again;
			$code = (int) $got['code'];
		} else {
			$shown = $code ? $code : (int) $again['code'];
			return array(
				'status' => 'broken',
				'code'   => $shown,
				'detail' => 'HTTP ' . $shown . ' after a second try.',
				'final'  => '',
			);
		}
	}

	if ( 404 === $code || 410 === $code ) {
		return array(
			'status' => 'broken',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '.',
			'final'  => '',
		);
	}
	if ( 401 === $code || 403 === $code || 429 === $code ) {
		return array(
			'status' => 'inconclusive',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '. The host blocked the checker. This is not marked broken.',
			'final'  => '',
		);
	}
	if ( $code >= 200 && $code < 400 ) {
		if ( link_bench_bot_wall( $got ) ) {
			return array(
				'status' => 'inconclusive',
				'code'   => $code,
				'detail' => 'The response looks like a bot wall. This is not marked broken.',
				'final'  => '',
			);
		}
		$final = isset( $got['final'] ) ? (string) $got['final'] : $url;
		if ( link_bench_address_moved( $url, $final ) ) {
			return array(
				'status' => 'redirect',
				'code'   => $code,
				'detail' => 'This address redirects.',
				'final'  => $final,
			);
		}
		return array(
			'status' => 'ok',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '.',
			'final'  => '',
		);
	}

	return array(
		'status' => 'inconclusive',
		'code'   => $code,
		'detail' => 'HTTP ' . $code . '. This is not marked broken.',
		'final'  => '',
	);
}

/**
 * True when the landing address is a different page than the one stored.
 *
 * A scheme change or a trailing slash is the same page.
 *
 * @param string $start Stored URL.
 * @param string $final URL after redirects.
 * @return bool
 */
function link_bench_address_moved( $start, $final ) {
	return link_bench_address_key( $start ) !== link_bench_address_key( $final );
}

/**
 * Host, path, and query. Scheme and a trailing slash do not count.
 *
 * @param string $url Absolute URL.
 * @return string
 */
function link_bench_address_key( $url ) {
	$normal = link_bench_normalize( $url, home_url( '/' ) );
	$parts  = wp_parse_url( $normal ? $normal[0] : $url );
	if ( empty( $parts['host'] ) ) {
		return strtolower( (string) $url );
	}
	$path = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
	$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
	return strtolower( $parts['host'] ) . $path . $query;
}

/**
 * Check one batch. Pauses between requests.
 *
 * @return int How many URLs were checked.
 */
function link_bench_check_batch() {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 180 );
	}
	$rows = link_bench_next_batch( LINK_BENCH_BATCH );
	if ( ! $rows ) {
		return 0;
	}
	$checked = 0;
	$last    = '';
	foreach ( $rows as $row ) {
		$host = strtolower( (string) wp_parse_url( $row->url, PHP_URL_HOST ) );
		if ( link_bench_host_skipped( $host ) ) {
			continue;
		}
		if ( '' !== $last ) {
			usleep( $host === $last ? 800000 : 400000 );
		}
		$last = $host;
		$result = link_bench_classify( $row->url );
		link_bench_save_result( (int) $row->id, $result['status'], $result['code'], $result['detail'], $result['final'] );
		$checked++;
	}
	return $checked;
}

/**
 * Mail the admin once for each URL that has newly become broken.
 *
 * @return int How many URLs were included.
 */
function link_bench_notify() {
	return link_bench_send_broken_mail( link_bench_unmailed_broken() );
}

/**
 * Mail the broken-link report for the given rows.
 *
 * @param array $rows Broken rows.
 * @return int Mailed count. 0 when there is nothing to send. -1 when mail fails.
 */
function link_bench_send_broken_mail( $rows ) {
	if ( ! $rows ) {
		return 0;
	}
	$to = sanitize_email( (string) get_option( 'admin_email' ) );
	if ( ! is_email( $to ) ) {
		return -1;
	}
	$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$host  = $host ? $host : 'this site';
	$ids   = array();
	$shown = array();
	foreach ( $rows as $row ) {
		$ids[] = (int) $row->id;
		if ( count( $shown ) < 40 ) {
			$shown[] = $row;
		}
	}
	$extra   = count( $rows ) - count( $shown );
	$screen  = admin_url( 'tools.php?page=link-bench' );
	$mail    = link_bench_broken_mail( $shown, $host, $extra, $screen );
	$count   = count( $rows );
	$subject = sprintf(
		'Link Bench: %1$d broken %2$s on %3$s',
		$count,
		1 === $count ? 'link' : 'links',
		$host
	);
	link_bench_mail_alt_store( $mail['plain'] );
	add_filter( 'wp_mail_content_type', 'link_bench_mail_html_type' );
	add_action( 'phpmailer_init', 'link_bench_mail_alt' );
	$sent = wp_mail( $to, $subject, $mail['html'] );
	remove_filter( 'wp_mail_content_type', 'link_bench_mail_html_type' );
	remove_action( 'phpmailer_init', 'link_bench_mail_alt' );
	link_bench_mail_alt_store( '' );
	if ( ! $sent ) {
		return -1;
	}
	link_bench_mark_mailed( $ids );
	return $count;
}

/**
 * HTML content type for the broken-link mail only.
 *
 * @return string
 */
function link_bench_mail_html_type() {
	return 'text/html';
}

/**
 * Hold the plain-text part for the message being sent.
 *
 * @param string|null $set Replacement text, or null to read.
 * @return string
 */
function link_bench_mail_alt_store( $set = null ) {
	static $alt = '';
	if ( null !== $set ) {
		$alt = (string) $set;
	}
	return $alt;
}

/**
 * Attach the plain-text part so clients that skip HTML still have the list.
 *
 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer.
 */
function link_bench_mail_alt( $phpmailer ) {
	$alt = link_bench_mail_alt_store();
	if ( '' !== $alt ) {
		$phpmailer->AltBody = $alt;
	}
}

/**
 * HTML and plain copies of the broken-link mail.
 *
 * @param array  $rows   Rows to show. At most 40.
 * @param string $host   Site host.
 * @param int    $extra  Broken rows left off this mail.
 * @param string $screen Link Bench admin URL.
 * @return array{html:string,plain:string}
 */
function link_bench_broken_mail( $rows, $host, $extra, $screen ) {
	$ids = array();
	foreach ( $rows as $row ) {
		$ids[] = (int) $row->id;
	}
	$places = link_bench_places_for( $ids );
	$count  = count( $rows ) + (int) $extra;
	$intro  = sprintf(
		'Link Bench checked %1$s. %2$s failed.',
		$host,
		sprintf( 1 === $count ? '%d address' : '%d addresses', $count )
	);

	$html  = '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f6f3ef;">';
	$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f3ef;"><tr><td align="center" style="padding:24px 12px;">';
	$html .= '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:640px;max-width:640px;background:#ffffff;border-radius:12px;">';
	$html .= '<tr><td style="background:#3c5460;padding:22px 24px 18px;font-family:Arial,Helvetica,sans-serif;">';
	$html .= '<div style="font-size:12px;font-weight:700;letter-spacing:0.08em;color:#fc8400;">LINK BENCH</div>';
	$html .= '<div style="font-size:28px;line-height:1.2;font-weight:700;color:#ffffff;margin-top:6px;">' . esc_html( sprintf( 1 === $count ? '%d broken link' : '%d broken links', $count ) ) . '</div>';
	$html .= '<div style="font-size:15px;color:#d7e0e6;margin-top:4px;">' . esc_html( $host ) . '</div>';
	$html .= '</td></tr>';
	$html .= '<tr><td style="height:5px;background:#fc8400;font-size:0;line-height:0;">&nbsp;</td></tr>';
	$html .= '<tr><td style="padding:18px 24px 8px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.45;color:#3c5460;">' . esc_html( $intro ) . ' Under each address: the code, the page it sits on, and the time of the check.</td></tr>';

	$plain   = array();
	$plain[] = sprintf( 1 === $count ? '%d broken link on %s' : '%d broken links on %s', $count, $host );
	$plain[] = $intro;
	$plain[] = '';

	foreach ( $rows as $row ) {
		$code  = (int) $row->http_code;
		$badge = $code > 0 ? 'HTTP ' . $code : 'No answer';
		$when  = '';
		if ( ! empty( $row->checked_at ) ) {
			$when = wp_date( 'M j, Y g:i a', strtotime( $row->checked_at . ' UTC' ) );
		}
		$list = isset( $places[ (int) $row->id ] ) ? $places[ (int) $row->id ] : array();
		$where_html  = link_bench_mail_places_html( $list );
		$where_plain = link_bench_mail_places_plain( $list );

		$html .= '<tr><td style="padding:8px 24px;font-family:Arial,Helvetica,sans-serif;">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #d9e0e6;border-left:6px solid #c4382a;border-radius:10px;"><tr><td style="padding:12px 14px;">';
		$html .= '<div style="font-size:12px;font-weight:700;letter-spacing:0.04em;color:#c4382a;">' . esc_html( $badge ) . '</div>';
		$html .= '<a href="' . esc_url( $row->url ) . '" style="color:#3c5460;font-size:16px;font-weight:700;text-decoration:none;">' . esc_html( $row->url ) . '</a>';
		if ( $row->detail ) {
			$html .= '<div style="margin-top:6px;font-size:14px;line-height:1.4;color:#3c5460;">' . esc_html( $row->detail ) . '</div>';
		}
		$html .= '<div style="margin-top:8px;font-size:13px;line-height:1.4;color:#5c6e7c;">' . $where_html . '</div>';
		if ( $when ) {
			$html .= '<div style="margin-top:2px;font-size:13px;color:#5c6e7c;">Checked ' . esc_html( $when ) . '</div>';
		}
		$html .= '</td></tr></table></td></tr>';

		$plain[] = $badge;
		$plain[] = $row->url;
		if ( $row->detail ) {
			$plain[] = $row->detail;
		}
		$plain[] = $where_plain;
		if ( $when ) {
			$plain[] = 'Checked ' . $when;
		}
		$plain[] = '';
	}

	if ( $extra > 0 ) {
		$more = sprintf( 'This mail lists 40. Open Link Bench for the other %d.', (int) $extra );
		$html .= '<tr><td style="padding:8px 24px 0;font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#3c5460;">' . esc_html( $more ) . '</td></tr>';
		$plain[] = $more;
		$plain[] = '';
	}

	$html .= '<tr><td style="padding:18px 24px 24px;font-family:Arial,Helvetica,sans-serif;">';
	$html .= '<a href="' . esc_url( $screen ) . '" style="display:inline-block;background:#fc8400;color:#1c2830;font-size:15px;font-weight:700;text-decoration:none;padding:12px 18px;border-radius:8px;">Open Link Bench</a>';
	$html .= '</td></tr></table></td></tr></table></body></html>';

	$plain[] = 'Open Link Bench: ' . $screen;

	return array(
		'html'  => $html,
		'plain' => implode( "\n", $plain ),
	);
}

/**
 * Where a broken URL appears, as HTML.
 *
 * @param array $places Place rows.
 * @return string
 */
function link_bench_mail_places_html( $places ) {
	if ( ! $places ) {
		return 'This address is gone from the posts and menus.';
	}
	$bits  = array();
	$shown = array_slice( $places, 0, 4 );
	foreach ( $shown as $place ) {
		$label = $place->source_label ? $place->source_label : ( '#' . (int) $place->source_id );
		$url   = function_exists( 'link_bench_place_edit_url' ) ? link_bench_place_edit_url( $place ) : '';
		if ( $url ) {
			$bits[] = '<a href="' . esc_url( $url ) . '" style="color:#3c5460;">' . esc_html( $label ) . '</a>';
		} else {
			$bits[] = esc_html( $label );
		}
	}
	$text = 'Found on ' . implode( ', ', $bits );
	$more = count( $places ) - count( $shown );
	if ( $more > 0 ) {
		$text .= sprintf( ' and %d more', $more );
	}
	return $text;
}

/**
 * Where a broken URL appears, as plain text.
 *
 * @param array $places Place rows.
 * @return string
 */
function link_bench_mail_places_plain( $places ) {
	if ( ! $places ) {
		return 'This address is gone from the posts and menus.';
	}
	$bits  = array();
	$shown = array_slice( $places, 0, 4 );
	foreach ( $shown as $place ) {
		$bits[] = $place->source_label ? $place->source_label : ( '#' . (int) $place->source_id );
	}
	$text = 'Found on ' . implode( ', ', $bits );
	$more = count( $places ) - count( $shown );
	if ( $more > 0 ) {
		$text .= sprintf( ' and %d more', $more );
	}
	return $text;
}
