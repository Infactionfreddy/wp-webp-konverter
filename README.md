# WP WebP-Konverter

(bis 1.2.0 „Royals WebP-Konverter“)

Eigenes Plugin für jede WordPress-Seite (getestet mit Vereinsseite und WooCommerce-Shop). Keine externen Aufrufe; einzige Fremdbibliothek ist Mediabunny (MPL-2.0, lokal unter `assets/vendor/mediabunny/`) für Videos im Browser. Bedien-Doku für das Team: `PRO Wordpress/Doku/Handbuch/Medien-WebP-Duplikate-Suche.md`.

## Was es tut

- **Neue Uploads** (Mediathek, Block-Editor/REST, `media_handle_sideload`): JPEG, PNG und unbewegte GIFs werden direkt nach dem Hochladen WebP.
  - Qualität aus den Einstellungen, Standard 90.
  - Drehung nach EXIF, lange Kante höchstens 2560 px; IPTC/EXIF-Titel, Bildunterschrift, Fotograf und Copyright bleiben erhalten.
  - Das Ausgangsformat wird nicht aufbewahrt. Bewegte GIFs und SVG bleiben unverändert.
- **Videos** (ab 1.2.0, `includes/class-royals-webp-videos.php`, `assets/video.js`):
  - Beim Upload (Mediathek, Medien-Dialog, Customizer – alles über Plupload) verkleinert der Browser jedes Video zu MP4 (H.264 + AAC, Schnellstart) – der Hoster hat kein ffmpeg. `video.js` ersetzt den Plupload-Filter `max_file_size` (gleiche Prüfung), fängt Videos davor ab und reiht die MP4 wieder ein. Videos dürfen so größer als das Upload-Limit sein, wenn die MP4 darunter bleibt.
  - Je Video im Fenster: Auflösung, Qualität (Klein/Ausgewogen/Hoch/Sehr hoch = 1,5/3/5/8 Mbit/s bei 1080p), Ton – mit geschätzter Größe; nach 8 s Start mit der angezeigten Einstellung, nach einer Änderung per „Jetzt verkleinern“. Gleiches beim Verkleinern im Bestand.
  - Über dem Upload-Limit: Plupload schickt nur diese Datei in Stücken (`chunk_size` im `BeforeUpload`), `maybe_chunk()` nimmt sie auf `async-upload.php` an (Nonce `media-form`, `upload_files`, nur Videos, feste Reihenfolge), setzt sie in `uploads/royals-webp-tmp/` zusammen und legt den Anhang mit `media_handle_sideload()` an; Antwort wie der Kern. Bestand: `royals_webp_video_part` + `token` an `royals_webp_video_replace`. Obergrenze 1 GB (`royals_webp_video_max_bytes`).
  - Qualität: fester Quantisierer je Video statt fester Datenrate (`pickQp()` in video.js: zwei Stichproben-Durchgänge, Steigung je Video, Ziel 85 % der Zielrate, aufgerundet; >105 % → zweiter Durchgang). Ersatz: Datenrate, wenn der Browser keinen Quantisierer-Modus hat. Schlüsselbild alle 10 s, Ton >160 kbit/s → AAC 128 kbit/s.
  - Fassungen: Handy (H.264 720p, Video höchstens 1,1 Mbit/s – passt in 3G) und AV1 (60 % der Zielrate) nach der Hauptfassung, gespeichert über `royals_webp_video_extra` (groß: `royals_webp_video_part` mit `scope=extra`), Postmeta `_royals_video_extra`, Ausgabe fürs Theme `royals_webp_video_sources()`. Ersetzen/Wiederherstellen/Löschen entfernen sie (`drop_extras()`).
  - Schon kleine MP4 (H.264/AAC, Auflösung und Datenrate im Rahmen) gehen unverändert durch; eine H.264-MP4, die nicht kleiner wird, ebenfalls. Alles andere wird MP4.
  - Standbild (WebP, Safari JPEG) als eigener Bild-Anhang (Kind des Videos) und Beitragsbild des Videos (`attachment:video` unterstützt `thumbnail`).
  - Abschnitt „Videos“ auf der Konverter-Seite: Einstellungen (max. 720/1080/1440p, Klein/Ausgewogen/Hoch = 1,5/3/5 Mbit/s bei 1080p, Ton behalten/entfernen, automatisch an/aus) und Liste der vorhandenen Videos mit Verkleinern, Alle verkleinern, Wiederherstellen. Gleiche Knöpfe im Feld „Video“ der Dateidetails.
  - Bestand: Original nach `uploads/royals-webp-backup/videos/<pfad>`, ID bleibt, .mov/.webm → .mp4 mit Adress-Ersetzung (`replace_urls`). Erneut verkleinern startet von der Sicherung.
