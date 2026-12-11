<?php
use PHPUnit\Framework\TestCase;

final class Royals_WebP_Restore_Test extends TestCase {
	private $up;

	private function converter() {
		return ( new ReflectionClass( 'Royals_WebP_Converter' ) )->newInstanceWithoutConstructor();
	}

	protected function setUp(): void {
		$GLOBALS['royals_test_caps'] = array( 'edit_post' => true );
		$GLOBALS['royals_test_options'] = array();
		$GLOBALS['royals_test_transients'] = array();
		$GLOBALS['royals_test_meta'] = array();
		$GLOBALS['royals_test_posts'] = array( 7 => 'attachment', 8 => 'attachment' );
		$GLOBALS['royals_test_admin'] = false;
		$this->up = $GLOBALS['royals_test_uploads'];
		exec( 'rm -rf ' . escapeshellarg( $this->up . '/royals-webp-backup' ) . ' ' . escapeshellarg( $this->up . '/2026' ) );
		mkdir( $this->up . '/2026', 0777, true );
	}

	private function entry( $id ) {
		file_put_contents( $this->up . '/2026/a.webp', 'webp' );
		$entry = array( 'old_file' => '2026/a.jpg', 'new_file' => '2026/a.webp', 'old_mime' => 'image/jpeg', 'old_meta' => array(), 'old_files' => array( '2026/a.jpg', '2026/a-150.jpg' ), 'map' => array() );
		$GLOBALS['royals_test_meta'][ $id ]['_royals_webp_undo'] = $entry;
		$GLOBALS['royals_test_meta'][ $id ]['_wp_attached_file'] = '2026/a.webp';
		return $entry;
	}

	public function test_restore_without_backup_touches_nothing() {
		$this->entry( 7 );
		mkdir( $this->up . '/royals-webp-backup/2026', 0777, true );
		file_put_contents( $this->up . '/royals-webp-backup/2026/a.jpg', 'orig' ); // Groesse a-150.jpg fehlt in der Sicherung
		$r = $this->converter()->restore( 7 );
		$this->assertSame( 'error', $r['status'] );
		$this->assertFileExists( $this->up . '/2026/a.webp' );
		$this->assertFileExists( $this->up . '/royals-webp-backup/2026/a.jpg' );
		$this->assertFileDoesNotExist( $this->up . '/2026/a.jpg' );
		$this->assertSame( '2026/a.webp', $GLOBALS['royals_test_meta'][7]['_wp_attached_file'] );
		$this->assertArrayNotHasKey( 'restored', $GLOBALS['royals_test_meta'][7]['_royals_webp_undo'] );
	}

	public function test_restore_with_complete_backup_works_and_tolerates_missing_old_bytes() {
		$this->entry( 7 );
		mkdir( $this->up . '/royals-webp-backup/2026', 0777, true );
		file_put_contents( $this->up . '/royals-webp-backup/2026/a.jpg', 'orig' );
		file_put_contents( $this->up . '/royals-webp-backup/2026/a-150.jpg', 'orig' );
		$r = $this->converter()->restore( 7 );
		$this->assertSame( 'ok', $r['status'] );
		$this->assertFileExists( $this->up . '/2026/a.jpg' );
		$this->assertFileDoesNotExist( $this->up . '/2026/a.webp' );
	}

	public function test_restore_requires_edit_post_for_real_users() {
		$this->entry( 7 );
		$GLOBALS['royals_test_caps'] = array();
		$this->assertSame( 'error', $this->converter()->restore( 7 )['status'] );
		$this->assertSame( 'error', $this->converter()->convert( 7 )['status'] );
		$this->assertFileExists( $this->up . '/2026/a.webp' );
	}

	public function test_failed_ids_are_excluded_from_restorable_ids() {
		$GLOBALS['wpdb'] = new Royals_Test_WPDB();
		$GLOBALS['wpdb']->undo_ids = array( 7, 8 );
		$this->entry( 7 );
		$this->entry( 8 );
		$c = $this->converter();
		$this->assertSame( array( 7, 8 ), $c->restorable_ids() );
		$this->assertSame( array( 8 ), $c->restorable_ids( array( 7 ) ) );
	}

