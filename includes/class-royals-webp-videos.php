<?php
/**
 * Videos: Verkleinern im Browser des Redakteurs (Mediabunny/WebCodecs, MP4 mit H.264 + AAC), weil der Hoster kein ffmpeg
 * hat. Beim Upload (Mediathek, Medien-Dialog, Customizer) faengt assets/video.js jedes Video ab, verkleinert es und reiht
 * die MP4 wieder in die Warteschlange ein; danach kommen Standbild und Werte ueber royals_webp_video_attach. Vorhandene
 * Videos: Abschnitt „Videos“ auf der Konverter-Seite und Feld „Video“ in den Dateidetails – der Browser laedt die Datei,
 * verkleinert sie und schickt sie an royals_webp_video_replace; das Original wandert in die Sicherung und ist
 * wiederherstellbar (royals_webp_video_restore). Der Server rechnet nichts um.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Royals_WebP_Videos {

	const OPT         = 'royals_webp_video';
	const META        = '_royals_video';
	const META_POSTER = '_royals_video_poster';
	const META_EXTRA  = '_royals_video_extra';

	/** Weitere Fassungen neben der H.264-Hauptdatei: Handy (H.264, 720p, klein) und AV1 (modern, kleiner bei gleicher Qualität). */
	const EXTRA = array(
		'mobile' => array( 'suffix' => '-mobil', 'label' => 'Handy 720p' ),
		'av1'    => array( 'suffix' => '-av1', 'label' => 'AV1' ),
	);
	const BACKUP_SUB  = 'videos';
	const TMP_SUB     = 'royals-webp-tmp';
	const NONCE_UP    = 'royals_webp_video_up';
	const HANDLE      = 'royals-webp-video';

	/** Endungen, die der Browser lesen und nach MP4 umwandeln kann (HEVC nur, wo der Browser es dekodiert). */
	const EXT = array( 'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'mts', 'm2ts', '3gp' );

	/** Video-Bitrate in Mbit/s bei 1080p je Qualitaetsstufe; andere Aufloesungen anteilig nach Pixelzahl. */
	const QUALITY = array(
		'small'    => 1.5,
		'balanced' => 3.0,
		'high'     => 5.0,
		'max'      => 8.0,
	);

	/** Anzeigenamen der Qualitaetsstufen (uebersetzbar, daher keine Konstante). */
	public static function quality_labels() {
		return array(
			'small'    => __( 'Klein', 'wp-webp-konverter' ),
			'balanced' => __( 'Ausgewogen', 'wp-webp-konverter' ),
			'high'     => __( 'Hoch', 'wp-webp-konverter' ),
			'max'      => __( 'Sehr hoch', 'wp-webp-konverter' ),
		);
	}

	const AUDIO_BPS = 128000;

	/** Ab diesem Faktor ueber der Zielrate gilt ein Video als „zu groß“ (Spielraum fuer Szenen mit viel Bewegung). */
	const TOLERANCE = 1.15;

	/** @var self */
	private static $instance;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'thumbnail_support' ) );
		add_action( 'admin_init', array( $this, 'handle_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_royals_webp_video_attach', array( $this, 'ajax_attach' ) );
		add_action( 'wp_ajax_royals_webp_video_replace', array( $this, 'ajax_replace' ) );
		add_action( 'wp_ajax_royals_webp_video_restore', array( $this, 'ajax_restore' ) );
		add_action( 'wp_ajax_royals_webp_video_part', array( $this, 'ajax_part' ) );
		add_action( 'wp_ajax_royals_webp_video_extra', array( $this, 'ajax_extra' ) );
		// Videos ueber dem Upload-Limit schickt video.js in Stuecken an async-upload.php (Plupload chunk/chunks).
		add_action( 'admin_init', array( $this, 'maybe_chunk' ), 0 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'field' ), 20, 2 );
		add_action( 'delete_attachment', array( $this, 'on_delete' ) );
	}

	/** Standbild als Beitragsbild des Videos: Mediathek und Medien-Dialog zeigen dann ein echtes Vorschaubild. */
	public function thumbnail_support() {
		add_post_type_support( 'attachment:video', 'thumbnail' );
	}

	/* ------------------------------------------------------------------ Einstellungen */

	public function settings() {
		$s = wp_parse_args(
			(array) get_option( self::OPT, array() ),
			array(
				'max_res' => 1080,
				'quality' => 'balanced',
				'audio'   => 'keep',
				'auto'    => 1,
				'extras'  => 1,
			)
		);
		$s['max_res'] = in_array( (int) $s['max_res'], array( 720, 1080, 1440 ), true ) ? (int) $s['max_res'] : 1080;
		$s['quality'] = isset( self::QUALITY[ $s['quality'] ] ) ? $s['quality'] : 'balanced';
		$s['audio']   = 'remove' === $s['audio'] ? 'remove' : 'keep';
		$s['auto']    = empty( $s['auto'] ) ? 0 : 1;
		$s['extras']  = empty( $s['extras'] ) ? 0 : 1;
		return $s;
	}

	/**
	 * Einstellungen speichern (Formular im Abschnitt „Videos“).
	 *
	 * @param array $post Formularwerte (video_max_res, video_quality, video_audio, video_auto).
	 * @return array Gespeicherte Einstellungen.
	 */
	public function save_settings( array $post ) {
		$s = array(
			'max_res' => (int) ( $post['video_max_res'] ?? 1080 ),
			'quality' => sanitize_key( $post['video_quality'] ?? 'balanced' ),
			'audio'   => sanitize_key( $post['video_audio'] ?? 'keep' ),
			'auto'    => empty( $post['video_auto'] ) ? 0 : 1,
			'extras'  => empty( $post['video_extras'] ) ? 0 : 1,
		);
		update_option( self::OPT, $s, false );
		return $this->settings();
	}

	public function handle_settings() {
		if ( ! isset( $_POST['royals_webp_video_save'] ) || ! current_user_can( Royals_WebP_Converter::cap() ) ) {
			return;
		}
		check_admin_referer( Royals_WebP_Converter::NONCE );
		$this->save_settings( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( array( 'page' => 'royals-webp', 'tab' => 'video', 'saved' => 1 ), admin_url( 'upload.php' ) ) . '#rw-videos' );
		exit;
	}

	/**
	 * Zielgroesse nach den Einstellungen: kurze Seite hoechstens max_res, gerade Pixelzahlen (H.264).
	 *
	 * @return array { width, height, video_bps, total_bps }
	 */
	public function target( $width, $height, $with_audio = true ) {
		$s     = $this->settings();
		$width = max( 2, (int) $width );
		$hgt   = max( 2, (int) $height );
		$short = min( $width, $hgt );
		$scale = $short > $s['max_res'] ? $s['max_res'] / $short : 1;
		$tw    = max( 2, 2 * (int) round( $width * $scale / 2 ) );
		$th    = max( 2, 2 * (int) round( $hgt * $scale / 2 ) );
		$vbps  = (int) max( 400000, round( self::QUALITY[ $s['quality'] ] * 1000000 * $tw * $th / ( 1920 * 1080 ) ) );
		$audio = $with_audio && 'keep' === $s['audio'] ? self::AUDIO_BPS : 0;
		return array(
			'width'     => $tw,
			'height'    => $th,
			'video_bps' => $vbps,
			'total_bps' => $vbps + $audio,
		);
	}

	/* ------------------------------------------------------------------ Bestand */

	/** Video-Anhaenge (ohne Duplikat-Aliase), neueste zuerst. */
	public function ids() {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'video/%%' AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} al WHERE al.post_id = p.ID AND al.meta_key = %s ) ORDER BY p.post_date DESC, p.ID DESC",
					Royals_WebP_Converter::META_ALIAS
				)
			)
		);
	}

	/**
	 * Kennzahlen und Status eines Videos.
	 *
	 * Status: done (verkleinert), big (zu groß oder kein MP4), ok, format (nicht umwandelbar), missing (Datei fehlt).
	 *
	 * @return array
	 */
	public function info( $id ) {
		$id    = (int) $id;
		$up    = wp_get_upload_dir();
		$rel   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path  = $rel ? Royals_WebP_Converter::upload_path( $rel ) : '';
		$exist = $path && file_exists( $path );
		$bytes = $exist ? (int) filesize( $path ) : 0;
		$meta  = wp_get_attachment_metadata( $id );
		$meta  = is_array( $meta ) ? $meta : array();
		$w     = (int) ( $meta['width'] ?? 0 );
		$h     = (int) ( $meta['height'] ?? 0 );
		$len   = (float) ( $meta['length'] ?? 0 );
		$bps   = $len > 0 ? (int) round( $bytes * 8 / $len ) : (int) ( $meta['bitrate'] ?? 0 );
		$ext   = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
		$v     = get_post_meta( $id, self::META, true );
		$v     = is_array( $v ) ? $v : array();
		$tg    = $w && $h ? $this->target( $w, $h, ! empty( $meta['audio'] ) || empty( $meta ) ) : null;

		$backup_path = ! empty( $v['backup'] ) ? Royals_WebP_Converter::upload_path( $v['backup'] ) : '';
		$backup = $backup_path && file_exists( $backup_path );
		if ( ! $exist ) {
			$status = 'missing';
		} elseif ( ! empty( $v['time'] ) && empty( $v['unchanged'] ) ) {
			$status = 'done';
		} elseif ( ! in_array( $ext, self::EXT, true ) ) {
			$status = 'format';
		} elseif ( ! in_array( $ext, array( 'mp4', 'm4v' ), true ) || ( $tg && ( min( $w, $h ) > $this->settings()['max_res'] || $bps > self::TOLERANCE * $tg['total_bps'] ) ) ) {
			$status = 'big';
		} else {
			$status = 'ok';
		}
		$thumb = (int) get_post_thumbnail_id( $id );
		return array(
			'id'       => $id,
			'title'    => get_the_title( $id ),
			'file'     => $rel,
			'name'     => wp_basename( $rel ),
			'url'      => $exist ? wp_get_attachment_url( $id ) : '',
			// Erneut verkleinern immer vom Original aus, nicht von der schon verkleinerten Datei.
			'source'   => $backup ? $up['baseurl'] . '/' . $v['backup'] : ( $exist ? wp_get_attachment_url( $id ) : '' ),
			'mime'     => (string) get_post_mime_type( $id ),
			'bytes'    => $bytes,
			'width'    => $w,
			'height'   => $h,
			'length'   => $len,
			'bps'      => $bps,
			'status'   => $status,
			'saved'    => 'done' === $status && ! empty( $v['orig']['bytes'] ) ? max( 0, 1 - $bytes / max( 1, (int) $v['orig']['bytes'] ) ) : 0,
			'orig'     => $v['orig'] ?? array(),
			'source_t' => $v['source'] ?? '',
			'time'     => (int) ( $v['time'] ?? 0 ),
			'backup'   => $backup,
			'thumb'    => $thumb ? (string) wp_get_attachment_image_url( $thumb, 'thumbnail' ) : '',
			'extras'   => $this->extras( $id ),
		);
	}

	/**
	 * Verkleinerte MP4 an die Stelle eines vorhandenen Videos setzen. ID und Eintrag bleiben, das erste Original wandert
	 * nach uploads/royals-webp-backup/videos/ (bei erneutem Verkleinern bleibt diese Sicherung), aus .mov/.webm/… wird
	 * .mp4 und die Adressen in Inhalten, Metadaten und Optionen werden mitgezogen.
	 *
	 * @param int    $id     Video-Anhang.
	 * @param string $src    Pfad der verkleinerten MP4 (wird kopiert, nicht verschoben).
	 * @param string $poster Pfad eines Standbilds (WebP/JPEG/PNG) oder ''.
	 * @param array  $stats  Werte aus dem Browser (siehe clean_stats()).
	 * @return array|WP_Error { status, msg, info }
	 */
	public function replace( $id, $src, $poster = '', array $stats = array() ) {
		Royals_WebP_Converter::instance()->protect_backup_dir( true );
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return new WP_Error( 'royals_video', __( 'Kein Video-Anhang.', 'wp-webp-konverter' ) );
		}
		if ( ! self::is_mp4( $src ) ) {
			return new WP_Error( 'royals_video', __( 'Die übertragene Datei ist kein MP4-Video.', 'wp-webp-konverter' ) );
		}
		$up   = wp_get_upload_dir();
		$rel  = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path = Royals_WebP_Converter::upload_path( $rel );
		if ( ! $path ) { return new WP_Error( 'royals_video', __( 'Ungültiger Upload-Pfad.', 'wp-webp-konverter' ) ); }
		$v    = get_post_meta( $id, self::META, true );
		$v    = is_array( $v ) ? $v : array();

		if ( empty( $v['backup'] ) ) {
			if ( ! $rel || ! file_exists( $path ) ) {
				return new WP_Error( 'royals_video', __( 'Die Videodatei fehlt auf dem Server.', 'wp-webp-konverter' ) );
			}
			$orig       = array(
				'file'  => $rel,
				'mime'  => (string) get_post_mime_type( $id ),
				'bytes' => (int) filesize( $path ),
				'meta'  => wp_get_attachment_metadata( $id ),
			);
			$backup_rel = Royals_WebP_Converter::BACKUP_DIR . '/' . self::BACKUP_SUB . '/' . $rel;
			$backup     = Royals_WebP_Converter::upload_path( $backup_rel );
			if ( ! $backup ) { return new WP_Error( 'royals_video', __( 'Ungültiger Sicherungspfad.', 'wp-webp-konverter' ) ); }
			wp_mkdir_p( dirname( $backup ) );
			if ( file_exists( $backup ) ) {
				// Reste eines abgebrochenen Laufs: nicht ueberschreiben, eigenen Namen waehlen.
				$backup     = dirname( $backup ) . '/' . wp_unique_filename( dirname( $backup ), wp_basename( $backup ) );
				$backup_rel = ltrim( str_replace( $up['basedir'], '', $backup ), '/' );
			}
			if ( ! @rename( $path, $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return new WP_Error( 'royals_video', __( 'Das Original konnte nicht gesichert werden.', 'wp-webp-konverter' ) );
			}
		} else {
			$orig       = (array) $v['orig'];
			$backup_rel = (string) $v['backup'];
			if ( empty( $orig['file'] ) || ! Royals_WebP_Converter::upload_path( $orig['file'] ) ) { return new WP_Error( 'royals_video', __( 'Ungültiger Originalpfad in der Sicherung.', 'wp-webp-konverter' ) ); }
			$backup = Royals_WebP_Converter::upload_path( $backup_rel );
			if ( ! $backup || ! file_exists( $backup ) ) {
				return new WP_Error( 'royals_video', __( 'Die Sicherung des Originals fehlt – erneutes Verkleinern abgebrochen.', 'wp-webp-konverter' ) );
			}
		}

		// Ziel: Name des Originals mit .mp4 (bei .mp4 dieselbe Datei).
		$new_rel = preg_replace( '/\.[a-z0-9]+$/i', '.mp4', $orig['file'] );
		$new_rel = $new_rel === $orig['file'] && ! preg_match( '/\.mp4$/i', $new_rel ) ? $orig['file'] . '.mp4' : $new_rel;
		$target  = Royals_WebP_Converter::upload_path( $new_rel );
		if ( ! $target ) { return new WP_Error( 'royals_video', __( 'Ungültiger Zielpfad.', 'wp-webp-konverter' ) ); }
		if ( $new_rel !== $rel && file_exists( $target ) ) {
			$target  = dirname( $target ) . '/' . wp_unique_filename( dirname( $target ), wp_basename( $target ) );
			$new_rel = ltrim( str_replace( $up['basedir'], '', $target ), '/' );
		}
		if ( ! @copy( $src, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( empty( $v['backup'] ) ) {
				@rename( Royals_WebP_Converter::upload_path( $backup_rel ), $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return new WP_Error( 'royals_video', __( 'Die neue Datei konnte nicht gespeichert werden.', 'wp-webp-konverter' ) );
		}
		// Frueher verkleinerte Datei unter anderem Namen entfernen (das Original liegt in der Sicherung).
		if ( $rel !== $new_rel && ! empty( $v['backup'] ) && file_exists( $path ) ) {
			wp_delete_file( $path );
		}

		$this->drop_extras( $id ); // Fassungen der alten Datei passen nicht mehr; die neuen kommen danach aus dem Browser
		update_post_meta( $id, '_wp_attached_file', $new_rel );
		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => 'video/mp4',
			)
		);
		$this->regenerate( $id, $target );

		$from = $rel;
		if ( $from !== $new_rel ) {
			Royals_WebP_Converter::instance()->replace_urls( array( $from => $new_rel ) );
		}
		$poster_note = '';
		if ( $poster ) {
			$p = $this->set_poster( $id, $poster );
			if ( is_wp_error( $p ) ) {
				$poster_note = ' (Standbild: ' . $p->get_error_message() . ')';
			}
		}
		$bytes = (int) filesize( $target );
		update_post_meta(
			$id,
			self::META,
			array(
				'source'   => 'bestand',
				'orig'     => $orig,
				'backup'   => $backup_rel,
				'file'     => $new_rel,
				'bytes'    => $bytes,
				'time'     => time(),
				'settings' => $this->settings(),
				'stats'    => self::clean_stats( $stats ),
			)
		);
		clean_post_cache( $id );
		return array(
			'status' => 'ok',
			'msg'    => sprintf( '%s → %s (−%d %%)%s', size_format( $orig['bytes'], 1 ), size_format( $bytes, 1 ), round( 100 * max( 0, 1 - $bytes / max( 1, $orig['bytes'] ) ) ), $poster_note ),
			'info'   => $this->info( $id ),
		);
	}

	/**
	 * Original aus der Sicherung zurueckholen (Datei, Typ, Metadaten, Adressen). Das Standbild bleibt.
	 *
	 * @return array|WP_Error
	 */
	public function restore( $id ) {
		Royals_WebP_Converter::instance()->protect_backup_dir( true );
		$id = (int) $id;
		$v  = get_post_meta( $id, self::META, true );
		if ( ! is_array( $v ) || empty( $v['backup'] ) ) {
			return new WP_Error( 'royals_video', __( 'Keine Sicherung vorhanden – beim Hochladen verkleinerte Videos haben kein Original auf dem Server.', 'wp-webp-konverter' ) );
		}
		$up     = wp_get_upload_dir();
		$backup = Royals_WebP_Converter::upload_path( $v['backup'] );
		if ( ! file_exists( $backup ) ) {
			return new WP_Error( 'royals_video', __( 'Die Sicherung fehlt: ', 'wp-webp-konverter' ) . $v['backup'] );
		}
		$orig     = (array) $v['orig'];
		$orig_rel = (string) $orig['file'];
		$rel      = (string) get_post_meta( $id, '_wp_attached_file', true );
		$cur      = Royals_WebP_Converter::upload_path( $rel );
		$dest     = Royals_WebP_Converter::upload_path( $orig_rel );
		if ( ! $dest || ( $rel && ! $cur ) ) { return new WP_Error( 'royals_video', __( 'Ungültiger Upload-Pfad.', 'wp-webp-konverter' ) ); }
		if ( $dest !== $cur && file_exists( $dest ) ) {
			// Der alte Name (z. B. a.mov) ist inzwischen von einem anderen Upload belegt: nicht ueberschreiben.
			$dest     = dirname( $dest ) . '/' . wp_unique_filename( dirname( $dest ), wp_basename( $dest ) );
			$orig_rel = ltrim( str_replace( $up['basedir'], '', $dest ), '/' );
		}
		wp_mkdir_p( dirname( $dest ) );
		if ( ! @rename( $backup, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'royals_video', __( 'Das Original konnte nicht zurückgelegt werden.', 'wp-webp-konverter' ) );
		}
		// Verkleinerte Datei erst entfernen, wenn das Original sicher zurueck ist.
		if ( $rel && $cur !== $dest && file_exists( $cur ) ) {
			wp_delete_file( $cur );
		}
		$this->drop_extras( $id );
		update_post_meta( $id, '_wp_attached_file', $orig_rel );
		wp_update_post(
			array(
				'ID'             => $id,
				'post_mime_type' => $orig['mime'],
			)
		);
		if ( $orig_rel === $orig['file'] && is_array( $orig['meta'] ?? null ) && $orig['meta'] ) {
			wp_update_attachment_metadata( $id, $orig['meta'] );
		} else {
			$this->regenerate( $id, $dest );
		}
		if ( $rel && $rel !== $orig_rel ) {
			Royals_WebP_Converter::instance()->replace_urls( array( $rel => $orig_rel ) );
		}
		delete_post_meta( $id, self::META );
		clean_post_cache( $id );
		return array(
			'status' => 'ok',
			'msg'    => __( 'Original wiederhergestellt: ', 'wp-webp-konverter' ) . wp_basename( $orig_rel ),
			'info'   => $this->info( $id ),
		);
	}

	/**
	 * Nach einem Upload aus dem Browser: Standbild setzen und Werte merken (kein Original auf dem Server).
	 *
	 * @return array|WP_Error
	 */
	public function attach( $id, $poster = '', array $stats = array() ) {
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return new WP_Error( 'royals_video', __( 'Kein Video-Anhang.', 'wp-webp-konverter' ) );
		}
		$note = '';
		if ( $poster ) {
			$p = $this->set_poster( $id, $poster );
			if ( is_wp_error( $p ) ) {
				$note = $p->get_error_message();
			}
		}
		$stats = self::clean_stats( $stats );
		$v     = get_post_meta( $id, self::META, true );
		// Ein Video aus dem Bestand behaelt seine Sicherung; hier kommt dann nur das Standbild dazu.
		if ( ! is_array( $v ) || empty( $v['backup'] ) ) {
			$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
			$up  = wp_get_upload_dir();
			update_post_meta(
				$id,
				self::META,
				array(
					'source'    => 'upload',
					'orig'      => array(
						'file'  => $stats['orig_name'],
						'mime'  => $stats['orig_mime'],
						'bytes' => $stats['orig_bytes'],
					),
					'backup'    => '',
					'file'      => $rel,
					'bytes'     => $rel && Royals_WebP_Converter::upload_path( $rel ) && file_exists( Royals_WebP_Converter::upload_path( $rel ) ) ? (int) filesize( Royals_WebP_Converter::upload_path( $rel ) ) : 0,
					'time'      => time(),
					'unchanged' => $stats['unchanged'] ? 1 : 0,
					'settings'  => $this->settings(),
					'stats'     => $stats,
				)
			);
		}
		clean_post_cache( $id );
		return array(
			'status' => 'ok',
			'msg'    => $note,
			'info'   => $this->info( $id ),
		);
	}

	/** Nur bekannte Felder, Zahlen als Zahlen, Texte kurz. */
	public static function clean_stats( array $s ) {
		return array(
			'orig_name'  => sanitize_file_name( (string) ( $s['orig_name'] ?? '' ) ),
			'orig_mime'  => substr( sanitize_text_field( (string) ( $s['orig_mime'] ?? '' ) ), 0, 60 ),
			'orig_bytes' => max( 0, (int) ( $s['orig_bytes'] ?? 0 ) ),
			'width'      => max( 0, (int) ( $s['width'] ?? 0 ) ),
			'height'     => max( 0, (int) ( $s['height'] ?? 0 ) ),
			'duration'   => max( 0, round( (float) ( $s['duration'] ?? 0 ), 2 ) ),
			'video_bps'  => max( 0, (int) ( $s['video_bps'] ?? 0 ) ),
			'fps'        => max( 0, round( (float) ( $s['fps'] ?? 0 ), 2 ) ),
			'codec_in'   => substr( sanitize_key( (string) ( $s['codec_in'] ?? '' ) ), 0, 20 ),
			'ms'         => max( 0, (int) ( $s['ms'] ?? 0 ) ),
			'unchanged'  => ! empty( $s['unchanged'] ),
			'note'       => substr( sanitize_text_field( (string) ( $s['note'] ?? '' ) ), 0, 200 ),
		);
	}

	/** MP4/ISO-BMFF erkennen: Kasten „ftyp“ ab Byte 4. */
	public static function is_mp4( $path ) {
		if ( ! $path || ! is_file( $path ) || filesize( $path ) < 12 ) {
			return false;
		}
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			return false;
		}
		$head = fread( $fh, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return 'ftyp' === substr( (string) $head, 4, 4 );
	}

	/**
	 * Standbild als eigener Bild-Anhang (Kind des Videos) und Beitragsbild des Videos. Ein frueheres, von hier
	 * angelegtes Standbild wird ersetzt.
	 *
	 * @return int|WP_Error Anhang-ID.
	 */
	public function set_poster( $video_id, $path ) {
		$info = $path && is_file( $path ) ? wp_getimagesize( $path ) : false;
		$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';
		$ext  = array(
			'image/webp' => 'webp',
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
		);
		if ( ! isset( $ext[ $mime ] ) ) {
			return new WP_Error( 'royals_video', __( 'kein gültiges Bild', 'wp-webp-konverter' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$old = (int) get_post_thumbnail_id( $video_id );

		$tmp = wp_tempnam( 'royals-poster' );
		copy( $path, $tmp );
		$base = pathinfo( (string) get_post_meta( $video_id, '_wp_attached_file', true ), PATHINFO_FILENAME );
		$file = array(
			'name'     => sanitize_file_name( ( $base ? $base : 'video' ) . '-standbild.' . $ext[ $mime ] ),
			'tmp_name' => $tmp,
		);
		$pid  = media_handle_sideload( $file, $video_id, 'Standbild: ' . get_the_title( $video_id ) );
		if ( is_wp_error( $pid ) ) {
			wp_delete_file( $tmp );
			return $pid;
		}
		update_post_meta( $pid, self::META_POSTER, (int) $video_id );
		set_post_thumbnail( $video_id, $pid );
		if ( $old && $old !== $pid && (int) get_post_meta( $old, self::META_POSTER, true ) === (int) $video_id ) {
			wp_delete_attachment( $old, true );
		}
		return $pid;
	}

	private function regenerate( $id, $path ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$meta = wp_generate_attachment_metadata( $id, $path );
		wp_update_attachment_metadata( $id, is_array( $meta ) ? $meta : array() );
	}

	/** Video geloescht: eigene Sicherung und eigenes Standbild mit entfernen. */
	public function on_delete( $id ) {
		if ( 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return;
		}
		$v = get_post_meta( $id, self::META, true );
		if ( is_array( $v ) && ! empty( $v['backup'] ) ) {
			$up = wp_get_upload_dir();
			$backup = Royals_WebP_Converter::upload_path( $v['backup'] );
			if ( $backup ) { wp_delete_file( $backup ); }
		}
		$thumb = (int) get_post_thumbnail_id( $id );
		if ( $thumb && (int) get_post_meta( $thumb, self::META_POSTER, true ) === (int) $id ) {
			wp_delete_attachment( $thumb, true );
		}
		$this->drop_extras( $id );
	}

	/* ------------------------------------------------------------------ Weitere Fassungen (Handy, AV1) */

	/**
	 * Weitere Fassung speichern: neben der Hauptdatei als <name>-mobil.mp4 bzw. <name>-av1.mp4; eine frühere dieser Art wird
	 * ersetzt. Die Fassungen hängen an der aktuellen Hauptdatei – Ersetzen und Wiederherstellen entfernen sie.
	 *
	 * @return array|WP_Error
	 */
	public function set_extra( $id, $key, $src, array $info = array() ) {
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return new WP_Error( 'royals_video', __( 'Kein Video-Anhang.', 'wp-webp-konverter' ) );
		}
		if ( ! isset( self::EXTRA[ $key ] ) ) {
			return new WP_Error( 'royals_video', __( 'Unbekannte Fassung.', 'wp-webp-konverter' ) );
		}
		if ( ! self::is_mp4( $src ) ) {
			return new WP_Error( 'royals_video', __( 'Die Fassung ist kein MP4-Video.', 'wp-webp-konverter' ) );
		}
		$up  = wp_get_upload_dir();
		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( ! $rel ) {
			return new WP_Error( 'royals_video', __( 'Die Videodatei fehlt auf dem Server.', 'wp-webp-konverter' ) );
		}
		$source = Royals_WebP_Converter::upload_path( $rel );
		if ( ! $source ) { return new WP_Error( 'royals_video', __( 'Ungültiger Upload-Pfad.', 'wp-webp-konverter' ) ); }
		$this->drop_extras( $id, $key );
		$dir  = dirname( $source );
		$name = wp_unique_filename( $dir, pathinfo( $rel, PATHINFO_FILENAME ) . self::EXTRA[ $key ]['suffix'] . '.mp4' );
		$destination = Royals_WebP_Converter::upload_path( ltrim( str_replace( wp_normalize_path( $up['basedir'] ), '', wp_normalize_path( $dir . '/' . $name ) ), '/' ) );
		if ( ! $destination || ! @copy( $src, $destination ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'royals_video', __( 'Die Fassung konnte nicht gespeichert werden.', 'wp-webp-konverter' ) );
		}
		$all         = $this->extra_meta( $id );
		$all[ $key ] = array(
			'file'   => ltrim( str_replace( $up['basedir'], '', $destination ), '/' ),
			'bytes'  => (int) filesize( $destination ),
			'width'  => max( 0, (int) ( $info['width'] ?? 0 ) ),
			'height' => max( 0, (int) ( $info['height'] ?? 0 ) ),
			'codec'  => 'av1' === $key ? 'av1' : 'avc',
			'time'   => time(),
		);
		update_post_meta( $id, self::META_EXTRA, $all );
		return array(
			'status' => 'ok',
			'msg'    => sprintf( /* translators: 1: Name, 2: Größe */ __( '%s gespeichert (%s)', 'wp-webp-konverter' ), self::EXTRA[ $key ]['label'], size_format( $all[ $key ]['bytes'], 1 ) ),
			'info'   => $this->info( $id ),
		);
	}

	private function extra_meta( $id ) {
		$m = get_post_meta( (int) $id, self::META_EXTRA, true );
		return is_array( $m ) ? $m : array();
	}

	/** Fassungen entfernen (alle oder nur $only). */
	public function drop_extras( $id, $only = '' ) {
		$all = $this->extra_meta( $id );
		if ( ! $all ) {
			return;
		}
		$up = wp_get_upload_dir();
		foreach ( $all as $key => $e ) {
			if ( $only && $only !== $key ) {
				continue;
			}
			if ( ! empty( $e['file'] ) ) {
				$file = Royals_WebP_Converter::upload_path( $e['file'] );
				if ( $file ) { wp_delete_file( $file ); }
			}
			unset( $all[ $key ] );
		}
		$all ? update_post_meta( $id, self::META_EXTRA, $all ) : delete_post_meta( $id, self::META_EXTRA );
	}

	/**
	 * Vorhandene Fassungen mit Adresse.
	 *
	 * @return array key => { url, bytes, width, height, codec, label }
	 */
	public function extras( $id ) {
		$up  = wp_get_upload_dir();
		$out = array();
		foreach ( $this->extra_meta( $id ) as $key => $e ) {
			$file = empty( $e['file'] ) ? '' : Royals_WebP_Converter::upload_path( $e['file'] );
			if ( ! $file || ! isset( self::EXTRA[ $key ] ) || ! file_exists( $file ) ) {
				continue;
			}
			$out[ $key ] = array_merge( $e, array( 'url' => $up['baseurl'] . '/' . $e['file'], 'label' => self::EXTRA[ $key ]['label'] ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Ajax */

	/**
	 * Rechte und Nonce. upload: wer hochladen und den Anhang bearbeiten darf; manage: Recht des Konverters.
	 *
	 * @return true|WP_Error
	 */
	public function guard( $what, $id, $nonce ) {
		$id = (int) $id;
		if ( 'upload' === $what ) {
			if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'royals_video', __( 'Keine Berechtigung', 'wp-webp-konverter' ), array( 'status' => 403 ) );
			}
			$action = self::NONCE_UP;
		} else {
			if ( ! current_user_can( Royals_WebP_Converter::cap() ) ) {
				return new WP_Error( 'royals_video', __( 'Keine Berechtigung', 'wp-webp-konverter' ), array( 'status' => 403 ) );
			}
			$action = Royals_WebP_Converter::NONCE;
		}
		if ( ! wp_verify_nonce( (string) $nonce, $action ) ) {
			return new WP_Error( 'royals_video', __( 'Sitzung abgelaufen – bitte die Seite neu laden.', 'wp-webp-konverter' ), array( 'status' => 403 ) );
		}
		return true;
	}

	private function send( $r ) {
		if ( is_wp_error( $r ) ) {
			$data = $r->get_error_data();
			wp_send_json_error( array( 'message' => $r->get_error_message() ), is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 400 );
		}
		if ( isset( $r['info'] ) ) {
			$r['row']   = $this->row_html( $r['info'] );
			$r['field'] = $this->field_html( $r['info'] );
		}
		wp_send_json_success( $r );
	}

	/** @return array Werte aus dem Feld „stats“ (JSON). */
	private static function posted_stats() {
		$raw = isset( $_POST['stats'] ) ? wp_unslash( $_POST['stats'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard(); clean_stats()
		$s   = json_decode( (string) $raw, true );
		return is_array( $s ) ? $s : array();
	}

	/** @return string Pfad einer hochgeladenen Datei aus $_FILES[$key] oder ''. */
	private static function posted_file( $key ) {
		if ( empty( $_FILES[ $key ]['tmp_name'] ) || ! empty( $_FILES[ $key ]['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
			return '';
		}
		$tmp = (string) $_FILES[ $key ]['tmp_name']; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- guard(); is_uploaded_file()
		return is_uploaded_file( $tmp ) ? $tmp : '';
	}

	public function ajax_attach() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$g  = $this->guard( 'upload', $id, $_POST['nonce'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce
		$this->send( is_wp_error( $g ) ? $g : $this->attach( $id, self::posted_file( 'poster' ), self::posted_stats() ) );
	}

	public function ajax_replace() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$g  = $this->guard( 'manage', $id, $_POST['nonce'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce
		if ( is_wp_error( $g ) ) {
			$this->send( $g );
		}
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$part  = $token ? $this->part_path( self::part_key( get_current_user_id(), 'bestand|' . $id . '|' . $token ) ) : '';
		// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad aus is_uploaded_file() bzw. nur Hex-Zeichen (part_path)
		$file  = $part ? ( is_file( $part ) ? $part : '' ) : self::posted_file( 'file' );
		if ( ! $file ) {
			$this->send( new WP_Error( 'royals_video', sprintf( __( 'Datei nicht angekommen (höchstens %s je Upload).', 'wp-webp-konverter' ), size_format( wp_max_upload_size() ) ) ) );
		}
		$r = $this->replace( $id, $file, self::posted_file( 'poster' ), self::posted_stats() );
		if ( $part ) {
			$this->part_drop( $part );
		}
		$this->send( $r );
	}

	/** Bestand: verkleinerte Datei über dem Upload-Limit in Stücken (index 0 … n), danach royals_webp_video_replace mit token. */
	public function ajax_part() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$scope = isset( $_POST['scope'] ) && 'extra' === $_POST['scope'] ? 'extra' : 'bestand'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$g     = $this->guard( 'extra' === $scope ? 'upload' : 'manage', $id, $_POST['nonce'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce
		if ( is_wp_error( $g ) ) {
			$this->send( $g );
		}
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$file  = self::posted_file( 'part' );
		if ( ! $token || ! $file ) {
			$this->send( new WP_Error( 'royals_video', __( 'Stück nicht angekommen.', 'wp-webp-konverter' ) ) );
		}
		$r = $this->part_append( self::part_key( get_current_user_id(), $scope . '|' . $id . '|' . $token ), (int) ( $_POST['index'] ?? -1 ), $file ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$this->send( is_wp_error( $r ) ? $r : array( 'status' => 'ok', 'size' => $r ) );
	}

	/** Weitere Fassung (Handy/AV1) nach Upload oder Verkleinern: Datei direkt oder per token aus royals_webp_video_part (scope=extra). */
	public function ajax_extra() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$g  = $this->guard( 'upload', $id, $_POST['nonce'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce
		if ( is_wp_error( $g ) ) {
			$this->send( $g );
		}
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$part  = $token ? $this->part_path( self::part_key( get_current_user_id(), 'extra|' . $id . '|' . $token ) ) : '';
		// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- Pfad aus is_uploaded_file() bzw. nur Hex-Zeichen (part_path)
		$file  = $part ? ( is_file( $part ) ? $part : '' ) : self::posted_file( 'file' );
		if ( ! $file ) {
			$this->send( new WP_Error( 'royals_video', __( 'Fassung nicht angekommen.', 'wp-webp-konverter' ) ) );
		}
		$r = $this->set_extra( $id, $key, $file, self::posted_stats() );
		if ( $part ) {
			$this->part_drop( $part );
		}
		$this->send( $r );
	}

	/* ------------------------------------------------------------------ Grosse Dateien in Stuecken */

	/** Obergrenze fuer ein Video in Stuecken (Standard 1 GB, Filter royals_webp_video_max_bytes). */
	public static function max_bytes() {
		return (int) apply_filters( 'royals_webp_video_max_bytes', GB_IN_BYTES );
	}

	/** Stueckgroesse: 16 MB, aber sicher unter dem Upload-Limit des Servers. */
	public static function chunk_size() {
		return (int) max( MB_IN_BYTES, min( 16 * MB_IN_BYTES, wp_max_upload_size() - MB_IN_BYTES ) );
	}

	/** Schluessel einer Teildatei: an den Benutzer gebunden, nicht erratbar. */
	public static function part_key( $user_id, $token ) {
		// nosemgrep: php.lang.security.weak-crypto.weak-crypto -- md5 nur als Cache-Schlüssel/Datei-Fingerabdruck, nicht für Sicherheit
		return md5( (int) $user_id . '|' . $token . '|' . wp_salt( 'auth' ) );
	}

	/** Ordner fuer Teildateien (nicht abrufbar). */
	private function tmp_dir() {
		$up  = wp_get_upload_dir();
		$dir = $up['basedir'] . '/' . self::TMP_SUB;
		if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); }
		Royals_WebP_Converter::write_protection( $dir );
		return $dir;
	}

	public function part_path( $key ) {
		return $this->tmp_dir() . '/' . preg_replace( '/[^a-f0-9]/', '', (string) $key ) . '.part';
	}

	/** Teildatei samt Zaehler entfernen. */
	public function part_drop( $path ) {
		wp_delete_file( $path );
		wp_delete_file( $path . '.idx' );
	}

	/**
	 * Ein Stueck anhaengen. index 0 beginnt neu, jedes weitere Stueck muss genau auf das vorige folgen.
	 *
	 * @return int|WP_Error Neue Groesse der Teildatei.
	 */
	public function part_append( $key, $index, $src ) {
		$path  = $this->part_path( $key );
		$index = (int) $index;
		if ( $index < 0 || ! is_file( $src ) ) {
			return new WP_Error( 'royals_video', __( 'Ungültiges Stück.', 'wp-webp-konverter' ) );
		}
		if ( 0 === $index ) {
			$this->cleanup_parts();
			$this->part_drop( $path );
		} elseif ( ! is_file( $path ) || (int) @file_get_contents( $path . '.idx' ) !== $index - 1 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			return new WP_Error( 'royals_video', sprintf( /* translators: %d: Stücknummer */ __( 'Stück %d passt nicht an das vorige – Upload bitte neu starten.', 'wp-webp-konverter' ), $index + 1 ) );
		}
		clearstatcache();
		$have = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( $have + (int) filesize( $src ) > self::max_bytes() ) {
			$this->part_drop( $path );
			return new WP_Error( 'royals_video', sprintf( __( 'Das Video ist größer als %s.', 'wp-webp-konverter' ), size_format( self::max_bytes() ) ) );
		}
		$in  = fopen( $src, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out = fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $in || ! $out ) {
			return new WP_Error( 'royals_video', __( 'Teildatei nicht beschreibbar.', 'wp-webp-konverter' ) );
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $path . '.idx', (string) $index ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		clearstatcache();
		return (int) filesize( $path );
	}

	/** Liegengebliebene Teildateien (aelter als ein Tag) entfernen. */
	public function cleanup_parts() {
		foreach ( (array) glob( $this->tmp_dir() . '/*.part' ) as $f ) {
			if ( $f && filemtime( $f ) < time() - DAY_IN_SECONDS ) {
				$this->part_drop( $f );
			}
		}
	}

	/**
	 * Ein Stueck aus Plupload (async-upload.php mit chunk/chunks). Nur Videos; Rechte und Nonce wie im Kern
	 * (upload_files, media-form, Beitrag bearbeitbar). Mit dem letzten Stueck entsteht der Anhang (media_handle_sideload,
	 * dort gibt es keine Groessenpruefung von PHP mehr – jedes Stueck lag ja unter dem Limit).
	 *
	 * @param array $req  Anfrage (chunk, chunks, name, post_id, _wpnonce).
	 * @param array $file Hochgeladenes Stueck { tmp_name, error }.
	 * @return array|WP_Error { done, id, chunk }
	 */
	public function chunk_request( array $req, array $file ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'royals_video', __( 'Keine Berechtigung', 'wp-webp-konverter' ) );
		}
		if ( ! wp_verify_nonce( (string) ( $req['_wpnonce'] ?? '' ), 'media-form' ) ) {
			return new WP_Error( 'royals_video', __( 'Sitzung abgelaufen – bitte die Seite neu laden.', 'wp-webp-konverter' ) );
		}
		$post_id = absint( $req['post_id'] ?? 0 );
		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'royals_video', __( 'Keine Berechtigung für diesen Beitrag', 'wp-webp-konverter' ) );
		}
		$name = sanitize_file_name( (string) ( $req['name'] ?? '' ) );
		$type = wp_check_filetype( $name );
		if ( ! $name || 0 !== strpos( (string) $type['type'], 'video/' ) ) {
			return new WP_Error( 'royals_video', __( 'In Stücken lassen sich nur Videos hochladen.', 'wp-webp-konverter' ) );
		}
		$chunk  = (int) ( $req['chunk'] ?? -1 );
		$chunks = (int) ( $req['chunks'] ?? 0 );
		if ( $chunks < 1 || $chunk < 0 || $chunk >= $chunks || $chunks * self::chunk_size() > self::max_bytes() + self::chunk_size() ) {
			return new WP_Error( 'royals_video', __( 'Ungültiges Stück.', 'wp-webp-konverter' ) );
		}
		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'royals_video', __( 'Stück nicht angekommen.', 'wp-webp-konverter' ) );
		}
		$path = $this->part_path( self::part_key( get_current_user_id(), 'upload|' . $name . '|' . $chunks . '|' . $post_id ) );
		$size = $this->part_append( self::part_key( get_current_user_id(), 'upload|' . $name . '|' . $chunks . '|' . $post_id ), $chunk, $file['tmp_name'] );
		if ( is_wp_error( $size ) ) {
			return $size;
		}
		if ( $chunk < $chunks - 1 ) {
			return array( 'done' => false, 'chunk' => $chunk, 'size' => $size );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_delete_file( $path . '.idx' );
		$id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $path,
			),
			$post_id
		);
		if ( is_wp_error( $id ) ) {
			$this->part_drop( $path );
			return $id;
		}
		return array( 'done' => true, 'id' => (int) $id, 'chunk' => $chunk );
	}

	/** admin_init auf async-upload.php: Stuecke selbst annehmen und mit derselben Antwort wie der Kern beenden. */
	public function maybe_chunk() {
		if ( 'async-upload.php' !== ( $GLOBALS['pagenow'] ?? '' ) || ! isset( $_REQUEST['chunks'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chunk_request()
			return;
		}
		$req  = wp_unslash( $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chunk_request()
		$file = isset( $_FILES['async-upload'] ) && is_array( $_FILES['async-upload'] ) ? $_FILES['async-upload'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- chunk_request()
		if ( ! empty( $file['tmp_name'] ) && ! is_uploaded_file( $file['tmp_name'] ) ) {
			$file = array();
		}
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$r    = $this->chunk_request( $req, $file );
		$ajax = 'upload-attachment' === ( $req['action'] ?? '' );
		$name = sanitize_file_name( (string) ( $req['name'] ?? '' ) );
		if ( $ajax ) {
			if ( is_wp_error( $r ) ) {
				wp_send_json( array( 'success' => false, 'data' => array( 'message' => $r->get_error_message(), 'filename' => $name ) ) );
			}
			if ( ! $r['done'] ) {
				wp_send_json( array( 'success' => true, 'data' => array( 'chunk' => $r['chunk'] ) ) );
			}
			$att = wp_prepare_attachment_for_js( $r['id'] );
			wp_send_json( $att ? array( 'success' => true, 'data' => $att ) : array( 'success' => false, 'data' => array( 'message' => __( 'Anhang nicht lesbar', 'wp-webp-konverter' ), 'filename' => $name ) ) );
		}
		// Medien › Datei hinzufügen (short=1): ID bzw. Fehler-HTML wie async-upload.php.
		if ( is_wp_error( $r ) ) {
			echo '<div class="error-div error"><strong>' . esc_html( sprintf( __( '„%s“ konnte nicht hochgeladen werden.', 'wp-webp-konverter' ), $name ) ) . '</strong><br />' . esc_html( $r->get_error_message() ) . '</div>';
		} elseif ( $r['done'] ) {
			// nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int)
			echo (int) $r['id'];
		} else {
			// nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int)
			echo 'chunk ' . (int) $r['chunk'];
		}
		exit;
	}

	public function ajax_restore() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard()
		$g  = $this->guard( 'manage', $id, $_POST['nonce'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce
		$this->send( is_wp_error( $g ) ? $g : $this->restore( $id ) );
	}

	/* ------------------------------------------------------------------ Skripte */

	public function config() {
		$s      = $this->settings();
		$manage = current_user_can( Royals_WebP_Converter::cap() );
		return array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'lib'       => plugins_url( 'assets/vendor/mediabunny/mediabunny.min.js', dirname( __FILE__ ) ),
			'nonceUp'   => wp_create_nonce( self::NONCE_UP ),
			'nonce'     => $manage ? wp_create_nonce( Royals_WebP_Converter::NONCE ) : '',
			'auto'      => (int) $s['auto'],
			'maxRes'    => (int) $s['max_res'],
			'quality'   => $s['quality'],
			'mbit'      => (float) self::QUALITY[ $s['quality'] ],
			'qualities' => array_map(
				function ( $k ) {
					return array( 'key' => $k, 'label' => self::quality_labels()[ $k ], 'mbit' => self::QUALITY[ $k ] );
				},
				array_keys( self::QUALITY )
			),
			'audio'     => $s['audio'],
			'chunk'     => self::chunk_size(),
			'maxBytes'  => self::max_bytes(),
			'countdown' => 8,
			'extrasOn'  => (int) $s['extras'],
			'extras'    => array_map( function ( $e ) { return $e['label']; }, self::EXTRA ),
			'audioBps'  => self::AUDIO_BPS,
			'tolerance' => self::TOLERANCE,
			'maxUpload' => (int) wp_max_upload_size(),
			'ext'       => self::EXT,
			'settings'  => $manage ? admin_url( 'upload.php?page=royals-webp&tab=video#rw-videos' ) : '',
		);
	}

	/** Ueberall, wo hochgeladen wird (Medien-Dialog, Customizer, Beitrags-Editor). */
	public function enqueue() {
		if ( ! current_user_can( 'upload_files' ) || wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		$base = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/';
		$dir  = dirname( __DIR__ ) . '/assets/';
		wp_enqueue_style( self::HANDLE, $base . 'video.css', array(), Royals_WebP_Converter::VERSION . '.' . filemtime( $dir . 'video.css' ) );
		wp_enqueue_script( self::HANDLE, $base . 'video.js', array( 'plupload' ), Royals_WebP_Converter::VERSION . '.' . filemtime( $dir . 'video.js' ), true );
		// Als JSON statt wp_localize_script(): dort wuerden alle Zahlen zu Texten.
		wp_add_inline_script( self::HANDLE, 'window.royalsVideo = ' . wp_json_encode( $this->config() ) . ';', 'before' );
	}

	/** Medien › Datei hinzufuegen (eigener Uploader ohne wp_enqueue_media), Mediathek, Anhang bearbeiten, Konverter-Seite. */
	public function enqueue_admin( $hook ) {
		if ( in_array( $hook, array( 'media-new.php', 'upload.php', 'media_page_royals-webp', 'post.php' ), true ) ) {
			$this->enqueue();
		}
	}

	/* ------------------------------------------------------------------ Ausgabe */

	public static function mbit( $bps ) {
		return number_format_i18n( $bps / 1000000, 1 ) . ' Mbit/s';
	}

	public static function duration( $s ) {
		$s = (int) round( (float) $s );
		return sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
	}

	private static function chip( array $i ) {
		$labels = array(
			'done'    => sprintf( /* translators: %d: Prozent */ __( 'verkleinert −%d %%', 'wp-webp-konverter' ), round( 100 * $i['saved'] ) ),
			'big'     => in_array( strtolower( pathinfo( $i['file'], PATHINFO_EXTENSION ) ), array( 'mp4', 'm4v' ), true ) ? __( 'zu groß', 'wp-webp-konverter' ) : __( 'kein MP4', 'wp-webp-konverter' ),
			'ok'      => 'OK',
			'format'  => __( 'Format nicht umwandelbar', 'wp-webp-konverter' ),
			'missing' => __( 'Datei fehlt', 'wp-webp-konverter' ),
		);
		if ( 'done' === $i['status'] && 'upload' === $i['source_t'] ) {
			$labels['done'] = sprintf( __( 'beim Upload verkleinert −%d %%', 'wp-webp-konverter' ), round( 100 * $i['saved'] ) );
		}
		return sprintf( '<span class="rv-chip rv-chip--%1$s">%2$s</span>', esc_attr( $i['status'] ), esc_html( $labels[ $i['status'] ] ) );
	}

	private function buttons( array $i ) {
		if ( ! current_user_can( Royals_WebP_Converter::cap() ) ) {
			return '';
		}
		$out = '';
		if ( in_array( $i['status'], array( 'big', 'ok', 'done' ), true ) && $i['source'] ) {
			$out .= sprintf(
				'<button type="button" class="button%1$s" data-rv-compress="%2$d" data-src="%3$s" data-name="%4$s">%5$s</button> ',
				'big' === $i['status'] ? ' button-primary' : '',
				$i['id'],
				esc_url( $i['source'] ),
				esc_attr( $i['backup'] && ! empty( $i['orig']['file'] ) ? wp_basename( $i['orig']['file'] ) : $i['name'] ),
				'done' === $i['status'] ? __( 'Neu verkleinern', 'wp-webp-konverter' ) : 'Verkleinern'
			);
		}
		if ( $i['backup'] ) {
			$out .= sprintf( '<button type="button" class="button" data-rv-restore="%d">%s</button>', $i['id'], esc_html__( 'Original wiederherstellen', 'wp-webp-konverter' ) );
		}
		return $out;
	}

	public function row_html( array $i ) {
		$size = $i['bytes'] ? size_format( $i['bytes'], 1 ) : '–';
		if ( 'done' === $i['status'] && ! empty( $i['orig']['bytes'] ) ) {
			$size = size_format( $i['orig']['bytes'], 1 ) . ' → ' . $size;
		}
		foreach ( $i['extras'] as $e ) {
			$size .= ' · ' . $e['label'] . ' ' . size_format( $e['bytes'], 1 );
		}
		$thumb = $i['thumb']
			? sprintf( '<img src="%s" alt="" width="64" height="36" loading="lazy">', esc_url( $i['thumb'] ) )
			: '<span class="dashicons dashicons-video-alt3" aria-hidden="true"></span>';
		return sprintf(
			'<tr data-rv-row="%1$d" data-status="%2$s"><td class="rv-thumb">%3$s</td><td><a href="%4$s"><strong>%5$s</strong></a><br><span class="rv-file">%6$s</span></td><td>%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$s</td><td>%11$s</td><td class="rv-actions">%12$s</td></tr>',
			$i['id'],
			esc_attr( $i['status'] ),
			$thumb,
			esc_url( get_edit_post_link( $i['id'] ) ),
			esc_html( $i['title'] ? $i['title'] : $i['name'] ),
			esc_html( $i['name'] ),
			$i['width'] ? esc_html( $i['width'] . '×' . $i['height'] ) : '–',
			$i['length'] ? esc_html( self::duration( $i['length'] ) ) : '–',
			esc_html( $size ),
			$i['bps'] ? esc_html( self::mbit( $i['bps'] ) ) : '–',
			self::chip( $i ),
			$this->buttons( $i )
		);
	}

	/** Abschnitt „Videos“ auf Medien › WebP-Konverter. */
	public function section() {
		$s    = $this->settings();
		$rows = array_map( array( $this, 'info' ), $this->ids() );
		$big  = count( array_filter( $rows, function ( $r ) { return 'big' === $r['status']; } ) );
		$tg   = $this->target( 1920, 1080 );
		?>
		<h2 id="rw-videos"><?php esc_html_e( 'Videos', 'wp-webp-konverter' ); ?></h2>
		<div class="rv-section" data-rv-section>
			<p style="max-width:760px"><?php esc_html_e( 'Jedes Video, das in der Mediathek, im Medien-Dialog oder im Customizer hochgeladen wird, verkleinert', 'wp-webp-konverter' ); ?> <strong><?php esc_html_e( 'dein Browser vor dem Upload', 'wp-webp-konverter' ); ?></strong> <?php esc_html_e( 'zu einer MP4 (H.264 + AAC), die sofort startet und überall läuft – auch auf älteren iPhones. Ein Fenster unten rechts zeigt Fortschritt und Ersparnis. Schon kleine MP4 gehen unverändert durch. Aus jedem Video wird ein', 'wp-webp-konverter' ); ?> <strong><?php esc_html_e( 'Standbild', 'wp-webp-konverter' ); ?></strong><?php esc_html_e( ': Es erscheint als Vorschau in der Mediathek und im Hero, solange das Video lädt.', 'wp-webp-konverter' ); ?></p>
			<p class="rv-support" data-rv-support hidden></p>

			<form method="post" class="rv-settings">
				<?php wp_nonce_field( Royals_WebP_Converter::NONCE ); ?>
				<table class="form-table" style="max-width:760px">
					<tr><th><label for="video_max_res"><?php esc_html_e( 'Höchstens', 'wp-webp-konverter' ); ?></label></th><td>
						<select id="video_max_res" name="video_max_res">
							<?php foreach ( array( 720 => '720p (HD)', 1080 => __( '1080p (Full HD)', 'wp-webp-konverter' ), 1440 => '1440p (2K)' ) as $v => $l ) : ?>
								<option value="<?php echo (int) $v; ?>" <?php selected( $s['max_res'], $v ); ?>><?php echo esc_html( $l ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Kurze Seite des Videos, gilt auch für Hochkant-Videos vom Handy. Für den Hero reicht 1080p.', 'wp-webp-konverter' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Qualität', 'wp-webp-konverter' ); ?></th><td>
						<?php foreach ( self::quality_labels() as $v => $l ) : ?>
							<label class="rv-radio"><input type="radio" name="video_quality" value="<?php echo esc_attr( $v ); ?>" <?php checked( $s['quality'], $v ); ?>> <?php echo esc_html( $l ); ?> <span class="description">(<?php echo esc_html( number_format_i18n( self::QUALITY[ $v ], 1 ) ); ?> <?php esc_html_e( 'Mbit/s bei 1080p)', 'wp-webp-konverter' ); ?></span></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( '„Ausgewogen“ macht aus einem 22-Sekunden-Video in Full HD etwa', 'wp-webp-konverter' ); ?> <?php echo esc_html( size_format( $tg['total_bps'] * 22 / 8, 0 ) ); ?>.</p></td></tr>
					<tr><th><?php esc_html_e( 'Ton', 'wp-webp-konverter' ); ?></th><td>
						<label class="rv-radio"><input type="radio" name="video_audio" value="keep" <?php checked( $s['audio'], 'keep' ); ?>> <?php esc_html_e( 'behalten', 'wp-webp-konverter' ); ?></label>
						<label class="rv-radio"><input type="radio" name="video_audio" value="remove" <?php checked( $s['audio'], 'remove' ); ?>> <?php esc_html_e( 'entfernen', 'wp-webp-konverter' ); ?></label>
						<p class="description"><?php esc_html_e( 'Im Hero laufen Videos immer stumm; ohne Ton wird die Datei etwas kleiner.', 'wp-webp-konverter' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Beim Hochladen', 'wp-webp-konverter' ); ?></th><td><label><input type="checkbox" name="video_auto" value="1" <?php checked( $s['auto'] ); ?>> <?php esc_html_e( 'Videos automatisch verkleinern', 'wp-webp-konverter' ); ?></label></td></tr>
					<tr><th><?php esc_html_e( 'Fassungen für den Hero', 'wp-webp-konverter' ); ?></th><td><label><input type="checkbox" name="video_extras" value="1" <?php checked( $s['extras'] ); ?>> <?php esc_html_e( 'Zusätzlich eine Handy-Fassung (720p) und eine AV1-Fassung erzeugen', 'wp-webp-konverter' ); ?></label>
						<p class="description"><?php esc_html_e( 'Der Hero nimmt automatisch die passende Datei: AV1 für Browser, die es können (rund 40 % kleiner bei gleicher Qualität), die Handy-Fassung auf kleinen Bildschirmen, im Mobilfunk und bei langsamer Verbindung, sonst die normale MP4. Im Fenster je Video abwählbar.', 'wp-webp-konverter' ); ?></p></td></tr>
				</table>
				<p><button class="button" name="royals_webp_video_save" value="1"><?php esc_html_e( 'Video-Einstellungen speichern', 'wp-webp-konverter' ); ?></button></p>
			</form>

			<h3><?php esc_html_e( 'Vorhandene Videos (', 'wp-webp-konverter' ); ?><?php echo count( $rows ); ?>)</h3>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'Noch keine Videos in der Mediathek.', 'wp-webp-konverter' ); ?></p>
			<?php else : ?>
				<p style="max-width:760px"><?php esc_html_e( '„Verkleinern“ lädt das Video in deinen Browser, verkleinert es dort und ersetzt die Datei. ID und Adresse bleiben, aus .mov oder .webm wird .mp4 und alle Verweise werden angepasst. Das Original wandert nach', 'wp-webp-konverter' ); ?> <code><?php esc_html_e( 'uploads/', 'wp-webp-konverter' ); ?><?php echo esc_html( Royals_WebP_Converter::BACKUP_DIR . '/' . self::BACKUP_SUB ); ?>/</code> <?php esc_html_e( 'und lässt sich zurückholen. Den Tab dabei offen lassen.', 'wp-webp-konverter' ); ?></p>
				<p>
					<button type="button" class="button button-primary button-hero" data-rv-all <?php disabled( ! $big || ! current_user_can( Royals_WebP_Converter::cap() ) ); ?>><?php esc_html_e( 'Alle', 'wp-webp-konverter' ); ?> <?php echo (int) $big; ?> <?php esc_html_e( 'zu großen Videos verkleinern', 'wp-webp-konverter' ); ?></button>
					<button type="button" class="button button-hero" data-rv-stop disabled><?php esc_html_e( 'Stopp', 'wp-webp-konverter' ); ?></button>
				</p>
				<table class="widefat striped rv-table">
					<thead><tr><th class="rv-thumb"><span class="screen-reader-text"><?php esc_html_e( 'Vorschau', 'wp-webp-konverter' ); ?></span></th><th><?php esc_html_e( 'Video', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Auflösung', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Länge', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Größe', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Datenrate', 'wp-webp-konverter' ); ?></th><th><?php esc_html_e( 'Status', 'wp-webp-konverter' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Aktion', 'wp-webp-konverter' ); ?></span></th></tr></thead>
					<tbody>
					<?php
					foreach ( $rows as $r ) {
						echo $this->row_html( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row_html escapes.
					}
					?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ Feld in den Dateidetails */

	public function field_html( array $i ) {
		$parts = array_filter(
			array(
				$i['width'] ? $i['width'] . '×' . $i['height'] : '',
				$i['length'] ? self::duration( $i['length'] ) : '',
				$i['bytes'] ? size_format( $i['bytes'], 1 ) : '',
				$i['bps'] ? self::mbit( $i['bps'] ) : '',
			)
		);
		$html = '<div class="rv-field" data-rv-field="' . (int) $i['id'] . '">';
		$html .= '<p>' . esc_html( implode( ' · ', $parts ) ) . ' ' . self::chip( $i ) . '</p>';
		if ( 'done' === $i['status'] && ! empty( $i['orig']['bytes'] ) ) {
			$html .= '<p class="description">' . esc_html(
				sprintf(
					__( 'Vorher %1$s (%2$s), verkleinert am %3$s. %4$s', 'wp-webp-konverter' ),
					size_format( $i['orig']['bytes'], 1 ),
					wp_basename( (string) ( $i['orig']['file'] ?? '' ) ),
					wp_date( 'd.m.Y, H:i', $i['time'] ),
					$i['backup'] ? __( 'Original gesichert.', 'wp-webp-konverter' ) : __( 'Original nicht auf dem Server (beim Upload verkleinert).', 'wp-webp-konverter' )
				)
			) . '</p>';
		}
		if ( $i['extras'] ) {
			$list = array();
			foreach ( $i['extras'] as $e ) {
				$list[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a> (%s)', esc_url( $e['url'] ), esc_html( $e['label'] ), esc_html( size_format( $e['bytes'], 1 ) ) );
			}
			$html .= '<p class="description">' . esc_html__( 'Weitere Fassungen für den Hero:', 'wp-webp-konverter' ) . ' ' . implode( ', ', $list ) . '</p>';
		}
		$html .= '<p class="rv-field__actions">' . $this->buttons( $i ) . '</p></div>';
		return $html;
	}

	public function field( $fields, $post ) {
		if ( ! $post instanceof WP_Post || 0 !== strpos( (string) $post->post_mime_type, 'video/' ) ) {
			return $fields;
		}
		$fields['royals_video'] = array(
			'label'         => __( 'Video', 'wp-webp-konverter' ),
			'input'         => 'html',
			'html'          => $this->field_html( $this->info( $post->ID ) ),
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		return $fields;
	}
}

/**
 * Weitere Fassungen eines Videos für das Theme (Hero): array( 'mobile' => URL, 'av1' => URL ), nur vorhandene.
 *
 * @param int $id Video-Anhang.
 * @return array
 */
function royals_webp_video_sources( $id ) {
	return array_map(
		function ( $e ) {
			return $e['url'];
		},
		Royals_WebP_Videos::instance()->extras( (int) $id )
	);
}

/**
 * Weitere Fassungen mit Größe und Maßen (für die Datenraten-Auswahl im Hero): array( key => { url, bytes, width, height, codec } ).
 *
 * @param int $id Video-Anhang.
 * @return array
 */
function royals_webp_video_extras( $id ) {
	return Royals_WebP_Videos::instance()->extras( (int) $id );
}
