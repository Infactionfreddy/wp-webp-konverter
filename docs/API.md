# API

[← Zurück zur README](../README.md)

Das Plugin hat keine eigene REST-API. Folgende Schnittstellen sind aus den gesichteten Dateien und der README ableitbar; Signaturen aus Videos- und Duplikat-Klasse sind Annahmen.

## Filter

| Filter | Parameter | Beschreibung |
|---|---|---|
| `royals_webp_capability` | `string $cap` | Recht für Seiten und Ajax-Aktionen (Standard `manage_options`) |
| `royals_webp_convert_upload` | `bool $convert, array $upload, string $context` | Umwandlung eines Uploads verhindern |

## Öffentliche Funktionen und Methoden

| Funktion | Beschreibung |
|---|---|
| `royals_webp_video_sources()` | Ausgabe der Videoquellen für das Theme (Aufruf in Royals Light, mit `function_exists` abgesichert) |
| `royals_webp_video_extras()` | Zusatzfassungen (Handy, AV1) für das Theme |
| `Royals_WebP_Uploads::labels()` | Deutsche Größenbezeichnungen |
| `Royals_WebP_Uploads::sizes_of( $id )` | Alle Größen eines Bildes mit Maßen, Bytes, URL |
| `Royals_WebP_Uploads::valid_webp( $path )` | Prüft, ob eine lesbare WebP-Datei vorliegt |
| `Royals_WebP_Uploads::is_animated_gif( $path )` | Erkennt bewegte GIFs |
| `Royals_WebP_Uploads::missing_sizes( $id )`, `missing_ids()`, `fill_sizes( $id )` | Fehlende Größen ermitteln und erzeugen |

## Ajax-Aktionen (admin-ajax.php, mit Nonce)

| Aktion | Zweck |
|---|---|
| `royals_webp_video_attach` | Standbild und Werte am Video ablegen (`upload_files`, Nonce `royals_webp_video_up`) |
| `royals_webp_video_replace` | Bestandsvideo ersetzen |
| `royals_webp_video_part` | Stückupload (mit `token`, optional `scope=extra`) |
| `royals_webp_video_extra` | Zusatzfassung speichern |

Stückupload beim Neu-Upload: Annahme über `async-upload.php` (`maybe_chunk()`, Nonce `media-form`, `upload_files`, nur Videos).

## WP-CLI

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
