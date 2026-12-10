<?php
/**
 * Doppelte Bilder finden und zu einem Eintrag zusammenfuehren (Medien › Duplikate).
 *
 * Erkennen: identische Datei (MD5) oder gleiches Motiv bei gleichem Seitenverhaeltnis (Differenz-Hash, 64 Bit,
 * plus mittlere Farbe), auch in anderer Pixelgroesse. Zuschnitte eines Motivs bleiben getrennt.
 *
 * Zusammenfuehren (Kopie D -> behaltener Eintrag K):
 *  - Bild-Adressen von D (Original + jede Groesse) zeigen auf die passende Datei von K (Inhalte, Metadaten, Optionen).
 *  - Bild-IDs von D werden auf K umgestellt: Beitragsbilder, Theme-Felder, Theme-Einstellungen, Website-Icon,
 *    Bild-Bloecke (wp-image-, "id", mediaId, imgId, logoId, Galerie-IDs).
 *  - D wird ein unsichtbarer Verweis ("Alias") auf K: Datei und Metadaten von K, in der Mediathek ausgeblendet.
 *    Was oben nicht erfasst ist (z. B. Widgets, fremde Plugin-Felder), zeigt so weiterhin ein Bild.
 *  - Dateien von D wandern in den Sicherungsordner. Jede Aenderung wird protokolliert und laesst sich zuruecknehmen.
 *  - Sperren: Loeschen eines Alias loescht nie Dateien von K; K laesst sich nicht loeschen, solange Aliase bestehen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Royals_WebP_Duplicates {

	const PAGE         = 'royals-duplikate';
	const META_FP      = '_royals_fp';
	const META_ALIASES = '_royals_aliases';
	const META_LOG     = '_royals_merge_log';
	const OPT_GROUPS   = 'royals_webp_dupes';
	const OPT_IGNORE   = 'royals_webp_dupes_ignore';
	const FP_VERSION   = 3;
	const BACKUP_SUB   = 'duplikate';

	/** Vorfilter: hoechstens so viele abweichende Bits (von 64) im Differenz-Hash. */
	const HAMMING = 8;
	/** Feinvergleich 32×32 Graustufen: Pixel mit mehr als PIXEL_DIFF Stufen Abstand zaehlen als abweichend ... */
	const PIXEL_DIFF = 24;
	/** ... davon duerfen hoechstens so viele (von 1024) abweichen, und der mittlere Abstand hoechstens MEAN_DIFF sein. */
	const PIXEL_MAX  = 12;
	const MEAN_DIFF  = 5;
	/** Bestaetigung auf 128 px Breite in 16×16-Kacheln: keine Kachel darf im Mittel mehr als so viele Stufen abweichen
	 * (ein anderer Buchstabe oder ein anderes Logo faellt so auf, Umrechnungsrauschen nicht). */
	const BLOCK_MAX  = 6;
	/** Hoechster Abstand der mittleren Farbe (RGB, 0–441). */
	const COLOR = 18;
	/** Hoechste relative Abweichung des Seitenverhaeltnisses. */
	const ASPECT = 0.02;

	/** Postmeta-Schluessel mit Bild-IDs (exakt). */
	const ID_META_KEYS = array( '_thumbnail_id', 'banner_image', 'feature_image', 'custom_banner_image', '_yoast_wpseo_twitter-image-id', '_yoast_wpseo_opengraph-image-id' );
	/** Postmeta-/Termmeta-Schluessel mit Bild-IDs (Muster, z. B. ACF-Wiederholfelder "coaching_staff_info_0_staff_image"). */
	const ID_META_PATTERN = '/(^|_)(image|logo|img|photo|bild|thumbnail_id|image_id)$/i';
	/** Block-Attribute mit Bild-IDs; "id" nur in Medien-Bloecken. */
	const BLOCK_ID_KEYS    = array( 'mediaId', 'imgId', 'logoId', 'imageId' );
	const BLOCK_MEDIA_ONLY = array( 'image', 'cover', 'file', 'video', 'audio' );

	/** @var self */
	private static $instance;

	/** @var Royals_WebP_Converter */
	private $conv;

	/** @var string[] Absolute Pfade, die beim Loeschen eines Alias nicht entfernt werden duerfen. */
	private $protect = array();

	/** @var bool */
	private $syncing = false;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self( Royals_WebP_Converter::instance() );
		}
		return self::$instance;
	}

	private function __construct( Royals_WebP_Converter $conv ) {
		$this->conv = $conv;
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'wp_ajax_royals_dupes_scan', array( $this, 'ajax_scan' ) );
		add_action( 'wp_ajax_royals_dupes_merge', array( $this, 'ajax_merge' ) );
		add_action( 'wp_ajax_royals_dupes_ignore', array( $this, 'ajax_ignore' ) );
		add_action( 'wp_ajax_royals_dupes_undo', array( $this, 'ajax_undo' ) );

		// Aliase in Mediathek (Raster, Liste), Medien-Dialog und REST-Medienliste ausblenden.
		add_filter( 'ajax_query_attachments_args', array( $this, 'hide_in_ajax' ), 20 );
		add_action( 'pre_get_posts', array( $this, 'hide_in_list' ), 20 );
		add_filter( 'rest_attachment_query', array( $this, 'hide_in_rest' ), 20, 2 );

		// Sperren und Abgleich.
		add_filter( 'pre_delete_attachment', array( $this, 'guard_keeper_delete' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'protect_keeper_files' ), 1 );
		add_filter( 'wp_delete_file', array( $this, 'filter_delete_file' ), 1 );
		add_action( 'deleted_post', array( $this, 'forget_alias' ), 10, 2 );
		add_action( 'updated_post_meta', array( $this, 'sync_meta' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'sync_meta' ), 10, 4 );
		add_action( 'attachment_updated', array( $this, 'sync_mime' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'notice_field' ), 30, 2 );
	}

	/* ------------------------------------------------------------------ Fingerabdruck */

	/**
	 * Fingerabdruck eines Bildes: { md5, w, h, d (dHash hex), g (32×32 Graustufen, base64), c [r,g,b], f (einfarbig),
	 * a (hat transparente Flaechen), file, v }.
	 *
	 * @return array|null
	 */
	public function fingerprint( $id ) {
		$file = get_attached_file( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return null;
		}
		$meta = wp_get_attachment_metadata( $id );
		$w    = (int) ( $meta['width'] ?? 0 );
		$h    = (int) ( $meta['height'] ?? 0 );
		if ( ! $w || ! $h ) {
			$size = wp_getimagesize( $file );
			$w    = (int) ( $size[0] ?? 0 );
			$h    = (int) ( $size[1] ?? 0 );
		}
		$fp = array(
			// nosemgrep: php.lang.security.weak-crypto.weak-crypto -- md5 nur als Cache-Schlüssel/Datei-Fingerabdruck, nicht für Sicherheit
			'md5'  => (string) md5_file( $file ),
			'w'    => $w,
			'h'    => $h,
			'd'    => '',
			'g'    => '',
			'c'    => array( 0, 0, 0 ),
			'f'    => 1,
			'a'    => 0,
			'file' => (string) get_post_meta( $id, '_wp_attached_file', true ),
			'v'    => self::FP_VERSION,
		);
		$src = $this->hash_source( $file, $meta, $w, $h );
		$im  = $src ? @imagecreatefromstring( (string) file_get_contents( $src ) ) : false; // phpcs:ignore
		if ( ! $im ) {
			return $fp;
		}
		// Transparente Flaechen auf Weiss legen, damit Logos mit/ohne Hintergrund gleich aussehen.
		$t = imagecreatetruecolor( 9, 8 );
		imagefill( $t, 0, 0, imagecolorallocate( $t, 255, 255, 255 ) );
		imagealphablending( $t, true );
		imagecopyresampled( $t, $im, 0, 0, 0, 0, 9, 8, imagesx( $im ), imagesy( $im ) );
		$g = array();
		for ( $y = 0; $y < 8; $y++ ) {
			for ( $x = 0; $x < 9; $x++ ) {
				$px            = imagecolorat( $t, $x, $y );
				$g[ $y ][ $x ] = 0.299 * ( ( $px >> 16 ) & 255 ) + 0.587 * ( ( $px >> 8 ) & 255 ) + 0.114 * ( $px & 255 );
			}
		}
		$hi = 0;
		$lo = 0;
		$n  = 0;
		for ( $y = 0; $y < 8; $y++ ) {
			for ( $x = 0; $x < 8; $x++ ) {
				$bit = $g[ $y ][ $x ] > $g[ $y ][ $x + 1 ] ? 1 : 0;
				if ( $n < 32 ) {
					$hi = ( $hi << 1 ) | $bit;
				} else {
					$lo = ( $lo << 1 ) | $bit;
				}
				$n++;
			}
		}
		$flat = array_merge( ...$g );
		$mean = array_sum( $flat ) / count( $flat );
		$var  = 0;
		foreach ( $flat as $v ) {
			$var += ( $v - $mean ) ** 2;
		}
		$one = imagecreatetruecolor( 1, 1 );
		imagefill( $one, 0, 0, imagecolorallocate( $one, 255, 255, 255 ) );
		imagealphablending( $one, true );
		imagecopyresampled( $one, $im, 0, 0, 0, 0, 1, 1, imagesx( $im ), imagesy( $im ) );
		$px = imagecolorat( $one, 0, 0 );
		// 32×32 Graustufen fuer den Feinvergleich.
		$t32 = imagecreatetruecolor( 32, 32 );
		imagefill( $t32, 0, 0, imagecolorallocate( $t32, 255, 255, 255 ) );
		imagealphablending( $t32, true );
		imagecopyresampled( $t32, $im, 0, 0, 0, 0, 32, 32, imagesx( $im ), imagesy( $im ) );
		$gray = '';
		for ( $y = 0; $y < 32; $y++ ) {
			for ( $x = 0; $x < 32; $x++ ) {
				$c     = imagecolorat( $t32, $x, $y );
				$gray .= chr( (int) round( 0.299 * ( ( $c >> 16 ) & 255 ) + 0.587 * ( ( $c >> 8 ) & 255 ) + 0.114 * ( $c & 255 ) ) );
			}
		}

		// Transparenz: Logo mit und ohne Hintergrund sind verschiedene Dateien.
		$ta = imagecreatetruecolor( 32, 32 );
		imagealphablending( $ta, false );
		imagesavealpha( $ta, true );
		imagefill( $ta, 0, 0, imagecolorallocatealpha( $ta, 0, 0, 0, 127 ) );
		imagecopyresampled( $ta, $im, 0, 0, 0, 0, 32, 32, imagesx( $im ), imagesy( $im ) );
		$alpha = 0;
		for ( $y = 0; $y < 32 && ! $alpha; $y++ ) {
			for ( $x = 0; $x < 32; $x++ ) {
				if ( ( ( imagecolorat( $ta, $x, $y ) >> 24 ) & 127 ) > 40 ) {
					$alpha = 1;
					break;
				}
			}
		}

		$fp['d'] = sprintf( '%08x%08x', $hi, $lo );
		$fp['g'] = base64_encode( $gray );
		$fp['a'] = $alpha;
		$fp['c'] = array( ( $px >> 16 ) & 255, ( $px >> 8 ) & 255, $px & 255 );
		$fp['f'] = sqrt( $var / count( $flat ) ) < 8 ? 1 : 0;
		return $fp;
	}

	/** Kleinste unbeschnittene Groesse ab $min px als Quelle (schnell), sonst das Original. */
	private function hash_source( $file, $meta, $w, $h, $min = 64 ) {
		$best = $file;
		$bw   = PHP_INT_MAX;
		if ( $w && $h && ! empty( $meta['sizes'] ) ) {
			foreach ( (array) $meta['sizes'] as $sz ) {
				$sw = (int) ( $sz['width'] ?? 0 );
				$sh = (int) ( $sz['height'] ?? 0 );
				if ( $sw < $min || ! $sh || abs( ( $sw / $sh ) - ( $w / $h ) ) > 0.02 * ( $w / $h ) || $sw >= $bw ) {
					continue;
				}
				$path = dirname( $file ) . '/' . $sz['file'];
				if ( file_exists( $path ) ) {
					$best = $path;
					$bw   = $sw;
				}
			}
		}
		return $best;
	}

	/** Bild-Anhaenge ohne (aktuellen) Fingerabdruck. */
	private function ids_without_fp( $limit ) {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} fp ON fp.post_id = p.ID AND fp.meta_key = %s
					LEFT JOIN {$wpdb->postmeta} al ON al.post_id = p.ID AND al.meta_key = %s
					WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png','image/gif','image/webp')
					AND ( fp.meta_id IS NULL OR fp.meta_value NOT LIKE %s ) AND al.meta_id IS NULL ORDER BY p.ID DESC LIMIT %d",
					self::META_FP,
					Royals_WebP_Converter::META_ALIAS,
					'%' . $GLOBALS['wpdb']->esc_like( 's:1:"v";i:' . self::FP_VERSION . ';' ) . '%',
					$limit
				)
			)
		);
	}

	private function count_images() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} al ON al.post_id = p.ID AND al.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png','image/gif','image/webp') AND al.meta_id IS NULL", Royals_WebP_Converter::META_ALIAS ) );
	}

	/** Fingerabdruecke fuer bis zu $limit Bilder berechnen. Rueckgabe: Anzahl bearbeitet. */
	public function fingerprint_batch( $limit ) {
		$ids = $this->ids_without_fp( $limit );
		foreach ( $ids as $id ) {
			$fp = $this->fingerprint( $id );
			update_post_meta( $id, self::META_FP, $fp ? $fp : array( 'v' => self::FP_VERSION, 'missing' => 1 ) );
		}
		return count( $ids );
	}

	/* ------------------------------------------------------------------ Gruppen bilden */

	private static function popcount( $x ) {
		$c = 0;
		while ( $x ) {
			$x &= $x - 1;
			$c++;
		}
		return $c;
	}

	private static function hamming( $a, $b ) {
		return self::popcount( hexdec( substr( $a, 0, 8 ) ) ^ hexdec( substr( $b, 0, 8 ) ) ) + self::popcount( hexdec( substr( $a, 8, 8 ) ) ^ hexdec( substr( $b, 8, 8 ) ) );
	}

	private static function pair_key( $a, $b ) {
		return min( $a, $b ) . '-' . max( $a, $b );
	}

	/** Gleiches Motiv? Feinvergleich der 32×32-Graustufenbilder (Vorfilter Seitenverhaeltnis/Hash/Farbe vorher). */
	private static function same_picture( array $a, array $b ) {
		if ( $a['md5'] === $b['md5'] ) {
			return true;
		}
		if ( ! empty( $a['f'] ) || ! empty( $b['f'] ) || empty( $a['g'] ) || empty( $b['g'] ) ) {
			return false; // Einfarbige Flaechen nur bei identischer Datei.
		}
		if ( (int) ( $a['a'] ?? 0 ) !== (int) ( $b['a'] ?? 0 ) ) {
			return false;
		}
		$ra = $a['w'] / $a['h'];
		$rb = $b['w'] / $b['h'];
		if ( abs( $ra - $rb ) > self::ASPECT * max( $ra, $rb ) || self::hamming( $a['d'], $b['d'] ) > self::HAMMING ) {
			return false;
		}
		$dc = sqrt( ( $a['c'][0] - $b['c'][0] ) ** 2 + ( $a['c'][1] - $b['c'][1] ) ** 2 + ( $a['c'][2] - $b['c'][2] ) ** 2 );
		if ( $dc > self::COLOR ) {
			return false;
		}
		$ga  = base64_decode( $a['g'] ); // phpcs:ignore
		$gb  = base64_decode( $b['g'] ); // phpcs:ignore
		$off = 0;
		$sum = 0;
		for ( $i = 0, $n = min( strlen( $ga ), strlen( $gb ) ); $i < $n; $i++ ) {
			$d    = abs( ord( $ga[ $i ] ) - ord( $gb[ $i ] ) );
			$sum += $d;
			if ( $d > self::PIXEL_DIFF && ++$off > self::PIXEL_MAX ) {
				return false;
			}
		}
		return $n && ( $sum / $n ) <= self::MEAN_DIFF;
	}

	/** @var array<string,string> Graustufen-Cache fuer confirm(): "id-w-h" => Bytes. */
	private $gray_cache = array();

	/** Graustufen eines Bildes in w×h (Transparenz auf Hintergrund $bg: 255 = weiss, 0 = schwarz), als Byte-String. */
	private function gray( $id, $w, $h, $bg = 255 ) {
		$key = $id . '-' . $w . '-' . $h . '-' . $bg;
		if ( isset( $this->gray_cache[ $key ] ) ) {
			return $this->gray_cache[ $key ];
		}
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$src  = $file ? $this->hash_source( $file, $meta, (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ), 256 ) : '';
		$im   = $src && file_exists( $src ) ? @imagecreatefromstring( (string) file_get_contents( $src ) ) : false; // phpcs:ignore
		$out  = '';
		if ( $im ) {
			$t = imagecreatetruecolor( $w, $h );
			imagefill( $t, 0, 0, imagecolorallocate( $t, $bg, $bg, $bg ) );
			imagealphablending( $t, true );
			imagecopyresampled( $t, $im, 0, 0, 0, 0, $w, $h, imagesx( $im ), imagesy( $im ) );
			for ( $y = 0; $y < $h; $y++ ) {
				for ( $x = 0; $x < $w; $x++ ) {
					$c    = imagecolorat( $t, $x, $y );
					$out .= chr( (int) round( 0.299 * ( ( $c >> 16 ) & 255 ) + 0.587 * ( ( $c >> 8 ) & 255 ) + 0.114 * ( $c & 255 ) ) );
				}
			}
		}
		if ( count( $this->gray_cache ) > 400 ) {
			$this->gray_cache = array();
		}
		$this->gray_cache[ $key ] = $out;
		return $out;
	}

	/**
	 * Feinbestaetigung zweier Kandidaten in Kacheln (siehe BLOCK_MAX). Identische Dateien brauchen sie nicht.
	 * Bilder mit Transparenz zusaetzlich auf Schwarz: weisse Schrift auf transparentem Grund ("A-JUGEND") oder ein
	 * weisser Kasten hinter dem Logo waeren auf Weiss unsichtbar.
	 */
	private function confirm( $a, $b, array $items ) {
		if ( $items[ $a ]['md5'] === $items[ $b ]['md5'] ) {
			return true;
		}
		if ( ! $this->confirm_on( $a, $b, $items, 255 ) ) {
			return false;
		}
		return empty( $items[ $a ]['a'] ) || $this->confirm_on( $a, $b, $items, 0 );
	}

	private function confirm_on( $a, $b, array $items, $bg ) {
		$w  = 128;
		$h  = max( 16, (int) round( 128 * $items[ $a ]['h'] / $items[ $a ]['w'] ) );
		$ga = $this->gray( $a, $w, $h, $bg );
		$gb = $this->gray( $b, $w, $h, $bg );
		if ( strlen( $ga ) !== $w * $h || strlen( $gb ) !== $w * $h ) {
			return false;
		}
		for ( $by = 0; $by < $h; $by += 16 ) {
			for ( $bx = 0; $bx < $w; $bx += 16 ) {
				$sum = 0;
				$n   = 0;
				for ( $y = $by, $ye = min( $h, $by + 16 ); $y < $ye; $y++ ) {
					for ( $x = $bx; $x < $bx + 16; $x++ ) {
						$i    = $y * $w + $x;
						$sum += abs( ord( $ga[ $i ] ) - ord( $gb[ $i ] ) );
						$n++;
					}
				}
				if ( $n && $sum / $n > self::BLOCK_MAX ) {
					return false;
				}
			}
		}
		return true;
	}

	/** Alle Fingerabdruecke vergleichen und die Gruppen speichern. */
	public function build_groups() {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT fp.post_id, fp.meta_value FROM {$wpdb->postmeta} fp JOIN {$wpdb->posts} p ON p.ID = fp.post_id LEFT JOIN {$wpdb->postmeta} al ON al.post_id = p.ID AND al.meta_key = %s WHERE fp.meta_key = %s AND p.post_type = 'attachment' AND al.meta_id IS NULL", Royals_WebP_Converter::META_ALIAS, self::META_FP ) );
		$items = array();
		foreach ( $rows as $r ) {
			$fp = maybe_unserialize( $r->meta_value );
			if ( is_array( $fp ) && ! empty( $fp['md5'] ) && ! empty( $fp['w'] ) && ! empty( $fp['h'] ) ) {
				$items[ (int) $r->post_id ] = $fp;
			}
		}
		$ignore = array_flip( (array) get_option( self::OPT_IGNORE, array() ) );
		$parent = array();
		foreach ( array_keys( $items ) as $id ) {
			$parent[ $id ] = $id;
		}
		$find  = function ( $x ) use ( &$parent, &$find ) {
			if ( $parent[ $x ] === $x ) {
				return $x;
			}
			$parent[ $x ] = $find( $parent[ $x ] );
			return $parent[ $x ];
		};
		$union = function ( $a, $b ) use ( &$parent, $find, $ignore ) {
			if ( isset( $ignore[ self::pair_key( $a, $b ) ] ) ) {
				return;
			}
			$ra = $find( $a );
			$rb = $find( $b );
			if ( $ra !== $rb ) {
				$parent[ $ra ] = $rb;
			}
		};
		// Identische Dateien.
		$by_md5 = array();
		foreach ( $items as $id => $fp ) {
			$by_md5[ $fp['md5'] ][] = $id;
		}
		foreach ( $by_md5 as $ids ) {
			for ( $i = 1, $n = count( $ids ); $i < $n; $i++ ) {
				$union( $ids[0], $ids[ $i ] );
			}
		}
		// Gleiches Motiv: nach Seitenverhaeltnis sortieren, nur Nachbarn im Toleranzfenster vergleichen.
		$sim = array();
		foreach ( $items as $id => $fp ) {
			if ( empty( $fp['f'] ) && ! empty( $fp['g'] ) ) {
				$sim[] = array( $id, $fp['w'] / $fp['h'] );
			}
		}
		usort( $sim, function ( $a, $b ) { return $a[1] <=> $b[1]; } );
		for ( $i = 0, $n = count( $sim ); $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n && $sim[ $j ][1] <= $sim[ $i ][1] * ( 1 + self::ASPECT ); $j++ ) {
				if ( self::same_picture( $items[ $sim[ $i ][0] ], $items[ $sim[ $j ][0] ] ) && $this->confirm( $sim[ $i ][0], $sim[ $j ][0], $items ) ) {
					$union( $sim[ $i ][0], $sim[ $j ][0] );
				}
			}
		}
		$comp = array();
		foreach ( array_keys( $parent ) as $id ) {
			$comp[ $find( $id ) ][] = $id;
		}
		$groups = array();
		foreach ( $comp as $ids ) {
			if ( count( $ids ) < 2 ) {
				continue;
			}
			// Keine Ketten (A~B~C mit A≁C): jedes Mitglied muss direkt zum groessten Bild der Gruppe passen.
			usort( $ids, function ( $a, $b ) use ( $items ) { return ( $items[ $b ]['w'] * $items[ $b ]['h'] ) <=> ( $items[ $a ]['w'] * $items[ $a ]['h'] ); } );
			$anchor = $ids[0];
			$ids    = array_values( array_filter( $ids, function ( $id ) use ( $anchor, $items, $ignore ) { return $id === $anchor || ( ! isset( $ignore[ self::pair_key( $id, $anchor ) ] ) && self::same_picture( $items[ $anchor ], $items[ $id ] ) && $this->confirm( $anchor, $id, $items ) ); } ) );
			if ( count( $ids ) < 2 ) {
				continue;
			}
			sort( $ids );
			$md5s     = array_unique( array_map( function ( $id ) use ( $items ) { return $items[ $id ]['md5']; }, $ids ) );
			$groups[] = array(
				'ids'  => $ids,
				'type' => 1 === count( $md5s ) ? 'exact' : 'similar',
			);
		}
		usort(
			$groups,
			function ( $a, $b ) {
				return array( 'similar' === $a['type'], -count( $a['ids'] ), $a['ids'][0] ) <=> array( 'similar' === $b['type'], -count( $b['ids'] ), $b['ids'][0] );
			}
		);
		$data = array(
			'time'    => time(),
			'scanned' => count( $items ),
			'groups'  => $groups,
		);
		update_option( self::OPT_GROUPS, $data, false );
		return $data;
	}

	/** Gespeicherte Gruppen ohne inzwischen zusammengefuehrte oder geloeschte Eintraege. */
	public function groups() {
		$data = get_option( self::OPT_GROUPS, array() );
		if ( empty( $data['groups'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $data['groups'] as $g ) {
			$ids = array_values(
				array_filter(
					$g['ids'],
					function ( $id ) {
						return 'attachment' === get_post_type( $id ) && ! $this->is_alias( $id );
					}
				)
			);
			if ( count( $ids ) > 1 ) {
				$out[] = array( 'ids' => $ids, 'type' => $g['type'] );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Verwendung */

	/** Wie oft wird das Bild verwendet? (Felder mit ID + Inhalte mit ID oder Dateiname.) */
	public function usage( $id ) {
		global $wpdb;
		$cache = wp_cache_get( 'usage-' . $id, 'royals_dupes' );
		if ( false !== $cache ) {
			return $cache;
		}
		$meta = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->postmeta} WHERE meta_value = %s", (string) $id ) ) as $key ) {
			if ( self::is_id_meta_key( $key ) ) {
				$meta++;
			}
		}
		$rel     = (string) get_post_meta( $id, '_wp_attached_file', true );
		$stem    = preg_replace( '/(-scaled)?\.[a-z0-9]+$/i', '', basename( $rel ) );
		$pattern = '(wp-image-|"(id|mediaId|imgId|logoId|imageId)":)' . (int) $id . '([^0-9]|$)';
		if ( '' !== $stem ) {
			$pattern .= '|/' . preg_replace( '/([.\\\\+*?\[^\]$(){}=!<>|:#-])/', '\\\\$1', $stem ) . '(-scaled)?(-[0-9]+x[0-9]+)?\\.(webp|jpe?g|png|gif)';
		}
		$content = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND post_status NOT IN ('trash','auto-draft') AND post_content REGEXP %s", $pattern ) );
		$total   = $meta + $content;
		wp_cache_set( 'usage-' . $id, $total, 'royals_dupes', 300 );
		return $total;
	}

	public static function is_id_meta_key( $key ) {
		return in_array( $key, self::ID_META_KEYS, true ) || (bool) preg_match( self::ID_META_PATTERN, (string) $key );
	}

	/** Vorschlag, welcher Eintrag bleibt: groesste Flaeche, dann meiste Verwendung, dann aeltester. */
	public function suggest_keep( array $ids ) {
		$best = null;
		$key  = null;
		foreach ( $ids as $id ) {
			$m = wp_get_attachment_metadata( $id );
			$k = array( (int) ( $m['width'] ?? 0 ) * (int) ( $m['height'] ?? 0 ), $this->usage( $id ), -$id );
			if ( null === $key || $k > $key ) {
				$key  = $k;
				$best = $id;
			}
		}
		return (int) $best;
	}

	/* ------------------------------------------------------------------ Zusammenfuehren */

	public function is_alias( $id ) {
		return '' !== (string) get_post_meta( $id, Royals_WebP_Converter::META_ALIAS, true );
	}

	/** Relative Pfade aller Dateien eines Anhangs: [ 'full' => rel, 'original' => rel, <groesse> => rel ]. */
	private function files_of( $rel, $meta ) {
		$dir = trailingslashit( dirname( $rel ) );
		$out = array( 'full' => $rel );
		if ( ! empty( $meta['original_image'] ) ) {
			$out['original'] = $dir . $meta['original_image'];
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $sz ) {
			if ( ! empty( $sz['file'] ) ) {
				$out[ $name ] = $dir . $sz['file'];
			}
		}
		return $out;
	}

	/**
	 * Adress-Zuordnung D -> K: gleiche Groesse, wenn K sie im selben Seitenverhaeltnis hat, sonst die kleinste Datei
	 * von K, die mindestens so breit ist und dasselbe Seitenverhaeltnis hat, sonst Ks Original.
	 */
	private function url_map( $d_rel, $d_meta, $k_rel, $k_meta ) {
		$k_dir   = trailingslashit( dirname( $k_rel ) );
		$targets = array(
			'full' => array( 'rel' => $k_rel, 'w' => (int) ( $k_meta['width'] ?? 0 ), 'h' => (int) ( $k_meta['height'] ?? 0 ) ),
		);
		foreach ( (array) ( $k_meta['sizes'] ?? array() ) as $name => $sz ) {
			if ( ! empty( $sz['file'] ) ) {
				$targets[ $name ] = array( 'rel' => $k_dir . $sz['file'], 'w' => (int) $sz['width'], 'h' => (int) $sz['height'] );
			}
		}
		$ratio = function ( $w, $h ) {
			return $h ? $w / $h : 0;
		};
		$pick  = function ( $name, $w, $h ) use ( $targets, $ratio ) {
			$r = $ratio( $w, $h );
			if ( isset( $targets[ $name ] ) && $r && abs( $ratio( $targets[ $name ]['w'], $targets[ $name ]['h'] ) - $r ) <= 0.03 * $r ) {
				return $targets[ $name ]['rel'];
			}
			$best = null;
			foreach ( $targets as $t ) {
				if ( $t['w'] >= $w && $r && abs( $ratio( $t['w'], $t['h'] ) - $r ) <= 0.03 * $r && ( null === $best || $t['w'] < $best['w'] ) ) {
					$best = $t;
				}
			}
			return $best ? $best['rel'] : $targets['full']['rel'];
		};
		$d_dir = trailingslashit( dirname( $d_rel ) );
		$map   = array( $d_rel => $k_rel );
		if ( ! empty( $d_meta['original_image'] ) ) {
			$map[ $d_dir . $d_meta['original_image'] ] = $k_rel;
		}
		foreach ( (array) ( $d_meta['sizes'] ?? array() ) as $name => $sz ) {
			if ( ! empty( $sz['file'] ) ) {
				$map[ $d_dir . $sz['file'] ] = $pick( $name, (int) $sz['width'], (int) $sz['height'] );
			}
		}
		return $map;
	}

	/** Bild-IDs D -> K in einem Beitragsinhalt. */
	public static function rewrite_ids( $content, $d, $k ) {
		$d       = (int) $d;
		$k       = (int) $k;
		$content = preg_replace( '/\bwp-image-' . $d . '(?!\d)/', 'wp-image-' . $k, $content );
		$content = preg_replace( '/(\sdata-id=")' . $d . '(")/', '${1}' . $k . '${2}', $content );
		$content = preg_replace_callback(
			'/<!--\s+wp:([a-z0-9\/-]+)\s+(\{.*?\})\s+(\/?)-->/s',
			function ( $m ) use ( $d, $k ) {
				$keys = self::BLOCK_ID_KEYS;
				if ( in_array( $m[1], self::BLOCK_MEDIA_ONLY, true ) ) {
					$keys[] = 'id';
				}
				$json = preg_replace( '/("(?:' . implode( '|', $keys ) . ')":)' . $d . '(?!\d)/', '${1}' . $k, $m[2] );
				$json = preg_replace_callback(
					'/("ids":\[)([0-9,\s]*)(\])/',
					function ( $x ) use ( $d, $k ) {
						$ids = array_map(
							function ( $v ) use ( $d, $k ) {
								return (int) $v === $d ? $k : (int) $v;
							},
							array_filter( array_map( 'trim', explode( ',', $x[2] ) ), 'strlen' )
						);
						return $x[1] . implode( ',', $ids ) . $x[3];
					},
					$json
				);
				return $json === $m[2] ? $m[0] : str_replace( $m[2], $json, $m[0] );
			},
			$content
		);
		$content = preg_replace_callback(
			'/(\[gallery[^\]]*\sids=")([0-9,\s]+)(")/',
			function ( $x ) use ( $d, $k ) {
				return $x[1] . implode( ',', array_map( function ( $v ) use ( $d, $k ) { return (int) $v === $d ? $k : (int) $v; }, array_filter( array_map( 'trim', explode( ',', $x[2] ) ), 'strlen' ) ) ) . $x[3];
			},
			$content
		);
		return $content;
	}

	/** Alle bekannten Stellen mit der Bild-ID D auf K umstellen. Aenderungen werden protokolliert. */
	private function replace_ids( $d, $k, array &$changes ) {
		global $wpdb;
		$count = 0;
		// Inhalte (ohne Revisionen: das sind Altstaende, sie zeigen ueber den Alias weiter ein Bild).
		$re   = '(wp-image-|data-id="|"(id|mediaId|imgId|logoId|imageId)":|"ids":\\[[0-9, ]*|ids="[0-9, ]*)' . (int) $d . '([^0-9]|$)';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND post_content REGEXP %s", $re ) );
		foreach ( $rows as $r ) {
			$new = self::rewrite_ids( $r->post_content, $d, $k );
			if ( $new !== $r->post_content ) {
				$changes[] = array( 't' => 'posts', 'pk' => 'ID', 'id' => (int) $r->ID, 'col' => 'post_content', 'old' => $r->post_content, 'new' => $new );
				$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $r->ID ) );
				clean_post_cache( $r->ID );
				$count++;
			}
		}
		// Felder mit der ID als Wert.
		foreach ( array( 'postmeta' => 'post_id', 'termmeta' => 'term_id' ) as $logical => $obj ) {
			$table = $wpdb->$logical;
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, {$obj} AS obj, meta_key FROM {$table} WHERE meta_value = %s", (string) $d ) ) as $r ) { // phpcs:ignore
				if ( ! self::is_id_meta_key( $r->meta_key ) || (int) $r->obj === (int) $d ) {
					continue;
				}
				$changes[] = array( 't' => $logical, 'pk' => 'meta_id', 'id' => (int) $r->meta_id, 'col' => 'meta_value', 'old' => (string) $d, 'new' => (string) $k );
				$wpdb->update( $table, array( 'meta_value' => (string) $k ), array( 'meta_id' => $r->meta_id ) );
				if ( 'postmeta' === $logical ) {
					wp_cache_delete( (int) $r->obj, 'post_meta' );
				} else {
					wp_cache_delete( (int) $r->obj, 'term_meta' );
				}
				$count++;
			}
		}
		// Theme-Einstellungen (Logo, Slider, ...) und Website-Icon.
		foreach ( $wpdb->get_results( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'theme\\_mods\\_%' OR option_name = 'site_icon'" ) as $r ) {
			if ( 'site_icon' === $r->option_name ) {
				$new = (string) (int) $r->option_value === (string) $d ? (string) $k : $r->option_value;
			} else {
				$mods = maybe_unserialize( $r->option_value );
				if ( ! is_array( $mods ) ) {
					continue;
				}
				foreach ( $mods as $key => $val ) {
					if ( is_scalar( $val ) && (string) $val === (string) $d && ( 'custom_logo' === $key || preg_match( '/(image|logo|icon|img|bild)$/i', (string) $key ) ) ) {
						$mods[ $key ] = is_int( $val ) ? $k : (string) $k;
					}
				}
				$new = maybe_serialize( $mods );
			}
			if ( $new !== $r->option_value ) {
				$changes[] = array( 't' => 'options', 'pk' => 'option_id', 'id' => (int) $r->option_id, 'col' => 'option_value', 'old' => $r->option_value, 'new' => $new );
				$wpdb->update( $wpdb->options, array( 'option_value' => $new ), array( 'option_id' => $r->option_id ) );
				wp_cache_delete( $r->option_name, 'options' );
				$count++;
			}
		}
		wp_cache_delete( 'alloptions', 'options' );
		// Yoast SEO: Bild-IDs der Social-Media-Vorschau.
		$yt = Royals_WebP_Converter::table( 'yoast_indexable' );
		if ( $yt ) {
			foreach ( array( 'open_graph_image_id', 'twitter_image_id' ) as $col ) {
				foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$yt} WHERE {$col} = %d", $d ) ) as $rid ) { // phpcs:ignore
					$changes[] = array( 't' => 'yoast_indexable', 'pk' => 'id', 'id' => (int) $rid, 'col' => $col, 'old' => (string) $d, 'new' => (string) $k );
					$wpdb->update( $yt, array( $col => $k ), array( 'id' => $rid ) );
					$count++;
				}
			}
		}
		return $count;
	}

	/**
	 * Kopie $dup in $keep aufgehen lassen.
	 *
	 * @return array { status, msg }
	 */
	public function merge( $keep, $dup ) {
		global $wpdb;
		$keep = (int) $keep;
		$dup  = (int) $dup;
		$res  = array( 'id' => $dup, 'keep' => $keep, 'status' => 'error', 'msg' => '' );
		if ( $keep === $dup || 'attachment' !== get_post_type( $keep ) || 'attachment' !== get_post_type( $dup ) || ! wp_attachment_is_image( $keep ) || ! wp_attachment_is_image( $dup ) ) {
			$res['msg'] = 'ungültige Auswahl';
			return $res;
		}
		if ( $this->is_alias( $keep ) || $this->is_alias( $dup ) ) {
			$res['msg'] = 'bereits zusammengeführt';
			return $res;
		}
		if ( get_post_meta( $dup, self::META_ALIASES, true ) ) {
			$res['msg'] = 'die Kopie ist selbst Ziel einer Zusammenführung – zuerst dort zurücknehmen';
			return $res;
		}
		$up     = wp_get_upload_dir();
		$d_rel  = (string) get_post_meta( $dup, '_wp_attached_file', true );
		$k_rel  = (string) get_post_meta( $keep, '_wp_attached_file', true );
		$d_meta = wp_get_attachment_metadata( $dup );
		$k_meta = wp_get_attachment_metadata( $keep );
		if ( '' === $k_rel || ! file_exists( $up['basedir'] . '/' . $k_rel ) || ! is_array( $k_meta ) ) {
			$res['msg'] = 'Datei des behaltenen Eintrags fehlt';
			return $res;
		}
		$d_meta = is_array( $d_meta ) ? $d_meta : array();

		$changes = array();
		$map     = $this->url_map( $d_rel, $d_meta, $k_rel, $k_meta );
		$urls    = $this->conv->replace_urls( $map, $changes );
		$ids     = $this->replace_ids( $dup, $keep, $changes );

		// Alt-Text uebernehmen, wenn der behaltene Eintrag keinen hat.
		$alt_set = '';
		$d_alt   = trim( (string) get_post_meta( $dup, '_wp_attachment_image_alt', true ) );
		if ( '' !== $d_alt && '' === trim( (string) get_post_meta( $keep, '_wp_attachment_image_alt', true ) ) ) {
			update_post_meta( $keep, '_wp_attachment_image_alt', $d_alt );
			$alt_set = $d_alt;
		}

		// Ordner (Royals Medien-Ordner): behaltener Eintrag uebernimmt den Ordner der Kopie, wenn er keinen hat.
		$folder_d = 0;
		$folder_k = 0;
		if ( class_exists( 'RMF_Folders' ) ) {
			$folder_d = (int) RMF_Folders::folder_of( $dup );
			if ( $folder_d && ! RMF_Folders::folder_of( $keep ) ) {
				RMF_Folders::assign( array( $keep ), $folder_d );
				$folder_k = $folder_d;
			}
			if ( $folder_d ) {
				RMF_Folders::assign( array( $dup ), 0 );
			}
		}

		// Dateien der Kopie sichern (nur solche, die kein anderer Anhang nutzt).
		$k_files = array_flip( $this->files_of( $k_rel, $k_meta ) );
		$moved   = array();
		foreach ( array_unique( array_values( $this->files_of( $d_rel, $d_meta ) ) ) as $rel ) {
			if ( isset( $k_files[ $rel ] ) || $this->file_shared( $rel, $dup ) ) {
				continue;
			}
			$src = $up['basedir'] . '/' . $rel;
			$dst = $up['basedir'] . '/' . Royals_WebP_Converter::BACKUP_DIR . '/' . self::BACKUP_SUB . '/' . $rel;
			if ( file_exists( $src ) && wp_mkdir_p( dirname( $dst ) ) && @rename( $src, $dst ) ) { // phpcs:ignore
				$moved[] = $rel;
			}
		}

		// Kopie wird Alias.
		$log = array(
			'keep'     => $keep,
			'time'     => time(),
			'user'     => get_current_user_id(),
			'old_file' => $d_rel,
			'old_meta' => $d_meta,
			'old_mime' => get_post_mime_type( $dup ),
			'moved'    => $moved,
			'map'      => $map,
			'changes'  => $changes,
			'alt_set'  => $alt_set,
			'folder_d' => $folder_d,
			'folder_k' => $folder_k,
		);
		update_post_meta( $dup, self::META_LOG, wp_slash( $log ) );
		update_post_meta( $dup, Royals_WebP_Converter::META_ALIAS, $keep );
		$this->apply_alias( $dup, $keep );
		$aliases   = array_map( 'intval', (array) get_post_meta( $keep, self::META_ALIASES, true ) );
		$aliases[] = $dup;
		update_post_meta( $keep, self::META_ALIASES, array_values( array_unique( array_filter( $aliases ) ) ) );
		delete_post_meta( $dup, self::META_FP );
		wp_cache_flush();

		$res['status'] = 'ok';
		$res['msg']    = sprintf( '→ #%d, %d Adressen und %d ID-Verweise umgestellt, %d Dateien gesichert', $keep, $urls, $ids, count( $moved ) );
		return $res;
	}

	/** Wird die Datei von einem weiteren Anhang genutzt? */
	private function file_shared( $rel, $except ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d", $rel, $except ) );
	}

	/** Alias auf den Stand von K bringen (Datei, Metadaten, Mime-Typ). */
	private function apply_alias( $alias, $keep ) {
		global $wpdb;
		$this->syncing = true;
		update_post_meta( $alias, '_wp_attached_file', (string) get_post_meta( $keep, '_wp_attached_file', true ) );
		update_post_meta( $alias, '_wp_attachment_metadata', wp_get_attachment_metadata( $keep, true ) );
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => get_post_mime_type( $keep ) ), array( 'ID' => $alias ) );
		clean_post_cache( $alias );
		$this->syncing = false;
	}

	/* ------------------------------------------------------------------ Zuruecknehmen */

	/**
	 * Zusammenfuehrung einer Kopie zuruecknehmen.
	 *
	 * @return array { status, msg }
	 */
	public function undo( $dup ) {
		global $wpdb;
		$dup = (int) $dup;
		$log = get_post_meta( $dup, self::META_LOG, true );
		if ( ! is_array( $log ) || empty( $log['keep'] ) ) {
			return array( 'id' => $dup, 'status' => 'skip', 'msg' => 'kein Protokoll' );
		}
		$keep     = (int) $log['keep'];
		$exact    = 0;
		$conflict = 0;
		$touched  = array();
		foreach ( array_reverse( (array) $log['changes'] ) as $ch ) {
			$table = Royals_WebP_Converter::table( (string) $ch['t'] );
			if ( '' === $table ) {
				continue;
			}
			$pk    = preg_replace( '/[^A-Za-z_]/', '', (string) $ch['pk'] );
			$col   = preg_replace( '/[^A-Za-z_]/', '', (string) $ch['col'] );
			if ( '' === $pk || '' === $col ) {
				continue;
			}
			$cur   = $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$table} WHERE {$pk} = %d", $ch['id'] ) ); // phpcs:ignore
			if ( null === $cur ) {
				continue; // Datensatz inzwischen geloescht.
			}
			if ( $cur === $ch['new'] ) {
				$wpdb->update( $table, array( $col => $ch['old'] ), array( $pk => $ch['id'] ) );
				$exact++;
				if ( 'posts' === $ch['t'] ) {
					$touched[] = (int) $ch['id'];
				}
			} else {
				$conflict++; // Seitdem bearbeitet: zeigt weiter auf das behaltene Bild (gleiches Motiv).
			}
		}
		foreach ( array_unique( $touched ) as $pid ) {
			clean_post_cache( $pid );
		}
		if ( '' !== (string) $log['alt_set'] && (string) get_post_meta( $keep, '_wp_attachment_image_alt', true ) === (string) $log['alt_set'] ) {
			delete_post_meta( $keep, '_wp_attachment_image_alt' );
		}
		if ( class_exists( 'RMF_Folders' ) ) {
			if ( ! empty( $log['folder_k'] ) && (int) RMF_Folders::folder_of( $keep ) === (int) $log['folder_k'] ) {
				RMF_Folders::assign( array( $keep ), 0 );
			}
			if ( ! empty( $log['folder_d'] ) && RMF_Folders::exists( (int) $log['folder_d'] ) ) {
				RMF_Folders::assign( array( $dup ), (int) $log['folder_d'] );
			}
		}
		$up      = wp_get_upload_dir();
		$missing = 0;
		foreach ( (array) $log['moved'] as $rel ) {
			$src = $up['basedir'] . '/' . Royals_WebP_Converter::BACKUP_DIR . '/' . self::BACKUP_SUB . '/' . $rel;
			$dst = $up['basedir'] . '/' . $rel;
			if ( file_exists( $src ) && ! file_exists( $dst ) && wp_mkdir_p( dirname( $dst ) ) ) {
				@rename( $src, $dst ); // phpcs:ignore
			} elseif ( ! file_exists( $dst ) ) {
				$missing++;
			}
		}
		$this->syncing = true;
		update_post_meta( $dup, '_wp_attached_file', $log['old_file'] );
		if ( ! empty( $log['old_meta'] ) ) {
			update_post_meta( $dup, '_wp_attachment_metadata', $log['old_meta'] );
		}
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $log['old_mime'] ), array( 'ID' => $dup ) );
		$this->syncing = false;
		delete_post_meta( $dup, Royals_WebP_Converter::META_ALIAS );
		delete_post_meta( $dup, self::META_LOG );
		delete_post_meta( $dup, self::META_FP );
		$this->detach_alias( $keep, $dup );
		clean_post_cache( $dup );
		wp_cache_flush();
		return array(
			'id'     => $dup,
			'status' => 'ok',
			'msg'    => sprintf( 'zurückgenommen, %d Stellen wiederhergestellt', $exact ) . ( $conflict ? sprintf( ', %d seitdem bearbeitete Stellen zeigen weiter auf #%d', $conflict, $keep ) : '' ) . ( $missing ? sprintf( ', %d Dateien fehlen in der Sicherung', $missing ) : '' ),
		);
	}

	private function detach_alias( $keep, $dup ) {
		$aliases = array_values( array_diff( array_map( 'intval', (array) get_post_meta( $keep, self::META_ALIASES, true ) ), array( (int) $dup, 0 ) ) );
		if ( $aliases ) {
			update_post_meta( $keep, self::META_ALIASES, $aliases );
		} else {
			delete_post_meta( $keep, self::META_ALIASES );
		}
	}

	/** Alle Aliase (zusammengefuehrte Kopien), neueste zuerst. */
	public function aliases( $limit = 0 ) {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC", Royals_WebP_Converter::META_ALIAS );
		if ( $limit ) {
			$sql .= ' LIMIT ' . (int) $limit;
		}
		return array_map( 'intval', $wpdb->get_col( $sql ) ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------ Ausblenden, Sperren, Abgleich */

	private function alias_clause( $mq ) {
		$clause = array(
			'key'     => Royals_WebP_Converter::META_ALIAS,
			'compare' => 'NOT EXISTS',
		);
		if ( empty( $mq ) || ! is_array( $mq ) ) {
			return array( $clause );
		}
		return array( 'relation' => 'AND', $mq, $clause );
	}

	public function hide_in_ajax( $query ) {
		if ( is_array( $query ) ) {
			$query['meta_query'] = $this->alias_clause( $query['meta_query'] ?? array() );
		}
		return $query;
	}

	public function hide_in_list( $q ) {
		global $pagenow;
		if ( is_admin() && 'upload.php' === $pagenow && $q->is_main_query() && 'attachment' === $q->get( 'post_type' ) ) {
			$q->set( 'meta_query', $this->alias_clause( $q->get( 'meta_query' ) ) );
		}
	}

	public function hide_in_rest( $args, $request ) {
		if ( empty( $request['include'] ) ) {
			$args['meta_query'] = $this->alias_clause( $args['meta_query'] ?? array() );
		}
		return $args;
	}

	/** Behaltene Eintraege mit Aliasen nicht loeschen (deren Dateien wuerden mit verschwinden). */
	public function guard_keeper_delete( $delete, $post ) {
		if ( null === $delete && $post instanceof WP_Post && get_post_meta( $post->ID, self::META_ALIASES, true ) ) {
			return false;
		}
		return $delete;
	}

	/** Beim Loeschen eines Alias: Dateien des behaltenen Eintrags schuetzen. */
	public function protect_keeper_files( $post_id ) {
		$this->protect = array(); // Schutz gilt nur fuer den laufenden Loeschvorgang.
		$keep          = (int) get_post_meta( $post_id, Royals_WebP_Converter::META_ALIAS, true );
		if ( ! $keep ) {
			return;
		}
		$up  = wp_get_upload_dir();
		$rel = (string) get_post_meta( $keep, '_wp_attached_file', true );
		foreach ( $this->files_of( $rel, (array) wp_get_attachment_metadata( $keep, true ) ) as $f ) {
			$this->protect[] = wp_normalize_path( $up['basedir'] . '/' . $f );
		}
		// Auch die Datei, auf die der Alias zeigt (falls K inzwischen eine andere hat).
		$own = (string) get_post_meta( $post_id, '_wp_attached_file', true );
		foreach ( $this->files_of( $own, (array) wp_get_attachment_metadata( $post_id, true ) ) as $f ) {
			$this->protect[] = wp_normalize_path( $up['basedir'] . '/' . $f );
		}
		// Die gesicherten eigenen Dateien des Alias werden mit ihm endgueltig geloescht.
		$log = get_post_meta( $post_id, self::META_LOG, true );
		foreach ( (array) ( is_array( $log ) ? $log['moved'] ?? array() : array() ) as $rel ) {
			$bak = $up['basedir'] . '/' . Royals_WebP_Converter::BACKUP_DIR . '/' . self::BACKUP_SUB . '/' . $rel;
			if ( file_exists( $bak ) ) {
				@unlink( $bak ); // phpcs:ignore -- wp_delete_file() liefe durch den eigenen Schutzfilter.
			}
		}
	}

	public function filter_delete_file( $file ) {
		if ( $this->protect && is_string( $file ) && in_array( wp_normalize_path( $file ), $this->protect, true ) ) {
			return '';
		}
		return $file;
	}

	public function forget_alias( $post_id, $post = null ) {
		// $this->protect bleibt bestehen: wp_delete_attachment() loescht die Dateien erst NACH "deleted_post".
		if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			global $wpdb;
			// Alias geloescht: aus der Liste des behaltenen Eintrags nehmen (Metadaten des Alias sind schon weg).
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", self::META_ALIASES, '%i:' . (int) $post_id . ';%' ) ) as $keep ) {
				$this->detach_alias( (int) $keep, (int) $post_id );
			}
		}
	}

	/** Datei/Metadaten des behaltenen Eintrags geaendert (z. B. WebP-Umstellung): Aliase nachziehen. */
	public function sync_meta( $meta_id, $object_id, $meta_key, $value ) {
		if ( $this->syncing || ! in_array( $meta_key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
			return;
		}
		if ( '_wp_attached_file' === $meta_key ) {
			delete_post_meta( $object_id, self::META_FP );
		}
		$aliases = get_post_meta( $object_id, self::META_ALIASES, true );
		if ( ! $aliases ) {
			return;
		}
		foreach ( (array) $aliases as $alias ) {
			if ( (int) get_post_meta( (int) $alias, Royals_WebP_Converter::META_ALIAS, true ) === (int) $object_id ) {
				$this->apply_alias( (int) $alias, (int) $object_id );
			}
		}
	}

	public function sync_mime( $post_id, $after ) {
		if ( ! $this->syncing && $after instanceof WP_Post && get_post_meta( $post_id, self::META_ALIASES, true ) ) {
			$this->sync_meta( 0, $post_id, '_wp_attached_file', null );
		}
	}

	/** Hinweis in den Dateidetails eines behaltenen Eintrags bzw. eines Alias. */
	public function notice_field( $fields, $post ) {
		if ( ! $post instanceof WP_Post ) {
			return $fields;
		}
		$page = admin_url( 'upload.php?page=' . self::PAGE );
		$keep = (int) get_post_meta( $post->ID, Royals_WebP_Converter::META_ALIAS, true );
		$html = '';
		if ( $keep ) {
			$html = sprintf( 'Dieser Eintrag ist mit <a href="%s">#%d</a> zusammengeführt und zeigt dessen Datei. <a href="%s">Zurücknehmen</a>', esc_url( (string) get_edit_post_link( $keep ) ), $keep, esc_url( $page . '#zusammengefuehrt' ) );
		} else {
			$aliases = (array) get_post_meta( $post->ID, self::META_ALIASES, true );
			$aliases = array_filter( array_map( 'intval', $aliases ) );
			if ( $aliases ) {
				$html = sprintf( '%d zusammengeführte Kopie(n) zeigen auf dieses Bild. Löschen ist gesperrt, bis sie <a href="%s">zurückgenommen</a> sind.', count( $aliases ), esc_url( $page . '#zusammengefuehrt' ) );
			}
		}
		if ( $html ) {
			$fields['royals_dupes'] = array(
				'label'         => 'Bild-Duplikate',
				'input'         => 'html',
				'html'          => '<p style="margin:0">' . $html . '</p>',
				'show_in_edit'  => true,
				'show_in_modal' => true,
			);
		}
		return $fields;
	}

	/* ------------------------------------------------------------------ Ajax */

	private function guard() {
		if ( ! current_user_can( Royals_WebP_Converter::cap() ) ) {
			wp_send_json_error( 'Keine Berechtigung', 403 );
		}
		check_ajax_referer( Royals_WebP_Converter::NONCE, 'nonce' );
		@set_time_limit( 120 ); // phpcs:ignore
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
	}

	public function ajax_scan() {
		$this->guard();
		$done = $this->fingerprint_batch( 60 );
		if ( $done ) {
			$left = count( $this->ids_without_fp( 100000 ) );
			wp_send_json_success( array( 'phase' => 'fp', 'done' => $done, 'left' => $left, 'total' => $this->count_images() ) );
		}
		$data = $this->build_groups();
		wp_send_json_success( array( 'phase' => 'built', 'groups' => count( $data['groups'] ), 'scanned' => $data['scanned'] ) );
	}

	public function ajax_merge() {
		$this->guard();
		$keep = isset( $_POST['keep'] ) ? absint( $_POST['keep'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$dups = isset( $_POST['dups'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['dups'] ) ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$out  = array();
		foreach ( $dups as $dup ) {
			$out[] = $this->merge( $keep, $dup );
		}
		wp_send_json_success( array( 'items' => $out ) );
	}

	public function ajax_ignore() {
		$this->guard();
		$ids    = isset( $_POST['ids'] ) ? array_values( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ignore = (array) get_option( self::OPT_IGNORE, array() );
		for ( $i = 0, $n = count( $ids ); $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$ignore[] = self::pair_key( $ids[ $i ], $ids[ $j ] );
			}
		}
		update_option( self::OPT_IGNORE, array_values( array_unique( $ignore ) ), false );
		$data = get_option( self::OPT_GROUPS, array() );
		if ( ! empty( $data['groups'] ) ) {
			$data['groups'] = array_values( array_filter( $data['groups'], function ( $g ) use ( $ids ) { return array_values( $g['ids'] ) !== $ids && array_diff( $g['ids'], $ids ); } ) );
			update_option( self::OPT_GROUPS, $data, false );
		}
		wp_send_json_success();
	}

	public function ajax_undo() {
		$this->guard();
		$id  = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ids = 'all' === $id ? $this->aliases( 10 ) : array( absint( $id ) );
		$out = array();
		foreach ( array_filter( $ids ) as $dup ) {
			$out[] = $this->undo( $dup );
		}
		wp_send_json_success( array( 'items' => $out, 'remaining' => 'all' === $id ? count( $this->aliases() ) : 0 ) );
	}

	/* ------------------------------------------------------------------ Seite */

	public function menu() {
		add_media_page( 'Bild-Duplikate', 'Bild-Duplikate', Royals_WebP_Converter::cap(), self::PAGE, array( $this, 'page' ) );
	}

	private function card( $id, $keep, $gi ) {
		$m     = wp_get_attachment_metadata( $id );
		$file  = get_attached_file( $id );
		$bytes = ! empty( $m['filesize'] ) ? (int) $m['filesize'] : ( $file && file_exists( $file ) ? (int) filesize( $file ) : 0 );
		$par   = (int) wp_get_post_parent_id( $id );
		$use   = $this->usage( $id );
		ob_start();
		?>
		<label class="rd-item<?php echo $id === $keep ? ' is-keep' : ''; ?>">
			<span class="rd-thumb"><?php echo wp_get_attachment_image( $id, 'medium', false, array( 'loading' => 'lazy', 'alt' => '' ) ); ?></span>
			<span class="rd-radio"><input type="radio" name="keep-<?php echo (int) $gi; ?>" value="<?php echo (int) $id; ?>" <?php checked( $id, $keep ); ?>> behalten</span>
			<span class="rd-meta">
				<strong><?php echo esc_html( (int) ( $m['width'] ?? 0 ) . '×' . (int) ( $m['height'] ?? 0 ) ); ?></strong> · <?php echo esc_html( $bytes ? size_format( $bytes, $bytes < MB_IN_BYTES ? 0 : 1 ) : '–' ); ?>
				<br><a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>" target="_blank">#<?php echo (int) $id; ?> <?php echo esc_html( wp_html_excerpt( get_the_title( $id ), 32, '…' ) ); ?></a>
				<br><?php echo esc_html( get_the_date( 'd.m.Y', $id ) ); ?> · <?php echo $use ? esc_html( sprintf( '%d× verwendet', $use ) ) : 'keine Verwendung gefunden'; ?>
				<?php if ( $par ) : ?><br><span class="rd-parent">zu: <?php echo esc_html( wp_html_excerpt( get_the_title( $par ), 34, '…' ) ); ?></span><?php endif; ?>
			</span>
		</label>
		<?php
		return ob_get_clean();
	}

	public function page() {
		$data     = get_option( self::OPT_GROUPS, array() );
		$groups   = $this->groups();
		$type     = isset( $_GET['typ'] ) && in_array( $_GET['typ'], array( 'exact', 'similar' ), true ) ? sanitize_key( $_GET['typ'] ) : ''; // phpcs:ignore
		$counts   = array( 'exact' => 0, 'similar' => 0 );
		$extra    = 0;
		foreach ( $groups as $g ) {
			$counts[ $g['type'] ]++;
			$extra += count( $g['ids'] ) - 1;
		}
		if ( $type ) {
			$groups = array_values( array_filter( $groups, function ( $g ) use ( $type ) { return $g['type'] === $type; } ) );
		}
		$per     = 25;
		$pages   = max( 1, (int) ceil( count( $groups ) / $per ) );
		$paged   = min( $pages, max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ) ); // phpcs:ignore
		$show    = array_slice( $groups, ( $paged - 1 ) * $per, $per );
		$aliases = $this->aliases();
		$base    = admin_url( 'upload.php?page=' . self::PAGE );
		$nonce   = wp_create_nonce( Royals_WebP_Converter::NONCE );
		$images  = $this->count_images();
		$left    = count( $this->ids_without_fp( 100000 ) );
		?>
		<div class="wrap royals-dupes wp-plg">
			<h1>Bild-Duplikate</h1>
			<?php Royals_WebP_Converter::tabs( 'dup' ); ?>
			<p style="max-width:820px">Findet Bilder, die mehrfach hochgeladen wurden – <strong>identisch</strong> (gleiche Datei) oder <strong>ähnlich</strong> (gleiches Motiv und Seitenverhältnis, andere Pixelgröße). Beim Zusammenführen zeigen alle Verwendungen der Kopien auf den behaltenen Eintrag, die Kopien verschwinden aus der Mediathek, ihre Dateien kommen in die Sicherung. Jede Zusammenführung lässt sich unten zurücknehmen.</p>

			<p>
				<button type="button" class="button button-primary" id="rd-scan"><?php echo empty( $data['time'] ) ? 'Duplikate suchen' : 'Suche aktualisieren'; ?></button>
				<span id="rd-scan-status" class="description">
					<?php if ( ! empty( $data['time'] ) ) : ?>
						Stand <?php echo esc_html( wp_date( 'd.m.Y H:i', $data['time'] ) ); ?> · <?php echo (int) $data['scanned']; ?> Bilder geprüft<?php echo $left ? esc_html( sprintf( ' · %d neue/geänderte Bilder noch nicht geprüft', $left ) ) : ''; ?>
					<?php else : ?>
						<?php echo (int) $images; ?> Bilder werden geprüft (dauert je nach Server 1–3 Minuten).
					<?php endif; ?>
				</span>
			</p>

			<?php if ( ! empty( $data['time'] ) ) : ?>
			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo '' === $type ? 'current' : ''; ?>">Alle <span class="count">(<?php echo (int) ( $counts['exact'] + $counts['similar'] ); ?>)</span></a> |</li>
				<li><a href="<?php echo esc_url( $base . '&typ=exact' ); ?>" class="<?php echo 'exact' === $type ? 'current' : ''; ?>">Identisch <span class="count">(<?php echo (int) $counts['exact']; ?>)</span></a> |</li>
				<li><a href="<?php echo esc_url( $base . '&typ=similar' ); ?>" class="<?php echo 'similar' === $type ? 'current' : ''; ?>">Ähnlich <span class="count">(<?php echo (int) $counts['similar']; ?>)</span></a></li>
			</ul>
			<br class="clear">
			<p><?php echo (int) ( $counts['exact'] + $counts['similar'] ); ?> Gruppen mit <?php echo (int) $extra; ?> überzähligen Einträgen. Vorgeschlagen wird jeweils das größte Bild (bei Gleichstand das meistverwendete). Identische Gruppen sind vorausgewählt, ähnliche bitte prüfen und ankreuzen.</p>

			<?php if ( $show ) : ?>
			<div class="rd-bar">
				<label><input type="checkbox" id="rd-all"> alle auf dieser Seite auswählen</label>
				<button type="button" class="button button-primary" id="rd-merge">Ausgewählte zusammenführen</button>
				<span id="rd-merge-status" aria-live="polite"></span>
			</div>
			<div class="rd-groups">
				<?php foreach ( $show as $i => $g ) : ?>
					<?php
					$gi   = ( $paged - 1 ) * $per + $i;
					$keep = $this->suggest_keep( $g['ids'] );
					?>
					<fieldset class="rd-group" data-ids="<?php echo esc_attr( implode( ',', $g['ids'] ) ); ?>" data-gi="<?php echo (int) $gi; ?>"> <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int) ?>
						<legend>
							<label><input type="checkbox" class="rd-pick" <?php checked( 'exact' === $g['type'] ); ?>> zusammenführen</label>
							<span class="rd-badge rd-badge--<?php echo esc_attr( $g['type'] ); ?>"><?php echo 'exact' === $g['type'] ? 'identisch' : 'ähnlich'; ?></span>
							<span class="rd-count"><?php echo count( $g['ids'] ); ?> Einträge</span> <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int) ?>
							<button type="button" class="button-link rd-ignore">kein Duplikat</button>
							<span class="rd-result"></span>
						</legend>
						<div class="rd-items">
							<?php
							foreach ( $g['ids'] as $id ) {
								// nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int)
								echo $this->card( (int) $id, $keep, $gi ); // phpcs:ignore WordPress.Security.EscapeOutput -- card() escaped.
							}
							?>
						</div>
					</fieldset>
				<?php endforeach; ?>
			</div>
			<?php if ( $pages > 1 ) : ?>
				<p class="rd-pages">Seite:
				<?php for ( $p = 1; $p <= $pages; $p++ ) : ?>
					<?php if ( $p === $paged ) : ?><strong><?php echo (int) $p; ?></strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( array( 'paged' => $p, 'typ' => $type ?: null ), $base ) ); ?>"><?php echo (int) $p; ?></a><?php endif; ?> <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request -- Ausgabe ist escaped (esc_attr/esc_html/int) ?>
				<?php endfor; ?>
				</p>
			<?php endif; ?>
			<?php else : ?>
				<p><strong>Keine Duplikate gefunden.</strong></p>
			<?php endif; ?>
			<?php endif; ?>

			<h2 id="zusammengefuehrt">Zusammengeführt (<?php echo count( $aliases ); ?>)</h2>
			<?php if ( $aliases ) : ?>
				<p><button type="button" class="button" id="rd-undo-all">Alle zurücknehmen</button> <span id="rd-undo-status" aria-live="polite"></span></p>
				<table class="widefat striped" style="max-width:820px">
					<thead><tr><th>Kopie</th><th>zeigt auf</th><th>wann</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( array_slice( $aliases, 0, 200 ) as $a ) : ?>
						<?php $log = get_post_meta( $a, self::META_LOG, true ); ?>
						<tr>
							<td>#<?php echo (int) $a; ?> <?php echo esc_html( wp_html_excerpt( get_the_title( $a ), 40, '…' ) ); ?><br><code><?php echo esc_html( is_array( $log ) ? basename( (string) $log['old_file'] ) : '' ); ?></code></td>
							<td><?php $k = (int) get_post_meta( $a, Royals_WebP_Converter::META_ALIAS, true ); ?><a href="<?php echo esc_url( (string) get_edit_post_link( $k ) ); ?>">#<?php echo (int) $k; ?> <?php echo esc_html( wp_html_excerpt( get_the_title( $k ), 40, '…' ) ); ?></a></td>
							<td><?php echo is_array( $log ) ? esc_html( wp_date( 'd.m.Y H:i', (int) $log['time'] ) ) : ''; ?></td>
							<td><button type="button" class="button-link rd-undo" data-id="<?php echo (int) $a; ?>">zurücknehmen</button></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p>Noch nichts zusammengeführt.</p>
			<?php endif; ?>
			<?php Royals_WebP_Converter::fuss(); ?>
		</div>
		<style>
			.royals-dupes .rd-bar{display:flex;gap:16px;align-items:center;margin:12px 0;position:sticky;top:32px;background:#f0f0f1;padding:8px 0;z-index:5}
			.royals-dupes .rd-groups{display:flex;flex-direction:column;gap:14px;max-width:1200px}
			.royals-dupes .rd-group{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:8px 12px 12px;margin:0}
			.royals-dupes .rd-group legend{display:flex;gap:12px;align-items:center;padding:0 6px;font-weight:600}
			.royals-dupes .rd-group.is-done{opacity:.55}
			.royals-dupes .rd-items{display:flex;flex-wrap:wrap;gap:12px}
			.royals-dupes .rd-item{width:210px;border:2px solid transparent;border-radius:4px;padding:6px;cursor:pointer;display:flex;flex-direction:column;gap:4px}
			.royals-dupes .rd-item.is-keep{border-color:#2271b1;background:#f0f6fc}
			.royals-dupes .rd-thumb{display:flex;align-items:center;justify-content:center;height:140px;background:repeating-conic-gradient(#f6f7f7 0 25%,#fff 0 50%) 50%/16px 16px}
			.royals-dupes .rd-thumb img{max-width:100%;max-height:140px;width:auto;height:auto}
			.royals-dupes .rd-meta{font-size:12px;line-height:1.5;color:#50575e;word-break:break-word}
			.royals-dupes .rd-parent{color:#787c82}
			.royals-dupes .rd-badge{font-size:11px;padding:1px 8px;border-radius:10px;font-weight:600}
			.royals-dupes .rd-badge--exact{background:#d1e7dd;color:#0f5132}
			.royals-dupes .rd-badge--similar{background:#fff3cd;color:#664d03}
			.royals-dupes .rd-count{font-weight:400;color:#646970}
			.royals-dupes .rd-result{font-weight:400}
			.royals-dupes .rd-pages a,.royals-dupes .rd-pages strong{margin:0 4px}
		</style>
		<script>
		(function(){
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce = <?php echo wp_json_encode( $nonce ); ?>;
			var $ = function(s, c){ return (c||document).querySelector(s); }, $$ = function(s, c){ return Array.prototype.slice.call((c||document).querySelectorAll(s)); };
			function post(action, data){ var fd = new FormData(); fd.append('action', action); fd.append('nonce', nonce); Object.keys(data||{}).forEach(function(k){ fd.append(k, data[k]); }); return fetch(ajax, {method:'POST', credentials:'same-origin', body:fd}).then(function(r){ return r.json(); }); }

			var scan = $('#rd-scan');
			scan.addEventListener('click', function(){
				scan.disabled = true;
				var st = $('#rd-scan-status');
				(function step(){
					post('royals_dupes_scan').then(function(d){
						if(!d.success){ st.textContent = 'Fehler: ' + (d.data||'unbekannt'); scan.disabled = false; return; }
						if(d.data.phase === 'fp'){ st.textContent = 'Prüfe Bilder … ' + (d.data.total - d.data.left) + ' von ' + d.data.total; step(); return; }
						st.textContent = 'Fertig: ' + d.data.groups + ' Gruppen.'; location.reload();
					}).catch(function(e){ st.textContent = 'Netzwerkfehler: ' + e; scan.disabled = false; });
				})();
			});

			$$('.rd-item input[type=radio]').forEach(function(r){
				r.addEventListener('change', function(){ var g = r.closest('.rd-group'); $$('.rd-item', g).forEach(function(i){ i.classList.toggle('is-keep', $('input', i).checked); }); });
			});
			var all = $('#rd-all');
			if(all){ all.addEventListener('change', function(){ $$('.rd-group:not(.is-done) .rd-pick').forEach(function(c){ c.checked = all.checked; }); }); }

			$$('.rd-ignore').forEach(function(b){
				b.addEventListener('click', function(){
					var g = b.closest('.rd-group');
					post('royals_dupes_ignore', {ids: g.dataset.ids}).then(function(d){ if(d.success){ g.classList.add('is-done'); $('.rd-pick', g).checked = false; $('.rd-result', g).textContent = 'als „kein Duplikat“ gemerkt'; } });
				});
			});

			var merge = $('#rd-merge');
			if(merge){ merge.addEventListener('click', function(){
				var todo = $$('.rd-group:not(.is-done)').filter(function(g){ return $('.rd-pick', g).checked; });
				if(!todo.length){ alert('Bitte zuerst Gruppen ankreuzen.'); return; }
				if(!confirm(todo.length + ' Gruppe(n) zusammenführen? Verwendungen der Kopien werden auf das behaltene Bild umgestellt (zurücknehmbar).')) return;
				merge.disabled = true;
				var st = $('#rd-merge-status'), n = 0;
				(function next(){
					var g = todo.shift();
					if(!g){ st.textContent = 'Fertig – ' + n + ' Gruppen zusammengeführt.'; setTimeout(function(){ location.reload(); }, 1200); return; }
					var keep = ($('input[type=radio]:checked', g)||{}).value;
					var dups = g.dataset.ids.split(',').filter(function(id){ return id !== keep; });
					st.textContent = 'Führe zusammen … ' + (n+1);
					post('royals_dupes_merge', {keep: keep, dups: dups.join(',')}).then(function(d){
						var ok = d.success && d.data.items.every(function(i){ return i.status === 'ok'; });
						$('.rd-result', g).textContent = d.success ? d.data.items.map(function(i){ return '#' + i.id + ' ' + i.msg; }).join(' · ') : ('Fehler: ' + d.data);
						if(ok){ g.classList.add('is-done'); n++; }
						next();
					}).catch(function(e){ $('.rd-result', g).textContent = 'Netzwerkfehler: ' + e; next(); });
				})();
			}); }

			$$('.rd-undo').forEach(function(b){
				b.addEventListener('click', function(){
					b.disabled = true;
					post('royals_dupes_undo', {id: b.dataset.id}).then(function(d){ b.closest('tr').querySelector('td:nth-child(3)').textContent = d.success ? d.data.items[0].msg : 'Fehler'; b.remove(); });
				});
			});
			var undoAll = $('#rd-undo-all');
			if(undoAll){ undoAll.addEventListener('click', function(){
				if(!confirm('Alle Zusammenführungen zurücknehmen?')) return;
				undoAll.disabled = true;
				var st = $('#rd-undo-status');
				(function step(){
					post('royals_dupes_undo', {id: 'all'}).then(function(d){
						if(!d.success){ st.textContent = 'Fehler'; return; }
						st.textContent = 'noch ' + d.data.remaining + ' …';
						if(d.data.remaining > 0 && d.data.items.length){ step(); } else { st.textContent = 'Fertig.'; setTimeout(function(){ location.reload(); }, 1000); }
					});
				})();
			}); }
		})();
		</script>
		<?php
	}

	/* ------------------------------------------------------------------ WP-CLI */

	/**
	 * wp webp dupes scan | list [--type=exact|similar] | merge <behalten> <kopie>... | undo <kopie>|--all
	 */
	public function cli( $args, $assoc ) {
		$cmd = $args[0] ?? 'list';
		if ( 'scan' === $cmd ) {
			if ( isset( $assoc['refresh'] ) ) {
				global $wpdb;
				$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => self::META_FP ) );
				wp_cache_flush();
			}
			$total = $this->count_images();
			while ( $n = $this->fingerprint_batch( 100 ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				WP_CLI::log( sprintf( '%d Bilder geprüft, %d offen', $n, count( $this->ids_without_fp( 100000 ) ) ) );
			}
			$data  = $this->build_groups();
			$types = array_count_values( wp_list_pluck( $data['groups'], 'type' ) );
			WP_CLI::success( sprintf( '%d von %d Bildern verglichen: %d identische, %d ähnliche Gruppen.', $data['scanned'], $total, $types['exact'] ?? 0, $types['similar'] ?? 0 ) );
			return;
		}
		if ( 'list' === $cmd ) {
			foreach ( $this->groups() as $g ) {
				if ( ! empty( $assoc['type'] ) && $assoc['type'] !== $g['type'] ) {
					continue;
				}
				$keep  = $this->suggest_keep( $g['ids'] );
				$parts = array();
				foreach ( $g['ids'] as $id ) {
					$m       = wp_get_attachment_metadata( $id );
					$parts[] = sprintf( '%s#%d %s %dx%d', $id === $keep ? '*' : '', $id, basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ), $m['width'] ?? 0, $m['height'] ?? 0 );
				}
				WP_CLI::log( $g['type'] . ': ' . implode( ' | ', $parts ) );
			}
			return;
		}
		if ( 'merge' === $cmd ) {
			$keep = (int) ( $args[1] ?? 0 );
			foreach ( array_slice( $args, 2 ) as $dup ) {
				$r = $this->merge( $keep, (int) $dup );
				WP_CLI::log( sprintf( '#%d %s %s', $r['id'], $r['status'], $r['msg'] ) );
			}
			return;
		}
		if ( 'undo' === $cmd ) {
			$ids = isset( $assoc['all'] ) ? $this->aliases() : array_map( 'intval', array_slice( $args, 1 ) );
			foreach ( $ids as $dup ) {
				$r = $this->undo( $dup );
				WP_CLI::log( sprintf( '#%d %s %s', $r['id'], $r['status'], $r['msg'] ) );
			}
			return;
		}
		WP_CLI::error( 'dupes scan [--refresh] | list [--type=exact|similar] | merge <behalten> <kopie>... | undo <kopie>|--all' );
	}
}
