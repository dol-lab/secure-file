<?php
/**
 * Tests for how a requested path becomes a file and the folders access is checked for.
 *
 * @package sfile
 */

/**
 * SFile_Manager::resolve_path() on a temporary uploads directory.
 */
class Test_Resolve_Path extends PHPUnit\Framework\TestCase {

	/** @var string A temporary directory holding uploads/ and its neighbours. */
	private static $root;

	/** @var string The uploads directory, without trailing slash. */
	private static $uploads;

	public static function setUpBeforeClass(): void {
		self::$root    = sys_get_temp_dir() . '/sfile-test-' . getmypid();
		self::$uploads = self::$root . '/uploads';
		$files         = array( 'uploads/sites/1/2024/05/a.pdf', 'uploads/root.txt', 'outside/secret.txt', 'uploads_evil/x.txt', 'uploads/sites/2/b.txt' );
		foreach ( $files as $file ) {
			@mkdir( dirname( self::$root . '/' . $file ), 0777, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			file_put_contents( self::$root . '/' . $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		symlink( self::$root . '/outside/secret.txt', self::$uploads . '/sites/1/link.txt' );
		symlink( self::$root . '/outside', self::$uploads . '/sites/1/linkdir' );
		symlink( self::$uploads . '/sites/2/b.txt', self::$uploads . '/sites/1/other-site.txt' );
	}

	public static function tearDownAfterClass(): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::$root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions -- no WordPress here.
			( $file->isDir() && ! $file->isLink() ) ? rmdir( $file ) : unlink( $file );
		}
		rmdir( self::$root ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_file_in_a_folder() {
		$this->assertSame(
			array( self::$uploads . '/sites/1/2024/05/a.pdf', array( 'sites', '1', '2024', '05' ) ),
			SFile_Manager::resolve_path( self::$uploads, 'sites/1/2024/05/a.pdf' )
		);
	}

	public function test_leading_slash_and_dots_resolve_inside_uploads() {
		$this->assertSame(
			array( self::$uploads . '/sites/2/b.txt', array( 'sites', '2' ) ),
			SFile_Manager::resolve_path( self::$uploads, '/sites/1/../2/./b.txt' )
		);
	}

	public function test_symlink_is_checked_for_its_target_folder() {
		$this->assertSame( array( 'sites', '2' ), SFile_Manager::resolve_path( self::$uploads, 'sites/1/other-site.txt' )[1] );
	}

	/**
	 * @dataProvider refused_cases
	 *
	 * @param string $path   The requested path.
	 * @param int    $status The status it is refused with.
	 */
	public function test_refused( $path, $status ) {
		try {
			SFile_Manager::resolve_path( self::$uploads, $path );
			$this->fail( "Served $path" );
		} catch ( UnexpectedValueException $e ) {
			$this->assertSame( $status, $e->getCode() );
		}
	}

	/**
	 * @return array
	 */
	public function refused_cases() {
		return array(
			'missing'                  => array( 'sites/1/missing.pdf', 404 ),
			'a folder'                 => array( 'sites/1', 404 ),
			'the uploads dir'          => array( '', 403 ),
			'file in the uploads root' => array( 'root.txt', 403 ),
			'traversal'                => array( 'sites/1/../../../outside/secret.txt', 403 ),
			'traversal to a sibling'   => array( '../uploads_evil/x.txt', 403 ),
			'symlink out of uploads'   => array( 'sites/1/link.txt', 403 ),
			'through a symlinked dir'  => array( 'sites/1/linkdir/secret.txt', 403 ),
			'nul byte'                 => array( "sites/1/2024/05/a.pdf\0.jpg", 404 ),
			'longer than PATH_MAX'     => array( 'sites/1/' . str_repeat( 'a/', 3000 ) . 'x.pdf', 404 ),
		);
	}

	public function test_missing_uploads_dir() {
		$this->expectExceptionCode( 500 );
		SFile_Manager::resolve_path( self::$root . '/nope', 'sites/1/a.pdf' );
	}

	/**
	 * @dataProvider below_root_cases
	 *
	 * @param string $document_root The document root, relative to the temporary directory unless empty.
	 * @param string $upload_dir    The uploads directory, relative to it.
	 * @param string $expected      The path nginx is handed, '' for none.
	 */
	public function test_path_below_root( $document_root, $upload_dir, $expected ) {
		$root = '' === $document_root ? '' : self::$root . $document_root;
		$this->assertSame( $expected, SFile_Manager::path_below_root( $root, self::$root . $upload_dir, 'sites/1/a.pdf' ) );
	}

	/**
	 * @return array
	 */
	public function below_root_cases() {
		return array(
			'no document root'          => array( '', '/uploads', '' ),
			'uploads below the root'    => array( '/', '/uploads', '/uploads/sites/1/a.pdf' ),
			'root given unresolved'     => array( '/uploads/sites/../..', '/uploads', '/uploads/sites/1/a.pdf' ),
			'uploads outside the root'  => array( '/outside', '/uploads', '' ),
			'root a prefix of the name' => array( '/uploads', '/uploads_evil', '' ),
			'missing root'              => array( '/nope', '/uploads', '' ),
		);
	}
}
