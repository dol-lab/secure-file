<?php
/**
 * Requests against a running site: the server rewrite, the cookie round trip and the headers of
 * real responses. Fixtures come from fixtures.php, so any site with secure-file set up will do.
 * Run where wp-cli reaches the site (readme, "Tests").
 *
 * @package sfile
 */

use PHPUnit\Framework\TestCase;

class Test_Http extends TestCase {

	/** @var array{base: string, entry: string, logged_in: string} What fixtures.php set up. */
	private static $site;

	/** @var string[] Cookies minted once per run, by name. */
	private static $minted = array();

	/** @var bool Whether requests ask PHP to send the files itself where nginx would (Test_Http_Php). */
	protected static $php = false;

	public static function setUpBeforeClass(): void {
		self::$minted = array(); // Bound to the fixture user, who is new each setup.
		$json         = self::wp( 'setup' );
		self::$site   = json_decode( $json, true );
		if ( ! is_array( self::$site ) ) {
			self::fail( "fixtures.php setup printed no JSON:\n$json" );
		}
		$origin = getenv( 'SFILE_TEST_URL' );
		if ( $origin ) {
			foreach ( array( 'base', 'entry' ) as $key ) {
				self::$site[ $key ] = preg_replace( '#^https?://[^/]+#', rtrim( $origin, '/' ), self::$site[ $key ] );
			}
		}
	}

	public static function tearDownAfterClass(): void {
		self::wp( 'teardown' );
	}

	/**
	 * Run fixtures.php through wp-cli (`SFILE_TEST_WP`, default `wp`).
	 *
	 * @param string $action setup or teardown.
	 * @return string What it printed.
	 */
	private static function wp( $action ) {
		$wp  = getenv( 'SFILE_TEST_WP' ) ? getenv( 'SFILE_TEST_WP' ) : 'wp';
		$cmd = $wp . ' eval-file ' . escapeshellarg( __DIR__ . '/fixtures.php' ) . ' ' . $action . ' 2>&1';
		exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- the test drives wp-cli.
		if ( 0 !== $code ) {
			self::fail( "$cmd failed:\n" . implode( "\n", $out ) );
		}
		return end( $out );
	}