- **Bildgrößen:** Alle Größen werden mit Qualität 90 als WebP erzeugt. Die Größe `2048x2048` entfällt.
  - Deutsche Namen im Medien-Dialog und im Bild-Block („Auflösung“): Vorschau, Klein, Mittel, Groß, Sehr groß, Karte 16:9, Hochformat, Breitbild, Original.
  - Feld **Bildgrößen** in den Dateidetails mit Maßen, Dateigröße, Öffnen/Kopieren.
- **Clientseitige Bildverarbeitung von WordPress 7.1 ist aus** (`wp_client_side_media_processing_enabled`), damit alle Uploads einheitlich über den Server laufen.
- **Bestand** (Medien › WebP-Konverter):
  - JPEG/PNG/unbewegte GIFs nach WebP umstellen, mit URL-Ersetzung in Inhalten, Postmeta, Optionen, Termmeta und der Yoast-Tabelle; Originale gesichert und wiederherstellbar.
  - Fehlende Größen nachziehen: nie erzeugt oder Datei fehlt.
- **Duplikate** (Medien › Duplikate):
  - Erkennung: identische Datei (MD5) oder gleiches Motiv. Gleiches Motiv heißt: Differenz-Hash, mittlere Farbe und 32×32-Graustufen als Vorfilter, dann Kachelvergleich auf 128 px; Bilder mit Transparenz zusätzlich auf schwarzem Grund verglichen.
  - Zusammenführen: Adressen und ID-Verweise werden umgestellt (Beitragsbild, Theme-Felder, Theme-Mods, Website-Icon, Bild-Blöcke, Galerien, Yoast). Die Kopie wird ein unsichtbarer Alias. Ihre Dateien kommen in die Sicherung, jede Änderung wird für ein exaktes Zurücknehmen protokolliert.
  - Sperren: Ein Original mit Aliasen ist nicht löschbar. Das Löschen eines Alias schützt die Dateien des Originals und entfernt die Sicherung des Alias.

## Technik

| | |
|---|---|
| Dateien | `wp-webp-konverter.php` (Konverter, Seite, CLI), `includes/class-royals-webp-uploads.php` (Upload, Größen, Felder), `includes/class-royals-webp-duplicates.php` (Duplikate), `includes/class-royals-webp-videos.php` + `assets/video.js`/`video.css` (Videos), `assets/vendor/mediabunny/` |
| Optionen | `royals_webp_settings` (quality, only_smaller, batch), `royals_webp_video` (max_res, quality, audio, auto), `royals_webp_log` (Umstellungen), `royals_webp_dupes` (Gruppen), `royals_webp_dupes_ignore` („kein Duplikat“), `royals_webp_version` |
| Postmeta | `_royals_video` (Video: source upload/bestand, orig, backup, file, bytes, time, settings, stats), `_royals_video_poster` (Standbild → Video), `_royals_webp_converted`, `_royals_fp` (Fingerabdruck), `_royals_alias_of` / `_royals_merge_log` (Kopie), `_royals_aliases` (Original) |
| Sicherung | `uploads/royals-webp-backup/` (Umstellung), `uploads/royals-webp-backup/duplikate/` (zusammengeführte Kopien), `uploads/royals-webp-backup/videos/` (Video-Originale) |
| Recht | `royals_webp_capability` (Standard `manage_options`; Royals Gruppen & Rechte: Bereich „WebP-Konverter“), gilt für beide Seiten und alle Ajax-Aktionen (mit Nonce). Ausnahme: Verkleinern beim Upload und `royals_webp_video_attach` (Standbild + Werte) dürfen alle mit `upload_files`, die den Anhang bearbeiten dürfen (eigene Nonce `royals_webp_video_up`) |
| Filter | `royals_webp_capability`, `royals_webp_convert_upload` (bool, Umwandlung je Upload abschalten) |
| Ausblenden | Aliase fehlen in Mediathek (Raster/Liste), Medien-Dialog und REST-Medienliste (außer bei `include`) |

