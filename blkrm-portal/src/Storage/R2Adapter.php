<?php
/**
 * Cloudflare R2 storage (private bucket, S3-compatible API).
 *
 * Objects hold exactly the same encrypted bytes as local storage, so R2
 * never sees plaintext. Layout:
 *   - object  "o/<key>"           = the encrypted chunks (everything after
 *                                   the 45-byte header);
 *   - metadata x-amz-meta-blkrm-h = that header, hex-encoded.
 * Keeping the header in metadata makes every multipart part the same size
 * (R2 requires equal parts except the last), and read() stitches header +
 * body back together so callers see one continuous object.
 *
 * Uploads use R2 multipart: each 8 MB encrypted chunk is one part, uploaded
 * as it arrives (any order, retries replace the part). The multipart
 * UploadId lives in the portal's uploads table (remote_id).
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

use BLKRM\Portal\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * R2 adapter.
 */
class R2Adapter implements StorageAdapter {

	const META_HEADER = 'x-amz-meta-blkrm-h';

	/** R2's smallest allowed multipart part (all but the last). */
	const MIN_PART = 5242880;

	/** Part size used when copying local files into R2. */
	const IMPORT_PART = 16777216;

	/**
	 * Client.
	 *
	 * @var R2Client
	 */
	private $client;

	/**
	 * Header cache for the current request: key => header bytes.
	 *
	 * @var array<string,string>
	 */
	private $headers = array();

	/**
	 * Constructor.
	 *
	 * @param R2Client|null $client Client (from wp-config constants if null).
	 */
	public function __construct( ?R2Client $client = null ) {
		$this->client = $client ? $client : R2Client::from_constants();
	}

	/**
	 * Client.
	 *
	 * @return R2Client
	 */
	public function client() {
		return $this->client;
	}

	/**
	 * Object name in the bucket.
	 *
	 * @param string $key Storage key.
	 * @return string
	 */
	public static function object_name( $key ) {
		self::assert_id( $key );
		return 'o/' . $key;
	}

