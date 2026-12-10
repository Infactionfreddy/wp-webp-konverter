<?php
/**
 * Hauptklasse von WP WebP-Konverter. Liegt in includes/ und wird erst hinter dem Wächter in wp-webp-konverter.php geladen:
 * eine Klasse auf oberster Ebene der Hauptdatei bände OPcache schon beim Laden (Review 04.12., C1).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Royals_WebP_Converter {

	const OPT_SETTINGS = 'royals_webp_settings';
	const OPT_LOG      = 'royals_webp_log';
	const META_DONE    = '_royals_webp_converted';
	const META_ALIAS   = '_royals_alias_of';
	const VERSION      = '1.3.0';
	const BACKUP_DIR   = 'royals-webp-backup';
	const NONCE        = 'royals_webp_nonce';

	/** @var self */
	private static $instance;

	/** @var Royals_WebP_Uploads */
	public $uploads;

	/** Link „Einstellungen“ in der Plugin-Liste (Medien → WebP-Konverter). */
	public function aktionslinks( $links ) {
		if ( current_user_can( self::cap() ) ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'upload.php?page=royals-webp' ) ) . '">Einstellungen</a>' );
		}
		return $links;
	}

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->uploads = new Royals_WebP_Uploads( $this );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'stil' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/wp-webp-konverter.php' ), array( $this, 'aktionslinks' ) );
		add_action( 'admin_init', array( $this, 'handle_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		add_action( 'wp_ajax_royals_webp_batch', array( $this, 'ajax_batch' ) );
		add_action( 'wp_ajax_royals_webp_restore', array( $this, 'ajax_restore' ) );
		add_action( 'wp_ajax_royals_webp_analyze', array( $this, 'ajax_analyze' ) );
		add_action( 'wp_ajax_royals_webp_sizes', array( $this, 'ajax_sizes' ) );
		add_filter( 'image_editor_output_format', array( $this, 'output_format_filter' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'webp', array( $this, 'cli' ) );
			WP_CLI::add_command( 'royals-webp', array( $this, 'cli' ) ); // alter Name, läuft weiter
		}
	}

	/**
	 * Recht für Seite, Einstellungen und Umwandeln (Standard: Administratoren). Royals Gruppen & Rechte stellt es auf den
	 * Bereich „WebP-Konverter“ um (ab 1.0.1).
	 *
	 * @return string
	 */
	public static function cap() {
		return (string) apply_filters( 'royals_webp_capability', 'manage_options' );
	}

	/** Einmalig nach dem Update: Yoast-Vorschaubilder aus frueheren Umstellungen reparieren. */
	public function maybe_upgrade() {
		if ( version_compare( (string) get_option( 'royals_webp_version', '0' ), self::VERSION, '>=' ) ) {
			return;
		}
		update_option( 'royals_webp_version', self::VERSION, false );
		$this->repair_yoast();
	}

	/* ------------------------------------------------------------------ Einstellungen */

	public function settings() {
		$defaults = array(
			'quality'      => 90,
			'only_smaller' => 1,
			'batch'        => 4,
		);
		return wp_parse_args( (array) get_option( self::OPT_SETTINGS, array() ), $defaults );
	}

	public function handle_settings() {
		if ( ! isset( $_POST['royals_webp_save'] ) || ! current_user_can( self::cap() ) ) {
			return;
		}
		check_admin_referer( self::NONCE );
		$s = array(
			'quality'      => max( 50, min( 100, (int) ( $_POST['quality'] ?? 90 ) ) ),
			'only_smaller' => empty( $_POST['only_smaller'] ) ? 0 : 1,
			'batch'        => max( 1, min( 10, (int) ( $_POST['batch'] ?? 4 ) ) ),
		);
		update_option( self::OPT_SETTINGS, $s, false );
		delete_transient( 'royals_webp_analysis' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'royals-webp', 'saved' => 1 ), admin_url( 'upload.php' ) ) );
		exit;
	}

	/** Groessen aelterer JPEG/PNG-Originale ebenfalls als WebP erzeugen (neue Uploads sind bereits WebP). */
	public function output_format_filter( $formats ) {
		if ( $this->webp_supported() ) {
			$formats['image/jpeg'] = 'image/webp';
			$formats['image/png']  = 'image/webp';
		}
		return $formats;
	}

	public function webp_supported() {
		return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	}

	/* ------------------------------------------------------------------ Analyse */

	/**
	 * Bestand erfassen: Anzahl und Bytes je Typ (Original + Groessen), Kandidaten, groesste Dateien.
	 */
	public function analyze( $force = false ) {
		$cached = get_transient( 'royals_webp_analysis' );
		if ( $cached && ! $force && isset( $cached['missing_sizes'] ) ) {
			return $cached;
		}
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT p.ID, p.post_mime_type, f.meta_value AS file FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} al WHERE al.post_id = p.ID AND al.meta_key = '" . self::META_ALIAS . "' )" );
		$up   = wp_get_upload_dir();
		$out  = array( 'total' => 0, 'types' => array(), 'candidates' => 0, 'candidate_bytes' => 0, 'converted' => 0, 'missing' => 0, 'largest' => array(), 'bytes_total' => 0 );
		$done = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_DONE ) );
		$done = array_flip( array_map( 'intval', $done ) );
		foreach ( $rows as $r ) {
			$out['total']++;
			$mime = $r->post_mime_type;
			if ( ! isset( $out['types'][ $mime ] ) ) {
				$out['types'][ $mime ] = array( 'count' => 0, 'bytes' => 0 );
			}
			$out['types'][ $mime ]['count']++;
			$path = $r->file ? $up['basedir'] . '/' . $r->file : '';
			if ( ! $path || ! file_exists( $path ) ) {
				$out['missing']++;
				continue;
			}
			$bytes = (int) filesize( $path );
			$meta  = wp_get_attachment_metadata( $r->ID );
			$dir   = dirname( $path );
			if ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $sz ) {
					$sp = $dir . '/' . $sz['file'];
					if ( file_exists( $sp ) ) {
						$bytes += (int) filesize( $sp );
					}
				}
			}
			$out['types'][ $mime ]['bytes'] += $bytes;
			$out['bytes_total']             += $bytes;
			if ( isset( $done[ (int) $r->ID ] ) || preg_match( '/\.webp$/i', (string) $r->file ) ) {
				$out['converted']++;
			} elseif ( in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) || ( 'image/gif' === $mime && ! Royals_WebP_Uploads::is_animated_gif( $path ) ) ) {
				$out['candidates']++;
				$out['candidate_bytes'] += $bytes;
				$out['largest'][]        = array( 'id' => (int) $r->ID, 'file' => $r->file, 'bytes' => $bytes );
			}
		}
		usort( $out['largest'], function ( $a, $b ) { return $b['bytes'] <=> $a['bytes']; } );
		$out['largest'] = array_slice( $out['largest'], 0, 15 );
		$out['log']           = count( (array) get_option( self::OPT_LOG, array() ) );
		$out['missing_sizes'] = count( $this->uploads->missing_ids() );
		$out['time']          = time();
		set_transient( 'royals_webp_analysis', $out, HOUR_IN_SECONDS );
		return $out;
	}

	/** Testlauf: die groessten Kandidaten probeweise nach WebP wandeln (nur im Speicher/Temp), Ersparnis messen. */
	public function sample_savings( array $largest, $quality, $n = 8 ) {
		$up = wp_get_upload_dir();
		$in = 0;
		$ou = 0;
		$k  = 0;
		foreach ( $largest as $item ) {
			if ( $k >= $n ) {
				break;
			}
			$path = $up['basedir'] . '/' . $item['file'];
			$tmp  = tempnam( get_temp_dir(), 'royals-webp' );
			$res  = $this->to_webp( $path, $tmp . '.webp', $quality );
			@unlink( $tmp );
			if ( is_wp_error( $res ) ) {
				continue;
			}
			$in += (int) filesize( $path );
			$ou += (int) $res['filesize'];
			@unlink( $res['path'] );
			$k++;
		}
		return $in ? array( 'in' => $in, 'out' => $ou, 'n' => $k, 'ratio' => 1 - $ou / $in ) : null;
	}

	/* ------------------------------------------------------------------ Konvertierung */

	/** Naechste unbearbeitete JPEG/PNG/GIF-Anhaenge (bewegte GIFs markiert convert() als uebersprungen). */
	public function next_ids( $limit ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png','image/gif') AND d.meta_id IS NULL ORDER BY p.ID DESC LIMIT %d", self::META_DONE, $limit ) ) );
	}

	/**
	 * Einen Anhang nach WebP umstellen. Gibt ein Ergebnis-Array zurueck.
	 */
	public function convert( $id ) {
		$id   = (int) $id;
		$s    = $this->settings();
		$up   = wp_get_upload_dir();
		$rel  = get_post_meta( $id, '_wp_attached_file', true );
		$path = $rel ? $up['basedir'] . '/' . $rel : '';
		$res  = array( 'id' => $id, 'file' => $rel, 'status' => 'skip', 'saved' => 0, 'msg' => '' );

		if ( ! $path || ! file_exists( $path ) ) {
			update_post_meta( $id, self::META_DONE, 'missing' );
			$res['msg'] = 'Datei fehlt';
			return $res;
		}
		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif' ), true ) ) {
			update_post_meta( $id, self::META_DONE, 'skipped' );
			$res['msg'] = 'kein JPEG/PNG/GIF';
			return $res;
		}
		if ( 'image/gif' === $mime && Royals_WebP_Uploads::is_animated_gif( $path ) ) {
			update_post_meta( $id, self::META_DONE, 'animated' );
			$res['msg'] = 'bewegtes GIF – bleibt GIF';
			return $res;
		}
		// Datei ist bereits WebP (z. B. durch einen frueheren Regenerate-Lauf mit WebP-Ausgabe): nur den Mime-Typ geradeziehen.
		if ( preg_match( '/\.webp$/i', $rel ) ) {
			wp_update_post( array( 'ID' => $id, 'post_mime_type' => 'image/webp' ) );
			update_post_meta( $id, self::META_DONE, 'webp' );
			$res['status'] = 'ok';
			$res['msg']    = 'war bereits WebP, Mime-Typ korrigiert';
			return $res;
		}
		$old_meta  = wp_get_attachment_metadata( $id );
		$old_bytes = $this->bytes_of( $path, $old_meta );

		$new_path = preg_replace( '/\.(jpe?g|png|gif)$/i', '.webp', $path );
		if ( $new_path === $path ) {
			$new_path = $path . '.webp';
		}
		$new_path = $this->unique_path( $new_path );
		$saved    = $this->to_webp( $path, $new_path, (int) $s['quality'] );
		if ( is_wp_error( $saved ) ) {
			update_post_meta( $id, self::META_DONE, 'error' );
			$res['status'] = 'error';
			$res['msg']    = $saved->get_error_message();
			return $res;
		}
		if ( ! empty( $s['only_smaller'] ) && (int) $saved['filesize'] >= (int) filesize( $path ) ) {
			@unlink( $saved['path'] );
			update_post_meta( $id, self::META_DONE, 'kept' );
			$res['msg'] = 'WebP nicht kleiner – Original behalten';
			return $res;
		}

		// Originale + alte Groessen in den Sicherungsordner verschieben.
		$backup_root = $up['basedir'] . '/' . self::BACKUP_DIR;
		$old_files   = array( $rel );
		if ( ! empty( $old_meta['original_image'] ) ) { // unskaliertes Original (big_image_size_threshold)
			$old_files[] = trailingslashit( dirname( $rel ) ) . $old_meta['original_image'];
		}
		if ( ! empty( $old_meta['sizes'] ) ) {
			foreach ( $old_meta['sizes'] as $sz ) {
				$old_files[] = trailingslashit( dirname( $rel ) ) . $sz['file'];
			}
		}
		$old_files = array_values( array_unique( $old_files ) );
		foreach ( $old_files as $of ) {
			$src = $up['basedir'] . '/' . $of;
			if ( file_exists( $src ) ) {
				wp_mkdir_p( dirname( $backup_root . '/' . $of ) );
				@rename( $src, $backup_root . '/' . $of );
			}
		}

		// Anhang umschreiben und Groessen als WebP erzeugen.
		$new_rel = ltrim( str_replace( $up['basedir'], '', $saved['path'] ), '/' );
		update_post_meta( $id, '_wp_attached_file', $new_rel );
		wp_update_post( array( 'ID' => $id, 'post_mime_type' => 'image/webp' ) );
		$force = function ( $f ) { $f['image/webp'] = 'image/webp'; return $f; };
		add_filter( 'image_editor_output_format', $force );
		$new_meta = wp_generate_attachment_metadata( $id, $saved['path'] );
		remove_filter( 'image_editor_output_format', $force );
		if ( ! is_array( $new_meta ) || empty( $new_meta['file'] ) ) {
			$new_meta = array( 'file' => $new_rel, 'width' => (int) $saved['width'], 'height' => (int) $saved['height'], 'sizes' => array(), 'filesize' => (int) $saved['filesize'] );
		}
		wp_update_attachment_metadata( $id, $new_meta );

		// URL-Zuordnung alt -> neu (Original + jede Groesse).
		$map = array( $rel => $new_rel );
		if ( ! empty( $old_meta['sizes'] ) ) {
			foreach ( $old_meta['sizes'] as $name => $sz ) {
				$old = trailingslashit( dirname( $rel ) ) . $sz['file'];
				$new = isset( $new_meta['sizes'][ $name ] ) ? trailingslashit( dirname( $new_rel ) ) . $new_meta['sizes'][ $name ]['file'] : $new_rel;
				$map[ $old ] = $new;
			}
		}
		$replaced = $this->replace_urls( $map );

		$new_bytes = $this->bytes_of( $saved['path'], $new_meta );
		$log       = (array) get_option( self::OPT_LOG, array() );
		$log[ $id ] = array( 'old_file' => $rel, 'new_file' => $new_rel, 'old_mime' => $mime, 'old_meta' => $old_meta, 'old_files' => $old_files, 'map' => $map, 'old_bytes' => $old_bytes, 'new_bytes' => $new_bytes, 'time' => time() );
		update_option( self::OPT_LOG, $log, false );
		update_post_meta( $id, self::META_DONE, 'webp' );
		delete_transient( 'royals_webp_analysis' );

		$res['status'] = 'ok';
		$res['saved']  = max( 0, $old_bytes - $new_bytes );
		$res['msg']    = sprintf( '%s → %s, %d Verweise angepasst', size_format( $old_bytes ), size_format( $new_bytes ), $replaced );
		return $res;
	}

	/** Eine Umstellung rueckgaengig machen. */
	public function restore( $id ) {
		$id  = (int) $id;
		$log = (array) get_option( self::OPT_LOG, array() );
		if ( empty( $log[ $id ] ) ) {
			return array( 'id' => $id, 'status' => 'skip', 'msg' => 'kein Eintrag' );
		}
		if ( '' !== (string) get_post_meta( $id, self::META_ALIAS, true ) ) {
			return array( 'id' => $id, 'status' => 'skip', 'msg' => 'mit einem anderen Bild zusammengeführt – zuerst unter Medien › Duplikate zurücknehmen' );
		}
		$e  = $log[ $id ];
		$up = wp_get_upload_dir();
		// WebP-Dateien entfernen.
		$new_meta = wp_get_attachment_metadata( $id );
		$np       = $up['basedir'] . '/' . $e['new_file'];
		if ( file_exists( $np ) ) {
			@unlink( $np );
		}
		if ( ! empty( $new_meta['sizes'] ) ) {
			foreach ( $new_meta['sizes'] as $sz ) {
				$sp = dirname( $np ) . '/' . $sz['file'];
				if ( file_exists( $sp ) ) {
					@unlink( $sp );
				}
			}
		}
		// Sicherungen zurueck.
		foreach ( (array) $e['old_files'] as $of ) {
			$b = $up['basedir'] . '/' . self::BACKUP_DIR . '/' . $of;
			if ( file_exists( $b ) ) {
				wp_mkdir_p( dirname( $up['basedir'] . '/' . $of ) );
				@rename( $b, $up['basedir'] . '/' . $of );
			}
		}
		update_post_meta( $id, '_wp_attached_file', $e['old_file'] );
		wp_update_post( array( 'ID' => $id, 'post_mime_type' => $e['old_mime'] ) );
		if ( is_array( $e['old_meta'] ) && ! empty( $e['old_meta']['file'] ) ) {
			wp_update_attachment_metadata( $id, $e['old_meta'] );
		} else {
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $up['basedir'] . '/' . $e['old_file'] ) );
		}
		$this->replace_urls( array_flip( (array) $e['map'] ) );
		unset( $log[ $id ] );
		update_option( self::OPT_LOG, $log, false );
		delete_post_meta( $id, self::META_DONE );
		delete_transient( 'royals_webp_analysis' );
		return array( 'id' => $id, 'status' => 'ok', 'msg' => 'wiederhergestellt: ' . $e['old_file'] );
	}

	/* ------------------------------------------------------------------ URL-Ersetzung */

	/**
	 * Relative Upload-Pfade alt -> neu in Inhalten, Metadaten und Optionen ersetzen
	 * (auch in serialisierten Werten und JSON mit maskierten Schraegstrichen).
	 *
	 * @param array      $map     Relativer Upload-Pfad alt => neu.
	 * @param array|null $changes Wenn gesetzt: jede Aenderung als { t, pk, id, col, old, new } fuer ein exaktes Rueckgaengig.
	 * @return int Anzahl geaenderter Datensaetze.
	 */
	public function replace_urls( array $map, &$changes = null ) {
		global $wpdb;
		$count = 0;
		$pairs = array();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			$pairs[ $old ]                       = $new;
			$pairs[ str_replace( '/', '\/', $old ) ] = str_replace( '/', '\/', $new ); // JSON (Elementor u. a.)
		}
		if ( ! $pairs ) {
			return 0;
		}
		$like = array();
		foreach ( array_keys( $map ) as $old ) {
			$like[] = '%' . $wpdb->esc_like( basename( $old ) ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $like ), '%s LIKE %s' ) );

		// posts
		$sql  = "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE " . implode( ' OR ', array_fill( 0, count( $like ), 'post_content LIKE %s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $like ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$c = strtr( $r->post_content, $pairs );
			$x = strtr( $r->post_excerpt, $pairs );
			if ( $c !== $r->post_content || $x !== $r->post_excerpt ) {
				if ( is_array( $changes ) ) {
					foreach ( array( 'post_content' => $c, 'post_excerpt' => $x ) as $col => $val ) {
						if ( $val !== $r->$col ) {
							$changes[] = array( 't' => 'posts', 'pk' => 'ID', 'id' => (int) $r->ID, 'col' => $col, 'old' => $r->$col, 'new' => $val );
						}
					}
				}
				$wpdb->update( $wpdb->posts, array( 'post_content' => $c, 'post_excerpt' => $x ), array( 'ID' => $r->ID ) );
				clean_post_cache( $r->ID );
				$count++;
			}
		}
		// postmeta / options / termmeta
		$targets = array(
			array( 'postmeta', 'meta_id', 'meta_value', "meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_royals_merge_log','_royals_fp')" ),
			array( 'options', 'option_id', 'option_value', "option_name NOT LIKE '_transient%' AND option_name NOT LIKE '_site_transient%' AND option_name NOT IN ('" . self::OPT_LOG . "')" ),
			array( 'termmeta', 'meta_id', 'meta_value', '1=1' ),
		);
		// Yoast SEO: Bild fuer Social-Media-Vorschau (og:image, Twitter) liegt in einer eigenen Tabelle.
		if ( self::table( 'yoast_indexable' ) ) {
			foreach ( array( 'open_graph_image', 'twitter_image', 'open_graph_image_meta' ) as $col ) {
				$targets[] = array( 'yoast_indexable', 'id', $col, '1=1' );
			}
		}
		foreach ( $targets as $t ) {
			list( $logical, $pk, $col, $extra ) = $t;
			$table = self::table( $logical );
			$sql  = "SELECT {$pk} AS pk, {$col} AS val FROM {$table} WHERE ({$extra}) AND (" . implode( ' OR ', array_fill( 0, count( $like ), "{$col} LIKE %s" ) ) . ')';
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $like ) ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$new = $this->replace_deep( $r->val, $pairs );
				if ( $new !== $r->val ) {
					if ( is_array( $changes ) ) {
						$changes[] = array( 't' => $logical, 'pk' => $pk, 'id' => (int) $r->pk, 'col' => $col, 'old' => $r->val, 'new' => $new );
					}
					$wpdb->update( $table, array( $col => $new ), array( $pk => $r->pk ) );
					$count++;
				}
			}
		}
		wp_cache_flush();
		return $count;
	}

	/**
	 * Tabellenname zu einem logischen Namen (nur bekannte Tabellen), '' wenn nicht vorhanden.
	 */
	public static function table( $logical ) {
		global $wpdb;
		static $exists = array();
		if ( in_array( $logical, array( 'posts', 'postmeta', 'termmeta', 'options' ), true ) ) {
			return $wpdb->$logical;
		}
		if ( 'yoast_indexable' !== $logical ) {
			return '';
		}
		$name = $wpdb->prefix . 'yoast_indexable';
		if ( ! isset( $exists[ $name ] ) ) {
			$exists[ $name ] = $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
		}
		return $exists[ $name ] ? $name : '';
	}

	/**
	 * Yoast-Vorschaubilder reparieren, die noch auf Dateien vor einer Umstellung oder Zusammenfuehrung zeigen
	 * (Yoast-Tabelle wurde vor 1.1.0 nicht mit ersetzt). Zuordnung aus den Protokollen.
	 *
	 * @return int Anzahl reparierter Zeilen.
	 */
	public function repair_yoast() {
		global $wpdb;
		$table = self::table( 'yoast_indexable' );
		if ( ! $table ) {
			return 0;
		}
		$map = array();
		foreach ( (array) get_option( self::OPT_LOG, array() ) as $e ) {
			foreach ( (array) ( $e['map'] ?? array() ) as $old => $new ) {
				$map[ $old ] = $new;
			}
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_royals_merge_log' ) ) as $raw ) {
			$e = maybe_unserialize( $raw );
			foreach ( (array) ( is_array( $e ) ? $e['map'] ?? array() : array() ) as $old => $new ) {
				$map[ $old ] = $new;
			}
		}
		if ( ! $map ) {
			return 0;
		}
		// Ketten aufloesen (a.png -> a.webp -> b.webp), hoechstens 5 Schritte.
		foreach ( $map as $old => $new ) {
			for ( $i = 0; $i < 5 && isset( $map[ $new ] ) && $map[ $new ] !== $new; $i++ ) {
				$new = $map[ $new ];
			}
			$map[ $old ] = $new;
		}
		$up    = wp_get_upload_dir();
		$fixed = 0;
		$rows  = $wpdb->get_results( "SELECT id, open_graph_image, twitter_image, open_graph_image_meta FROM {$table} WHERE open_graph_image LIKE '%/uploads/%' OR twitter_image LIKE '%/uploads/%'" ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$pairs = array();
			foreach ( array( $r->open_graph_image, $r->twitter_image ) as $url ) {
				if ( ! $url || false === strpos( $url, '/uploads/' ) ) {
					continue;
				}
				$rel = preg_replace( '#^.*?/uploads/#', '', strtok( $url, '?' ) );
				if ( isset( $map[ $rel ] ) && ! file_exists( $up['basedir'] . '/' . $rel ) ) {
					$pairs[ $rel ]                         = $map[ $rel ];
					$pairs[ str_replace( '/', '\/', $rel ) ] = str_replace( '/', '\/', $map[ $rel ] );
				}
			}
			if ( ! $pairs ) {
				continue;
			}
			$data = array();
			foreach ( array( 'open_graph_image', 'twitter_image', 'open_graph_image_meta' ) as $col ) {
				if ( null !== $r->$col && '' !== $r->$col ) {
					$new = strtr( $r->$col, $pairs );
					if ( $new !== $r->$col ) {
						$data[ $col ] = $new;
					}
				}
			}
			if ( $data ) {
				$wpdb->update( $table, $data, array( 'id' => $r->id ) );
				$fixed++;
			}
		}
		return $fixed;
	}

	public function replace_deep( $value, array $pairs ) {
		if ( is_string( $value ) && is_serialized( $value ) ) {
			// Nur stdClass als Objekt zulassen (keine Objekt-Injektion); fremde Klassen bleiben unveraendert erhalten.
			$data = @unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
			if ( false !== $data || 'b:0;' === $value ) {
				return serialize( $this->replace_walk( $data, $pairs ) ); // phpcs:ignore
			}
		}
		return is_string( $value ) ? strtr( $value, $pairs ) : $value;
	}

	private function replace_walk( $data, array $pairs ) {
		if ( $data instanceof __PHP_Incomplete_Class ) {
			return $data;
		}
		if ( is_string( $data ) ) {
			return strtr( $data, $pairs );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = $this->replace_walk( $v, $pairs );
			}
		} elseif ( is_object( $data ) ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = $this->replace_walk( $v, $pairs );
			}
		}
		return $data;
	}

	/* ------------------------------------------------------------------ Helfer */

	/**
	 * Datei nach WebP schreiben. Palette-Bilder (GIF, 8-Bit-PNG) schreibt GD nicht direkt als WebP (Ergebnis waere
	 * eine leere Datei), sie werden vorher in Truecolor umgewandelt; alles andere laeuft ueber den WP-Bildeditor.
	 *
	 * @return array|WP_Error { path, filesize, width, height }
	 */
	public function to_webp( $src, $dest, $quality ) {
		$mime = wp_check_filetype( $src, wp_get_mime_types() )['type'] ?? '';
		if ( in_array( $mime, array( 'image/png', 'image/gif' ), true ) && function_exists( 'imagewebp' ) && function_exists( 'imagepalettetotruecolor' ) ) {
			$im = 'image/gif' === $mime ? @imagecreatefromgif( $src ) : @imagecreatefrompng( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $im && ! imageistruecolor( $im ) ) {
				imagepalettetotruecolor( $im );
				imagealphablending( $im, false );
				imagesavealpha( $im, true );
				$ok = @imagewebp( $im, $dest, (int) $quality ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$w  = imagesx( $im );
				$h  = imagesy( $im );
				if ( ! $ok || ! Royals_WebP_Uploads::valid_webp( $dest ) ) {
					wp_delete_file( $dest );
					return new WP_Error( 'webp', 'Palette-Bild konnte nicht gespeichert werden' );
				}
				return array( 'path' => $dest, 'filesize' => (int) filesize( $dest ), 'width' => $w, 'height' => $h );
			}
		}
		$ed = wp_get_image_editor( $src );
		if ( is_wp_error( $ed ) ) {
			return $ed;
		}
		$ed->set_quality( (int) $quality );
		$r = $ed->save( $dest, 'image/webp' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( ! Royals_WebP_Uploads::valid_webp( $r['path'] ) ) {
			wp_delete_file( $r['path'] );
			return new WP_Error( 'webp', 'WebP-Datei ist leer oder unlesbar' );
		}
		return array( 'path' => $r['path'], 'filesize' => (int) $r['filesize'], 'width' => (int) $r['width'], 'height' => (int) $r['height'] );
	}

	private function bytes_of( $path, $meta ) {
		$b = file_exists( $path ) ? (int) filesize( $path ) : 0;
		if ( ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $sz ) {
				$sp = dirname( $path ) . '/' . $sz['file'];
				if ( file_exists( $sp ) ) {
					$b += (int) filesize( $sp );
				}
			}
		}
		return $b;
	}

	private function unique_path( $path ) {
		$dir  = dirname( $path );
		$name = wp_unique_filename( $dir, basename( $path ) );
		return $dir . '/' . $name;
	}

	/* ------------------------------------------------------------------ Ajax */

	private function ajax_guard() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'Keine Berechtigung', 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
		@set_time_limit( 120 );
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
	}

	public function ajax_batch() {
		$this->ajax_guard();
		$s   = $this->settings();
		$ids = $this->next_ids( (int) $s['batch'] );
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = $this->convert( $id );
		}
		$remaining = count( $this->next_ids( 1 ) ) ? $this->count_remaining() : 0;
		wp_send_json_success( array( 'items' => $out, 'remaining' => $remaining ) );
	}

	public function ajax_restore() {
		$this->ajax_guard();
		// Zusammengefuehrte Kopien (Aliase) ueberspringen, sonst stuende der Lauf immer wieder bei denselben Eintraegen.
		$ids = array_slice( $this->restorable_ids(), 0, 5 );
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = $this->restore( $id );
		}
		wp_send_json_success( array( 'items' => $out, 'remaining' => count( $this->restorable_ids() ) ) );
	}

	/** IDs im Umstellungs-Protokoll, die keine Aliase sind. */
	private function restorable_ids() {
		$ids = array_map( 'intval', array_keys( (array) get_option( self::OPT_LOG, array() ) ) );
		return array_values( array_filter( $ids, function ( $id ) { return '' === (string) get_post_meta( $id, self::META_ALIAS, true ); } ) );
	}

	public function ajax_analyze() {
		$this->ajax_guard();
		delete_transient( 'royals_webp_sample' );
		$a = $this->analyze( true );
		wp_send_json_success( $a );
	}

	/** Fehlende Groessen: naechste Bilder ab Cursor (absteigende IDs). */
	public function ajax_sizes() {
		$this->ajax_guard();
		$after = isset( $_POST['after'] ) ? absint( $_POST['after'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ajax_guard
		$limit = (int) $this->settings()['batch'];
		$ids   = $this->uploads->missing_ids( $limit, $after );
		$out   = array();
		foreach ( $ids as $id ) {
			$r         = $this->uploads->fill_sizes( $id );
			$r['file'] = (string) get_post_meta( $id, '_wp_attached_file', true );
			$out[]     = $r;
		}
		$more = count( $ids ) >= $limit;
		if ( ! $more ) {
			delete_transient( 'royals_webp_analysis' );
		}
		wp_send_json_success( array( 'items' => $out, 'more' => $more, 'cursor' => $ids ? min( $ids ) : $after ) );
	}

	public function count_remaining() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png','image/gif') AND d.meta_id IS NULL", self::META_DONE ) );
	}

	/* ------------------------------------------------------------------ Admin-Seite */

	/** Gemeinsamer Seitenstil (wp-plg) für „Bilder optimieren“ und „Bild-Duplikate“. */
	public static function stil( $hook ) {
		if ( in_array( $hook, array( 'media_page_royals-webp', 'media_page_royals-duplikate' ), true ) ) {
			$haupt = dirname( __DIR__ ) . '/wp-webp-konverter.php';
			wp_enqueue_style( 'wp-plg', plugins_url( 'assets/wp-plg.css', $haupt ), array(), self::VERSION );
			wp_enqueue_style( 'rw-medien-optik', plugins_url( 'assets/medien-optik.css', $haupt ), array( 'wp-plg' ), self::VERSION . '.' . filemtime( dirname( __DIR__ ) . '/assets/medien-optik.css' ) );
		}
	}

	/** Einheitlicher Fuß (Name, Version, Update-URI aus dem Plugin-Kopf). */
	public static function fuss() {
		$k = get_file_data( dirname( __DIR__ ) . '/wp-webp-konverter.php', array( 'n' => 'Plugin Name', 'v' => 'Version', 'u' => 'Update URI' ) );
		printf( '<p class="wp-plg-fuss">%s %s · infactionfreddy · <a href="%s" target="_blank" rel="noopener">GitHub</a></p>', esc_html( $k['n'] ), esc_html( $k['v'] ), esc_url( $k['u'] ) );
	}

	/** Reiter „Bilder optimieren · Videos · Bild-Duplikate“ (gleiche Leiste auf allen drei Seiten). */
	public static function tabs( $aktiv ) {
		$eintraege = array(
			'bilder' => array( 'Bilder optimieren', admin_url( 'upload.php?page=royals-webp' ) ),
			'video'  => array( 'Videos', admin_url( 'upload.php?page=royals-webp&tab=video' ) ),
		);
		if ( class_exists( 'Royals_WebP_Duplicates' ) ) {
			$eintraege['dup'] = array( 'Bild-Duplikate', admin_url( 'upload.php?page=' . Royals_WebP_Duplicates::PAGE ) );
		}
		echo '<nav class="rw-tabs" aria-label="Medien-Werkzeuge">';
		foreach ( $eintraege as $k => $e ) {
			printf( '<a href="%s"%s>%s</a>', esc_url( $e[1] ), $k === $aktiv ? ' aria-current="page"' : '', esc_html( $e[0] ) );
		}
		echo '</nav>';
	}

	public function menu() {
		add_media_page( 'Bilder optimieren', 'Bilder optimieren', self::cap(), 'royals-webp', array( $this, 'page' ) );
	}

	public function page() {
		$s      = $this->settings();
		$a      = $this->analyze();
		$sample = get_transient( 'royals_webp_sample' );
		if ( ! is_array( $sample ) || (int) ( $sample['q'] ?? 0 ) !== (int) $s['quality'] ) {
			$sample = $this->sample_savings( $a['largest'], (int) $s['quality'] );
			$sample = is_array( $sample ) ? $sample + array( 'q' => (int) $s['quality'] ) : array( 'q' => (int) $s['quality'] );
			set_transient( 'royals_webp_sample', $sample, HOUR_IN_SECONDS );
		}
		if ( empty( $sample['n'] ) ) {
			$sample = null;
		}
		$nonce  = wp_create_nonce( self::NONCE );
		$log    = (array) get_option( self::OPT_LOG, array() );
		$saved  = 0;
		foreach ( $log as $e ) {
			$saved += max( 0, (int) $e['old_bytes'] - (int) $e['new_bytes'] );
		}
		$labels = Royals_WebP_Uploads::labels();
		$sizes  = wp_get_registered_image_subsizes();
		$tab    = isset( $_GET['tab'] ) && 'video' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'video' : 'bilder'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige
		$bilder = 'bilder' === $tab;
		uasort( $sizes, function ( $x, $y ) { return ( $x['width'] ?: $x['height'] ) <=> ( $y['width'] ?: $y['height'] ); } );
		?>
		<div class="wrap royals-webp wp-plg">
			<h1><?php echo $bilder ? 'Bilder optimieren' : 'Videos'; ?></h1>
			<?php self::tabs( $tab ); ?>
			<?php if ( ! $this->webp_supported() ) : ?>
				<div class="notice notice-error"><p>Die PHP-Bildbibliothek (GD/Imagick) kann kein WebP schreiben. Konvertierung nicht möglich.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-success is-dismissible"><p>Einstellungen gespeichert.</p></div>
			<?php endif; ?>

			<?php if ( $bilder ) : ?>
			<?php $anteil = $a['total'] ? min( 100, round( 100 * ( $a['converted'] + max( 0, $a['total'] - $a['candidates'] - $a['converted'] ) ) / $a['total'], 1 ) ) : 100; ?>
			<div class="rw-kacheln">
				<div class="rw-kachel <?php echo $a['candidates'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) ( $a['total'] - $a['candidates'] ); ?> / <?php echo (int) $a['total']; ?></b><span>Bilder als WebP</span></div>
				<div class="rw-kachel"><b><?php echo esc_html( size_format( $a['bytes_total'] ) ); ?></b><span>Speicher (Original + Größen)</span></div>
				<div class="rw-kachel <?php echo $a['candidates'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) $a['candidates']; ?></b><span>warten auf Umstellung</span></div>
				<div class="rw-kachel <?php echo $a['missing_sizes'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) $a['missing_sizes']; ?></b><span>Bilder mit fehlenden Größen</span></div>
			</div>

			<div class="rw-karte">
			<h2>Neue Uploads</h2>
			<p style="max-width:760px">Jedes hochgeladene JPEG, PNG und unbewegte GIF wird sofort zu <strong>WebP mit Qualität <?php echo (int) $s['quality']; ?></strong>, die lange Kante auf höchstens <?php echo (int) Royals_WebP_Uploads::MAX_EDGE; ?> px begrenzt und Handyfotos richtig gedreht. Das Ausgangsformat wird nicht aufbewahrt. Bewegte GIFs und SVGs bleiben unverändert. In der Mediathek bleibt es <strong>ein Eintrag</strong>; diese Größen werden dazu angelegt und sind beim Einfügen unter „Größe“ bzw. im Bild-Block unter „Auflösung“ wählbar:</p>
			<details><summary>Bildgrößen, die erzeugt werden</summary>
			<table class="widefat striped" style="max-width:760px">
				<thead><tr><th>Auswahl im Editor</th><th>Maße</th><th>Interner Name</th></tr></thead>
				<tbody>
				<?php foreach ( $sizes as $name => $sz ) : ?>
					<?php
					if ( in_array( $name, Royals_WebP_Uploads::DROPPED_SIZES, true ) ) {
						continue;
					}
					?>
					<tr>
						<td><?php echo esc_html( $labels[ $name ] ?? $name ); ?></td>
						<td><?php echo esc_html( $sz['crop'] ? sprintf( '%d×%d (zugeschnitten)', $sz['width'], $sz['height'] ) : sprintf( 'bis %d px', max( $sz['width'], $sz['height'] ) ) ); ?></td>
						<td><code><?php echo esc_html( $name ); ?></code></td>
					</tr>
				<?php endforeach; ?>
				<tr><td><?php echo esc_html( $labels['full'] ); ?></td><td>bis <?php echo (int) Royals_WebP_Uploads::MAX_EDGE; ?> px</td><td><code>full</code></td></tr>
				</tbody>
			</table>
			<p class="description">Nicht mehr erzeugt: <?php echo esc_html( implode( ', ', Royals_WebP_Uploads::DROPPED_SIZES ) ); ?> (liegt zwischen „Breitbild“ und „Original“). Die Liste aller Größen eines Bildes steht in den Dateidetails unter „Bildgrößen“.</p>
			</details>
			<p style="max-width:760px">Videos werden beim Hochladen im Browser verkleinert – Einstellungen und vorhandene Videos im Reiter <a href="<?php echo esc_url( admin_url( 'upload.php?page=royals-webp&tab=video' ) ); ?>">Videos</a>.</p>
			</div>

			<div class="rw-karte">
			<h2>Analyse <small style="font-weight:normal">(Stand <?php echo esc_html( wp_date( 'H:i', $a['time'] ) ); ?> Uhr)</small> <button type="button" class="button" id="rw-analyze">Neu analysieren</button></h2>
			<div class="rw-balken" role="img" aria-label="<?php echo esc_attr( $anteil . ' Prozent als WebP' ); ?>"><i style="width:<?php echo esc_attr( $anteil ); ?>%"></i></div>
			<table class="widefat striped" style="max-width:760px">
				<thead><tr><th>Typ</th><th>Bilder</th><th>Speicher (Original + Größen)</th></tr></thead>
				<tbody>
				<?php foreach ( $a['types'] as $mime => $t ) : ?>
					<tr><td><?php echo esc_html( $mime ); ?></td><td><?php echo (int) $t['count']; ?></td><td><?php echo esc_html( size_format( $t['bytes'] ) ); ?></td></tr>
				<?php endforeach; ?>
				<tr><th>Gesamt</th><th><?php echo (int) $a['total']; ?></th><th><?php echo esc_html( size_format( $a['bytes_total'] ) ); ?></th></tr>
				</tbody>
			</table>
			<p>
				<strong><?php echo (int) $a['candidates']; ?> Bilder</strong> (JPEG/PNG/unbewegte GIFs, <?php echo esc_html( size_format( $a['candidate_bytes'] ) ); ?>) können nach WebP umgestellt werden.
				<?php echo (int) $a['converted']; ?> sind bereits umgestellt<?php echo $saved ? ' (gespart: ' . esc_html( size_format( $saved ) ) . ')' : ''; ?>,
				<?php echo (int) $a['missing']; ?> Anhänge ohne Datei, <strong><?php echo (int) $a['missing_sizes']; ?> Bilder mit fehlenden Größen</strong>.
				<?php if ( $sample ) : ?>
					<br>Testlauf mit den <?php echo (int) $sample['n']; ?> größten Bildern bei Qualität <?php echo (int) $s['quality']; ?>: <strong><?php echo esc_html( round( $sample['ratio'] * 100 ) ); ?> % kleiner</strong>
					(<?php echo esc_html( size_format( $sample['in'] ) ); ?> → <?php echo esc_html( size_format( $sample['out'] ) ); ?>). Hochgerechnet auf alle Kandidaten etwa <strong><?php echo esc_html( size_format( $a['candidate_bytes'] * $sample['ratio'] ) ); ?></strong> Ersparnis.
				<?php endif; ?>
			</p>
			<?php if ( $a['largest'] ) : ?>
			<details><summary>Die 15 größten Kandidaten</summary>
				<table class="widefat striped" style="max-width:760px"><tbody>
				<?php foreach ( $a['largest'] as $l ) : ?>
					<tr><td><a href="<?php echo esc_url( get_edit_post_link( $l['id'] ) ); ?>"><?php echo esc_html( $l['file'] ); ?></a></td><td><?php echo esc_html( size_format( $l['bytes'] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			</details>
			<?php endif; ?>
			</div>

			<div class="rw-karte">
			<h2>Einstellungen</h2>
			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<table class="form-table" style="max-width:760px">
					<tr><th><label for="quality">Qualität</label></th><td><input type="range" id="quality" name="quality" min="50" max="100" value="<?php echo (int) $s['quality']; ?>" oninput="document.getElementById('rw-q').textContent=this.value"> <strong id="rw-q"><?php echo (int) $s['quality']; ?></strong><p class="description">Gilt für neue Uploads, alle Bildgrößen und das Umstellen. 90 = Standard, sichtbar verlustfrei. 85 spart rund ein Viertel mehr, 95+ bringt kaum noch sichtbaren Gewinn.</p></td></tr>
					<tr><th>Nur wenn kleiner</th><td><label><input type="checkbox" name="only_smaller" value="1" <?php checked( $s['only_smaller'] ); ?>> Beim Umstellen des Bestands das Original behalten, wenn das WebP nicht kleiner wird</label></td></tr>
					<tr><th><label for="batch">Bilder je Durchgang</label></th><td><input type="number" id="batch" name="batch" min="1" max="10" value="<?php echo (int) $s['batch']; ?>" class="small-text"><p class="description">Bei Zeitüberschreitungen kleiner stellen.</p></td></tr>
				</table>
				<p><button class="button" name="royals_webp_save" value="1">Einstellungen speichern</button></p>
			</form>
			</div>

			<div class="rw-karte">
			<h2>Bestand umstellen</h2>
			<p style="max-width:760px">Original und alle Bildgrößen werden als WebP neu geschrieben, die Bild-Adressen in Beiträgen, Seiten, Metadaten und Optionen angepasst. Die Originale wandern nach <code>uploads/<?php echo esc_html( self::BACKUP_DIR ); ?>/</code> und lassen sich jederzeit zurückholen. Bilder, die schon WebP sind, werden nicht erneut komprimiert.</p>
			<p>
				<button type="button" class="button button-primary button-hero" id="rw-start" <?php disabled( ! $this->webp_supported() || ! $a['candidates'] ); ?>>Alle <?php echo (int) $a['candidates']; ?> Bilder nach WebP umstellen</button>
				<button type="button" class="button button-hero" id="rw-restore" <?php disabled( ! $log ); ?>>Alle <?php echo count( $log ); ?> wiederherstellen</button>
			</p>
			</div>

			<div class="rw-karte">
			<h2>Fehlende Größen nachziehen</h2>
			<p style="max-width:760px">Erzeugt bei älteren Bildern die Größen, die noch nie angelegt wurden oder deren Datei fehlt – aus dem vorhandenen Original, ohne die bestehenden Dateien anzufassen. Bilder, deren Original fehlt, werden übersprungen.</p>
			<p><button type="button" class="button button-hero" id="rw-sizes" <?php disabled( ! $a['missing_sizes'] ); ?>>Bei <?php echo (int) $a['missing_sizes']; ?> Bildern Größen ergänzen</button>
				<button type="button" class="button button-hero" id="rw-stop" disabled>Stopp</button></p>
			<div id="rw-progress" style="display:none;max-width:760px"><div style="background:#e3e3e3;border-radius:3px;height:18px;overflow:hidden"><div id="rw-bar" style="background:#e3001b;height:100%;width:0"></div></div><p id="rw-status" style="margin:6px 0"></p></div>
			<pre id="rw-log" style="max-width:760px;max-height:320px;overflow:auto;background:#fff;border:1px solid #e3e3e3;padding:10px;display:none"></pre>
			</div>
			<?php else : ?>
				<?php Royals_WebP_Videos::instance()->section(); ?>
			<?php endif; ?>
			<?php self::fuss(); ?>
		</div>
		<?php if ( $bilder ) : ?>
		<script>
		(function(){
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce = <?php echo wp_json_encode( $nonce ); ?>;
			var actions = { batch: 'royals_webp_batch', restore: 'royals_webp_restore', sizes: 'royals_webp_sizes' };
			var totals = { batch: <?php echo (int) $a['candidates']; ?>, restore: <?php echo count( $log ); ?>, sizes: <?php echo (int) $a['missing_sizes']; ?> };
			var done = 0, running = false, mode = 'batch', cursor = 0;
			var $ = function(id){ return document.getElementById(id); };
			var buttons = ['rw-start','rw-restore','rw-sizes'];
			function log(t){ var el=$('rw-log'); el.style.display='block'; el.textContent += t + "\n"; el.scrollTop = el.scrollHeight; }
			function post(action, extra){ var fd=new FormData(); fd.append('action',action); fd.append('nonce',nonce); Object.keys(extra||{}).forEach(function(k){ fd.append(k, extra[k]); }); return fetch(ajax,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){ return r.json(); }); }
			function step(){
				if(!running) return;
				post(actions[mode], { after: cursor }).then(function(d){
					if(!d.success){ log('Fehler: ' + (d.data||'unbekannt')); stop(); return; }
					d.data.items.forEach(function(i){ done++; log('#' + i.id + ' ' + (i.file||'') + ' – ' + i.status + (i.msg?': '+i.msg:'')); });
					if (d.data.cursor) { cursor = d.data.cursor; }
					var rem = 'remaining' in d.data ? d.data.remaining : (d.data.more ? Math.max(1, totals[mode] - done) : 0), all = done + rem;
					$('rw-bar').style.width = (all ? Math.round(done/all*100) : 100) + '%';
					$('rw-status').textContent = done + ' erledigt, ' + rem + ' offen';
					if(rem > 0 && d.data.items.length) { step(); } else { log('Fertig.'); stop(true); }
				}).catch(function(e){ log('Netzwerkfehler: ' + e); stop(); });
			}
			function start(m){ mode=m; running=true; done=0; cursor=0; $('rw-progress').style.display='block'; buttons.forEach(function(b){ $(b).disabled=true; }); $('rw-stop').disabled=false; log({batch:'Starte Umstellung …',restore:'Starte Wiederherstellung …',sizes:'Ergänze fehlende Größen …'}[m]); step(); }
			function stop(reload){ running=false; $('rw-stop').disabled=true; if(reload){ setTimeout(function(){ location.reload(); }, 1500); } else { buttons.forEach(function(b){ $(b).disabled=false; }); } }
			$('rw-start').addEventListener('click', function(){ if(confirm('Alle JPEG/PNG-Bilder und unbewegten GIFs nach WebP umstellen? Originale werden gesichert.')) start('batch'); });
			$('rw-restore').addEventListener('click', function(){ if(confirm('Alle umgestellten Bilder aus der Sicherung wiederherstellen?')) start('restore'); });
			$('rw-sizes').addEventListener('click', function(){ start('sizes'); });
			$('rw-stop').addEventListener('click', function(){ log('Gestoppt – Fortsetzen jederzeit mit dem jeweiligen Knopf.'); stop(); });
			$('rw-analyze').addEventListener('click', function(){ this.disabled=true; post('royals_webp_analyze').then(function(){ location.reload(); }); });
		})();
		</script>
		<?php endif; ?>
		<?php
	}

	/* ------------------------------------------------------------------ WP-CLI */

	/**
	 * wp webp analyze | convert [--limit=<n>] | restore [--limit=<n>] | sizes [--limit=<n>] [--dry-run] | videos [--restore=<id>]
	 */
	public function cli( $args, $assoc ) {
		$cmd   = $args[0] ?? 'analyze';
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0;
		if ( 'analyze' === $cmd ) {
			$a = $this->analyze( true );
			foreach ( $a['types'] as $m => $t ) {
				WP_CLI::log( sprintf( '%-12s %5d  %s', $m, $t['count'], size_format( $t['bytes'] ) ) );
			}
			WP_CLI::log( sprintf( 'Kandidaten: %d (%s), umgestellt: %d, ohne Datei: %d', $a['candidates'], size_format( $a['candidate_bytes'] ), $a['converted'], $a['missing'] ) );
			$s = $this->sample_savings( $a['largest'], (int) $this->settings()['quality'] );
			if ( $s ) {
				WP_CLI::log( sprintf( 'Testlauf (%d Bilder): %d %% kleiner', $s['n'], round( $s['ratio'] * 100 ) ) );
			}
			return;
		}
		if ( 'convert' === $cmd ) {
			$n = 0;
			while ( true ) {
				$ids = $this->next_ids( 5 );
				if ( ! $ids ) {
					break;
				}
				foreach ( $ids as $id ) {
					$r = $this->convert( $id );
					WP_CLI::log( sprintf( '#%d %s – %s %s', $r['id'], $r['file'], $r['status'], $r['msg'] ) );
					$n++;
					if ( $limit && $n >= $limit ) {
						WP_CLI::success( "$n Bilder bearbeitet (Limit)." );
						return;
					}
				}
			}
			WP_CLI::success( "$n Bilder bearbeitet." );
			return;
		}
		if ( 'restore' === $cmd ) {
			$log = (array) get_option( self::OPT_LOG, array() );
			$n   = 0;
			foreach ( array_keys( $log ) as $id ) {
				$r = $this->restore( $id );
				WP_CLI::log( sprintf( '#%d %s %s', $r['id'], $r['status'], $r['msg'] ) );
				$n++;
				if ( $limit && $n >= $limit ) {
					break;
				}
			}
			WP_CLI::success( "$n Bilder wiederhergestellt." );
			return;
		}
		if ( 'sizes' === $cmd ) {
			$ids = $this->uploads->missing_ids( $limit );
			WP_CLI::log( count( $ids ) . ' Bilder mit fehlenden Größen.' );
			if ( isset( $assoc['dry-run'] ) ) {
				foreach ( $ids as $id ) {
					WP_CLI::log( sprintf( '#%d %s: %s', $id, get_post_meta( $id, '_wp_attached_file', true ), implode( ', ', $this->uploads->missing_sizes( $id ) ) ) );
				}
				return;
			}
			$ok = 0;
			foreach ( $ids as $id ) {
				$r = $this->uploads->fill_sizes( $id );
				$ok += 'ok' === $r['status'] ? 1 : 0;
				WP_CLI::log( sprintf( '#%d %s %s', $r['id'], $r['status'], $r['msg'] ) );
			}
			delete_transient( 'royals_webp_analysis' );
			WP_CLI::success( "$ok von " . count( $ids ) . ' Bildern vollständig.' );
			return;
		}
		if ( 'repair-yoast' === $cmd ) {
			WP_CLI::success( $this->repair_yoast() . ' Yoast-Vorschaubilder repariert.' );
			return;
		}
		if ( 'videos' === $cmd ) {
			$v = Royals_WebP_Videos::instance();
			foreach ( $v->ids() as $id ) {
				$i = $v->info( $id );
				WP_CLI::log( sprintf( '#%d %-48s %9s %6s %5s %-8s %s', $i['id'], $i['file'], $i['width'] ? $i['width'] . 'x' . $i['height'] : '-', size_format( $i['bytes'], 1 ), Royals_WebP_Videos::duration( $i['length'] ), $i['bps'] ? round( $i['bps'] / 1000000, 1 ) . 'Mb' : '-', $i['status'] ) );
			}
			if ( isset( $assoc['restore'] ) ) {
				$r = $v->restore( (int) $assoc['restore'] );
				is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( $r['msg'] );
			}
			return;
		}
		if ( 'dupes' === $cmd && class_exists( 'Royals_WebP_Duplicates' ) ) {
			Royals_WebP_Duplicates::instance()->cli( array_slice( $args, 1 ), $assoc );
			return;
		}
		WP_CLI::error( 'Unbekannter Befehl. analyze | convert [--limit=n] | restore [--limit=n] | sizes [--limit=n] [--dry-run] | videos [--restore=<id>] | dupes scan|list|merge|undo' );
	}
}
