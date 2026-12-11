<?php
use PHPUnit\Framework\TestCase;

final class Royals_WebP_Security_Test extends TestCase {
	private function converter() {
		$reflection = new ReflectionClass( 'Royals_WebP_Converter' );
		return $reflection->newInstanceWithoutConstructor();
	}

	protected function setUp(): void {
		$GLOBALS['royals_test_caps'] = array();
		$GLOBALS['royals_test_options'] = array();
		$GLOBALS['royals_test_transients'] = array();
		$GLOBALS['royals_test_nonce_valid'] = false;
	}

	/** @dataProvider ajaxActions */
	public function test_ajax_actions_reject_anonymous_and_unauthorized_users( $method ) {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'json-error:403' );
		$this->converter()->$method();
	}

	public static function ajaxActions() {
		return array( array( 'ajax_batch' ), array( 'ajax_restore' ), array( 'ajax_analyze' ), array( 'ajax_sizes' ) );
	}

	/** @dataProvider allAjaxActions */
	public function test_every_registered_ajax_callback_rejects_anonymous_requests( $class, $method ) {
		$object = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'json-error:403' );
		$object->$method();
	}

	/** @dataProvider allAjaxActions */
	public function test_every_registered_ajax_callback_rejects_bad_nonces( $class, $method ) {
		$GLOBALS['royals_test_caps']['manage_options'] = true;
		$GLOBALS['royals_test_caps']['upload_files'] = true;
		$GLOBALS['royals_test_caps']['edit_post'] = true;
		$object = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Royals_WebP_Videos' === $class ? 'json-error:403' : 'invalid-nonce' );
		$object->$method();
	}

	public static function allAjaxActions() {
		return array(
			array( 'Royals_WebP_Converter', 'ajax_batch' ), array( 'Royals_WebP_Converter', 'ajax_restore' ),
			array( 'Royals_WebP_Converter', 'ajax_analyze' ), array( 'Royals_WebP_Converter', 'ajax_sizes' ),
			array( 'Royals_WebP_Duplicates', 'ajax_scan' ), array( 'Royals_WebP_Duplicates', 'ajax_merge' ),
			array( 'Royals_WebP_Duplicates', 'ajax_ignore' ), array( 'Royals_WebP_Duplicates', 'ajax_undo' ),
			array( 'Royals_WebP_Videos', 'ajax_attach' ), array( 'Royals_WebP_Videos', 'ajax_replace' ),
			array( 'Royals_WebP_Videos', 'ajax_restore' ), array( 'Royals_WebP_Videos', 'ajax_part' ),
			array( 'Royals_WebP_Videos', 'ajax_extra' ),
		);
	}

	/** @dataProvider ajaxActions */
	public function test_ajax_actions_reject_invalid_nonce( $method ) {
		$GLOBALS['royals_test_caps']['manage_options'] = true;
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'invalid-nonce' );
		$this->converter()->$method();
	}

	public function test_parallel_run_lock_rejects_second_request() {
		$GLOBALS['royals_test_caps']['manage_options'] = true;
		$GLOBALS['royals_test_nonce_valid'] = true;
		$reflection = new ReflectionClass( 'Royals_WebP_Converter' );
		$method = $reflection->getMethod( 'ajax_guard' );
		$method->setAccessible( true );
		$converter = $this->converter();
		$method->invoke( $converter );
		$this->assertArrayHasKey( Royals_WebP_Converter::LOCK_KEY, $GLOBALS['royals_test_transients'] );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'json-error:409' );
		$method->invoke( $converter );
	}

	public function test_backup_directory_gets_both_protection_files() {
		$converter = $this->converter();
		$converter->protect_backup_dir( true );
		$backup = $GLOBALS['royals_test_uploads'] . '/royals-webp-backup';
		$this->assertFileExists( $backup . '/.htaccess' );
		$this->assertStringContainsString( 'Require all denied', file_get_contents( $backup . '/.htaccess' ) );
		$this->assertStringContainsString( 'Order deny,allow', file_get_contents( $backup . '/.htaccess' ) );
		$this->assertFileExists( $backup . '/index.php' );
	}

	public function test_write_protection_uses_ifmodule_and_upgrades_existing_folders() {
		$dir = $GLOBALS['royals_test_uploads'] . '/royals-webp-tmp-test';
		mkdir( $dir );
		file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		Royals_WebP_Converter::write_protection( $dir );
		Royals_WebP_Converter::write_protection( $dir );
		$rules = file_get_contents( $dir . '/.htaccess' );
		$this->assertStringContainsString( '<IfModule mod_authz_core.c>', $rules );
		$this->assertSame( 1, substr_count( $rules, '# Royals WebP backup protection' ) );
		$this->assertFileExists( $dir . '/index.php' );
	}

	public function test_upload_path_rejects_traversal_and_accepts_upload_relative_path() {
		$this->assertSame( '', Royals_WebP_Converter::upload_path( '../outside.jpg' ) );
		$this->assertSame( '', Royals_WebP_Converter::upload_path( '/outside.jpg' ) );
		$this->assertSame( $GLOBALS['royals_test_uploads'] . '/2026/image.jpg', Royals_WebP_Converter::upload_path( '2026/image.jpg' ) );
		if ( function_exists( 'symlink' ) ) {
			$link = $GLOBALS['royals_test_uploads'] . '/outside-link';
			if ( ! file_exists( $link ) ) { @symlink( sys_get_temp_dir(), $link ); }
			if ( is_link( $link ) ) { $this->assertSame( '', Royals_WebP_Converter::upload_path( 'outside-link/not-created/image.jpg' ) ); }
		}
	}

	public function test_duplicate_actions_require_capability_and_nonce() {
		$reflection = new ReflectionClass( 'Royals_WebP_Duplicates' );
		$object = $reflection->newInstanceWithoutConstructor();
		$guard = $reflection->getMethod( 'guard' );
		$guard->setAccessible( true );	
		try { $guard->invoke( $object ); $this->fail( 'Unauthenticated request was accepted.' ); }
		catch ( ReflectionException $error ) { throw $error; }
		catch ( RuntimeException $error ) { $this->assertSame( 'json-error:403', $error->getMessage() ); }
		$GLOBALS['royals_test_caps']['manage_options'] = true;
		try { $guard->invoke( $object ); $this->fail( 'Missing nonce was accepted.' ); }
		catch ( ReflectionException $error ) { throw $error; }
		catch ( RuntimeException $error ) { $this->assertSame( 'invalid-nonce', $error->getMessage() ); }
	}

	public function test_video_actions_require_appropriate_capability_and_nonce() {
		$reflection = new ReflectionClass( 'Royals_WebP_Videos' );
		$object = $reflection->newInstanceWithoutConstructor();
		$this->assertSame( 403, $object->guard( 'manage', 1, 'bad' )->get_error_data()['status'] );
		$GLOBALS['royals_test_caps']['upload_files'] = true;
		$this->assertSame( 403, $object->guard( 'upload', 1, 'bad' )->get_error_data()['status'] );
		$GLOBALS['royals_test_caps']['edit_post'] = true;
		$GLOBALS['royals_test_nonce_valid'] = true;
		$this->assertTrue( $object->guard( 'upload', 1, 'valid' ) );
		$this->assertSame( 403, $object->guard( 'manage', 1, 'bad' )->get_error_data()['status'] );
	}
}