WP-CLI:

```bash
wp royals-webp analyze
wp royals-webp convert [--limit=<n>]
wp royals-webp restore [--limit=<n>]
wp royals-webp sizes [--limit=<n>] [--dry-run]
wp royals-webp videos [--restore=<id>]
wp royals-webp repair-yoast
wp royals-webp dupes scan [--refresh]
wp royals-webp dupes list [--type=exact|similar]
wp royals-webp dupes merge <behalten> <kopie>...
wp royals-webp dupes undo <kopie>... | --all
```

## 1.2.1 (04.12.2026) – allgemeines Plugin
- Neuer Name „WP WebP-Konverter“, Ordner `wp-webp-konverter`, Repo `Infactionfreddy/wp-webp-konverter` (öffentlich). Einstellungen, Sicherungen und Metadaten bleiben.
- Übernimmt beim Aktivieren eine alte Kopie `royals-webp-converter` (still deaktivieren, Ordner löschen).
- Im WooCommerce-Shop geprüft: Produktbild-Upload wird WebP (lange Kante ≤ 2560), `woocommerce_thumbnail`, `woocommerce_single` und `woocommerce_gallery_thumbnail` werden erzeugt, 2048×2048 nicht.
- GitHub: PHPStan, Semgrep (Fehlalarme einzeln begründet markiert), WPCS, Release über Tag `wp-webp-konverter-<version>`.

## 1.2.0 (09.10.2026)

- Videos: Verkleinern im Browser beim Upload und im Bestand mit Auswahl je Video (Countdown), Upload in Stücken bis 1 GB, Standbild, Abschnitt „Videos“, Feld „Video“, Wiederherstellen, WP-CLI `videos`. Tests: `_testserver/tests/royals-webp/run.sh` (88 + 27 + 19 Prüfungen) und Browser-Tests in Chrome (Doku: `Doku/Handbuch/Medien-WebP-Duplikate-Suche.md`, Abschnitt 2).
- Grenzen: Block-Editor (REST) und WP-CLI laden Videos unverändert hoch. Firefox kann keinen AAC-Ton erzeugen (Videos mit AAC-Ton gehen, der Ton wird kopiert); HEVC nur, wo der Browser es dekodiert.
- Livegang: ganzen Plugin-Ordner hochladen (inkl. `assets/`); keine Datenänderung nötig. Server liefert `.js` als JavaScript aus (die Bibliothek heißt deshalb `mediabunny.min.js`, nicht `.mjs`).

## 1.1.0 (07.10.2026)

- Upload-Umwandlung des Originals, Qualität 90, 2560 px, EXIF-Drehung, statische GIFs; Größenliste und Feld „Bildgrößen“.
- Bestand: unbewegte GIFs umstellbar, „Fehlende Größen nachziehen“.
- Neue Seite *Duplikate*.
- Yoast-Tabelle wird bei jeder Ersetzung mitgeführt; einmalige Reparatur alter Vorschaubilder beim Update.
- `unserialize` nur noch mit `allowed_classes => ['stdClass']`; fremde Objekte bleiben unverändert.
- Behoben: GD speicherte 8-Bit-Bilder (Palette) als leere WebP-Datei, ohne einen Fehler zu melden. Jede erzeugte Datei wird jetzt geprüft.

## Repo und Verweise (15.10.2026)

Eigenes privates Repo: https://github.com/Infactionfreddy/royals-webp-converter. Tag je Version: `royals-webp-converter-<version>`, der Workflow
`.github/workflows/pruefen.yml` prüft die PHP-Syntax bei jedem Push. Ein Tag baut über `.github/workflows/release.yml` ein Release mit `<slug>.zip` (Update-Kanal, mu-Plugin `royals-updater` im Repo `royals-light`); Tags setzt nur Freddy. Das Theme Royals Light ruft `royals_webp_video_sources()` und `royals_webp_video_extras()` für Hero-Videos auf (abgesichert mit `function_exists`). Dieses Plugin nutzt die Klasse `RMF_Folders` aus Royals Medien-Ordner (`royals-media-folders`) für die Ordnerablage. Rechte kommen über den Filter `royals_webp_capability` aus Royals Gruppen & Rechte.
Theme und gebundene Plugins: https://github.com/Infactionfreddy/royals-light.
