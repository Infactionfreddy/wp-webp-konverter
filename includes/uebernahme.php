<?php
/**
 * Übernahme einer alten Plugin-Kopie nach dem Umbenennen (royals-* → wp-*). Gleiche Datei in wp-cve-check,
 * wp-medien-ordner und wp-webp-konverter.
 *
 * Das alte Plugin wird still deaktiviert (ohne seine Abschalt-Routine – geplante Läufe bleiben) und sein Ordner direkt
 * gelöscht. Direktes Löschen führt uninstall.php NICHT aus; „Löschen“ in WordPress würde es tun und dabei die
 * Einstellungen entfernen, die das neue Plugin unter denselben Namen weiterverwendet.
 * Git-Arbeitskopien und Symlinks werden nie gelöscht, nur entschärft (Review 04.12., I1).
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_plugin_uebernahme' ) ) {

	/**
	 * @param string $alt Ordner des alten Plugins, z. B. „royals-cve-check“.
	 */
	function wp_plugin_uebernahme( $alt ) {
		$alt = basename( (string) $alt );
		$dir = WP_PLUGIN_DIR . '/' . $alt;
		// delete_plugins: auf Multisite nur Super-Admins, beachtet DISALLOW_FILE_MODS (Review I4).
		if ( '' === $alt || ! is_dir( $dir ) || ! current_user_can( 'delete_plugins' ) ) {
			return;
		}
		// Nie den eigenen Ordner löschen (neuer Code per FTP oder Update in den alten Ordner gelegt).
		if ( realpath( $dir ) === realpath( dirname( __DIR__ ) ) ) {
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
		// Erst uninstall.php entschärfen: klappt das Löschen nicht, richtet „Löschen“ in WordPress keinen Schaden an.
		if ( is_file( $dir . '/uninstall.php' ) && is_writable( $dir ) ) {
			rename( $dir . '/uninstall.php', $dir . '/uninstall.php.aus' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		}
		if ( is_file( $dir . '/uninstall.php' ) ) {
			$w = (array) get_option( 'wp_plugin_uebernahme_warnung', array() );
			update_option( 'wp_plugin_uebernahme_warnung', array_values( array_unique( array_merge( $w, array( $alt ) ) ) ), false );
		}
		if ( is_link( $dir ) || file_exists( $dir . '/.git' ) ) {
			return; // Git-Arbeitskopie bzw. eingebundener Ordner: nur deaktiviert, über Git/Dateisystem entfernen
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem( false, false, true ) ) { // direkt schreiben, wenn beschreibbar – auch bei abweichendem Dateieigentümer
			global $wp_filesystem;
			$wp_filesystem->delete( trailingslashit( $wp_filesystem->wp_plugins_dir() ) . $alt, true ); // Pfad der Methode (FTP!)
		}
	}

	// Konnte uninstall.php nicht entschärft werden: warnen, bis der alte Ordner weg ist.
	add_action(
		'admin_notices',
		static function () {
			$w = (array) get_option( 'wp_plugin_uebernahme_warnung', array() );
			if ( ! $w || ! current_user_can( 'delete_plugins' ) ) {
				return;
			}
			$offen = array_values( array_filter( $w, static fn( $alt ) => is_file( WP_PLUGIN_DIR . '/' . basename( $alt ) . '/uninstall.php' ) ) );
			if ( ! $offen ) {
				delete_option( 'wp_plugin_uebernahme_warnung' );
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html(
				__( 'Alte Plugin-Kopie bitte per FTP oder Git entfernen – NICHT über „Löschen“ in WordPress, das löscht die Einstellungen des neuen Plugins: ', 'wp-webp-konverter' ) . implode( ', ', $offen )
			) . '</p></div>';
		}
	);
}
