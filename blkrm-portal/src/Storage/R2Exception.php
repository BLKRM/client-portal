<?php
/**
 * Error talking to Cloudflare R2.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * R2 error with the S3 error code, when one was returned.
 */
class R2Exception extends \RuntimeException {

	/**
	 * S3 error code, e.g. NoSuchKey, AccessDenied.
	 *
	 * @var string
	 */
	public $s3_code = '';

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	public $http_status = 0;

	/**
	 * Build from an error response.
	 *
	 * @param string $method HTTP method.
	 * @param int    $status HTTP status.
	 * @param string $body   Response body (S3 XML error, or empty for HEAD).
	 * @return self
	 */
	public static function from_response( $method, $status, $body ) {
		$code = '';
		$msg  = '';
		if ( preg_match( '#<Code>([^<]+)</Code>#', (string) $body, $m ) ) {
			$code = $m[1];
		}
		if ( preg_match( '#<Message>([^<]*)</Message>#', (string) $body, $m ) ) {
			$msg = html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 );
		}
		if ( '' === $code ) {
			$code = 404 === $status ? 'NotFound' : ( 403 === $status ? 'AccessDenied' : 'HTTP' . $status );
		}
		$e              = new self( sprintf( 'R2 %s failed: HTTP %d %s%s', $method, $status, $code, '' !== $msg ? ' (' . $msg . ')' : '' ) );
		$e->s3_code     = $code;
		$e->http_status = (int) $status;
		return $e;
	}

	/**
	 * Whether this means "the object or upload doesn't exist".
	 *
	 * @return bool
	 */
	public function is_not_found() {
		return 404 === $this->http_status || in_array( $this->s3_code, array( 'NoSuchKey', 'NoSuchUpload', 'NotFound' ), true );
	}
}
