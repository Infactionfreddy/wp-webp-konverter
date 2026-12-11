<?php
/**
 * Neue Uploads: Original direkt nach WebP (Qualitaet aus den Einstellungen, Standard 90, lange Kante hoechstens
 * MAX_EDGE), Bildgroessen als WebP, Groessen im Editor waehlbar, Feld "Bildgroessen" in den Dateidetails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Royals_WebP_Uploads {

	/** Lange Kante des gespeicherten Originals (= WordPress-Schwelle fuer "-scaled"). */
	const MAX_EDGE = 2560;

	/** Groessen, die nicht mehr erzeugt werden (liegen zwischen "Breitbild" 2000 und dem Original 2560). */
	const DROPPED_SIZES = array( '2048x2048' );

	/** @var Royals_WebP_Converter */
	private $conv;

	/** @var array<string,array> IPTC/EXIF-Angaben der umgewandelten Uploads, Schluessel = neuer Pfad. */
	private $pending_meta = array();
	/** @var array<string,array> Original upload files to attach as reversible per-image records. */
	private $pending_originals = array();

	public function __construct( Royals_WebP_Converter $conv ) {
		$this->conv = $conv;
		add_filter( 'wp_handle_upload', array( $this, 'convert_upload' ), 5, 2 );
		add_filter( 'wp_read_image_metadata', array( $this, 'keep_image_meta' ), 10, 2 );
		add_filter( 'wp_editor_set_quality', array( $this, 'quality' ), 20, 2 );
		add_filter( 'big_image_size_threshold', array( $this, 'threshold' ), 20 );
		add_filter( 'intermediate_image_sizes_advanced', array( $this, 'drop_sizes' ) );
		add_filter( 'wp_get_missing_image_subsizes', array( $this, 'drop_sizes' ) );
		add_filter( 'image_size_names_choose', array( $this, 'size_names' ), 20 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'sizes_field' ), 20, 2 );
		// WordPress 7.1 rechnet Bildgroessen im Block-Editor sonst im Browser (nur unter HTTPS) – dann gelten weder
		// WebP-Original noch Qualitaet noch Groessenliste. Alles bleibt auf dem Server, einheitlich fuer jeden Upload-Weg.
		add_filter( 'wp_client_side_media_processing_enabled', '__return_false' );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_sizes_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_sizes_assets' ) );
		add_action( 'add_attachment', array( $this, 'save_upload_original_record' ) );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'save_upload_original_metadata' ), 1, 2 );
	}

	/* ------------------------------------------------------------------ Upload */

	/**
	 * Nach dem Verschieben in den Upload-Ordner: JPEG, PNG und unbewegte GIFs nach WebP umwandeln, das Ausgangsformat
	 * wird nicht aufbewahrt. Greift fuer Mediathek, Block-Editor (REST) und media_handle_sideload.
	 *
	 * @param array  $upload  { file, url, type }
	 * @param string $context upload|sideload
	 * @return array
	 */
	public function convert_upload( $upload, $context = 'upload' ) {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}
		$src  = (string) $upload['file'];
		$type = (string) $upload['type'];
		if ( ! in_array( $type, array( 'image/jpeg', 'image/png', 'image/gif' ), true ) || ! file_exists( $src ) ) {
			return $upload;
		}
		if ( 'image/gif' === $type && self::is_animated_gif( $src ) ) {
			return $upload;
		}
		$up = wp_get_upload_dir();
		if ( 0 !== strpos( wp_normalize_path( $src ), wp_normalize_path( $up['basedir'] ) . '/' ) ) {
			return $upload; // Eigene Upload-Ziele anderer Plugins nicht anfassen.
		}
		/**
		 * Umwandlung fuer einen einzelnen Upload abschalten.
		 *
		 * @param bool   $convert
		 * @param array  $upload
		 * @param string $context
		 */
		if ( ! apply_filters( 'royals_webp_convert_upload', $this->conv->webp_supported(), $upload, $context ) ) {
			return $upload;
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}

		$image_meta = wp_read_image_metadata( $src ); // Titel, Fotograf, Copyright aus dem Ausgangsbild.
		$dir        = dirname( $src );
		$ext        = strtolower( pathinfo( $src, PATHINFO_EXTENSION ) );
		// Ausgangsdatei kurz beiseite legen, sonst haelt wp_unique_filename "name.jpg" fuer einen Konflikt mit "name.webp".
		$work = $dir . '/.royals-webp-' . wp_generate_password( 10, false ) . '.' . $ext;
		if ( ! @rename( $src, $work ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return $upload;
		}
		$dest  = $dir . '/' . wp_unique_filename( $dir, preg_replace( '/\.(jpe?g|png|gif)$/i', '', basename( $src ) ) . '.webp' );
		$saved = $this->write_webp( $work, $dest, $type );
		if ( is_wp_error( $saved ) ) {
			@rename( $work, $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Lieber das Ausgangsformat behalten als einen Upload verlieren.
			return $upload;
		}
		$settings = $this->conv->settings();
		if ( ! empty( $settings['upload_only_smaller'] ) && filesize( $saved ) >= filesize( $work ) ) {
			wp_delete_file( $saved );
			@rename( $work, $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return $upload;
		}
		if ( ! empty( $settings['keep_original'] ) ) {
			$this->conv->protect_backup_dir( true );
			$relative = ltrim( str_replace( wp_normalize_path( $up['basedir'] ), '', wp_normalize_path( $src ) ), '/' );
			$backup = Royals_WebP_Converter::upload_path( Royals_WebP_Converter::BACKUP_DIR . '/' . $relative );
			if ( $backup && wp_mkdir_p( dirname( $backup ) ) && ! file_exists( $backup ) && @rename( $work, $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$new_relative = ltrim( str_replace( wp_normalize_path( $up['basedir'] ), '', wp_normalize_path( $saved ) ), '/' );
				$this->pending_originals[ wp_normalize_path( $saved ) ] = array(
					'old_file' => $relative, 'new_file' => $new_relative, 'old_mime' => $type, 'old_meta' => array(),
					'old_files' => array( $relative ), 'map' => array( $relative => $new_relative ),
					'old_bytes' => (int) filesize( $backup ), 'new_bytes' => (int) filesize( $saved ), 'time' => time(), 'upload' => true,
				);
			} else {
				wp_delete_file( $saved );
				@rename( $work, $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return $upload;
			}
		} else {
			wp_delete_file( $work );
		}
		if ( is_array( $image_meta ) ) {
			$this->pending_meta[ wp_normalize_path( $saved ) ] = $image_meta;
		}
		$upload['file'] = $saved;
		$upload['url']  = trailingslashit( dirname( (string) $upload['url'] ) ) . basename( $saved );
		$upload['type'] = 'image/webp';
		return $upload;
	}

	/**
	 * Drehen (EXIF), auf MAX_EDGE begrenzen, als WebP speichern.
	 *
	 * @return string|WP_Error Pfad der WebP-Datei.
	 */
	private function write_webp( $src, $dest, $type ) {
		$quality = (int) $this->conv->settings()['quality'];
		$settings = $this->conv->settings();
		$size = @getimagesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_array( $size ) && isset( $size[0], $size[1] ) ) {
			$required = (int) $size[0] * (int) $size[1] * 5 + 16 * MB_IN_BYTES;
			$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
			if ( $limit > 0 && memory_get_usage( true ) + $required > $limit ) { return new WP_Error( 'royals_webp_memory', __( 'Nicht genügend Arbeitsspeicher für dieses Bild.', 'wp-webp-konverter' ) ); }
		}
		if ( 'image/png' === $type && ! empty( $settings['upload_lossless'] ) ) {
			if ( ! class_exists( 'Imagick' ) ) { return new WP_Error( 'royals_webp_lossless', __( 'Imagick für verlustfreies WebP ist nicht verfügbar.', 'wp-webp-konverter' ) ); }
			try {
				$image = new Imagick( $src );
				if ( method_exists( $image, 'autoOrientImage' ) ) { $image->autoOrientImage(); }
				if ( max( $image->getImageWidth(), $image->getImageHeight() ) > self::MAX_EDGE ) { $image->thumbnailImage( self::MAX_EDGE, self::MAX_EDGE, true, true ); }
				$image->setImageFormat( 'WEBP' );
				$image->setImageOption( 'webp:lossless', 'true' );
				$image->setImageCompressionQuality( 100 );
				$image->writeImage( $dest );
				$image->clear();
				if ( self::valid_webp( $dest ) ) { return $dest; }
				wp_delete_file( $dest );
			} catch ( Throwable $e ) {
				wp_delete_file( $dest );
				return new WP_Error( 'royals_webp_lossless', __( 'Imagick konnte kein verlustfreies WebP erzeugen.', 'wp-webp-konverter' ) );
			}
			return new WP_Error( 'royals_webp_lossless', __( 'Imagick konnte kein gültiges WebP erzeugen.', 'wp-webp-konverter' ) );
		}
		// GD schreibt Palette-Bilder (GIF, 8-Bit-PNG) als leere WebP-Datei: vorher in Truecolor umwandeln.
		$tmp = 'image/jpeg' === $type ? '' : $this->truecolor_copy( $src, $type );
		$ed  = wp_get_image_editor( $tmp ? $tmp : $src );
		$out = new WP_Error( 'royals_webp', __( 'WebP konnte nicht gespeichert werden', 'wp-webp-konverter' ) );
		if ( is_wp_error( $ed ) ) {
			$out = $ed;
		} else {
			$ed->maybe_exif_rotate();
			$size = $ed->get_size();
			if ( max( (int) $size['width'], (int) $size['height'] ) > self::MAX_EDGE ) {
				$ed->resize( self::MAX_EDGE, self::MAX_EDGE, false );
			}
			$ed->set_quality( $quality );
			$r = $ed->save( $dest, 'image/webp' );
			if ( ! is_wp_error( $r ) && ! empty( $r['path'] ) && self::valid_webp( $r['path'] ) ) {
				$out = $r['path'];
			} elseif ( ! is_wp_error( $r ) && ! empty( $r['path'] ) ) {
				wp_delete_file( $r['path'] );
			}
		}
		if ( $tmp ) {
			wp_delete_file( $tmp );
		}
		return $out;
	}

	/** Lesbare WebP-Datei mit Inhalt? (GD meldet bei Palette-Bildern Erfolg und schreibt 0 Byte.) */
	public static function valid_webp( $path ) {
		if ( ! file_exists( $path ) || filesize( $path ) < 30 ) {
			return false;
		}
		$size = wp_getimagesize( $path );
		return is_array( $size ) && ! empty( $size[0] ) && 'image/webp' === ( $size['mime'] ?? '' );
	}

	/**
	 * Palette-Bild als Truecolor-PNG (Transparenz bleibt) in eine Temp-Datei schreiben.
	 *
	 * @return string Pfad oder '' wenn nicht noetig/moeglich.
	 */
	private function truecolor_copy( $src, $type ) {
		if ( ! function_exists( 'imagecreatefrompng' ) || ! function_exists( 'imagepalettetotruecolor' ) ) {
			return '';
		}
		$im = 'image/gif' === $type ? @imagecreatefromgif( $src ) : @imagecreatefrompng( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $im ) {
			return '';
		}
		if ( imageistruecolor( $im ) ) {
			unset( $im ); // imagedestroy() ist ab PHP 8.5 veraltet, Freigabe ueber den Referenzzaehler.
			return '';
		}
		imagepalettetotruecolor( $im );
		imagealphablending( $im, false );
		imagesavealpha( $im, true );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$base = wp_tempnam( 'royals-webp' );
		$tmp  = $base . '.png';
		wp_delete_file( $base );
		$ok = imagepng( $im, $tmp );
		unset( $im ); // imagedestroy() ist ab PHP 8.5 veraltet, Freigabe ueber den Referenzzaehler.
		return $ok ? $tmp : '';
	}

	/** Bewegtes GIF = mehr als ein Bild-Block (Graphic Control Extension vor jedem Frame). */
	public static function is_animated_gif( $path ) {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			return true; // Im Zweifel nicht umwandeln.
		}
		$frames = 0;
		$tail   = '';
		while ( ! feof( $fh ) && $frames < 2 ) {
			$chunk   = $tail . fread( $fh, 1024 * 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$frames += preg_match_all( '#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $chunk );
			$tail    = substr( $chunk, -20 );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $frames > 1;
	}

	/** Titel, Bildunterschrift, Fotograf und Copyright des Ausgangsbildes an das WebP weiterreichen. */
	public function keep_image_meta( $meta, $file ) {
		$key = wp_normalize_path( (string) $file );
		if ( empty( $this->pending_meta[ $key ] ) ) {
			return $meta;
		}
		$keep = $this->pending_meta[ $key ];
		foreach ( (array) $meta as $k => $v ) {
			if ( ! empty( $v ) ) {
				$keep[ $k ] = $v;
			}
		}
		$keep['orientation'] = 0; // Bereits gedreht.
		return $keep;
	}

	/** Add retained upload originals to the same per-image restore queue as bulk conversions. */
	public function save_upload_original_record( $attachment_id ) {
		$path = get_attached_file( $attachment_id );
		$key = wp_normalize_path( (string) $path );
		if ( isset( $this->pending_originals[ $key ] ) ) {
			update_post_meta( $attachment_id, '_royals_webp_undo', $this->pending_originals[ $key ] );
			unset( $this->pending_originals[ $key ] );
		}
	}

	public function save_upload_original_metadata( $metadata, $attachment_id ) {
		$this->save_upload_original_record( $attachment_id );
		return $metadata;
	}

	/* ------------------------------------------------------------------ Qualitaet und Groessen */

	public function quality( $quality, $mime = '' ) {
		return 'image/webp' === $mime ? (int) $this->conv->settings()['quality'] : $quality;
	}

	public function threshold( $threshold ) {
		return $threshold ? self::MAX_EDGE : $threshold;
	}

	public function drop_sizes( $sizes ) {
		foreach ( self::DROPPED_SIZES as $name ) {
			unset( $sizes[ $name ] );
		}
		return $sizes;
	}

	/** Bezeichnungen fuer die Auswahl im Medien-Dialog und im Bild-Block ("Aufloesung"). */
	public static function labels() {
		return array(
			'thumbnail'    => 'Vorschau',
			'medium'       => 'Klein',
			'medium_large' => 'Mittel',
			'large'        => __( 'Groß', 'wp-webp-konverter' ),
			'1536x1536'    => __( 'Sehr groß', 'wp-webp-konverter' ),
			'royals-card'  => 'Karte 16:9',
			'royals-team'  => 'Hochformat',
			'royals-hero'  => 'Breitbild',
			'full'         => 'Original',
		);
	}

	public function size_names( $names ) {
		$registered = wp_get_registered_image_subsizes();
		$out        = array();
		foreach ( self::labels() as $name => $label ) {
			if ( 'full' === $name || isset( $registered[ $name ] ) ) {
				$out[ $name ] = $label;
			}
		}
		// Groessen, die andere Plugins/Themes zusaetzlich anbieten, bleiben dahinter erhalten.
		foreach ( (array) $names as $name => $label ) {
			if ( ! isset( $out[ $name ] ) && ! in_array( $name, self::DROPPED_SIZES, true ) ) {
				$out[ $name ] = $label;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Dateidetails: Bildgroessen */

	/**
	 * Alle vorhandenen Groessen eines Bildes: [ name => { label, width, height, bytes, url } ], groesste zuletzt.
	 */
	public static function sizes_of( $id ) {
		$meta = wp_get_attachment_metadata( $id );
		$file = get_attached_file( $id );
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || ! $file ) {
			return array();
		}
		$labels = self::labels();
		$base   = trailingslashit( dirname( (string) wp_get_attachment_url( $id ) ) );
		$out    = array();
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $sz ) {
			if ( empty( $sz['file'] ) ) {
				continue;
			}
			$path         = dirname( $file ) . '/' . $sz['file'];
			$out[ $name ] = array(
				'label'  => $labels[ $name ] ?? $name,
				'width'  => (int) $sz['width'],
				'height' => (int) $sz['height'],
				'bytes'  => ! empty( $sz['filesize'] ) ? (int) $sz['filesize'] : ( file_exists( $path ) ? (int) filesize( $path ) : 0 ),
				'url'    => $base . rawurlencode( $sz['file'] ),
			);
		}
		$out['full'] = array(
			'label'  => $labels['full'],
			'width'  => (int) $meta['width'],
			'height' => (int) $meta['height'],
			'bytes'  => ! empty( $meta['filesize'] ) ? (int) $meta['filesize'] : ( file_exists( $file ) ? (int) filesize( $file ) : 0 ),
			'url'    => (string) wp_get_attachment_url( $id ),
		);
		// Gleiche Datei unter mehreren Namen (z. B. Hochformat: "Mittel" und "Gross" beide 768×1024) nur einmal zeigen.
		$by_url = array();
		foreach ( $out as $name => $s ) {
			if ( isset( $by_url[ $s['url'] ] ) ) {
				$out[ $by_url[ $s['url'] ] ]['label'] .= ' / ' . $s['label'];
				unset( $out[ $name ] );
			} else {
				$by_url[ $s['url'] ] = $name;
			}
		}
		uasort(
			$out,
			function ( $a, $b ) {
				return ( $a['width'] * $a['height'] ) <=> ( $b['width'] * $b['height'] );
			}
		);
		return $out;
	}

	public function sizes_field( $fields, $post ) {
		if ( ! $post instanceof WP_Post || ! wp_attachment_is_image( $post ) ) {
			return $fields;
		}
		$sizes = self::sizes_of( $post->ID );
		if ( ! $sizes ) {
			return $fields;
		}
		$rows = '';
		foreach ( $sizes as $s ) {
			$rows .= sprintf(
				'<tr><th scope="row">%1$s</th><td>%2$d×%3$d</td><td>%4$s</td><td><a href="%5$s" target="_blank" rel="noopener">%6$s</a> · <button type="button" class="button-link rwu-copy" data-url="%5$s">%7$s</button></td></tr>',
				esc_html( $s['label'] ),
				$s['width'],
				$s['height'],
				esc_html( $s['bytes'] ? size_format( $s['bytes'], $s['bytes'] < MB_IN_BYTES ? 0 : 1 ) : '–' ),
				esc_url( $s['url'] ),
				esc_html__( 'öffnen', 'wp-webp-konverter' ),
				esc_html__( 'kopieren', 'wp-webp-konverter' )
			);
		}
		$html  = '<details class="rwu-sizes"><summary>' . esc_html( sprintf( __( '%d Größen anzeigen', 'wp-webp-konverter' ), count( $sizes ) ) ) . '</summary>';
		$html .= '<table class="rwu-sizes__table"><tbody>' . $rows . '</tbody></table></details>';

		$fields['royals_webp_sizes'] = array(
			'label'         => __( 'Bildgrößen', 'wp-webp-konverter' ),
			'input'         => 'html',
			'html'          => $html,
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);
		return $fields;
	}

	/** CSS/JS fuer das Feld "Bildgroessen" (Kopieren-Knopf); Texte per wp_localize_script. */
	public function enqueue_sizes_assets( $hook = '' ) {
		if ( is_string( $hook ) && '' !== $hook && ! in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) { return; }
		if ( ! current_user_can( 'upload_files' ) ) { return; }
		$main = dirname( __DIR__ ) . '/wp-webp-konverter.php';
		$ver  = Royals_WebP_Converter::VERSION . '.' . filemtime( dirname( __DIR__ ) . '/assets/sizes.js' );
		wp_enqueue_style( 'royals-webp-sizes', plugins_url( 'assets/sizes.css', $main ), array(), $ver );
		wp_enqueue_script( 'royals-webp-sizes', plugins_url( 'assets/sizes.js', $main ), array(), $ver, true );
		wp_localize_script( 'royals-webp-sizes', 'royalsWebpSizes', array(
			'copied' => __( 'kopiert ✓', 'wp-webp-konverter' ),
			'copy'   => __( 'kopieren', 'wp-webp-konverter' ),
			'prompt' => __( 'Adresse kopieren:', 'wp-webp-konverter' ),
		) );
	}

	/* ------------------------------------------------------------------ Fehlende Groessen */

	/**
	 * Fehlende Groessen eines Bildes: noch nie erzeugt oder in den Metadaten eingetragen, aber Datei weg.
	 *
	 * @return string[] Groessen-Namen.
	 */
	public function missing_sizes( $id ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$file = wp_get_original_image_path( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return array();
		}
		$names = array_keys( wp_get_missing_image_subsizes( $id ) );
		$meta  = wp_get_attachment_metadata( $id );
		$dir   = dirname( (string) get_attached_file( $id ) );
		$reg   = $this->drop_sizes( wp_get_registered_image_subsizes() );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $sz ) {
			if ( isset( $reg[ $name ] ) && ( empty( $sz['file'] ) || ! file_exists( $dir . '/' . $sz['file'] ) ) ) {
				$names[] = $name;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/** Bilder mit fehlenden Groessen (Originaldatei vorhanden). */
	public function missing_ids( $limit = 0, $after = 0 ) {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp') AND ( %d = 0 OR ID < %d ) ORDER BY ID DESC", $after, $after ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( $this->is_alias( $id ) || ! $this->missing_sizes( $id ) ) {
				continue;
			}
			$out[] = $id;
			if ( $limit && count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** Fehlende Groessen eines Bildes erzeugen. */
	public function fill_sizes( $id ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$names = $this->missing_sizes( $id );
		$meta  = wp_get_attachment_metadata( $id );
		if ( $names && is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
			// Eintraege ohne Datei entfernen, sonst haelt WordPress die Groesse fuer vorhanden.
			foreach ( $names as $n ) {
				unset( $meta['sizes'][ $n ] );
			}
			wp_update_attachment_metadata( $id, $meta );
		}
		$res = wp_update_image_subsizes( $id );
		if ( is_wp_error( $res ) ) {
			return array( 'id' => $id, 'status' => 'error', 'msg' => $res->get_error_message() );
		}
		$still = $this->missing_sizes( $id );
		$done  = array_diff( $names, $still );
		$l     = self::labels();
		$fmt   = function ( $n ) use ( $l ) {
			return $l[ $n ] ?? $n;
		};
		return array(
			'id'     => $id,
			'status' => $still ? 'error' : 'ok',
			'msg'    => ( $done ? __( 'ergänzt: ', 'wp-webp-konverter' ) . implode( ', ', array_map( $fmt, $done ) ) : '' ) . ( $still ? __( ' – fehlt weiter: ', 'wp-webp-konverter' ) . implode( ', ', array_map( $fmt, $still ) ) : '' ),
		);
	}

	private function is_alias( $id ) {
		return '' !== (string) get_post_meta( $id, Royals_WebP_Converter::META_ALIAS, true );
	}
}
