<?php
/**
 * Plugin Name: WP WebP-Konverter
 * Description: Jeder Bild-Upload wird WebP (Qualität 90, lange Kante max. 2560 px) mit festen Standardgrößen, die im Editor auswählbar sind. Videos verkleinert der Browser vor dem Upload zu MP4 (H.264 + AAC) mit Standbild. Bestand: per Knopfdruck nach WebP umstellen bzw. Videos verkleinern (URLs werden mit umgeschrieben, Originale gesichert und wiederherstellbar), fehlende Größen nachziehen, doppelte Bilder finden und zu einem Eintrag zusammenführen. Menü: Medien › WebP-Konverter und Medien › Duplikate. WP-CLI: wp royals-webp analyze|convert|restore|sizes|videos|dupes.
 * Version: 1.2.1
 * Author: infactionfreddy
 * Author URI: https://github.com/Infactionfreddy
 * Plugin URI: https://github.com/Infactionfreddy/wp-webp-konverter
 * Requires PHP: 7.4
 * Requires at least: 6.4
 * Text Domain: royals-webp
 * License: GPL-2.0-or-later
 * Update URI: https://github.com/Infactionfreddy/wp-webp-konverter
 *
 * Bis 1.2.0 „Royals WebP-Konverter“ (Ordner royals-webp-converter). Interne Namen (Klassen, Optionen, Metadaten, Textdomain) bleiben gleich.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/uebernahme.php';

// Alte Kopie „royals-webp-converter“ noch geladen (gleiche Klassen): still bleiben, beim Aktivieren bzw. im Admin übernehmen.
if ( class_exists( 'Royals_WebP_Converter', false ) ) {
	$wp_webp_uebernahme = static function () {
		wp_plugin_uebernahme( 'royals-webp-converter' );
	};
	register_activation_hook( __FILE__, $wp_webp_uebernahme );
	add_action( 'admin_init', $wp_webp_uebernahme );
	return;
}
register_activation_hook(
	__FILE__,
	static function () {
		wp_plugin_uebernahme( 'royals-webp-converter' );
	}
);

require_once __DIR__ . '/includes/class-royals-webp-converter.php';
require_once __DIR__ . '/includes/class-royals-webp-uploads.php';
require_once __DIR__ . '/includes/class-royals-webp-duplicates.php';
require_once __DIR__ . '/includes/class-royals-webp-videos.php';

Royals_WebP_Converter::instance();
Royals_WebP_Duplicates::instance();
Royals_WebP_Videos::instance();
