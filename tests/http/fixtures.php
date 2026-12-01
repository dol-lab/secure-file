<?php
/**
 * Creates and removes what the HTTP test reads: files under uploads/sfile-http-test/, a user, and
 * the mu-plugin granting those folders (fixture-filter.php).
 *
 *     wp eval-file tests/http/fixtures.php setup     # prints the URLs and the user's cookie as JSON
 *     wp eval-file tests/http/fixtures.php teardown
 *
 * Setup tears down first, so a run that died halfway leaves nothing behind for long.
 *
 * @package sfile
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- a wp-cli script writing its own fixtures.

const SFILE_HTTP_ROOT  = 'sfile-http-test';
const SFILE_HTTP_LOGIN = 'sfile-http-test';

/**
 * Where secure-file looks for uploads (SFile_Manager::__construct()), and their URL.
 *
 * @return string[] Directory and URL, without trailing slash.
 */
function sfile_http_uploads() {
	if ( defined( 'UPLOADS' ) ) {
		return array( rtrim( ABSPATH, '/' ) . '/' . UPLOADS, site_url( UPLOADS ) );
	}
	return array( WP_CONTENT_DIR . '/uploads', WP_CONTENT_URL . '/uploads' );
}

/**
 * Remove the fixtures, whatever is left of them.
 *
 * @return void
 */
function sfile_http_teardown() {
	$dir = sfile_http_uploads()[0] . '/' . SFILE_HTTP_ROOT;
	if ( is_dir( $dir ) ) {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $dir );
	}
	if ( file_exists( WPMU_PLUGIN_DIR . '/sfile-http-test-fixture.php' ) ) {
		unlink( WPMU_PLUGIN_DIR . '/sfile-http-test-fixture.php' );
	}
	$user = get_user_by( 'login', SFILE_HTTP_LOGIN );
	if ( $user ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $user->ID );
		} else {
			wp_delete_user( $user->ID );
		}
	}
}

/**
 * Create the fixtures and print what the test needs.
 *
 * @return void
 */
function sfile_http_setup() {
	sfile_http_teardown();
	list( $uploads_dir, $uploads_url ) = sfile_http_uploads();

	$files = array(
		'open/a.jpg'      => random_bytes( 200000 ),
		'open/a.svg'      => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
		'open/a.html'     => '<script>alert(1)</script>',
		'open/noext'      => 'x',
		'members/a.jpg'   => random_bytes( 1000 ),
		'members/a.pdf'   => '%PDF-1.4',
		'odd_name/a.txt'  => 'odd',
		'perfile/yes.txt' => 'yes',
		'perfile/no.txt'  => 'no',
	);
	// Names a URL or header has to carry (test_odd_names_reach_their_file), each holding its name.
	foreach ( array( 'Prüfung 100% #1?+&=.txt', 'end.txt ', "line\nbreak.txt" ) as $name ) {
		$files[ 'open/' . $name ] = $name;
	}
	foreach ( $files as $path => $content ) {
		$file = $uploads_dir . '/' . SFILE_HTTP_ROOT . '/' . $path;
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, $content );
	}
	copy( __DIR__ . '/fixture-filter.php', WPMU_PLUGIN_DIR . '/sfile-http-test-fixture.php' );

	$user_id = wp_insert_user(
		array(
			'user_login' => SFILE_HTTP_LOGIN,
			'user_pass'  => wp_generate_password( 32 ),
			'user_email' => SFILE_HTTP_LOGIN . '@example.invalid',
		)
	);
	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( $user_id );
	}

	$origin = preg_replace( '#^(https?://[^/]+).*$#', '$1', $uploads_url );
	echo wp_json_encode(
		array(
			'base'      => $uploads_url . '/' . SFILE_HTTP_ROOT,
			'entry'     => $origin . '/wp-config.php?sfile=', // Where the server rewrites uploads to (readme, "Setup").
			'logged_in' => LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' ) ),
		)
	);
}

if ( 'setup' === ( $args[0] ?? '' ) ) {
	sfile_http_setup();
} elseif ( 'teardown' === ( $args[0] ?? '' ) ) {
	sfile_http_teardown();
} else {
	WP_CLI::error( 'Usage: wp eval-file tests/http/fixtures.php setup|teardown' );
}
