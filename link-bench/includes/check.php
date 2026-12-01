<?php
/**
 * Link Bench — request URLs and classify them.
 *
 * Purpose: Browser-like GET. 404 is broken. 403 and bot walls are inconclusive.
 * Created: 2026-11-30
 * Modified: 2026-11-30
 * Author: Doug Hesseltine
 * Version: 1.2.0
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
 * @return array{status:string,code:int,detail:string}
 */
function link_bench_classify( $url ) {
	$got = link_bench_follow( $url );
	if ( $got['loop'] ) {
		return array(
			'status' => 'broken',
			'code'   => 0,
			'detail' => $got['error'],
		);
	}
	if ( $got['transport'] ) {
		$got = link_bench_follow( $url );
		if ( $got['transport'] || $got['loop'] ) {
			return array(
				'status' => 'broken',
				'code'   => 0,
				'detail' => 'The host did not answer after a second try.',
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
			);
		}
	}

	if ( 404 === $code || 410 === $code ) {
		return array(
			'status' => 'broken',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '.',
		);
	}
	if ( 401 === $code || 403 === $code || 429 === $code ) {
		return array(
			'status' => 'inconclusive',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '. The host blocked the checker. This is not marked broken.',
		);
	}
	if ( $code >= 200 && $code < 400 ) {
		if ( link_bench_bot_wall( $got ) ) {
			return array(
				'status' => 'inconclusive',
				'code'   => $code,
				'detail' => 'The response looks like a bot wall. This is not marked broken.',
			);
		}
		return array(
			'status' => 'ok',
			'code'   => $code,
			'detail' => 'HTTP ' . $code . '.',
		);
	}

	return array(
		'status' => 'inconclusive',
		'code'   => $code,
		'detail' => 'HTTP ' . $code . '. This is not marked broken.',
	);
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
		if ( '' !== $last ) {
			usleep( $host === $last ? 800000 : 400000 );
		}
		$last = $host;
		$result = link_bench_classify( $row->url );
		link_bench_save_result( (int) $row->id, $result['status'], $result['code'], $result['detail'] );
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
	$rows = link_bench_unmailed_broken();
	if ( ! $rows ) {
		return 0;
	}
	$to = sanitize_email( (string) get_option( 'admin_email' ) );
	if ( ! is_email( $to ) ) {
		return 0;
	}
	$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$lines = array();
	$lines[] = sprintf( 'Link Bench found broken links on %s.', $host ? $host : 'this site' );
	$lines[] = '';
	$ids   = array();
	$shown = 0;
	foreach ( $rows as $row ) {
		$ids[] = (int) $row->id;
		if ( $shown >= 40 ) {
			continue;
		}
		$lines[] = $row->url;
		$lines[] = $row->detail;
		$lines[] = '';
		$shown++;
	}
	$extra = count( $rows ) - $shown;
	if ( $extra > 0 ) {
		$lines[] = sprintf( '%d more are on the Link Bench screen.', $extra );
		$lines[] = '';
	}
	$lines[] = 'Open wp-admin, then Tools, then Link Bench.';
	$sent = wp_mail( $to, sprintf( 'Link Bench: broken links on %s', $host ? $host : 'this site' ), implode( "\n", $lines ) );
	if ( ! $sent ) {
		return 0;
	}
	link_bench_mark_mailed( $ids );
	return count( $ids );
}
