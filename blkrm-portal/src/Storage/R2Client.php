<?php
/**
 * Minimal S3-compatible client for Cloudflare R2: AWS Signature V4 signing
 * over the WordPress HTTP API. No SDK needed.
 *
 * Settings come from wp-config.php constants (never the database):
 *   BLKRM_PORTAL_R2_ACCOUNT_ID         Cloudflare account ID.
 *   BLKRM_PORTAL_R2_ACCESS_KEY_ID      R2 API token: Access Key ID.
 *   BLKRM_PORTAL_R2_SECRET_ACCESS_KEY  R2 API token: Secret Access Key.
 *   BLKRM_PORTAL_R2_BUCKET             Bucket name.
 *   BLKRM_PORTAL_R2_ENDPOINT           Optional; overrides the endpoint
 *                                      (EU jurisdiction, or local testing).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * R2 HTTP client.
 */
class R2Client {

	const REGION  = 'auto';
	const SERVICE = 's3';

	/**
	 * Endpoint base URL, no trailing slash (e.g. https://<acct>.r2.cloudflarestorage.com).
	 *
	 * @var string
	 */
	private $endpoint;

	/**
	 * Bucket.
	 *
	 * @var string
	 */
	private $bucket;

	/**
	 * Access key ID.
	 *
	 * @var string
	 */
	private $access_key;

	/**
	 * Secret access key.
	 *
	 * @var string
	 */
	private $secret;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint   Endpoint base URL.
	 * @param string $bucket     Bucket.
	 * @param string $access_key Access key ID.
	 * @param string $secret     Secret access key.
	 */
	public function __construct( $endpoint, $bucket, $access_key, $secret ) {
		$this->endpoint   = rtrim( (string) $endpoint, '/' );
		$this->bucket     = (string) $bucket;
		$this->access_key = (string) $access_key;
		$this->secret     = (string) $secret;
	}

	/**
	 * Names of the wp-config constants, keyed by purpose.
	 *
	 * @return array<string,string>
	 */
	public static function constant_names() {
		return array(
			'account' => 'BLKRM_PORTAL_R2_ACCOUNT_ID',
			'key'     => 'BLKRM_PORTAL_R2_ACCESS_KEY_ID',
			'secret'  => 'BLKRM_PORTAL_R2_SECRET_ACCESS_KEY',
			'bucket'  => 'BLKRM_PORTAL_R2_BUCKET',
		);
	}

