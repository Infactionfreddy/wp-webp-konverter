<?php
/**
 * Übernahme einer alten Plugin-Kopie nach dem Umbenennen (royals-* → wp-*). Gleiche Datei in wp-cve-check,
 * wp-medien-ordner und wp-webp-konverter.
 *
 * Das alte Plugin wird still deaktiviert (ohne seine Abschalt-Routine – geplante Läufe bleiben) und sein Ordner direkt
 * gelöscht. Direktes Löschen führt uninstall.php NICHT aus; „Löschen“ in WordPress würde es tun und dabei die
 * Einstellungen entfernen, die das neue Plugin unter denselben Namen weiterverwendet.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_plugin_uebernahme' ) ) {

	/**
	 * @param string $alt Ordner des alten Plugins, z. B. „royals-cve-check“.
	 */
	function wp_plugin_uebernahme( $alt ) {
		$alt = basename( (string) $alt );
		$dir = WP_PLUGIN_DIR . '/' . $alt;
		if ( '' === $alt || ! is_dir( $dir ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( array_keys( get_plugins( '/' . $alt ) ) as $datei ) {
			$datei = $alt . '/' . $datei;
			if ( is_multisite() && is_plugin_active_for_network( $datei ) ) {
				deactivate_plugins( $datei, true, true );
			}
			if ( is_plugin_active( $datei ) ) {
				deactivate_plugins( $datei, true );
			}
		}
		// Erst uninstall.php entschärfen: klappt das Löschen nicht (Dateirechte), richtet „Löschen“ in WordPress keinen Schaden an.
		if ( is_file( $dir . '/uninstall.php' ) ) {
			rename( $dir . '/uninstall.php', $dir . '/uninstall.php.aus' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem( false, false, true ) ) { // direkt schreiben, wenn beschreibbar – auch bei abweichendem Dateieigentümer
			global $wp_filesystem;
			$wp_filesystem->delete( $dir, true );
		}
	}
}
