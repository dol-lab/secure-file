<?php
/**
 * Tests for the request logic of ServeFile: validators, ranges, types, versioned URLs.
 *
 * @package sfile
 */

/**
 * ServeFile's pure functions.
 */
class Test_Serve_File extends PHPUnit\Framework\TestCase {

	const MTIME = 1700000000;
	const SIZE  = 100;

	/**
	 * The ETag of the test file.
	 *
	 * @return string
	 */
	private static function etag() {
		return ServeFile::etag( self::MTIME, self::SIZE );
	}

	public function test_etag_uses_nginx_format() {
		$this->assertSame( '"6553f100-64"', self::etag() );
	}

	/**
	 * @dataProvider not_modified_cases
	 *
	 * @param string $if_none_match     If-None-Match.
	 * @param string $if_modified_since If-Modified-Since.
	 * @param bool   $expected          Whether the client's copy is current.
	 */
	public function test_is_not_modified( $if_none_match, $if_modified_since, $expected ) {
		$this->assertSame( $expected, (bool) ServeFile::is_not_modified( self::etag(), self::MTIME, $if_none_match, $if_modified_since ) );
	}

	/**
	 * @return array
	 */
	public function not_modified_cases() {
		$etag   = ServeFile::etag( self::MTIME, self::SIZE );
		$mtime  = gmdate( 'D, d M Y H:i:s', self::MTIME ) . ' GMT';
		$before = gmdate( 'D, d M Y H:i:s', self::MTIME - 1 ) . ' GMT';
		return array(
			'no validators'            => array( '', '', false ),
			'same etag'                => array( $etag, '', true ),
			'weak etag'                => array( 'W/' . $etag, '', true ),
			'etag in a list'           => array( '"a-1", ' . $etag, '', true ),
			'star'                     => array( '*', '', true ),
			'other etag'               => array( '"a-1"', '', false ),
			'etag wins over the date'  => array( '"a-1"', $mtime, false ),
			'date equal to mtime'      => array( '', $mtime, true ),
			'date before mtime'        => array( '', $before, false ),
			'date that does not parse' => array( '', 'yesterday-ish', false ),
		);
	}

	/**
	 * @dataProvider range_cases
	 *
	 * @param string           $range    Range.
	 * @param string           $if_range If-Range.
	 * @param int              $size     File size.
	 * @param int[]|false|null $expected The range, false for a 416, null for the whole file.
	 */
	public function test_range( $range, $if_range, $size, $expected ) {
		$etag = ServeFile::etag( self::MTIME, $size );
		$this->assertSame( $expected, ServeFile::range( $range, $if_range, $etag, self::MTIME, $size ) );
	}

	/**
	 * @return array
	 */
	public function range_cases() {
		$etag = ServeFile::etag( self::MTIME, self::SIZE );
		$date = gmdate( 'D, d M Y H:i:s', self::MTIME ) . ' GMT';
		return array(
			'none'                        => array( '', '', self::SIZE, null ),
			'start and end'               => array( 'bytes=0-9', '', self::SIZE, array( 0, 9 ) ),
			'open end'                    => array( 'bytes=90-', '', self::SIZE, array( 90, 99 ) ),
			'suffix'                      => array( 'bytes=-10', '', self::SIZE, array( 90, 99 ) ),
			'suffix longer than the file' => array( 'bytes=-200', '', self::SIZE, array( 0, 99 ) ),
			'end past the file'           => array( 'bytes=50-500', '', self::SIZE, array( 50, 99 ) ),
			'last byte'                   => array( 'bytes=99-99', '', self::SIZE, array( 99, 99 ) ),
			'start at the end'            => array( 'bytes=100-', '', self::SIZE, false ),
			'empty suffix'                => array( 'bytes=-0', '', self::SIZE, false ),
			'empty file'                  => array( 'bytes=0-', '', 0, false ),
			'suffix of an empty file'     => array( 'bytes=-5', '', 0, false ),
			'end before start'            => array( 'bytes=9-0', '', self::SIZE, null ),
			'several ranges'              => array( 'bytes=0-1,5-6', '', self::SIZE, null ),
			'no numbers'                  => array( 'bytes=-', '', self::SIZE, null ),
			'other unit'                  => array( 'items=0-1', '', self::SIZE, null ),
			'huge start'                  => array( 'bytes=99999999999999999999-', '', self::SIZE, false ),
			'if-range with the etag'      => array( 'bytes=0-9', $etag, self::SIZE, array( 0, 9 ) ),
			'if-range with another etag'  => array( 'bytes=0-9', '"a-1"', self::SIZE, null ),
			'if-range with the date'      => array( 'bytes=0-9', $date, self::SIZE, array( 0, 9 ) ),
			'if-range with another date'  => array( 'bytes=0-9', 'Mon, 01 Jan 2001 00:00:00 GMT', self::SIZE, null ),
		);
	}

