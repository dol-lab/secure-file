<?php
/**
 * Plugin Name: Secure File HTTP test fixture
 * Description: Grants the folders under uploads/sfile-http-test/ that secure-file's HTTP test asks for. Copied into the mu-plugins directory and removed again by the test (tests/http/fixtures.php).
 *
 * @package sfile
 */

add_filter(
	'secure_file_cookie',
	function ( $args, $file_url, $is_logged_in ) {
		if ( 'sfile-http-test' !== ( $args['dir'][0] ?? '' ) ) {
			return $args;
		}
		$folder      = $args['dir'][1] ?? '';
		$args['dir'] = array_slice( $args['dir'], 0, 2 );

		switch ( $folder ) {
			case 'open': // Everyone.
			case 'odd_name': // Everyone, but the name cannot carry a cookie.
				$args['can_access'] = true;
				break;
			case 'members':
				$args['can_access'] = $is_logged_in;
				$args['message']    = 'sfile-http-test: members only';
				break;
			case 'perfile': // Decided per file, never cached in a cookie.
				$args['can_access']    = 'yes.txt' === $args['file'];
				$args['valid_minutes'] = 0;
				break;
		}
		return $args;
	},
	20,
	3
);