	/**
	 * Constants that are still missing (empty when fully configured).
	 *
	 * @return string[]
	 */
	public static function missing_constants() {
		$missing = array();
		foreach ( self::constant_names() as $purpose => $name ) {
			if ( 'account' === $purpose && defined( 'BLKRM_PORTAL_R2_ENDPOINT' ) && '' !== (string) constant( 'BLKRM_PORTAL_R2_ENDPOINT' ) ) {
				continue;
			}
			if ( ! defined( $name ) || '' === trim( (string) constant( $name ) ) ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Whether all constants are present.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return array() === self::missing_constants();
	}

	/**
	 * Build a client from wp-config constants.
	 *
	 * @return self
	 * @throws R2Exception When not configured.
	 */
	public static function from_constants() {
		if ( ! self::is_configured() ) {
			throw new R2Exception( 'Cloudflare R2 is not configured in wp-config.php.' );
		}
		$endpoint = defined( 'BLKRM_PORTAL_R2_ENDPOINT' ) && '' !== (string) constant( 'BLKRM_PORTAL_R2_ENDPOINT' )
			? (string) constant( 'BLKRM_PORTAL_R2_ENDPOINT' )
			: 'https://' . trim( (string) constant( 'BLKRM_PORTAL_R2_ACCOUNT_ID' ) ) . '.r2.cloudflarestorage.com';
		return new self(
			$endpoint,
			trim( (string) constant( 'BLKRM_PORTAL_R2_BUCKET' ) ),
			trim( (string) constant( 'BLKRM_PORTAL_R2_ACCESS_KEY_ID' ) ),
			trim( (string) constant( 'BLKRM_PORTAL_R2_SECRET_ACCESS_KEY' ) )
		);
	}

	/**
	 * Endpoint base URL.
	 *
	 * @return string
	 */
	public function endpoint() {
		return $this->endpoint;
	}

	/**
	 * Bucket name.
	 *
	 * @return string
	 */
	public function bucket() {
		return $this->bucket;
	}

	/**
	 * Send a request for an object (or the bucket when $key is '').
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $key     Object key.
	 * @param array<string,string> $query   Query parameters.
	 * @param array<string,string> $headers Extra headers (signed).
	 * @param string               $body    Request body.
	 * @param int[]                $ok      Acceptable status codes.
	 * @return array{code:int,headers:array,body:string}
	 * @throws R2Exception On transport errors or unexpected status codes.
	 */
	public function request( $method, $key, array $query = array(), array $headers = array(), $body = '', array $ok = array( 200 ) ) {
		$path = '/' . rawurlencode( $this->bucket ) . ( '' === $key ? '' : '/' . self::encode_path( $key ) );
		$url  = $this->endpoint . $path;
		$qs   = self::canonical_query( $query );
		if ( '' !== $qs ) {
			$url .= '?' . $qs;
		}

		// Without this, the HTTP layer labels raw bytes as form data.
		$has_type = false;
		foreach ( $headers as $name => $value ) {
			if ( 'content-type' === strtolower( (string) $name ) ) {
				$has_type = true;
			}
		}
		if ( '' !== (string) $body && ! $has_type ) {
			$headers['content-type'] = 'application/octet-stream';
		}

		$signed = self::sign(
			$method,
			$url,
			$headers,
			hash( 'sha256', (string) $body ),
			time(),
			$this->access_key,
			$this->secret,
			self::REGION
		);
		unset( $signed['host'] ); // The HTTP layer sends Host itself (same value).

		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $signed,
				'body'        => '' === $body ? null : $body,
				'timeout'     => 120,
				'redirection' => 0,
				'decompress'  => false,
				'httpversion' => '1.1',
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new R2Exception( 'Could not reach Cloudflare R2: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$out  = array(
			'code'    => $code,
			'headers' => self::header_array( wp_remote_retrieve_headers( $response ) ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
		if ( ! in_array( $code, $ok, true ) ) {
			throw R2Exception::from_response( $method, $code, $out['body'] );
		}
		return $out;
	}

	/**
	 * Normalize response headers to a lowercase-keyed array.
	 *
	 * @param mixed $headers Headers from the HTTP API.
	 * @return array<string,string>
	 */
	private static function header_array( $headers ) {
		$out = array();
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		foreach ( (array) $headers as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) end( $value ) : (string) $value;
		}
		return $out;
	}

	/**
	 * URI-encode an object key, keeping slashes.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function encode_path( $key ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', (string) $key ) ) );
	}

	/**
	 * Canonical (sorted, RFC 3986 encoded) query string.
	 *
	 * @param array<string,string> $query Query.
	 * @return string
	 */
	public static function canonical_query( array $query ) {
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[ rawurlencode( (string) $k ) ] = rawurlencode( (string) $v );
		}
		ksort( $pairs, SORT_STRING );
		$out = array();
		foreach ( $pairs as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		return implode( '&', $out );
	}

	/**
	 * AWS Signature Version 4. Returns the headers to send, including
	 * Authorization, x-amz-date, x-amz-content-sha256 and host.
	 *
	 * @param string               $method       HTTP method.
	 * @param string               $url          Full URL (path and query already encoded).
	 * @param array<string,string> $headers      Headers to sign.
	 * @param string               $payload_hash Hex SHA-256 of the body.
	 * @param int                  $time         Unix time.
	 * @param string               $access_key   Access key ID.
	 * @param string               $secret       Secret access key.
	 * @param string               $region       Region.
	 * @return array<string,string> Lowercase header names.
	 */
	public static function sign( $method, $url, array $headers, $payload_hash, $time, $access_key, $secret, $region ) {
		$parts = wp_parse_url( $url );
		$host  = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path  = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		$amz   = gmdate( 'Ymd\THis\Z', $time );
		$date  = substr( $amz, 0, 8 );

		$all = array();
		foreach ( $headers as $name => $value ) {
			$all[ strtolower( trim( (string) $name ) ) ] = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
		}
		$all['host']                 = $host;
		$all['x-amz-date']           = $amz;
		$all['x-amz-content-sha256'] = $payload_hash;
		ksort( $all, SORT_STRING );

		$canonical_headers = '';
		foreach ( $all as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}
		$signed_headers = implode( ';', array_keys( $all ) );

		// Re-sort the query (it arrives already encoded).
		$query = '';
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$pairs = array();
			foreach ( explode( '&', $parts['query'] ) as $pair ) {
				$kv               = explode( '=', $pair, 2 );
				$pairs[ $kv[0] ] = isset( $kv[1] ) ? $kv[1] : '';
			}
			ksort( $pairs, SORT_STRING );
			$q = array();
			foreach ( $pairs as $k => $v ) {
				$q[] = $k . '=' . $v;
			}
			$query = implode( '&', $q );
		}

		$canonical = implode( "\n", array( strtoupper( $method ), $path, $query, $canonical_headers, $signed_headers, $payload_hash ) );
		$scope     = $date . '/' . $region . '/' . self::SERVICE . '/aws4_request';
		$to_sign   = "AWS4-HMAC-SHA256\n" . $amz . "\n" . $scope . "\n" . hash( 'sha256', $canonical );

		$k = hash_hmac( 'sha256', $date, 'AWS4' . $secret, true );
		$k = hash_hmac( 'sha256', $region, $k, true );
		$k = hash_hmac( 'sha256', self::SERVICE, $k, true );
		$k = hash_hmac( 'sha256', 'aws4_request', $k, true );

		$all['authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$access_key,
			$scope,
			$signed_headers,
			hash_hmac( 'sha256', $to_sign, $k )
		);
		return $all;
	}
}
