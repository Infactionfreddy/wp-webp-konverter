# Konfiguration

[← Zurück zur README](../README.md)

Das Plugin liest keine Umgebungsvariablen. Einstellungen erfolgen im Backend (*Medien › WebP-Konverter*) und über Filter.

## Optionen

| Option | Inhalt |
|---|---|
| `royals_webp_settings` | `quality` (Standard 90), `only_smaller`, `batch` |
| `royals_webp_video` | `max_res` (720/1080/1440), `quality` (Klein/Ausgewogen/Hoch = 1,5/3/5 Mbit/s bei 1080p), `audio` (behalten/entfernen), `auto` (an/aus) |
| `royals_webp_log` | Umstellungsprotokoll |
| `royals_webp_dupes` | Duplikat-Gruppen |
| `royals_webp_dupes_ignore` | als „kein Duplikat“ markierte Paare |
| `royals_webp_version` | zuletzt installierte Version |

## Postmeta

| Schlüssel | Bedeutung |
|---|---|
| `_royals_video` | Videodaten (source, orig, backup, file, bytes, time, settings, stats) |
| `_royals_video_extra` | Zusatzfassungen (Handy, AV1) |
| `_royals_video_poster` | Standbild → Video |
| `_royals_webp_converted` | Umstellungs-Kennzeichen |
| `_royals_fp` | Fingerabdruck für Duplikaterkennung |
| `_royals_alias_of`, `_royals_merge_log` | an der Kopie |
| `_royals_aliases` | am Original |

## Filter

| Filter | Typ | Zweck |
|---|---|---|
| `royals_webp_capability` | string | Benötigtes Recht (Standard `manage_options`) |
| `royals_webp_convert_upload` | bool | Umwandlung je Upload abschalten (Parameter: `$convert`, `$upload`, `$context`) |
| `royals_webp_video_max_bytes` | int | Obergrenze Videoupload (1 GB) |

Zusätzlich fest eingehängte WordPress-Filter: `wp_handle_upload`, `wp_read_image_metadata`, `wp_editor_set_quality`, `big_image_size_threshold`, `intermediate_image_sizes_advanced`, `wp_get_missing_image_subsizes`, `image_size_names_choose`, `attachment_fields_to_edit`, `wp_client_side_media_processing_enabled` (immer `false`).

## Feste Werte im Code

| Konstante | Wert | Bedeutung |
|---|---|---|
| `MAX_EDGE` | 2560 | lange Kante des Originals |
| `DROPPED_SIZES` | `2048x2048` | Größe wird nicht mehr erzeugt |

## Verzeichnisse

- `uploads/royals-webp-backup/` – Umstellung
- `uploads/royals-webp-backup/duplikate/` – zusammengeführte Kopien
- `uploads/royals-webp-backup/videos/` – Video-Originale
- `uploads/royals-webp-tmp/` – zusammengesetzte Upload-Stücke

## Rechte

Gilt für beide Admin-Seiten und alle Ajax-Aktionen (mit Nonce). Ausnahmen für Upload-Verkleinerung und `royals_webp_video_attach`: `upload_files` plus Bearbeitungsrecht am Anhang (Nonce `royals_webp_video_up`).
