<?php
/**
 * Contains filters and actions for the secure-file plugin.
 *
 * @package plugin secure-file
 */

/**
 * Triggered on plugin activation.
 * Dies and disables Plugin if requirements are not met.
 *
 * @return void
 */
function sfile_activate_plugin() {
	require_once __DIR__ . '/sfile-install-checks.php';

	$msg   = array();
	$msg[] = sfile_check_wp();
	$msg[] = sfile_check_php();
	$msg[] = sfile_check_config();
	$msg[] = sfile_check_htaccess();
	$msg[] = sfile_check_uploads();

	$msg = array_filter( $msg );

	if ( ! empty( $msg ) ) {
		array_unshift( $msg, __( 'The plugin could not be activated.', 'sfile' ) );
		$msg[] = '<a href="' . admin_url( 'plugins.php' ) . '">' . __( 'go back', 'sfile' ) . '</a>';
		$elems = implode( '</p><p>', $msg );
		$msg   = "
			<p>$elems</p>
			<style>code{background-color:whitesmoke;display:inline-block;padding:10px;}</style>
		";
		wp_die( wp_kses_post( $msg ) );
	}
}


/** Delete all secure-file cookies from the client on logout */
function sfile_delete_all_cookies() {
	require_once __DIR__ . '/class-sfile-cookie.php';
	$cookie = new SFile_Cookie();
	$cookie->remove_all_file_cookies();
}

/**
 * Puts the main site's uploads under sites/1, like every other site's.
 *
 * WordPress keeps the main site's uploads in the uploads root (uploads/2024/01/...), but
 * access is granted per folder, and the folder naming a site is sites/<blog_id>.
 *
 * @param array $uploads See wp_upload_dir().
 * @return array
 */
function sfile_change_main_site_upload_dir( $uploads ) {
	$site_dir = is_multisite() ? '/sites/1' : '/1';
	if ( 1 !== get_current_blog_id() || str_ends_with( $uploads['basedir'], $site_dir ) ) {
		return $uploads;
	}
	$uploads['basedir'] .= $site_dir;
	$uploads['baseurl'] .= $site_dir;
	$uploads['path']     = $uploads['basedir'] . $uploads['subdir'];
	$uploads['url']      = $uploads['baseurl'] . $uploads['subdir'];
	return $uploads;
}
