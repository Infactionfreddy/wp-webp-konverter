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
	const VERSION      = '1.4.0';
	const BACKUP_DIR   = 'royals-webp-backup';
	const NONCE        = 'royals_webp_nonce';
	const LOCK_KEY     = 'royals_webp_run_lock';
	const RUN_BUDGET   = 20;
	const LOCK_TTL     = 60;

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
		add_action( 'init', array( $this, 'protect_backup_dir' ), 1 );
		add_action( 'init', array( $this, 'load_textdomain' ), 2 );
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

	public function load_textdomain() {
		load_plugin_textdomain( 'wp-webp-konverter', false, dirname( plugin_basename( dirname( __DIR__ ) . '/wp-webp-konverter.php' ) ) . '/languages' );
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
			'keep_original' => 0,
			'upload_only_smaller' => 0,
			'upload_lossless' => 0,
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
			'keep_original' => empty( $_POST['keep_original'] ) ? 0 : 1,
			'upload_only_smaller' => empty( $_POST['upload_only_smaller'] ) ? 0 : 1,
			'upload_lossless' => empty( $_POST['upload_lossless'] ) ? 0 : 1,
		);
		update_option( 'royals_webp_delete_backups_on_uninstall', empty( $_POST['delete_backups_on_uninstall'] ) ? 0 : 1, false );
		update_option( self::OPT_SETTINGS, $s, false );
		delete_transient( 'royals_webp_analysis' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'royals-webp', 'saved' => 1 ), admin_url( 'upload.php' ) ) );
		exit;
	}

	/** Schutzdateien (.htaccess mit IfModule, index.php) in einen Ordner schreiben; idempotent, auch fuer bestehende Ordner. */
	public static function write_protection( $dir ) {
		if ( ! is_dir( $dir ) ) { return; }
		$rules = "# Royals WebP backup protection\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
		$file = trailingslashit( $dir ) . '.htaccess';
		$current_rules = file_exists( $file ) ? (string) @file_get_contents( $file ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === strpos( $current_rules, '# Royals WebP backup protection' ) ) { @file_put_contents( $file, $current_rules . "\n" . $rules, LOCK_EX ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) { @file_put_contents( $index, "<?php\n// Silence is golden.\n", LOCK_EX ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Sichert vorhandene Sicherungsordner ab. Ohne $create nur im Admin/Ajax/WP-CLI, nur wenn der Ordner existiert und
	 * nur einmal je Version (Option); mit $create (Sicherung wird geschrieben) wird der Ordner angelegt.
	 */
	public function protect_backup_dir( $create = false ) {
		$create = true === $create;
		if ( ! $create ) {
			$cli = defined( 'WP_CLI' ) && WP_CLI;
			if ( ! ( $cli || ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) ) { return; }
			if ( get_option( 'royals_webp_protected' ) === self::VERSION ) { return; }
		}
		$up = wp_get_upload_dir();
		$root = trailingslashit( wp_normalize_path( $up['basedir'] ) ) . self::BACKUP_DIR;
		if ( ! is_dir( $root ) && ! ( $create && wp_mkdir_p( $root ) ) ) { return; }
		$root = realpath( $root );
		$base = realpath( $up['basedir'] );
		if ( ! $root || ! $base || 0 !== strpos( wp_normalize_path( $root ) . '/', trailingslashit( wp_normalize_path( $base ) ) ) ) { return; }
		self::write_protection( $root );
		if ( ! $create ) { update_option( 'royals_webp_protected', self::VERSION, false ); }
	}

	/** Nur relative, normalisierte Dateien innerhalb uploads zulassen. */
	public static function upload_path( $relative ) {
		$relative = wp_normalize_path( (string) $relative );
		if ( '' === $relative || 0 === strpos( $relative, '/' ) || preg_match( '#(^|/)\.\.?(/|$)|[\\\\]#', $relative ) ) { return ''; }
		$up = wp_get_upload_dir();
		$base = realpath( $up['basedir'] );
		$path = wp_normalize_path( trailingslashit( $up['basedir'] ) . $relative );
		$probe = dirname( $path );
		while ( ! realpath( $probe ) && dirname( $probe ) !== $probe ) { $probe = dirname( $probe ); }
		$parent = realpath( $probe );
		if ( ! $base || ! $parent || 0 !== strpos( trailingslashit( wp_normalize_path( $parent ) ), trailingslashit( wp_normalize_path( $base ) ) ) ) { return ''; }
		$real = realpath( $path );
		if ( $real && 0 !== strpos( trailingslashit( wp_normalize_path( $real ) ), trailingslashit( wp_normalize_path( $base ) ) ) ) { return ''; }
		return $path;
	}

	/** Per-image postmeta is authoritative; legacy option entries are read for backwards compatibility. */
	public function log_entry( $id ) {
		if ( 'attachment' !== get_post_type( (int) $id ) ) { return array(); } // keine Karteileichen geloeschter Anhaenge
		$entry = get_post_meta( (int) $id, '_royals_webp_undo', true );
		if ( is_array( $entry ) ) { return ! empty( $entry['restored'] ) ? array() : $entry; }
		$legacy = (array) get_option( self::OPT_LOG, array() );
		if ( isset( $legacy[ (int) $id ] ) && is_array( $legacy[ (int) $id ] ) ) {
			update_post_meta( (int) $id, '_royals_webp_undo', $legacy[ (int) $id ] );
			return $legacy[ (int) $id ];
		}
		return array();
	}

	public function log_ids() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", '_royals_webp_undo' ) );
		$ids = array_unique( array_map( 'intval', array_merge( (array) $ids, array_keys( (array) get_option( self::OPT_LOG, array() ) ) ) ) );
		return array_values( array_filter( $ids, function ( $id ) { return 'attachment' === get_post_type( $id ); } ) );
	}

	public function all_log_entries() {
		$entries = array();
		foreach ( $this->log_ids() as $id ) { $entry = $this->log_entry( $id ); if ( $entry ) { $entries[ $id ] = $entry; } }
		return $entries;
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
		$out  = array( 'total' => 0, 'types' => array(), 'candidates' => 0, 'candidate_bytes' => 0, 'converted' => 0, 'missing' => 0, 'largest' => array(), 'bytes_total' => 0 );
		$done = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_DONE ) );
		$done = array_flip( array_map( 'intval', $done ) );
		$offset = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_mime_type, f.meta_value AS file FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} al WHERE al.post_id = p.ID AND al.meta_key = %s ) ORDER BY p.ID ASC LIMIT %d OFFSET %d", self::META_ALIAS, 250, $offset ) );
			foreach ( (array) $rows as $r ) {
			$out['total']++;
			$mime = $r->post_mime_type;
			if ( ! isset( $out['types'][ $mime ] ) ) {
				$out['types'][ $mime ] = array( 'count' => 0, 'bytes' => 0 );
			}
			$out['types'][ $mime ]['count']++;
			$path = $r->file ? self::upload_path( $r->file ) : '';
			if ( ! $path || ! file_exists( $path ) ) {
				$out['missing']++;
				continue;
			}
			$bytes = (int) filesize( $path );
			$meta  = wp_get_attachment_metadata( $r->ID );
			$relative_dir = dirname( wp_normalize_path( $r->file ) );
			if ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $sz ) {
					$sp = self::upload_path( trailingslashit( '.' === $relative_dir ? '' : $relative_dir ) . sanitize_file_name( $sz['file'] ?? '' ) );
					if ( $sp && file_exists( $sp ) ) {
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
				if ( count( $out['largest'] ) > 15 ) {
					usort( $out['largest'], function ( $a, $b ) { return $b['bytes'] <=> $a['bytes']; } );
					$out['largest'] = array_slice( $out['largest'], 0, 15 );
				}
			}
			}
			$offset += 250;
		} while ( count( (array) $rows ) === 250 );
		usort( $out['largest'], function ( $a, $b ) { return $b['bytes'] <=> $a['bytes']; } );
		$out['largest'] = array_slice( $out['largest'], 0, 15 );
		$out['log']           = count( $this->all_log_entries() );
		$out['missing_sizes'] = count( $this->uploads->missing_ids() );
		$out['time']          = time();
		set_transient( 'royals_webp_analysis', $out, HOUR_IN_SECONDS );
		return $out;
	}

	/** Testlauf: die groessten Kandidaten probeweise nach WebP wandeln (nur im Speicher/Temp), Ersparnis messen. */
	public function sample_savings( array $largest, $quality, $n = 8 ) {
		$in = 0;
		$ou = 0;
		$k  = 0;
		foreach ( $largest as $item ) {
			if ( $k >= $n ) {
				break;
			}
			$path = self::upload_path( $item['file'] );
			if ( ! $path ) { continue; }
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
		$path = $rel ? self::upload_path( $rel ) : '';
		$res  = array( 'id' => $id, 'file' => $rel, 'status' => 'skip', 'saved' => 0, 'msg' => '' );

		if ( get_current_user_id() > 0 && ! current_user_can( 'edit_post', $id ) ) { // WP-CLI/Cron (Nutzer 0) unberuehrt
			$res['status'] = 'error';
			$res['msg']    = __( 'Keine Berechtigung', 'wp-webp-konverter' );
			return $res;
		}
		self::heartbeat();
		if ( ! $path || ! file_exists( $path ) ) {
			update_post_meta( $id, self::META_DONE, 'missing' );
			$res['msg'] = __( 'Datei fehlt', 'wp-webp-konverter' );
			return $res;
		}
		$this->protect_backup_dir( true );
		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif' ), true ) ) {
			update_post_meta( $id, self::META_DONE, 'skipped' );
			$res['msg'] = __( 'kein JPEG/PNG/GIF', 'wp-webp-konverter' );
			return $res;
		}
		if ( 'image/gif' === $mime && Royals_WebP_Uploads::is_animated_gif( $path ) ) {
			update_post_meta( $id, self::META_DONE, 'animated' );
			$res['msg'] = __( 'bewegtes GIF – bleibt GIF', 'wp-webp-konverter' );
			return $res;
		}
		// Datei ist bereits WebP (z. B. durch einen frueheren Regenerate-Lauf mit WebP-Ausgabe): nur den Mime-Typ geradeziehen.
		if ( preg_match( '/\.webp$/i', $rel ) ) {
			wp_update_post( array( 'ID' => $id, 'post_mime_type' => 'image/webp' ) );
			update_post_meta( $id, self::META_DONE, 'webp' );
			$res['status'] = 'ok';
			$res['msg']    = __( 'war bereits WebP, Mime-Typ korrigiert', 'wp-webp-konverter' );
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
		self::heartbeat();
		if ( is_wp_error( $saved ) ) {
			update_post_meta( $id, self::META_DONE, 'error' );
			$res['status'] = 'error';
			$res['msg']    = $saved->get_error_message();
			return $res;
		}
		if ( ! empty( $s['only_smaller'] ) && (int) $saved['filesize'] >= (int) filesize( $path ) ) {
			@unlink( $saved['path'] );
			update_post_meta( $id, self::META_DONE, 'kept' );
			$res['msg'] = __( 'WebP nicht kleiner – Original behalten', 'wp-webp-konverter' );
			return $res;
		}

		// Originale + alte Groessen in den Sicherungsordner verschieben.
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
		$moved_files = array();
		foreach ( $old_files as $of ) {
			$src = self::upload_path( $of );
			$dst = self::upload_path( self::BACKUP_DIR . '/' . $of );
			if ( ! $src || ! $dst ) {
				foreach ( $moved_files as $moved ) { @rename( self::upload_path( self::BACKUP_DIR . '/' . $moved ), self::upload_path( $moved ) ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors
				wp_delete_file( $saved['path'] );
				return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Ungültiger Sicherungspfad', 'wp-webp-konverter' ) );
			}
			if ( file_exists( $src ) ) {
				wp_mkdir_p( dirname( $dst ) );
				if ( file_exists( $dst ) || ! @rename( $src, $dst ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					foreach ( $moved_files as $moved ) { @rename( self::upload_path( self::BACKUP_DIR . '/' . $moved ), self::upload_path( $moved ) ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors
					wp_delete_file( $saved['path'] );
					return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Original konnte nicht gesichert werden', 'wp-webp-konverter' ) );
				}
				$moved_files[] = $of;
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
		update_post_meta( $id, '_royals_webp_undo', array( 'old_file' => $rel, 'new_file' => $new_rel, 'old_mime' => $mime, 'old_meta' => $old_meta, 'old_files' => $old_files, 'map' => $map, 'old_bytes' => $old_bytes, 'new_bytes' => $new_bytes, 'time' => time() ) );
		update_post_meta( $id, self::META_DONE, 'webp' );
		delete_transient( 'royals_webp_analysis' );

		$res['status'] = 'ok';
		$res['saved']  = max( 0, $old_bytes - $new_bytes );
		$res['msg']    = sprintf( __( '%s → %s, %d Verweise angepasst', 'wp-webp-konverter' ), size_format( $old_bytes ), size_format( $new_bytes ), $replaced );
		return $res;
	}

	/** Eine Umstellung rueckgaengig machen. */
	public function restore( $id ) {
		$id  = (int) $id;
		$e = $this->log_entry( $id );
		if ( ! $e ) {
			return array( 'id' => $id, 'status' => 'skip', 'msg' => __( 'kein Eintrag', 'wp-webp-konverter' ) );
		}
		if ( '' !== (string) get_post_meta( $id, self::META_ALIAS, true ) ) {
			return array( 'id' => $id, 'status' => 'skip', 'msg' => __( 'mit einem anderen Bild zusammengeführt – zuerst unter Medien › Duplikate zurücknehmen', 'wp-webp-konverter' ) );
		}
		if ( get_current_user_id() > 0 && ! current_user_can( 'edit_post', $id ) ) {
			return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Keine Berechtigung', 'wp-webp-konverter' ) );
		}
		$up = wp_get_upload_dir();
		$this->protect_backup_dir();
		$old_files = (array) ( $e['old_files'] ?? array( $e['old_file'] ?? '' ) );
		if ( ! self::upload_path( $e['new_file'] ?? '' ) || ! self::upload_path( $e['old_file'] ?? '' ) ) {
			return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Ungültiger Sicherungspfad', 'wp-webp-konverter' ) );
		}
		// Vor jeder Aenderung pruefen: Sicherung muss fuer jede Datei da sein (oder das Original unberuehrt am Platz liegen).
		foreach ( $old_files as $old_file ) {
			$backup_file = self::upload_path( self::BACKUP_DIR . '/' . $old_file );
			$original_file = self::upload_path( $old_file );
			if ( ! $backup_file || ! $original_file || ( file_exists( $backup_file ) && file_exists( $original_file ) ) || ( ! file_exists( $backup_file ) && ! file_exists( $original_file ) ) ) {
				return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Sicherung fehlt oder Zieldatei bereits vorhanden – nichts verändert', 'wp-webp-konverter' ) );
			}
		}
		// Sicherungen zurueck; schlaegt eines fehl, alles wieder zurueck und abbrechen, bevor WebP-Dateien geloescht werden.
		$restored = array();
		foreach ( $old_files as $of ) {
			$b = self::upload_path( self::BACKUP_DIR . '/' . $of );
			$destination = self::upload_path( $of );
			if ( ! file_exists( $b ) ) { continue; }
			wp_mkdir_p( dirname( $destination ) );
			if ( ! @rename( $b, $destination ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				foreach ( $restored as $r ) { @rename( self::upload_path( $r ), self::upload_path( self::BACKUP_DIR . '/' . $r ) ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return array( 'id' => $id, 'status' => 'error', 'msg' => __( 'Sicherung konnte nicht zurückgelegt werden – nichts verändert', 'wp-webp-konverter' ) );
			}
			$restored[] = $of;
		}
		// WebP-Dateien entfernen.
		$new_meta = wp_get_attachment_metadata( $id );
		$np       = self::upload_path( $e['new_file'] );
		if ( file_exists( $np ) ) {
			@unlink( $np );
		}
		if ( ! empty( $new_meta['sizes'] ) ) {
			foreach ( $new_meta['sizes'] as $sz ) {
				$sp = self::upload_path( trailingslashit( dirname( $e['new_file'] ) ) . sanitize_file_name( $sz['file'] ?? '' ) );
				if ( $sp && file_exists( $sp ) && ! in_array( $sp, array_map( array( __CLASS__, 'upload_path' ), $old_files ), true ) ) {
					@unlink( $sp );
				}
			}
		}
		update_post_meta( $id, '_wp_attached_file', $e['old_file'] );
		wp_update_post( array( 'ID' => $id, 'post_mime_type' => $e['old_mime'] ?? 'image/jpeg' ) );
		if ( is_array( $e['old_meta'] ?? null ) && ! empty( $e['old_meta']['file'] ) ) {
			wp_update_attachment_metadata( $id, $e['old_meta'] );
		} else {
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $up['basedir'] . '/' . $e['old_file'] ) );
		}
		$this->replace_urls( array_flip( (array) ( $e['map'] ?? array() ) ) );
		update_post_meta( $id, '_royals_webp_undo', array( 'restored' => true ) );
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
		foreach ( $this->all_log_entries() as $e ) {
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
		$size = @getimagesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_array( $size ) && isset( $size[0], $size[1] ) ) {
			$required = (int) $size[0] * (int) $size[1] * 5 + 16 * MB_IN_BYTES;
			$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
			if ( $limit > 0 && memory_get_usage( true ) + $required > $limit ) { return new WP_Error( 'royals_webp_memory', __( 'Nicht genügend Arbeitsspeicher für dieses Bild.', 'wp-webp-konverter' ) ); }
		}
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
					return new WP_Error( 'webp', __( 'Palette-Bild konnte nicht gespeichert werden', 'wp-webp-konverter' ) );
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
			return new WP_Error( 'webp', __( 'WebP-Datei ist leer oder unlesbar', 'wp-webp-konverter' ) );
		}
		return array( 'path' => $r['path'], 'filesize' => (int) $r['filesize'], 'width' => (int) $r['width'], 'height' => (int) $r['height'] );
	}

	private function bytes_of( $path, $meta ) {
		$b = file_exists( $path ) ? (int) filesize( $path ) : 0;
		$uploads = wp_get_upload_dir();
		$relative = ltrim( str_replace( wp_normalize_path( $uploads['basedir'] ), '', wp_normalize_path( $path ) ), '/' );
		$relative_dir = dirname( $relative );
		if ( ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $sz ) {
				$sp = self::upload_path( trailingslashit( '.' === $relative_dir ? '' : $relative_dir ) . sanitize_file_name( $sz['file'] ?? '' ) );
				if ( $sp && file_exists( $sp ) ) {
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

	/** Sperre fuer schreibende Laeufe; true = erhalten. Veraltete Sperre (kein Herzschlag seit LOCK_TTL) wird uebernommen. */
	public static function take_lock( $who ) {
		$lock = array( 'user' => $who, 'time' => time() );
		if ( ! add_option( self::LOCK_KEY, $lock, '', false ) ) {
			$current = (array) get_option( self::LOCK_KEY, array() );
			if ( ! empty( $current['time'] ) && time() - (int) $current['time'] <= self::LOCK_TTL ) { return false; }
			delete_option( self::LOCK_KEY );
			if ( ! add_option( self::LOCK_KEY, $lock, '', false ) ) { return false; }
		}
		set_transient( self::LOCK_KEY, $who, self::LOCK_TTL );
		register_shutdown_function( function () { delete_transient( self::LOCK_KEY ); delete_option( self::LOCK_KEY ); } );
		return true;
	}

	/** Sperre als lebendig markieren (lange Bilder, lange Schleifen). */
	public static function heartbeat() {
		$lock = get_option( self::LOCK_KEY );
		if ( is_array( $lock ) ) {
			$lock['time'] = time();
			update_option( self::LOCK_KEY, $lock, false );
			set_transient( self::LOCK_KEY, $lock['user'] ?? 0, self::LOCK_TTL );
		}
	}

	private function ajax_guard() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( __( 'Keine Berechtigung', 'wp-webp-konverter' ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->protect_backup_dir();
		if ( ! self::take_lock( get_current_user_id() ) ) {
			wp_send_json_error( __( 'Ein anderer Lauf ist bereits aktiv.', 'wp-webp-konverter' ), 409 );
		}
		$GLOBALS['royals_webp_run_started'] = microtime( true );
		@set_time_limit( self::RUN_BUDGET + 5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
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
			if ( microtime( true ) - $GLOBALS['royals_webp_run_started'] >= self::RUN_BUDGET ) { break; }
			$out[] = $this->convert( $id );
		}
		$remaining = count( $this->next_ids( 1 ) ) ? $this->count_remaining() : 0;
		wp_send_json_success( array( 'items' => $out, 'remaining' => $remaining ) );
	}

	public function ajax_restore() {
		$this->ajax_guard();
		// Schon gescheiterte IDs (vom Browser gemerkt) ausschliessen, sonst kaeme dieselbe Gruppe immer wieder dran.
		$exclude = isset( $_POST['exclude'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['exclude'] ) ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ajax_guard
		$ids     = array_slice( $this->restorable_ids( $exclude ), 0, 5 );
		$out     = array();
		$failed  = array();
		foreach ( $ids as $id ) {
			if ( microtime( true ) - $GLOBALS['royals_webp_run_started'] >= self::RUN_BUDGET ) { break; }
			self::heartbeat();
			$r = $this->restore( $id );
			if ( 'ok' !== $r['status'] ) { $failed[] = $id; }
			$out[] = $r;
		}
		wp_send_json_success( array( 'items' => $out, 'failed' => $failed, 'remaining' => count( $this->restorable_ids( array_merge( $exclude, $failed ) ) ) ) );
	}

	/** IDs im Umstellungs-Protokoll, die keine Aliase sind (ohne die ausgeschlossenen). */
	public function restorable_ids( array $exclude = array() ) {
		$ids = array_diff( $this->log_ids(), array_map( 'intval', $exclude ) );
		return array_values( array_filter( $ids, function ( $id ) { return $this->log_entry( $id ) && '' === (string) get_post_meta( $id, self::META_ALIAS, true ); } ) );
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
			if ( microtime( true ) - $GLOBALS['royals_webp_run_started'] >= self::RUN_BUDGET ) { break; }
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
			if ( 'media_page_royals-duplikate' === $hook && class_exists( 'Royals_WebP_Duplicates' ) ) {
				Royals_WebP_Duplicates::enqueue_assets();
			}
			if ( 'media_page_royals-webp' === $hook ) {
				wp_enqueue_script( 'royals-webp-admin', plugins_url( 'assets/converter.js', $haupt ), array(), self::VERSION, true );
			}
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
			'bilder' => array( __( 'Bilder optimieren', 'wp-webp-konverter' ), admin_url( 'upload.php?page=royals-webp' ) ),
			'video'  => array( __( 'Videos', 'wp-webp-konverter' ), admin_url( 'upload.php?page=royals-webp&tab=video' ) ),
		);
		if ( class_exists( 'Royals_WebP_Duplicates' ) ) {
			$eintraege['dup'] = array( __( 'Bild-Duplikate', 'wp-webp-konverter' ), admin_url( 'upload.php?page=' . Royals_WebP_Duplicates::PAGE ) );
		}
		echo '<nav class="rw-tabs" aria-label="Medien-Werkzeuge">';
		foreach ( $eintraege as $k => $e ) {
			printf( '<a href="%s"%s>%s</a>', esc_url( $e[1] ), $k === $aktiv ? ' aria-current="page"' : '', esc_html( $e[0] ) );
		}
		echo '</nav>';
	}

	public function menu() {
		add_media_page( __( 'Bilder optimieren', 'wp-webp-konverter' ), __( 'Bilder optimieren', 'wp-webp-konverter' ), self::cap(), 'royals-webp', array( $this, 'page' ) );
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
		$log    = $this->all_log_entries();
		$saved  = 0;
		foreach ( $log as $e ) {
			$saved += max( 0, (int) ( $e['old_bytes'] ?? 0 ) - (int) ( $e['new_bytes'] ?? 0 ) );
		}
		$labels = Royals_WebP_Uploads::labels();
		$sizes  = wp_get_registered_image_subsizes();
		$tab    = isset( $_GET['tab'] ) && 'video' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'video' : 'bilder'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige
		$bilder = 'bilder' === $tab;
		if ( $bilder ) {
			wp_localize_script( 'royals-webp-admin', 'royalsWebp', array(
				'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => $nonce,
				'totals' => array( 'batch' => (int) $a['candidates'], 'restore' => count( $log ), 'sizes' => (int) $a['missing_sizes'] ),
			) );
		}
		uasort( $sizes, function ( $x, $y ) { return ( $x['width'] ?: $x['height'] ) <=> ( $y['width'] ?: $y['height'] ); } );
		?>
		<div class="wrap royals-webp wp-plg">
			<h1><?php echo esc_html( $bilder ? __( 'Bilder optimieren', 'wp-webp-konverter' ) : __( 'Videos', 'wp-webp-konverter' ) ); ?></h1>
			<?php self::tabs( $tab ); ?>
			<?php if ( ! $this->webp_supported() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Die PHP-Bildbibliothek (GD/Imagick) kann kein WebP schreiben. Konvertierung nicht möglich.', 'wp-webp-konverter' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Einstellungen gespeichert.', 'wp-webp-konverter' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $bilder ) : ?>
			<?php $anteil = $a['total'] ? min( 100, round( 100 * ( $a['converted'] + max( 0, $a['total'] - $a['candidates'] - $a['converted'] ) ) / $a['total'], 1 ) ) : 100; ?>
			<div class="rw-kacheln">
				<div class="rw-kachel <?php echo $a['candidates'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) ( $a['total'] - $a['candidates'] ); ?> / <?php echo (int) $a['total']; ?></b><span><?php esc_html_e( 'Bilder als WebP', 'wp-webp-konverter' ); ?></span></div>
				<div class="rw-kachel"><b><?php echo esc_html( size_format( $a['bytes_total'] ) ); ?></b><span><?php esc_html_e( 'Speicher (Original + Größen)', 'wp-webp-konverter' ); ?></span></div>
				<div class="rw-kachel <?php echo $a['candidates'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) $a['candidates']; ?></b><span><?php esc_html_e( 'warten auf Umstellung', 'wp-webp-konverter' ); ?></span></div>
				<div class="rw-kachel <?php echo $a['missing_sizes'] ? 'warn' : 'ok'; ?>"><b><?php echo (int) $a['missing_sizes']; ?></b><span><?php esc_html_e( 'Bilder mit fehlenden Größen', 'wp-webp-konverter' ); ?></span></div>
			</div>

			<div class="rw-karte">
			<h2><?php esc_html_e( 'Neue Uploads', 'wp-webp-konverter' ); ?></h2>
			<p class="rw-max-760"><?php esc_html_e( 'Jedes hochgeladene JPEG, PNG und unbewegte GIF wird sofort zu', 'wp-webp-konverter' ); ?> <strong><?php esc_html_e( 'WebP mit Qualität', 'wp-webp-konverter' ); ?> <?php echo (int) $s['quality']; ?></strong><?php esc_html_e( ', die lange Kante auf höchstens', 'wp-webp-konverter' ); ?> <?php echo (int) Royals_WebP_Uploads::MAX_EDGE; ?> <?php esc_html_e( 'px begrenzt und Handyfotos richtig gedreht. Original behalten, nur kleinere WebP verwenden und PNG verlustfrei konvertieren lassen sich unten einstellen. Bewegte GIFs und SVGs bleiben unverändert. In der Mediathek bleibt es', 'wp-webp-konverter' ); ?> <strong><?php esc_html_e( 'ein Eintrag', 'wp-webp-konverter' ); ?></strong><?php esc_html_e( '; diese Größen werden dazu angelegt und sind beim Einfügen unter „Größe“ bzw. im Bild-Block unter „Auflösung“ wählbar:', 'wp-webp-konverter' ); ?></p>
			<details><summary><?php esc_html_e( 'Bildgrößen, die erzeugt werden', 'wp-webp-konverter' ); ?></summary>
			<table class="widefat striped rw-max-760">
				<thead><tr><th><?php esc_html_e( 'Auswahl im Editor', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Maße', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Interner Name', 'wp-webp-konverter' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $sizes as $name => $sz ) : ?>
					<?php
					if ( in_array( $name, Royals_WebP_Uploads::DROPPED_SIZES, true ) ) {
						continue;
					}
					?>
					<tr>
						<td><?php echo esc_html( $labels[ $name ] ?? $name ); ?></td>
						<td><?php echo esc_html( $sz['crop'] ? sprintf( __( '%d×%d (zugeschnitten)', 'wp-webp-konverter' ), $sz['width'], $sz['height'] ) : sprintf( __( 'bis %d px', 'wp-webp-konverter' ), max( $sz['width'], $sz['height'] ) ) ); ?></td>
						<td><code><?php echo esc_html( $name ); ?></code></td>
					</tr>
				<?php endforeach; ?>
				<tr><td><?php echo esc_html( $labels['full'] ); ?></td><td><?php esc_html_e( 'bis', 'wp-webp-konverter' ); ?> <?php echo (int) Royals_WebP_Uploads::MAX_EDGE; ?> px</td><td><code>full</code></td></tr>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'Nicht mehr erzeugt:', 'wp-webp-konverter' ); ?> <?php echo esc_html( implode( ', ', Royals_WebP_Uploads::DROPPED_SIZES ) ); ?> <?php esc_html_e( '(liegt zwischen „Breitbild“ und „Original“). Die Liste aller Größen eines Bildes steht in den Dateidetails unter „Bildgrößen“.', 'wp-webp-konverter' ); ?></p>
			</details>
			<p class="rw-max-760"><?php esc_html_e( 'Videos werden beim Hochladen im Browser verkleinert – Einstellungen und vorhandene Videos im Reiter', 'wp-webp-konverter' ); ?> <a href="<?php echo esc_url( admin_url( 'upload.php?page=royals-webp&tab=video' ) ); ?>"><?php esc_html_e( 'Videos', 'wp-webp-konverter' ); ?></a>.</p>
			</div>

			<div class="rw-karte">
			<h2><?php esc_html_e( 'Analyse', 'wp-webp-konverter' ); ?> <small class="rw-normal"><?php esc_html_e( '(Stand', 'wp-webp-konverter' ); ?> <?php echo esc_html( wp_date( 'H:i', $a['time'] ) ); ?> <?php esc_html_e( 'Uhr)', 'wp-webp-konverter' ); ?></small> <button type="button" class="button" id="rw-analyze"><?php esc_html_e( 'Neu analysieren', 'wp-webp-konverter' ); ?></button></h2>
			<div class="rw-balken" role="progressbar" aria-label="<?php echo esc_attr__( 'Bilder als WebP', 'wp-webp-konverter' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( $anteil ); ?>"><i style="width:<?php echo esc_attr( $anteil ); ?>%"></i></div>
			<table class="widefat striped rw-max-760">
				<thead><tr><th><?php esc_html_e( 'Typ', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Bilder', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Speicher (Original + Größen)', 'wp-webp-konverter' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $a['types'] as $mime => $t ) : ?>
					<tr><td><?php echo esc_html( $mime ); ?></td><td><?php echo (int) $t['count']; ?></td><td><?php echo esc_html( size_format( $t['bytes'] ) ); ?></td></tr>
				<?php endforeach; ?>
				<tr><th><?php esc_html_e( 'Gesamt', 'wp-webp-konverter' ); ?></th><th><?php echo (int) $a['total']; ?></th><th><?php echo esc_html( size_format( $a['bytes_total'] ) ); ?></th></tr>
				</tbody>
			</table>
			<p>
				<strong><?php echo (int) $a['candidates']; ?> <?php esc_html_e( 'Bilder', 'wp-webp-konverter' ); ?></strong> <?php esc_html_e( '(JPEG/PNG/unbewegte GIFs,', 'wp-webp-konverter' ); ?> <?php echo esc_html( size_format( $a['candidate_bytes'] ) ); ?><?php esc_html_e( ') können nach WebP umgestellt werden.', 'wp-webp-konverter' ); ?>

				<?php echo (int) $a['converted']; ?> <?php esc_html_e( 'sind bereits umgestellt', 'wp-webp-konverter' ); ?><?php echo $saved ? ' (gespart: ' . esc_html( size_format( $saved ) ) . ')' : ''; ?>,
				<?php echo (int) $a['missing']; ?> <?php esc_html_e( 'Anhänge ohne Datei,', 'wp-webp-konverter' ); ?> <strong><?php echo (int) $a['missing_sizes']; ?> <?php esc_html_e( 'Bilder mit fehlenden Größen', 'wp-webp-konverter' ); ?></strong>.
				<?php if ( $sample ) : ?>
					<br><?php esc_html_e( 'Testlauf mit den', 'wp-webp-konverter' ); ?> <?php echo (int) $sample['n']; ?> <?php esc_html_e( 'größten Bildern bei Qualität', 'wp-webp-konverter' ); ?> <?php echo (int) $s['quality']; ?>: <strong><?php echo esc_html( round( $sample['ratio'] * 100 ) ); ?> <?php esc_html_e( '% kleiner', 'wp-webp-konverter' ); ?></strong>
					(<?php echo esc_html( size_format( $sample['in'] ) ); ?> → <?php echo esc_html( size_format( $sample['out'] ) ); ?><?php esc_html_e( '). Hochgerechnet auf alle Kandidaten etwa', 'wp-webp-konverter' ); ?> <strong><?php echo esc_html( size_format( $a['candidate_bytes'] * $sample['ratio'] ) ); ?></strong> <?php esc_html_e( 'Ersparnis.', 'wp-webp-konverter' ); ?>

				<?php endif; ?>
			</p>
			<?php if ( $a['largest'] ) : ?>
			<details><summary><?php esc_html_e( 'Die 15 größten Kandidaten', 'wp-webp-konverter' ); ?></summary>
				<table class="widefat striped rw-max-760"><tbody>
				<?php foreach ( $a['largest'] as $l ) : ?>
					<tr><td><a href="<?php echo esc_url( get_edit_post_link( $l['id'] ) ); ?>"><?php echo esc_html( $l['file'] ); ?></a></td><td><?php echo esc_html( size_format( $l['bytes'] ) ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			</details>
			<?php endif; ?>
			</div>

			<div class="rw-karte">
			<h2><?php esc_html_e( 'Einstellungen', 'wp-webp-konverter' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<table class="form-table rw-max-760">
					<tr><th><label for="quality"><?php esc_html_e( 'Qualität', 'wp-webp-konverter' ); ?></label></th><td><input type="range" id="quality" name="quality" min="50" max="100" value="<?php echo (int) $s['quality']; ?>"> <strong id="rw-q"><?php echo (int) $s['quality']; ?></strong><p class="description"><?php esc_html_e( 'Gilt für neue Uploads, alle Bildgrößen und das Umstellen. 90 = Standard. 85 spart rund ein Viertel mehr, 95+ bringt kaum noch sichtbaren Gewinn.', 'wp-webp-konverter' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Nur wenn kleiner', 'wp-webp-konverter' ); ?></th><td><label><input type="checkbox" name="only_smaller" value="1" <?php checked( $s['only_smaller'] ); ?>> <?php esc_html_e( 'Beim Umstellen des Bestands das Original behalten, wenn das WebP nicht kleiner wird', 'wp-webp-konverter' ); ?></label></td></tr>
					<tr><th><?php esc_html_e( 'Uploads', 'wp-webp-konverter' ); ?></th><td><label><input type="checkbox" name="keep_original" value="1" <?php checked( $s['keep_original'] ); ?>> <?php esc_html_e( 'Originale neuer Uploads in der Sicherung behalten', 'wp-webp-konverter' ); ?></label><br><label><input type="checkbox" name="upload_only_smaller" value="1" <?php checked( $s['upload_only_smaller'] ); ?>> <?php esc_html_e( 'Upload nur ersetzen, wenn WebP kleiner ist', 'wp-webp-konverter' ); ?></label><br><label><input type="checkbox" name="upload_lossless" value="1" <?php checked( $s['upload_lossless'] ); ?>> <?php esc_html_e( 'PNG mit Imagick verlustfrei als WebP speichern', 'wp-webp-konverter' ); ?></label></td></tr>
					<tr><th><?php esc_html_e( 'Deinstallation', 'wp-webp-konverter' ); ?></th><td><label><input type="checkbox" name="delete_backups_on_uninstall" value="1" <?php checked( get_option( 'royals_webp_delete_backups_on_uninstall', 0 ) ); ?>> <?php esc_html_e( 'Sicherungen bei Deinstallation löschen', 'wp-webp-konverter' ); ?></label></td></tr>
					<tr><th><label for="batch"><?php esc_html_e( 'Bilder je Durchgang', 'wp-webp-konverter' ); ?></label></th><td><input type="number" id="batch" name="batch" min="1" max="10" value="<?php echo (int) $s['batch']; ?>" class="small-text"><p class="description"><?php esc_html_e( 'Bei Zeitüberschreitungen kleiner stellen.', 'wp-webp-konverter' ); ?></p></td></tr>
				</table>
				<p><button class="button" name="royals_webp_save" value="1"><?php esc_html_e( 'Einstellungen speichern', 'wp-webp-konverter' ); ?></button></p>
			</form>
			</div>

			<div class="rw-karte">
			<h2><?php esc_html_e( 'Bestand umstellen', 'wp-webp-konverter' ); ?></h2>
			<p class="rw-max-760"><?php esc_html_e( 'Original und alle Bildgrößen werden als WebP neu geschrieben, die Bild-Adressen in Beiträgen, Seiten, Metadaten und Optionen angepasst. Die Originale wandern nach', 'wp-webp-konverter' ); ?> <code><?php esc_html_e( 'uploads/', 'wp-webp-konverter' ); ?><?php echo esc_html( self::BACKUP_DIR ); ?>/</code> <?php esc_html_e( 'und lassen sich jederzeit zurückholen. Bilder, die schon WebP sind, werden nicht erneut komprimiert.', 'wp-webp-konverter' ); ?></p>
			<p class="notice notice-info inline rw-max-760"><strong><?php esc_html_e( 'Nginx-Hinweis:', 'wp-webp-konverter' ); ?></strong> <?php esc_html_e( 'Nginx wertet .htaccess nicht aus. Sperre uploads/royals-webp-backup daher zusätzlich in der Serverkonfiguration.', 'wp-webp-konverter' ); ?></p>
			<p>
				<button type="button" class="button button-primary button-hero" id="rw-start" <?php disabled( ! $this->webp_supported() || ! $a['candidates'] ); ?>><?php esc_html_e( 'Alle', 'wp-webp-konverter' ); ?> <?php echo (int) $a['candidates']; ?> <?php esc_html_e( 'Bilder nach WebP umstellen', 'wp-webp-konverter' ); ?></button>
				<button type="button" class="button button-hero" id="rw-restore" <?php disabled( ! $log ); ?>><?php esc_html_e( 'Alle', 'wp-webp-konverter' ); ?> <?php echo count( $log ); ?> <?php esc_html_e( 'wiederherstellen', 'wp-webp-konverter' ); ?></button>
			</p>
			</div>

			<div class="rw-karte">
			<h2><?php esc_html_e( 'Fehlende Größen nachziehen', 'wp-webp-konverter' ); ?></h2>
			<p class="rw-max-760"><?php esc_html_e( 'Erzeugt bei älteren Bildern die Größen, die noch nie angelegt wurden oder deren Datei fehlt – aus dem vorhandenen Original, ohne die bestehenden Dateien anzufassen. Bilder, deren Original fehlt, werden übersprungen.', 'wp-webp-konverter' ); ?></p>
			<p><button type="button" class="button button-hero" id="rw-sizes" <?php disabled( ! $a['missing_sizes'] ); ?>><?php esc_html_e( 'Bei', 'wp-webp-konverter' ); ?> <?php echo (int) $a['missing_sizes']; ?> <?php esc_html_e( 'Bildern Größen ergänzen', 'wp-webp-konverter' ); ?></button>
				<button type="button" class="button button-hero" id="rw-stop" disabled><?php esc_html_e( 'Stopp', 'wp-webp-konverter' ); ?></button></p>
			<div id="rw-progress" class="rw-progress" hidden><div class="rw-progress-track"><div id="rw-bar" class="rw-progress-bar" role="progressbar" aria-label="<?php echo esc_attr__( 'Fortschritt', 'wp-webp-konverter' ); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div></div><p id="rw-status" class="rw-status" aria-live="polite"></p></div>
			<pre id="rw-log" class="rw-log" hidden></pre>
			</div>
			<?php else : ?>
				<?php Royals_WebP_Videos::instance()->section(); ?>
			<?php endif; ?>
			<?php self::fuss(); ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ WP-CLI */

	/**
	 * wp webp analyze | convert [--limit=<n>] | restore [--limit=<n>] | sizes [--limit=<n>] [--dry-run] | videos [--restore=<id>]
	 */
	public function cli( $args, $assoc ) {
		$cmd   = $args[0] ?? 'analyze';
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 0;
		$started = microtime( true );
		if ( in_array( $cmd, array( 'convert', 'restore', 'sizes' ), true ) ) {
			@set_time_limit( self::RUN_BUDGET + 5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! self::take_lock( 'cli' ) ) { WP_CLI::error( 'Ein anderer WebP-Lauf ist bereits aktiv.' ); }
			$this->protect_backup_dir();
		}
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
				if ( microtime( true ) - $started >= self::RUN_BUDGET ) { break; }
				$ids = $this->next_ids( 5 );
				if ( ! $ids ) {
					break;
				}
				foreach ( $ids as $id ) {
					if ( microtime( true ) - $started >= self::RUN_BUDGET ) { break 2; }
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
			$log = $this->all_log_entries();
			$n   = 0;
			foreach ( array_keys( $log ) as $id ) {
				if ( microtime( true ) - $started >= self::RUN_BUDGET ) { break; }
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
				if ( microtime( true ) - $started >= self::RUN_BUDGET ) { break; }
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