	/**
	 * GET a URL.
	 *
	 * @param string   $url     Absolute, or a path under the fixture folder.
	 * @param string[] $cookies `name=value` pairs.
	 * @param string[] $headers Request headers.
	 * @return array{status: int, headers: array<string, string[]>, body: string}
	 */
	private function get( $url, array $cookies = array(), array $headers = array() ) {
		if ( ! preg_match( '#^https?://#', $url ) ) {
			$url = self::$site['base'] . '/' . $url;
		}
		if ( static::$php ) {
			// Appended after the server rewrite's own sfile_x_accel=1, and the last one wins.
			$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . 'sfile_x_accel=0';
		}
		if ( $cookies ) {
			$headers[] = 'Cookie: ' . implode( '; ', $cookies );
		}
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER         => true,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_PATH_AS_IS     => true,
			)
		);
		$raw = curl_exec( $ch );
		$this->assertIsString( $raw, curl_error( $ch ) );
		$head_size = curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
		$response  = array(
			'status'  => curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ),
			'headers' => array(),
			'body'    => substr( $raw, $head_size ),
		);
		foreach ( explode( "\r\n", substr( $raw, 0, $head_size ) ) as $line ) {
			if ( str_contains( $line, ':' ) ) {
				list( $name, $value )                         = explode( ':', $line, 2 );
				$response['headers'][ strtolower( $name ) ][] = trim( $value );
			}
		}
		return $response;
	}

	/**
	 * A response header, the first if there are several.
	 *
	 * @param array  $response From get().
	 * @param string $name     Lowercase.
	 * @return string|null
	 */
	private function header( array $response, $name ) {
		return $response['headers'][ $name ][0] ?? null;
	}

	/**
	 * The `pv_` cookies a response sets, as `name=value`, deletions included.
	 *
	 * @param array $response From get().
	 * @return string[]
	 */
	private function pv_cookies( array $response ) {
		$cookies = array();
		foreach ( $response['headers']['set-cookie'] ?? array() as $line ) {
			if ( str_starts_with( $line, 'pv_' ) ) {
				$cookies[] = strtok( $line, ';' );
			}
		}
		return $cookies;
	}

	/**
	 * The cookie a first request mints for a file, the same one for the whole run.
	 *
	 * @param string $path      Under the fixture folder.
	 * @param bool   $logged_in As the fixture user, or anonymous.
	 * @return string `name=value`.
	 */
	private function mint( $path, $logged_in ) {
		$key = $path . (int) $logged_in;
		if ( ! isset( self::$minted[ $key ] ) ) {
			$response = $this->get( $path, $logged_in ? array( self::$site['logged_in'] ) : array() );
			$this->assertSame( 200, $response['status'] );
			$this->assertCount( 1, $this->pv_cookies( $response ) );
			self::$minted[ $key ] = $this->pv_cookies( $response )[0];
		}
		return self::$minted[ $key ];
	}

	/**
	 * Cookies of the fixture user with access to members/.
	 *
	 * @return string[]
	 */
	private function member() {
		return array( self::$site['logged_in'], $this->mint( 'members/a.jpg', true ) );
	}

	/**
	 * Cookies of a visitor with access to open/.
	 *
	 * @return string[]
	 */
	private function visitor() {
		return array( $this->mint( 'open/a.jpg', false ) );
	}

	/**
	 * Whether nginx sent a file under open/ (readme, "nginx sends the file"): it answers two
	 * ranges with a multipart body, PHP with the whole file.
	 *
	 * @param string $path Under the fixture folder, at least two bytes long.
	 * @return bool
	 */
	private function sent_by_nginx( $path ) {
		return 206 === $this->get( $path, $this->visitor(), array( 'Range: bytes=0-0,1-1' ) )['status'];
	}

	public function test_first_request_mints_a_signed_cookie_for_the_folder() {
		$response = $this->get( 'members/a.jpg', array( self::$site['logged_in'] ) );

		$this->assertSame( 200, $response['status'] );
		$this->assertMatchesRegularExpression( '/^pv_sfile-http-test_members=\d{10}\.[A-Za-z0-9_-]{22}$/', $this->pv_cookies( $response )[0] ?? '' );
		$set_cookie = implode( "\n", $response['headers']['set-cookie'] );
		$this->assertStringContainsStringIgnoringCase( 'httponly', $set_cookie );
		$this->assertStringContainsStringIgnoringCase( 'samesite=strict', $set_cookie );
		$this->assertStringContainsStringIgnoringCase( 'path=/', $set_cookie );
	}

	public function test_valid_cookie_serves_without_a_new_one() {
		$response = $this->get( 'members/a.jpg', $this->member() );

		$this->assertSame( 200, $response['status'] );
		$this->assertArrayNotHasKey( 'set-cookie', $response['headers'] );
		$this->assertSame( 1000, strlen( $response['body'] ) );
		$this->assertSame( 'image/jpeg', $this->header( $response, 'content-type' ) );
		$this->assertSame( 'bytes', $this->header( $response, 'accept-ranges' ) );
		$this->assertSame( 'Cookie', $this->header( $response, 'vary' ) );
		$this->assertSame( 'private, max-age=3600', $this->header( $response, 'cache-control' ) );
		$this->assertNotContains( 'sandbox', $response['headers']['content-security-policy'] ?? array() );
		$this->assertMatchesRegularExpression( '/^"[0-9a-f]+-[0-9a-f]+"$/', $this->header( $response, 'etag' ) );
	}

	public function test_versioned_url_is_cached_for_a_year() {
		$response = $this->get( 'members/a.jpg?v=1', $this->member() );

		$this->assertSame( 'private, max-age=31536000, immutable', $this->header( $response, 'cache-control' ) );
	}

	public function test_bad_cookie_is_deleted_and_replaced() {
		list( $name, $value ) = explode( '=', $this->mint( 'members/a.jpg', true ), 2 );
		$bad_values           = array(
			'garbage' => 'VmIxR1BpempiUkV%3D',
			'altered' => substr( $value, 0, -1 ) . ( str_ends_with( $value, 'x' ) ? 'y' : 'x' ),
			'expired' => '1000000000.' . explode( '.', $value )[1],
		);
		foreach ( $bad_values as $label => $bad ) {
			$response = $this->get( 'members/a.jpg', array( self::$site['logged_in'], "$name=$bad" ) );

			$this->assertSame( 200, $response['status'], $label );
			$names = array_map( fn( $c ) => strtok( $c, '=' ), $this->pv_cookies( $response ) );
			$this->assertSame( array( $name, $name ), $names, $label );
		}
	}

	public function test_cookie_is_bound_to_the_user() {
		$response = $this->get( 'members/a.jpg', array( $this->mint( 'members/a.jpg', true ) ) );

		$this->assertSame( 403, $response['status'] );
	}

	/**
	 * The fast path cannot check the login cookie, so the folder cookie is bound to its session token.
	 */
	public function test_cookie_is_bound_to_the_session() {
		$login_name = strtok( self::$site['logged_in'], '=' );
		$forged     = $login_name . '=' . rawurlencode( 'sfile-http-test|9999999999|forged|forged' );
		$response   = $this->get( 'members/a.jpg', array( $forged, $this->mint( 'members/a.jpg', true ) ) );

		$this->assertSame( 403, $response['status'] );
	}

	public function test_refused_image_gets_an_error_image() {
		$response = $this->get( 'members/a.jpg' );

		$this->assertSame( 403, $response['status'] );
		$this->assertStringStartsWith( 'image/svg+xml', $this->header( $response, 'content-type' ) );
		$this->assertStringContainsString( 'no-store', $this->header( $response, 'cache-control' ) );
	}

	public function test_refused_document_shows_the_filter_message() {
		$response = $this->get( 'members/a.pdf' );

		$this->assertSame( 403, $response['status'] );
		$this->assertStringContainsString( 'sfile-http-test: members only', $response['body'] );
		$this->assertArrayNotHasKey( 'set-cookie', $response['headers'] );
	}

	public function test_ranges() {
		$full = $this->get( 'open/a.jpg', $this->visitor() )['body'];
		$size = strlen( $full );
		$this->assertSame( 200000, $size );

		// Both allowed by RFC 9110: nginx refuses an invalid range and sends several as multipart,
		// PHP ignores them and sends the whole file.
		$nginx   = $this->sent_by_nginx( 'open/a.jpg' );
		$invalid = array( $nginx ? 416 : 200 );

		$cases = array(
			'bytes=-100'         => array( 206, $size - 100, $size - 1 ),
			'bytes=100-199'      => array( 206, 100, 199 ),
			'bytes=100-'         => array( 206, 100, $size - 1 ),
			'bytes=0-9999999999' => array( 206, 0, $size - 1 ),
			'bytes=5-1'          => $invalid,
			'bytes=0-1,5-6'      => array( $nginx ? 206 : 200 ),
			'bytes=a-b'          => $invalid,
			"bytes=$size-"       => array( 416 ),
			'bytes=-0'           => array( 416 ),
		);
		foreach ( $cases as $range => $want ) {
			$response = $this->get( 'open/a.jpg', $this->visitor(), array( "Range: $range" ) );

			$this->assertSame( $want[0], $response['status'], $range );
			if ( 206 === $want[0] && ! isset( $want[1] ) ) {
				$this->assertStringStartsWith( 'multipart/byteranges', $this->header( $response, 'content-type' ), $range );
			} elseif ( 206 === $want[0] ) {
				$this->assertSame( "bytes {$want[1]}-{$want[2]}/$size", $this->header( $response, 'content-range' ), $range );
				$this->assertSame( substr( $full, $want[1], $want[2] - $want[1] + 1 ), $response['body'], $range );
				$this->assertSame( (string) ( $want[2] - $want[1] + 1 ), $this->header( $response, 'content-length' ), $range );
			} elseif ( 416 === $want[0] ) {
				$this->assertSame( "bytes */$size", $this->header( $response, 'content-range' ), $range );
			} else {
				$this->assertSame( $full, $response['body'], $range );
			}
		}
	}

	public function test_if_range() {
		$first = $this->get( 'open/a.jpg', $this->visitor() );
		$cases = array(
			'matching etag' => array( $this->header( $first, 'etag' ), 206 ),
			'stale etag'    => array( '"0-0"', 200 ),
			'matching date' => array( $this->header( $first, 'last-modified' ), 206 ),
		);
		foreach ( $cases as $label => list( $if_range, $status ) ) {
			$response = $this->get( 'open/a.jpg', $this->visitor(), array( 'Range: bytes=0-9', "If-Range: $if_range" ) );
			$this->assertSame( $status, $response['status'], $label );
		}
	}

	public function test_conditional_get() {
		$first = $this->get( 'open/a.jpg', $this->visitor() );
		$etag  = $this->header( $first, 'etag' );
		$date  = $this->header( $first, 'last-modified' );
		$cases = array(
			'exact etag'            => array( array( "If-None-Match: $etag" ), 304 ),
			'weak etag'             => array( array( "If-None-Match: W/$etag" ), 304 ),
			'etag in a list'        => array( array( "If-None-Match: \"x\", $etag" ), 304 ),
			'star'                  => array( array( 'If-None-Match: *' ), 304 ),
			'same date'             => array( array( "If-Modified-Since: $date" ), 304 ),
			'older date'            => array( array( 'If-Modified-Since: Mon, 01 Jan 2001 00:00:00 GMT' ), 200 ),
			'etag wins over a date' => array( array( 'If-None-Match: "x"', "If-Modified-Since: $date" ), 200 ),
		);
		foreach ( $cases as $label => list( $headers, $status ) ) {
			$response = $this->get( 'open/a.jpg', $this->visitor(), $headers );
			$this->assertSame( $status, $response['status'], $label );
			if ( 304 === $status ) {
				$this->assertSame( '', $response['body'], $label );
			}
		}
	}

	/**
	 * Without a cookie WordPress loads, and it slashes $_SERVER: the quotes of the ETag must still match.
	 */
	public function test_conditional_get_through_wordpress() {
		$etag     = $this->header( $this->get( 'members/a.jpg', $this->member() ), 'etag' );
		$response = $this->get( 'members/a.jpg', array( self::$site['logged_in'] ), array( "If-None-Match: $etag" ) );

		$this->assertSame( 304, $response['status'] );
	}

	public function test_types() {
		$this->assertSame( 'application/octet-stream', $this->header( $this->get( 'open/noext', $this->visitor() ), 'content-type' ) );
		foreach ( array(
			'a.svg'  => 'image/svg+xml',
			'a.html' => 'text/html',
		) as $file => $type ) {
			$response = $this->get( "open/$file", $this->visitor() );
			$this->assertStringStartsWith( $type, $this->header( $response, 'content-type' ), $file );
			$this->assertContains( 'sandbox', $response['headers']['content-security-policy'] ?? array(), $file );
		}
	}

	/**
	 * Names a URL has to encode reach their file, whoever sends it. A header cannot carry a
	 * trailing space or a line break, so PHP sends those even where nginx would.
	 */
	public function test_odd_names_reach_their_file() {
		$nginx = $this->sent_by_nginx( 'open/a.jpg' );
		foreach ( array(
			'Prüfung 100% #1?+&=.txt' => $nginx,
			'end.txt '                => false,
			"line\nbreak.txt"         => false,
		) as $name => $by_nginx ) {
			$path = 'open/' . rawurlencode( $name );
			$this->assertSame( $name, $this->get( $path, $this->visitor() )['body'], $name );
			$this->assertSame( $by_nginx, $this->sent_by_nginx( $path ), $name );
		}
	}

	public function test_paths_outside_uploads_and_missing_files() {
		$entry = self::$site['entry'];

		$this->assertSame( 403, $this->get( $entry . '../plugins/secure-file/readme.md', $this->member() )['status'] );
		$this->assertSame( 404, $this->get( $entry . 'sfile-http-test/open/a.jpg%00.jpg', $this->member() )['status'] );
		$this->assertSame( 404, $this->get( 'open/nope.jpg', $this->visitor() )['status'] );
	}

	public function test_access_is_decided_on_the_resolved_folder() {
		$entry = self::$site['entry'] . 'sfile-http-test/';

		// Into open/: its own cookie serves it, so the request was judged as open/.
		$response = $this->get( $entry . 'members/../open/a.jpg', $this->visitor() );
		$this->assertSame( 200, $response['status'] );
		$this->assertArrayNotHasKey( 'set-cookie', $response['headers'] );

		$this->assertSame( 403, $this->get( $entry . 'open/../members/a.pdf', $this->visitor() )['status'] );
	}

	public function test_visitor_cookie_names_the_folder() {
		$this->assertStringStartsWith( 'pv_sfile-http-test_open=', $this->mint( 'open/a.jpg', false ) );
	}

	public function test_folder_name_with_underscore_is_granted_without_a_cookie() {
		$response = $this->get( 'odd_name/a.txt' );

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( array(), $this->pv_cookies( $response ) );
	}

	public function test_per_file_decision_mints_no_cookie() {
		$response = $this->get( 'perfile/yes.txt' );
		$this->assertSame( 200, $response['status'] );
		$this->assertSame( array(), $this->pv_cookies( $response ) );

		$this->assertSame( 403, $this->get( 'perfile/no.txt' )['status'] );
	}
}
