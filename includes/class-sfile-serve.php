<?php
/**
 * File serving for secure-file plugin.
 *
 * @package sfile
 */

// Autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Sends a file the request may read: whole, as one byte range, or as 304.
 *
 * Runs with and without WordPress loaded. Loaded, WordPress has added slashes to
 * $_SERVER (wp_magic_quotes), so request headers are read through header_value().
 */
class ServeFile {

	/** @var string Query parameter that marks a URL as versioned (`file.pdf?v=<mtime>`). */
	const VERSION_PARAM = 'v';

	/** @var int Seconds a versioned URL may be cached: its content never changes. */
	const MAX_AGE_VERSIONED = 31536000;

	/** @var int Seconds an unversioned URL may be cached: how long a replaced file can show stale. */
	const MAX_AGE = 3600;

	/** @var string[] Types a browser renders as a document that can run scripts when opened directly. */
	const ACTIVE_TYPES = array( 'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml' );

	/** @var string The nginx location that sends a file PHP hands over (readme, "nginx sends the file"). */
	const X_ACCEL_LOCATION = '@sfile';

	/** @var string Absolute path to the file. */
	private $abs_path;

	/** @var int File size in bytes. */
	private $filesize;

	/** @var int Modification time of the file. */
	private $mtime;

	/** @var bool Whether the client may cache this response. */
	private $cacheable;

	/**
	 * Set up the file to send.
	 *
	 * @param string $abs_path  Absolute path to the file.
	 * @param bool   $cacheable False for placeholders served under another file's URL.
	 */
	public function __construct( $abs_path, $cacheable = true ) {
		$this->abs_path  = $abs_path;
		$this->cacheable = $cacheable;
		$this->filesize  = (int) filesize( $abs_path );
		$this->mtime     = (int) filemtime( $abs_path );
	}

	/**
	 * Send the file, one byte range of it, or a 304 when the client's copy is current.
	 *
	 * A placeholder (not cacheable) is always sent whole: it is not the file the client
	 * asked for, and a 206 or 304 would overwrite the refusal's status code.
	 *
	 * @param string $x_accel_path The file's path below nginx's document root, for nginx to send it; '' to send it from PHP.
	 * @return void
	 */
	public function serve( $x_accel_path = '' ) {
		// A buffer opened by php.ini or a plugin would hold the whole file in memory.
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$type = self::mime_type( $this->abs_path );
		header( 'Content-Type: ' . $type );
		if ( in_array( $type, self::ACTIVE_TYPES, true ) ) {
			// Opened directly, an uploaded page or SVG would run its scripts as the site. Sandboxed, it
			// gets an origin of its own and no scripts; in an <img> or as a download nothing changes.
			header( 'Content-Security-Policy: sandbox' );
		}

		if ( ! $this->cacheable ) {
			header( 'Cache-Control: no-store, max-age=0' );
			$this->send( 0, $this->filesize );
			return;
		}

		$etag = self::etag( $this->mtime, $this->filesize );
		$this->send_cache_headers( $etag );

		if ( self::can_x_accel( $x_accel_path, $type ) ) {
			// nginx answers ranges and conditional requests itself, with an ETag of the same format.
			header( 'X-Sfile-Path: ' . $x_accel_path );
			header( 'X-Accel-Redirect: ' . self::X_ACCEL_LOCATION );
			return;
		}

		header( 'Accept-Ranges: bytes' );

		if ( self::is_not_modified( $etag, $this->mtime, self::header_value( 'HTTP_IF_NONE_MATCH' ), self::header_value( 'HTTP_IF_MODIFIED_SINCE' ) ) ) {
			header( StatusCodes::httpHeaderFor( 304 ) );
			return;
		}

		$range = self::range( self::header_value( 'HTTP_RANGE' ), self::header_value( 'HTTP_IF_RANGE' ), $etag, $this->mtime, $this->filesize );
		if ( null === $range ) {
			$this->send( 0, $this->filesize );
		} elseif ( false === $range ) {
			header( StatusCodes::httpHeaderFor( 416 ) );
			header( 'Content-Range: bytes */' . $this->filesize );
		} else {
			list( $start, $end ) = $range;
			header( StatusCodes::httpHeaderFor( 206 ) );
			header( "Content-Range: bytes $start-$end/$this->filesize" );
			$this->send( $start, $end - $start + 1 );
		}
	}

	/**
	 * Whether nginx may send the file. Of the response that hands it over, nginx keeps
	 * Content-Type, Cache-Control and Set-Cookie: a type that needs its
	 * Content-Security-Policy stays with PHP, as does a path a header cannot carry
	 * (control characters, or a space at the end, which header parsing trims).
	 *
	 * @param string $path The file's path below nginx's document root, '' if nginx cannot send it.
	 * @param string $type The file's mime type.
	 * @return bool
	 */
	public static function can_x_accel( $path, $type ) {
		return '' !== $path
			&& ! in_array( $type, self::ACTIVE_TYPES, true )
			&& ! preg_match( '/ $|[\x00-\x1f\x7f]/', $path );
	}

