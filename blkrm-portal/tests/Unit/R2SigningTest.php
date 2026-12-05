<?php
/**
 * R2 client: AWS Signature V4 against AWS's published example, plus the
 * adapter's header/body stitching for reads.
 *
 * @package BLKRM\Portal
 */

namespace BLKRM\Portal\Tests\Unit;

use BLKRM\Portal\Storage\R2Client;
use BLKRM\Portal\Storage\R2Exception;
use PHPUnit\Framework\TestCase;

final class R2SigningTest extends TestCase {

	/**
	 * AWS docs, "Example: GET Object" (Signature V4, header-based auth).
	 */
	public function test_matches_aws_example_signature() {
		$headers = R2Client::sign(
			'GET',
			'https://examplebucket.s3.amazonaws.com/test.txt',
			array( 'Range' => 'bytes=0-9' ),
			'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
			gmmktime( 0, 0, 0, 5, 24, 2013 ),
			'AKIAIOSFODNN7EXAMPLE',
			'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
			'us-east-1'
		);
		$this->assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
			$headers['authorization']
		);
		$this->assertSame( '20130524T000000Z', $headers['x-amz-date'] );
	}

	public function test_canonical_query_is_sorted_and_encoded() {
		$this->assertSame( 'partNumber=2&uploadId=a%2Fb%3D', R2Client::canonical_query( array( 'uploadId' => 'a/b=', 'partNumber' => '2' ) ) );
		$this->assertSame( 'uploads=', R2Client::canonical_query( array( 'uploads' => '' ) ) );
	}

	public function test_path_encoding_keeps_slashes() {
		$this->assertSame( 'o/ab%20c/d', R2Client::encode_path( 'o/ab c/d' ) );
	}

	public function test_error_parsing() {
		$e = R2Exception::from_response( 'GET', 404, '<?xml version="1.0"?><Error><Code>NoSuchKey</Code><Message>The specified key does not exist.</Message></Error>' );
		$this->assertSame( 'NoSuchKey', $e->s3_code );
		$this->assertTrue( $e->is_not_found() );
		$e = R2Exception::from_response( 'HEAD', 403, '' );
		$this->assertSame( 'AccessDenied', $e->s3_code );
		$this->assertFalse( $e->is_not_found() );
	}
}
