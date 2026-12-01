<?php
/**
 * Tests for the cookie that unlocks a folder without WordPress.
 *
 * @package sfile
 */

/**
 * SFile_Cookie's pure functions.
 */
class Test_Cookie extends PHPUnit\Framework\TestCase {

	const SALT = 'test-salt';
	const KEY  = 'pv_sites_123';
	const NOW  = 1700000000;

	/**
	 * A cookie value as make_cookie() writes it.
	 *
	 * @param string $user   The username.
	 * @param string $key    The cookie name.
	 * @param int    $expire The expiry.
	 * @param string $salt   The signing key.
	 * @return string
	 */
	private static function value( $user = 'alice', $key = self::KEY, $expire = self::NOW + 60, $salt = self::SALT ) {
		return $expire . '.' . SFile_Cookie::mac( $user, $key, $expire, $salt );
	}

	public function test_mac_is_128_bits_base64url() {
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{22}$/', SFile_Cookie::mac( 'alice', self::KEY, self::NOW, self::SALT ) );
	}

	public function test_valid_cookie() {
		$this->assertTrue( SFile_Cookie::is_valid( self::value(), 'alice', self::KEY, self::SALT, self::NOW ) );
	}

	/**
	 * @dataProvider invalid_cases
	 *
	 * @param string $value The cookie value.
	 * @param string $user  The user presenting it.
	 * @param string $key   The cookie name it was sent under.
	 */
	public function test_invalid_cookie( $value, $user = 'alice', $key = self::KEY ) {
		$this->assertFalse( SFile_Cookie::is_valid( $value, $user, $key, self::SALT, self::NOW ) );
	}

	/**
	 * @return array
	 */
	public function invalid_cases() {
		$valid                = self::value();
		list( $expire, $mac ) = explode( '.', $valid );
		return array(
			'expired'              => array( self::value( 'alice', self::KEY, self::NOW - 1 ) ),
			'expiry extended'      => array( ( $expire + 3600 ) . '.' . $mac ),
			'signature changed'    => array( $expire . '.' . strrev( $mac ) ),
			'other user'           => array( $valid, 'bob' ),
			'other session'        => array( self::value( 'alice|token1' ), 'alice|token2' ),
			'username only'        => array( self::value( 'alice|token1' ), 'alice' ),
			'anonymous user'       => array( $valid, SFile_Cookie::get_anon_user() ),
			'other folder'         => array( $valid, 'alice', 'pv_sites_124' ),
			'other salt'           => array( self::value( 'alice', self::KEY, self::NOW + 60, 'other' ) ),
			'empty'                => array( '' ),
			'no signature'         => array( (string) $expire ),
			'expiry not a number'  => array( '1e9.' . $mac ),
			'negative expiry'      => array( '-1.' . $mac ),
			'old encrypted format' => array( 'eyJpdiI6IkFCQyIsInZhbHVlIjoiWFlaIn0=' ),
		);
	}

	/**
	 * @dataProvider key_cases
	 *
	 * @param array        $segments The folder.
	 * @param string|false $expected Its cookie name, false if it cannot have one.
	 */
	public function test_cookie_key( $segments, $expected ) {
		$this->assertSame( $expected, SFile_Cookie::cookie_key( $segments ) );
	}

	/**
	 * @return array
	 */
	public function key_cases() {
		return array(
			'a Space'       => array( array( 'sites', '123' ), 'pv_sites_123' ),
			'a dash'        => array( array( 'kisd-archive', '2019' ), 'pv_kisd-archive_2019' ),
			'no folder'     => array( array(), false ),
			'underscore'    => array( array( 'exports', '1_2' ), false ),
			'dot'           => array( array( 'avatars', 'a.b' ), false ),
			'space'         => array( array( 'sites', '1 2' ), false ),
			'bracket'       => array( array( 'sites', '1[2]' ), false ),
			'empty segment' => array( array( 'sites', '' ), false ),
		);
	}

	/**
	 * @dataProvider find_cases
	 *
	 * @param array        $cookies  The request's cookies.
	 * @param string|false $expected The cookie name found.
	 */
	public function test_find_cookie_key( $cookies, $expected ) {
		$this->assertSame( $expected, SFile_Cookie::find_cookie_key( array( 'sites', '123', '2024', '05' ), $cookies ) );
	}

	/**
	 * @return array
	 */
	public function find_cases() {
		return array(
			'none'               => array( array(), false ),
			'the folder'         => array( array( 'pv_sites_123_2024_05' => 'x' ), 'pv_sites_123_2024_05' ),
			'a parent'           => array( array( 'pv_sites_123' => 'x' ), 'pv_sites_123' ),
			'most specific wins' => array(
				array(
					'pv_sites_123'      => 'x',
					'pv_sites_123_2024' => 'x',
				),
				'pv_sites_123_2024',
			),
			'root folder'        => array( array( 'pv_sites' => 'x' ), 'pv_sites' ),
			'a sibling'          => array(
				array(
					'pv_sites_12'   => 'x',
					'pv_sites_1234' => 'x',
				),
				false,
			),
			'other cookies'      => array( array( 'wordpress_logged_in_abc' => 'x' ), false ),
		);
	}

	public function test_a_folder_with_an_underscore_is_not_unlocked_by_its_lookalike() {
		$cookies = array(
			'pv_exports_1_2' => 'x',
			'pv_exports'     => 'x',
		);
		$this->assertSame( 'pv_exports_1_2', SFile_Cookie::find_cookie_key( array( 'exports', '1', '2' ), $cookies ) );
		$this->assertSame( 'pv_exports', SFile_Cookie::find_cookie_key( array( 'exports', '1_2' ), $cookies ) );
		$this->assertFalse( SFile_Cookie::find_cookie_key( array( 'exports', '1_2' ), array( 'pv_exports_1_2' => 'x' ) ) );
	}

	/**
	 * @dataProvider owner_cases
	 *
	 * @param array        $cookies  The request's cookies.
	 * @param string|false $expected The owner.
	 */
	public function test_extract_owner( $cookies, $expected ) {
		$this->assertSame( $expected, SFile_Cookie::extract_owner( $cookies ) );
	}

	/**
	 * @return array
	 */
	public function owner_cases() {
		return array(
			'logged in'    => array(
				array(
					'pv_sites_1'              => 'x',
					'wordpress_logged_in_abc' => 'alice|1700000000|token|hmac',
				),
				'alice|token',
			),
			'no login'     => array( array( 'wordpress_abc' => 'alice|1|t|h' ), false ),
			'wrong format' => array( array( 'wordpress_logged_in_abc' => 'alice|1700000000' ), false ),
			'array value'  => array( array( 'wordpress_logged_in_abc' => array( 'alice|1|t|h' ) ), false ),
		);
	}
}
