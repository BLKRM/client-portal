<?php
/**
 * Messages and notifications helpers: message bodies, @mention checks,
 * delete rights, notification text, and email choices.
 *
 * @package BLKRM\Portal
 */

use BLKRM\Portal\Data\Messages;
use BLKRM\Portal\Data\Notifications;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_user_meta' ) ) {
	$GLOBALS['blkrm_test_usermeta'] = array();
	function get_user_meta( $uid, $key, $single = false ) {
		return $GLOBALS['blkrm_test_usermeta'][ $uid ][ $key ] ?? '';
	}
	function update_user_meta( $uid, $key, $value ) {
		$GLOBALS['blkrm_test_usermeta'][ $uid ][ $key ] = $value;
		return true;
	}
}

final class MessagesTest extends TestCase {

	public function test_clean_body() {
		$this->assertSame( 'Hello there', Messages::clean_body( "  Hello there \n" ) );
		$this->assertSame( Messages::MAX_BODY, mb_strlen( Messages::clean_body( str_repeat( 'é', 6000 ) ) ) );
	}

	public function test_mentions_must_be_project_people_named_in_the_text() {
		$people = array(
			4 => 'Alex Tester',
			6 => 'Jordan Tester',
			9 => 'Sam Other',
		);
		$body = 'Hi @Alex Tester and @jordan tester, see this.';
		$this->assertSame( array( 4, 6 ), Messages::clean_mentions( $body, array( 4, 6, 9, 999, 4 ), $people ), 'named people only; case-insensitive; no strangers or repeats' );
		$this->assertSame( array(), Messages::clean_mentions( 'No mentions', array( 4 ), $people ) );
	}

	public function test_delete_rights() {
		$m = (object) array( 'user_id' => 5, 'deleted_at' => null );
		$this->assertTrue( Messages::can_delete( $m, 5, false ), 'author' );
		$this->assertFalse( Messages::can_delete( $m, 6, false ), 'someone else' );
		$this->assertTrue( Messages::can_delete( $m, 6, true ), 'staff' );
		$m->deleted_at = '2026-12-10 10:00:00';
		$this->assertFalse( Messages::can_delete( $m, 5, true ), 'already deleted' );
	}

	public function test_cut() {
		$this->assertSame( 'Short', Notifications::cut( "  Short\n", 10 ) );
		$this->assertSame( 'one two…', Notifications::cut( "one two   three four", 9 ) );
		$this->assertSame( 5, mb_strlen( Notifications::cut( 'ééééééééé', 5 ) ) );
	}

	public function test_email_prefs_default_on_and_save() {
		$prefs = Notifications::prefs( 77 );
		$this->assertSame( array_keys( Notifications::categories() ), array_keys( $prefs ) );
		$this->assertNotContains( false, $prefs, 'everything is on by default' );

		$saved = Notifications::save_prefs( 77, array( 'comments' => 'false', 'files' => false, 'bogus' => true ) );
		$this->assertFalse( $saved['comments'] );
		$this->assertFalse( $saved['files'] );
		$this->assertTrue( $saved['mentions'] );
		$this->assertArrayNotHasKey( 'bogus', $saved );
		$this->assertSame( $saved, Notifications::prefs( 77 ) );
	}
}
