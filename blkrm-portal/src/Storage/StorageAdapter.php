<?php
/**
 * Storage backend contract, implemented by LocalPrivateAdapter (site disk)
 * and R2Adapter (Cloudflare R2). The portal UI and REST API don't know
 * which one holds a file; each file version records its backend.
 *
 * Objects are opaque encrypted blobs addressed by a random key.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Storage;

defined( 'ABSPATH' ) || exit;

interface StorageAdapter {

	/**
	 * Prepare a new upload session. Returns backend state to keep with the
	 * session (R2: the multipart UploadId; local: '').
	 *
	 * @param string $upload_id Upload session ID.
	 * @param string $key       Destination object key.
	 * @param string $header    Object header.
	 * @return string
	 */
	public function begin_upload( $upload_id, $key, $header );

	/**
	 * Store one encrypted part of an in-progress upload.
	 *
	 * @param string $upload_id Upload session ID.
	 * @param int    $index     Part index.
	 * @param string $bytes     Encrypted bytes.
	 */
	public function store_part( $upload_id, $index, $bytes );

	/**
	 * Indexes of parts received so far.
	 *
	 * @param string $upload_id Upload session ID.
	 * @return int[]
	 */
	public function received_parts( $upload_id );

	/**
	 * Join header + all parts into the final object.
	 *
	 * @param string $upload_id   Upload session ID.
	 * @param int    $total_parts Number of parts.
	 * @param string $header      Object header.
	 * @param string $key         Destination object key.
	 * @return int Stored size in bytes.
	 */
	public function finalize( $upload_id, $total_parts, $header, $key );

	/**
	 * Remove an upload session's temporary parts.
	 *
	 * @param string $upload_id Upload session ID.
	 */
	public function discard_upload( $upload_id );

	/**
	 * Read a byte range of a stored object.
	 *
	 * @param string $key    Object key.
	 * @param int    $offset Start byte.
	 * @param int    $length Bytes to read.
	 * @return string
	 */
	public function read( $key, $offset, $length );

	/**
	 * Whether an object exists.
	 *
	 * @param string $key Object key.
	 * @return bool
	 */
	public function exists( $key );

	/**
	 * Delete an object.
	 *
	 * @param string $key Object key.
	 */
	public function delete( $key );
}