	public function test_log_ignores_deleted_attachments() {
		$GLOBALS['wpdb'] = new Royals_Test_WPDB();
		$GLOBALS['wpdb']->undo_ids = array( 7, 99 );
		$this->entry( 7 );
		$GLOBALS['royals_test_meta'][99]['_royals_webp_undo'] = array( 'old_file' => 'x' );
		$c = $this->converter();
		$this->assertSame( array( 7 ), $c->log_ids() );
		$this->assertSame( array(), $c->log_entry( 99 ) );
	}

	public function test_protect_backup_dir_does_not_create_folder_on_frontend_or_without_backup() {
		$backup = $this->up . '/royals-webp-backup';
		$this->converter()->protect_backup_dir();
		$this->assertDirectoryDoesNotExist( $backup );
		$GLOBALS['royals_test_admin'] = true;
		$this->converter()->protect_backup_dir();
		$this->assertDirectoryDoesNotExist( $backup ); // auch im Admin kein leeres Anlegen
		mkdir( $backup );
		$GLOBALS['royals_test_admin'] = false;
		$this->converter()->protect_backup_dir();
		$this->assertFileDoesNotExist( $backup . '/.htaccess' ); // Frontend: nichts
		$GLOBALS['royals_test_admin'] = true;
		$this->converter()->protect_backup_dir();
		$this->assertFileExists( $backup . '/.htaccess' );
		$this->assertSame( Royals_WebP_Converter::VERSION, get_option( 'royals_webp_protected' ) );
	}

	public function test_stale_lock_is_taken_over_and_heartbeat_keeps_it() {
		$this->assertTrue( Royals_WebP_Converter::take_lock( 1 ) );
		$this->assertFalse( Royals_WebP_Converter::take_lock( 2 ) );
		$GLOBALS['royals_test_options'][ Royals_WebP_Converter::LOCK_KEY ]['time'] = time() - Royals_WebP_Converter::LOCK_TTL - 5;
		Royals_WebP_Converter::heartbeat();
		$this->assertFalse( Royals_WebP_Converter::take_lock( 2 ) );
		$GLOBALS['royals_test_options'][ Royals_WebP_Converter::LOCK_KEY ]['time'] = time() - Royals_WebP_Converter::LOCK_TTL - 5;
		$this->assertTrue( Royals_WebP_Converter::take_lock( 2 ) );
	}

	public function test_uninstall_keeps_undo_data_without_checkbox_and_deletes_it_with_checkbox() {
		$undo = array( '_royals_webp_undo', '_royals_merge_log', '_royals_alias_of', '_royals_aliases' );
		mkdir( $this->up . '/royals-webp-backup' );
		$this->assertSame( array(), array_intersect( $undo, $this->run_uninstall( 0 ) ) );
		$this->assertDirectoryExists( $this->up . '/royals-webp-backup' );
		mkdir( $this->up . '/royals-webp-backup/2026', 0777, true );
		$this->assertEqualsCanonicalizing( $undo, array_intersect( $undo, $this->run_uninstall( 1 ) ) );
		$this->assertDirectoryDoesNotExist( $this->up . '/royals-webp-backup' );
	}

	private function run_uninstall( $flag ) {
		$GLOBALS['royals_test_options']['royals_webp_delete_backups_on_uninstall'] = $flag;
		$GLOBALS['wpdb'] = new Royals_Test_WPDB();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { define( 'WP_UNINSTALL_PLUGIN', 'x' ); }
		if ( ! function_exists( 'is_multisite' ) ) { eval( 'function is_multisite() { return false; }' ); }
		include dirname( __DIR__ ) . '/uninstall.php';
		return $GLOBALS['wpdb']->deleted;
	}
}
