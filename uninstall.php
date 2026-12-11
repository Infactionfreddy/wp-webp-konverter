<?php
/** Remove plugin data on explicit uninstall. Backups are retained unless opted in. */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$royals_webp_uninstall_site = static function () {
	$delete_backups = (bool) get_option( 'royals_webp_delete_backups_on_uninstall', 0 );
	global $wpdb;
	// Rueckgaengig-Daten (Undo, Zusammenfuehrungen) bleiben ohne den Haken erhalten: ohne sie waeren die Sicherungen nutzlos.
	$meta_keys = array( '_royals_webp_converted', '_royals_fp', '_royals_video', '_royals_video_poster', '_royals_video_extra' );
	if ( $delete_backups ) {
		$meta_keys = array_merge( $meta_keys, array( '_royals_webp_undo', '_royals_alias_of', '_royals_aliases', '_royals_merge_log' ) );
	}
	foreach ( $meta_keys as $meta_key ) {
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $meta_key ), array( '%s' ) );
	}
	$option_names = array( 'royals_webp_settings', 'royals_webp_protected', 'royals_webp_video', 'royals_webp_dupes', 'royals_webp_dupes_ignore', 'royals_webp_version', 'royals_webp_run_lock', 'royals_webp_delete_backups_on_uninstall' );
	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}
	if ( $delete_backups ) {
		delete_option( 'royals_webp_log' ); // alter Undo-Speicher
	}
	delete_transient( 'royals_webp_analysis' );
	delete_transient( 'royals_webp_sample' );
	delete_transient( 'royals_webp_run_lock' );
	if ( $delete_backups ) {
		$uploads = wp_get_upload_dir();
		$base    = realpath( $uploads['basedir'] );
		$backup  = realpath( trailingslashit( $uploads['basedir'] ) . 'royals-webp-backup' );
		if ( $base && $backup && 0 === strpos( wp_normalize_path( $backup ) . '/', trailingslashit( wp_normalize_path( $base ) ) ) ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $backup, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $iterator as $item ) {
				$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			@rmdir( $backup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $royals_webp_blog_id ) {
		switch_to_blog( (int) $royals_webp_blog_id );
		$royals_webp_uninstall_site();
		restore_current_blog();
	}
} else {
	$royals_webp_uninstall_site();
}