	/**
	 * Send `$length` bytes of the file, from `$start` on.
	 *
	 * @param int $start  First byte.
	 * @param int $length Number of bytes.
	 * @return void
	 */
	private function send( $start, $length ) {
		header( 'Content-Length: ' . $length );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- WordPress may not be loaded.
		$file   = fopen( $this->abs_path, 'rb' );
		$output = fopen( 'php://output', 'wb' );
		stream_copy_to_stream( $file, $output, $length, $start );
		fclose( $file );
		fclose( $output );
		// phpcs:enable
	}

	/**
	 * Send the headers that let the browser keep and revalidate the file.
	 *
	 * @param string $etag The file's ETag.
	 * @return void
	 */
	private function send_cache_headers( $etag ) {
		$versioned = self::is_versioned( self::header_value( 'REQUEST_URI' ) );
		$max_age   = $versioned ? self::MAX_AGE_VERSIONED : self::MAX_AGE;
		header( 'Cache-Control: private, max-age=' . $max_age . ( $versioned ? ', immutable' : '' ) );
		// Authorization depends on the cookies, so no shared cache may reuse this response.
		header( 'Vary: Cookie' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $this->mtime ) . ' GMT' );
		header( 'ETag: ' . $etag );
	}

	/**
	 * The ETag of a file, in the format nginx uses for static files: `"<mtime>-<size>"` in hex.
	 *
	 * @param int $mtime    Modification time.
	 * @param int $filesize Size in bytes.
	 * @return string
	 */
	public static function etag( $mtime, $filesize ) {
		return sprintf( '"%x-%x"', $mtime, $filesize );
	}

	/**
	 * Whether the client's copy is current. If-None-Match wins over If-Modified-Since (RFC 9110, 13.2.2).
	 *
	 * @param string $etag              The file's ETag.
	 * @param int    $mtime             The file's modification time.
	 * @param string $if_none_match     The If-None-Match header, '' if absent.
	 * @param string $if_modified_since The If-Modified-Since header, '' if absent.
	 * @return bool
	 */
	public static function is_not_modified( $etag, $mtime, $if_none_match, $if_modified_since ) {
		if ( '' !== $if_none_match ) {
			// A list of tags, compared weakly (a proxy that compresses marks them W/).
			$tags = array_map( 'trim', explode( ',', str_replace( 'W/', '', $if_none_match ) ) );
			return '*' === $if_none_match || in_array( $etag, $tags, true );
		}
		$since = strtotime( $if_modified_since );
		return $since && $since >= $mtime;
	}

	/**
	 * The one byte range the request asks for, as inclusive [ start, end ].
	 *
	 * Several ranges would need a multipart body, which nothing reading uploads needs:
	 * like an invalid range, they are ignored and get the whole file (RFC 9110 allows this).
	 *
	 * @param string $range    The Range header, '' if absent.
	 * @param string $if_range The If-Range header, '' if absent.
	 * @param string $etag     The file's ETag.
	 * @param int    $mtime    The file's modification time.
	 * @param int    $filesize The file's size in bytes.
	 * @return int[]|false|null Null for the whole file, false if the range lies outside the file.
	 */
	public static function range( $range, $if_range, $etag, $mtime, $filesize ) {
		if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $m ) || '' === $m[1] . $m[2] ) {
			return null;
		}
		// The client resumes a copy it has: if that copy is outdated, it needs the whole file.
		if ( '' !== $if_range && $if_range !== $etag && strtotime( $if_range ) !== $mtime ) {
			return null;
		}

		list( , $first, $last ) = $m;
		if ( '' === $first ) { // bytes=-n: the last n bytes.
			return ( (int) $last > 0 && $filesize > 0 )
				? array( max( 0, $filesize - (int) $last ), $filesize - 1 )
				: false;
		}
		if ( '' !== $last && (int) $last < (int) $first ) {
			return null;
		}
		if ( (int) $first >= $filesize ) {
			return false;
		}
		$end = '' === $last ? $filesize - 1 : min( (int) $last, $filesize - 1 );
		return array( (int) $first, $end );
	}

	/**
	 * The mime type, by extension: the file's bytes are never read for it.
	 *
	 * @param string $path The file path or name.
	 * @return string
	 */
	public static function mime_type( $path ) {
		$map = new League\MimeTypeDetection\GeneratedExtensionToMimeTypeMap();
		return $map->lookupMimeType( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) ?? 'application/octet-stream';
	}

	/**
	 * Whether the request names a version of the file. Whoever renders such a URL changes the
	 * version when the file changes, so the browser may keep it for good; a bare URL (as written
	 * into post content) has to be checked again soon, or a file replaced under it shows stale.
	 *
	 * Read from REQUEST_URI: the rewrite to `?sfile=` drops the original query from `$_GET`.
	 *
	 * @param string $request_uri The request URI.
	 * @return bool
	 */
	public static function is_versioned( $request_uri ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress may not be loaded.
		$query = (string) parse_url( $request_uri, PHP_URL_QUERY );
		parse_str( $query, $params );
		return isset( $params[ self::VERSION_PARAM ] ) && '' !== $params[ self::VERSION_PARAM ];
	}

	/**
	 * A value from $_SERVER, without the slashes WordPress adds once it is loaded.
	 *
	 * @param string $key The $_SERVER key, like HTTP_RANGE.
	 * @return string
	 */
	private static function header_value( $key ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only compared against computed values or parsed.
		return isset( $_SERVER[ $key ] ) ? trim( stripslashes( (string) $_SERVER[ $key ] ) ) : '';
	}
}