	/**
	 * {@inheritDoc}
	 */
	public function begin_upload( $upload_id, $key, $header ) {
		self::assert_id( $upload_id );
		$res = $this->client->request(
			'POST',
			self::object_name( $key ),
			array( 'uploads' => '' ),
			array(
				'content-type'    => 'application/octet-stream',
				self::META_HEADER => bin2hex( $header ),
			)
		);
		if ( ! preg_match( '#<UploadId>([^<]+)</UploadId>#', $res['body'], $m ) ) {
			throw new R2Exception( 'R2 did not return an upload ID.' );
		}
		return html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 );
	}

	/**
	 * {@inheritDoc}
	 */
	public function store_part( $upload_id, $index, $bytes ) {
		$s = self::session( $upload_id );
		$this->client->request(
			'PUT',
			self::object_name( $s->storage_key ),
			array(
				'partNumber' => (string) ( (int) $index + 1 ),
				'uploadId'   => $s->remote_id,
			),
			array(),
			$bytes
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function received_parts( $upload_id ) {
		$s = self::session( $upload_id );
		$out = array();
		foreach ( $this->list_parts( $s->storage_key, $s->remote_id ) as $n => $etag ) {
			$out[] = (int) $n - 1;
		}
		sort( $out );
		return $out;
	}

	/**
	 * All uploaded parts: part number => ETag.
	 *
	 * @param string $key       Storage key.
	 * @param string $remote_id Multipart UploadId.
	 * @return array<int,string>
	 */
	private function list_parts( $key, $remote_id ) {
		$parts  = array();
		$marker = '0';
		for ( $page = 0; $page < 100; $page++ ) {
			$query = array(
				'uploadId'  => $remote_id,
				'max-parts' => '1000',
			);
			if ( '0' !== $marker ) {
				$query['part-number-marker'] = $marker;
			}
			try {
				$res = $this->client->request( 'GET', self::object_name( $key ), $query );
			} catch ( R2Exception $e ) {
				if ( $e->is_not_found() ) {
					return array();
				}
				throw $e;
			}
			if ( preg_match_all( '#<Part>(.*?)</Part>#s', $res['body'], $m ) ) {
				foreach ( $m[1] as $part ) {
					if ( preg_match( '#<PartNumber>(\d+)</PartNumber>#', $part, $n ) && preg_match( '#<ETag>([^<]+)</ETag>#', $part, $t ) ) {
						$parts[ (int) $n[1] ] = html_entity_decode( $t[1], ENT_QUOTES | ENT_XML1 );
					}
				}
			}
			if ( ! preg_match( '#<IsTruncated>true</IsTruncated>#', $res['body'] ) || ! preg_match( '#<NextPartNumberMarker>(\d+)</NextPartNumberMarker>#', $res['body'], $nm ) ) {
				break;
			}
			$marker = $nm[1];
		}
		ksort( $parts );
		return $parts;
	}

	/**
	 * {@inheritDoc}
	 */
	public function finalize( $upload_id, $total_parts, $header, $key ) {
		$s     = self::session( $upload_id );
		$parts = $this->list_parts( $key, $s->remote_id );
		if ( array_keys( $parts ) !== range( 1, (int) $total_parts ) ) {
			throw new R2Exception( 'Upload parts are missing in R2.' );
		}
		$this->complete( $key, $s->remote_id, $parts );
		$this->headers[ $key ] = $header;
		return $this->stored_size( $key );
	}

	/**
	 * Complete a multipart upload.
	 *
	 * @param string            $key       Storage key.
	 * @param string            $remote_id UploadId.
	 * @param array<int,string> $parts     Part number => ETag.
	 */
	private function complete( $key, $remote_id, array $parts ) {
		$xml = '<CompleteMultipartUpload>';
		foreach ( $parts as $n => $etag ) {
			$xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . htmlspecialchars( $etag, ENT_XML1 ) . '</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';
		$res  = $this->client->request( 'POST', self::object_name( $key ), array( 'uploadId' => $remote_id ), array( 'content-type' => 'application/xml' ), $xml );
		// S3 can answer 200 with an error document.
		if ( false !== strpos( $res['body'], '<Error>' ) ) {
			throw R2Exception::from_response( 'POST', 500, $res['body'] );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function discard_upload( $upload_id ) {
		self::assert_id( $upload_id );
		$s = self::session( $upload_id, false );
		if ( ! $s || '' === (string) $s->remote_id || 'complete' === $s->status ) {
			return;
		}
		try {
			$this->client->request( 'DELETE', self::object_name( $s->storage_key ), array( 'uploadId' => $s->remote_id ), array(), '', array( 200, 204 ) );
		} catch ( R2Exception $e ) {
			if ( ! $e->is_not_found() ) {
				throw $e;
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function read( $key, $offset, $length ) {
		$offset = (int) $offset;
		$length = (int) $length;
		if ( $length <= 0 ) {
			return '';
		}
		$out = '';
		$hl  = Crypto::HEADER_LEN;
		if ( $offset < $hl ) {
			$out    .= (string) substr( $this->header( $key ), $offset, min( $length, $hl - $offset ) );
			$length -= strlen( $out );
			$offset  = $hl;
		}
		if ( $length > 0 ) {
			$from = $offset - $hl;
			$res  = $this->client->request(
				'GET',
				self::object_name( $key ),
				array(),
				array( 'range' => 'bytes=' . $from . '-' . ( $from + $length - 1 ) ),
				'',
				array( 200, 206 )
			);
			$body = $res['body'];
			if ( 200 === $res['code'] ) {
				$body = (string) substr( $body, $from, $length ); // Server ignored Range.
			}
			$out .= $body;
		}
		return $out;
	}

	/**
	 * Object header (from metadata), cached for this request.
	 *
	 * @param string $key Storage key.
	 * @return string
	 * @throws \RuntimeException When missing.
	 */
	public function header( $key ) {
		if ( ! isset( $this->headers[ $key ] ) ) {
			$res = $this->head( $key );
			if ( null === $res ) {
				throw new \RuntimeException( 'Stored file not found.' );
			}
			$hex = isset( $res['headers'][ self::META_HEADER ] ) ? $res['headers'][ self::META_HEADER ] : '';
			$bin = ctype_xdigit( $hex ) ? hex2bin( $hex ) : false;
			if ( false === $bin || Crypto::HEADER_LEN !== strlen( $bin ) ) {
				throw new \RuntimeException( 'Stored file header is missing.' );
			}
			$this->headers[ $key ] = $bin;
		}
		return $this->headers[ $key ];
	}

	/**
	 * HEAD an object; null if it doesn't exist.
	 *
	 * @param string $key Storage key.
	 * @return array|null
	 */
	private function head( $key ) {
		try {
			return $this->client->request( 'HEAD', self::object_name( $key ) );
		} catch ( R2Exception $e ) {
			if ( $e->is_not_found() ) {
				return null;
			}
			throw $e;
		}
	}

	/**
	 * Logical stored size (header + body), as local storage reports it.
	 *
	 * @param string $key Storage key.
	 * @return int
	 */
	public function stored_size( $key ) {
		$res = $this->head( $key );
		if ( null === $res ) {
			throw new \RuntimeException( 'Stored file not found.' );
		}
		return Crypto::HEADER_LEN + (int) ( $res['headers']['content-length'] ?? 0 );
	}

	/**
	 * {@inheritDoc}
	 */
	public function exists( $key ) {
		return null !== $this->head( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( $key ) {
		try {
			$this->client->request( 'DELETE', self::object_name( $key ), array(), array(), '', array( 200, 204 ) );
		} catch ( R2Exception $e ) {
			if ( ! $e->is_not_found() ) {
				throw $e;
			}
		}
		unset( $this->headers[ $key ] );
	}

	/**
	 * Copy an encrypted local object file into R2 (used by "Move files to R2").
	 * Streams in 16 MB parts so 1 GB files never sit in memory.
	 *
	 * @param string $path Local object file (header + body).
	 * @param string $key  Storage key.
	 * @return int Stored size in R2 (header + body).
	 */
	public function import_file( $path, $key ) {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new \RuntimeException( 'Local file not found.' );
		}
		try {
			$header = (string) fread( $fh, Crypto::HEADER_LEN ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			Crypto::parse_header( $header ); // Throws on a corrupt header.
			$body_len = (int) filesize( $path ) - Crypto::HEADER_LEN;
			$meta     = array(
				'content-type'    => 'application/octet-stream',
				self::META_HEADER => bin2hex( $header ),
			);

			if ( $body_len <= self::IMPORT_PART ) {
				$body = $body_len > 0 ? (string) fread( $fh, $body_len ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$this->client->request( 'PUT', self::object_name( $key ), array(), $meta, $body );
			} else {
				$fake_upload = bin2hex( random_bytes( 16 ) );
				$remote_id   = $this->begin_upload( $fake_upload, $key, $header );
				try {
					$parts = array();
					$n     = 0;
					while ( ! feof( $fh ) ) {
						$buf = self::read_exact( $fh, self::IMPORT_PART );
						if ( '' === $buf ) {
							break;
						}
						++$n;
						$res         = $this->client->request(
							'PUT',
							self::object_name( $key ),
							array(
								'partNumber' => (string) $n,
								'uploadId'   => $remote_id,
							),
							array(),
							$buf
						);
						$parts[ $n ] = isset( $res['headers']['etag'] ) ? $res['headers']['etag'] : '';
					}
					$this->complete( $key, $remote_id, $parts );
				} catch ( \Exception $e ) {
					try {
						$this->client->request( 'DELETE', self::object_name( $key ), array( 'uploadId' => $remote_id ), array(), '', array( 200, 204, 404 ) );
					} catch ( \Exception $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
						// The bucket's lifecycle rule cleans up abandoned uploads after 7 days.
					}
					throw $e;
				}
			}
		} finally {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		unset( $this->headers[ $key ] );
		return $this->stored_size( $key );
	}

	/**
	 * Read exactly $len bytes (or up to EOF).
	 *
	 * @param resource $fh  Handle.
	 * @param int      $len Bytes.
	 * @return string
	 */
	private static function read_exact( $fh, $len ) {
		$out = '';
		while ( strlen( $out ) < $len && ! feof( $fh ) ) {
			$buf = fread( $fh, $len - strlen( $out ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $buf || '' === $buf ) {
				break;
			}
			$out .= $buf;
		}
		return $out;
	}

	/**
	 * Quick end-to-end check: write, read a range, read metadata, multipart
	 * start + abort, delete. Returns one line per step.
	 *
	 * @return array{ok:bool,steps:array<int,array{label:string,ok:bool,detail:string}>}
	 */
	public function self_test() {
		$steps = array();
		$ok    = true;
		$key   = bin2hex( random_bytes( 16 ) );
		$head  = Crypto::make_header( 1048576, 11 );
		$run   = function ( $label, callable $fn ) use ( &$steps, &$ok ) {
			if ( ! $ok ) {
				return;
			}
			try {
				$detail  = (string) call_user_func( $fn );
				$steps[] = array( 'label' => $label, 'ok' => true, 'detail' => $detail );
			} catch ( \Exception $e ) {
				$ok      = false;
				$steps[] = array( 'label' => $label, 'ok' => false, 'detail' => $e->getMessage() );
			}
		};
		$run(
			__( 'Write a test file', 'blkrm-portal' ),
			function () use ( $key, $head ) {
				$this->client->request(
					'PUT',
					self::object_name( $key ),
					array(),
					array(
						'content-type'    => 'application/octet-stream',
						self::META_HEADER => bin2hex( $head ),
					),
					'hello world'
				);
				return __( 'OK', 'blkrm-portal' );
			}
		);
		$run(
			__( 'Read part of it back', 'blkrm-portal' ),
			function () use ( $key, $head ) {
				$got = $this->read( $key, Crypto::HEADER_LEN + 6, 5 );
				if ( 'world' !== $got || $this->header( $key ) !== $head ) {
					throw new \RuntimeException( __( 'The data read back did not match.', 'blkrm-portal' ) );
				}
				return __( 'OK', 'blkrm-portal' );
			}
		);
		$run(
			__( 'Start + cancel a large-file upload', 'blkrm-portal' ),
			function () use ( $key, $head ) {
				$mp = bin2hex( random_bytes( 16 ) );
				$id = $this->begin_upload( bin2hex( random_bytes( 16 ) ), $mp, $head );
				$this->client->request( 'DELETE', self::object_name( $mp ), array( 'uploadId' => $id ), array(), '', array( 200, 204 ) );
				return __( 'OK', 'blkrm-portal' );
			}
		);
		$run(
			__( 'Delete the test file', 'blkrm-portal' ),
			function () use ( $key ) {
				$this->delete( $key );
				if ( $this->exists( $key ) ) {
					throw new \RuntimeException( __( 'The test file is still there.', 'blkrm-portal' ) );
				}
				return __( 'OK', 'blkrm-portal' );
			}
		);
		$run(
			__( 'Bucket is private', 'blkrm-portal' ),
			function () {
				// A request signed with made-up keys must be refused.
				$probe = new R2Client( $this->client->endpoint(), $this->client->bucket(), 'blkrm-probe', 'blkrm-probe' );
				try {
					$probe->request( 'GET', '', array( 'list-type' => '2', 'max-keys' => '1' ) );
				} catch ( R2Exception $e ) {
					return __( 'Yes: requests without the keys are refused.', 'blkrm-portal' );
				}
				throw new \RuntimeException( __( 'The bucket answered a request made without valid keys.', 'blkrm-portal' ) );
			}
		);
		return array(
			'ok'    => $ok,
			'steps' => $steps,
		);
	}

	/**
	 * Upload session row (storage_key, remote_id, status).
	 *
	 * @param string $upload_id Upload ID.
	 * @param bool   $required  Throw when missing.
	 * @return object|null
	 */
	private static function session( $upload_id, $required = true ) {
		global $wpdb;
		self::assert_id( $upload_id );
		$t   = Schema::table( 'uploads' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT storage_key, remote_id, status FROM {$t} WHERE id = %s", $upload_id ) ); // phpcs:ignore
		if ( $required && ( ! $row || '' === (string) $row->remote_id ) ) {
			throw new R2Exception( 'Upload session not found for R2.' );
		}
		return $row;
	}

	/**
	 * Reject anything but lowercase hex IDs.
	 *
	 * @param string $id ID.
	 */
	private static function assert_id( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32,64}$/', $id ) ) {
			throw new \InvalidArgumentException( 'Invalid storage identifier.' );
		}
	}
}
