<?php
/**
 * File serving for secure-file plugin.
 *
 * @package sfile
 */

// Autoloader.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Serves files to authenticated users.
 */
class ServeFile {

	/** @var string Query parameter that marks a URL as versioned (`file.pdf?v=<mtime>`). */
	const VERSION_PARAM = 'v';

	/** @var int Seconds a versioned URL may be cached: its content never changes. */
	const MAX_AGE_VERSIONED = 31536000;

	/** @var int Seconds an unversioned URL may be cached: how long a replaced file can show stale. */
	const MAX_AGE = 3600;

	/**
	 * Absolute path to the file.
	 *
	 * @var string
	 */
	private $abs_path;

	/**
	 * File size in bytes.
	 *
	 * @var int
	 */
	private $filesize;

	/**
	 * MIME type detector instance.
	 *
	 * @var League\MimeTypeDetection\FinfoMimeTypeDetector
	 */
	private $mime_detector;

	/**
	 * Whether the client may cache this response.
	 *
	 * @var bool
	 */
	private $cacheable;

	/**
	 * Serve or stream the file.
	 *
	 * @param string $abs_path Absolute path to the file.
	 * @param bool   $cacheable False for placeholders served under another file's URL.
	 */
	public function __construct( $abs_path, $cacheable = true ) {
		$this->abs_path  = $abs_path;
		$this->cacheable = $cacheable;
		$this->filesize  = filesize( $this->abs_path );

		$map                 = new League\MimeTypeDetection\GeneratedExtensionToMimeTypeMap();
		$this->mime_detector = new League\MimeTypeDetection\FinfoMimeTypeDetector( '', $map );
	}

	/**
	 * Serve or stream the file.
	 *
	 * @return void
	 */
	public function serve() {
		// A placeholder is never a range of the file the client asked for, so answer it whole:
		// a 206 would also overwrite the refusal's status code.
		if ( isset( $_SERVER['HTTP_RANGE'] ) && $this->cacheable ) {
			$this->stream_file();
		} else {
			$this->output_headers( $this->filesize );
			readfile( $this->abs_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			flush();
		}
	}

	/**
	 * Streams a file.
	 * Thanks imanghafoori1/laravel-video
	 *
	 * @return void
	 */
	private function stream_file() {

		ob_get_clean();

		$buffer = 1024 * 1024; // 1 MB.

		$start = 0;
		$size  = $this->filesize;
		$end   = $size - 1;
		header( 'Accept-Ranges: 0-' . $end );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- HTTP_RANGE is validated below.
		list( , $range ) = explode( '=', $_SERVER['HTTP_RANGE'], 2 );

		if ( strpos( $range, ',' ) !== false ) {
			header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
			header( "Content-Range: bytes $start-$end/$size" );
			exit;
		}

		if ( '-' === $range ) {
			$start = $size - substr( $range, 1 );
		} else {
			$range = explode( '-', $range );
			$start = $range[0];

			$end = ( isset( $range[1] ) && is_numeric( $range[1] ) ) ? $range[1] : $end;
		}

		if ( $start > $end || $start > $size - 1 || $end >= $size ) {
			header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
			header( "Content-Range: bytes $start-$end/$size" );
			exit;
		}

		$length      = $end - $start + 1;
		$file_stream = fopen( $this->abs_path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fseek( $file_stream, $start );
		header( 'HTTP/1.1 206 Partial Content' );
		header( "Content-Range: bytes $start-$end/" . $size );
		$this->output_headers( $length );

		$i = $start;
		set_time_limit( 0 );
		while ( ! feof( $file_stream ) && $i <= $end ) {

			$bytes_to_read = $buffer;
			if ( ( $i + $bytes_to_read ) > $end ) {
				$bytes_to_read = $end - $i + 1;
			}
			$data = fread( $file_stream, $bytes_to_read ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file data.
			flush();
			$i += $bytes_to_read;
		}
		fclose( $file_stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Set the header for a file.
	 * This is partially WordPress (ms-files.php)
	 *
	 * @param int $content_length The content length in bytes.
	 * @return void
	 */
	private function output_headers( $content_length ) {

		$mimetype = $this->mime_detector->detectMimeTypeFromPath( $this->abs_path );

		header( 'Content-Type: ' . $mimetype ); // always send this.
		if ( $content_length ) {
			header( 'Content-Length: ' . $content_length );
		}

		if ( ! $this->cacheable ) {
			header( 'Cache-Control: no-store, max-age=0' );
			return;
		}

		$last_modified = gmdate( 'D, d M Y H:i:s', @filemtime( $this->abs_path ) );
		$etag          = '"' . md5( $last_modified ) . '"';
		$versioned     = $this->is_versioned();
		$max_age       = $versioned ? self::MAX_AGE_VERSIONED : self::MAX_AGE;
		header( 'Cache-Control: private, max-age=' . $max_age . ( $versioned ? ', immutable' : '' ) );
		// Authorization depends on the cookies, so no shared cache may reuse this response.
		header( 'Vary: Cookie' );
		header( "Last-Modified: $last_modified GMT" );
		header( 'ETag: ' . $etag );
		header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + $max_age ) . ' GMT' );

		// Support for Conditional GET - use stripslashes to avoid formatting.php dependency.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- HTTP headers used only for cache comparison.
		$client_etag = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? stripslashes( $_SERVER['HTTP_IF_NONE_MATCH'] ) : false;

		if ( ! isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
			$_SERVER['HTTP_IF_MODIFIED_SINCE'] = false;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- HTTP header used only for cache comparison.
		$client_last_modified = trim( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
		// If string is empty, return 0. If not, attempt to parse into a timestamp.
		$client_modified_timestamp = $client_last_modified ? strtotime( $client_last_modified . ' UTC' ) : 0;

		// Make a timestamp for our most recent modification...
		$modified_timestamp = strtotime( $last_modified . ' UTC' );

		if ( ( $client_last_modified && $client_etag )
		? ( ( $client_modified_timestamp >= $modified_timestamp ) && ( $client_etag === $etag ) )
		: ( ( $client_modified_timestamp >= $modified_timestamp ) || ( $client_etag === $etag ) )
		) {
			header( StatusCodes::httpHeaderFor( 304 ) );
			exit;
		}
	}

	/**
	 * Whether the request names a version of the file. Whoever renders such a URL changes the
	 * version when the file changes, so the browser may keep it for good; a bare URL (as written
	 * into post content) has to be checked again soon, or a file replaced under it shows stale.
	 *
	 * Read from REQUEST_URI: the rewrite to `?sfile=` drops the original query from `$_GET`.
	 *
	 * @return bool
	 */
	private function is_versioned() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- only parsed for one parameter; WordPress may not be loaded.
		$query = (string) parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_QUERY );
		parse_str( $query, $params );
		return isset( $params[ self::VERSION_PARAM ] ) && '' !== $params[ self::VERSION_PARAM ];
	}
}