	/**
	 * @dataProvider mime_cases
	 *
	 * @param string $path     The file.
	 * @param string $expected Its type.
	 */
	public function test_mime_type( $path, $expected ) {
		$this->assertSame( $expected, ServeFile::mime_type( $path ) );
	}

	/**
	 * @return array
	 */
	public function mime_cases() {
		return array(
			'pdf'                => array( '/u/sites/1/a.pdf', 'application/pdf' ),
			'upper case'         => array( '/u/sites/1/A.JPG', 'image/jpeg' ),
			'svg'                => array( '/u/sites/1/a.svg', 'image/svg+xml' ),
			'html'               => array( '/u/sites/1/a.html', 'text/html' ),
			'unknown extension'  => array( '/u/sites/1/a.qqqx', 'application/octet-stream' ),
			'no extension'       => array( '/u/sites/1/README', 'application/octet-stream' ),
			'extension of a dir' => array( '/u/sites/1.pdf/a', 'application/octet-stream' ),
		);
	}

	public function test_scriptable_types_are_sandboxed() {
		foreach ( array( 'a.svg', 'a.html', 'a.htm', 'a.xhtml', 'a.xml' ) as $file ) {
			$this->assertContains( ServeFile::mime_type( $file ), ServeFile::ACTIVE_TYPES, $file );
		}
		$this->assertNotContains( ServeFile::mime_type( 'a.pdf' ), ServeFile::ACTIVE_TYPES );
	}

	/**
	 * @dataProvider versioned_cases
	 *
	 * @param string $request_uri The request URI.
	 * @param bool   $expected    Whether it names a version.
	 */
	public function test_is_versioned( $request_uri, $expected ) {
		$this->assertSame( $expected, ServeFile::is_versioned( $request_uri ) );
	}

	/**
	 * @return array
	 */
	public function versioned_cases() {
		return array(
			'version'         => array( '/app/uploads/sites/1/a.pdf?v=1700000000', true ),
			'among others'    => array( '/app/uploads/sites/1/a.pdf?x=1&v=abc', true ),
			'empty version'   => array( '/app/uploads/sites/1/a.pdf?v=', false ),
			'other parameter' => array( '/app/uploads/sites/1/a.pdf?x=1', false ),
			'no query'        => array( '/app/uploads/sites/1/a.pdf', false ),
			'no request uri'  => array( '', false ),
		);
	}

	/**
	 * @dataProvider x_accel_cases
	 *
	 * @param string $path     The path below the document root.
	 * @param string $type     The mime type.
	 * @param bool   $expected Whether nginx may send it.
	 */
	public function test_can_x_accel( $path, $type, $expected ) {
		$this->assertSame( $expected, ServeFile::can_x_accel( $path, $type ) );
	}

	/**
	 * @return array
	 */
	public function x_accel_cases() {
		return array(
			'a file'             => array( '/app/uploads/sites/1/a.jpg', 'image/jpeg', true ),
			'odd but carried'    => array( '/app/uploads/sites/1/Prüfung 100% #1?.pdf', 'application/pdf', true ),
			'no path'            => array( '', 'image/jpeg', false ),
			'needs its sandbox'  => array( '/app/uploads/sites/1/a.svg', 'image/svg+xml', false ),
			'trailing space'     => array( '/app/uploads/sites/1/a.pdf ', 'application/pdf', false ),
			'line break'         => array( "/app/uploads/sites/1/a\nb.pdf", 'application/pdf', false ),
			'other control char' => array( "/app/uploads/sites/1/a\tb.pdf", 'application/pdf', false ),
		);
	}
}
