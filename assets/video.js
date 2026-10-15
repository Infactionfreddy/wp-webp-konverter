/* Royals WebP-Konverter – Videos im Browser verkleinern (Mediabunny/WebCodecs → MP4 mit H.264 + AAC).
 *
 * Ablauf je Video: lesen (Maße, Länge, Ton, Standbild) → Auswahl im Fenster unten rechts (Auflösung, Qualität, Ton mit
 * geschätzter Größe; nach cfg.countdown Sekunden startet es von selbst, wer etwas ändert, startet per Knopf) →
 * verkleinern (nacheinander) → hochladen.
 * Upload: Der Plupload-Größenfilter (Mediathek, Medien-Dialog, Customizer) fängt jedes Video ab, bevor es in die
 * Warteschlange kommt; die MP4 wird danach wieder eingereiht. Liegt sie über dem Upload-Limit, schickt Plupload sie in
 * Stücken (chunk_size nur für diese Datei, Server: Royals_WebP_Videos::maybe_chunk), bis cfg.maxBytes.
 * Nach dem Upload gehen Standbild und Werte an royals_webp_video_attach.
 * Bestand: Knöpfe [data-rv-compress] / [data-rv-restore] im Abschnitt „Videos“ und in den Dateidetails; große Dateien
 * gehen in Stücken an royals_webp_video_part und dann mit token an royals_webp_video_replace.
 * Die Bibliothek (assets/vendor/mediabunny) wird erst geladen, wenn wirklich ein Video kommt. */
(function () {
  'use strict';
  var cfg = window.royalsVideo;
  if (!cfg) return;
  ['auto', 'maxRes', 'mbit', 'audioBps', 'tolerance', 'maxUpload', 'chunk', 'maxBytes', 'countdown', 'extrasOn'].forEach(function (k) { cfg[k] = Number(cfg[k]); });

  var OTHER_VIDEO = ['avi', 'wmv', 'flv', 'mpg', 'mpeg', 'mpe', 'ogv', 'asf', 'asx', 'divx', '3g2', 'wm', 'wmx'];
  var RES = [720, 1080, 1440, 2160];
  // Qualität bei gleicher Größe (Messung 09.10.2026, VMAF): je Video fester Quantisierer statt fester Datenrate – die Bits
  // gehen dorthin, wo Bewegung ist. Stichproben bei PROBE_QP und einem zweiten Wert ergeben den Quantisierer für AIM × Zielrate.
  var SEG = 4, AIM = 0.85, KEYFRAME = 10, AUDIO_MAX = 160000;
  // Quantisierer-Skalen: H.264 0–51 (halbe Datenrate je ~6 Schritte), AV1 0–255 (je ~36 Schritte; gemessen 100/130/160/190).
  var QPAR = {
    avc: { probe: 30, half: 6, step: 3, lo: 18, hi: 42 },
    av1: { probe: 150, half: 36, step: 18, lo: 60, hi: 230 }
  };
  // Weitere Fassungen: Handy = H.264 720p (gleiche Qualitätsstufe, anteilig nach Pixeln), AV1 = Hauptauflösung mit 60 % der
  // H.264-Zielrate (gemessen: AV1 bei 1,66 Mbit/s besser als H.264 bei 2,68 Mbit/s).
  var MOBILE_RES = 720, AV1_FACTOR = 0.6;
  // Handy-Fassung höchstens 1,1 Mbit/s Video (+ Ton): passt in 3G (1,6 Mbit/s). Messung (Handy-Modell VMAF): 720p ist bei gleicher
  // Datenrate mindestens so gut wie 540p (1,12 Mbit/s: 87,2 gegen 86,0).
  var MOBILE_VBPS = 1100000;
  var passed = new WeakSet();   // native Dateien, die der Filter durchlassen soll (verkleinert oder bewusst unverändert)
  var big = new WeakSet();      // davon über dem Upload-Limit → in Stücken
  var pending = new WeakMap();  // native Datei → Auftrag, bis Plupload ihr eine ID gibt
  var byPid = {};               // Plupload-Datei-ID → Auftrag
  var queue = [], busy = false, active = 0, libP = null;

  /* ------------------------------------------------------------------ Hilfen */

  function mb(n) {
    return (n / 1048576).toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' MB';
  }
  function ext(name) { var m = /\.([a-z0-9]+)$/i.exec(name || ''); return m ? m[1].toLowerCase() : ''; }
  function isVideo(name, type) { return /^video\//.test(type || '') || cfg.ext.indexOf(ext(name)) !== -1 || OTHER_VIDEO.indexOf(ext(name)) !== -1; }
  function convertible(name) { return cfg.ext.indexOf(ext(name)) !== -1; }
  function supported() {
    return typeof window.VideoEncoder === 'function' && typeof window.VideoDecoder === 'function' && typeof window.EncodedVideoChunk === 'function';
  }
  function lib() { return libP || (libP = import(cfg.lib)); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function pct(saved) { return '−' + Math.max(0, Math.round(saved * 100)) + ' %'; }
  function duration(s) { s = Math.round(s); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function msg(e) { return e && e.message ? e.message : String(e); }
  function canceled() { var e = new Error('abgebrochen'); e.canceled = true; return e; }

  function post(action, fields, files) {
    var fd = new FormData();
    fd.append('action', action);
    Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });
    Object.keys(files || {}).forEach(function (k) {
      var f = files[k];
      if (f) fd.append(k, f, f.name || (k + (f.type === 'image/webp' ? '.webp' : '.jpg')));
    });
    return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) {
      return r.json().catch(function () { return { success: false, data: { message: 'Antwort des Servers unlesbar (HTTP ' + r.status + ')' } }; });
    });
  }

  /* ------------------------------------------------------------------ Einstellung je Video */

  function quality(key) {
    for (var k = 0; k < cfg.qualities.length; k++) if (cfg.qualities[k].key === key) return cfg.qualities[k];
    return { key: cfg.quality, label: '', mbit: cfg.mbit };
  }
  /** Vorgabe aus Medien › WebP-Konverter › Videos. res 0 = Originalauflösung. */
  function defaults(p) {
    var short = p ? Math.min(p.w, p.h) : Infinity;
    var o = { res: cfg.maxRes < short ? cfg.maxRes : 0, quality: cfg.quality, audio: cfg.audio, extras: [] };
    if (p && cfg.extrasOn) o.extras = extraKeys(p, o);
    return o;
  }

  /** Zielgröße wie Royals_WebP_Videos::target(): kurze Seite höchstens o.res, gerade Pixel, Bitrate nach Pixelzahl. */
  function target(w, h, withAudio, o) {
    o = o || defaults();
    var short = Math.min(w, h), cap = o.res || Infinity, scale = short > cap ? cap / short : 1;
    var tw = Math.max(2, 2 * Math.round(w * scale / 2)), th = Math.max(2, 2 * Math.round(h * scale / 2));
    var vbps = Math.max(400000, Math.round(quality(o.quality).mbit * 1e6 * tw * th / (1920 * 1080)));
    return { width: tw, height: th, scaled: scale < 1, vbps: vbps, total: vbps + (withAudio && o.audio === 'keep' ? cfg.audioBps : 0) };
  }

  /** Schon klein genug für diese Einstellung: MP4 mit H.264 (+ AAC), keine Verkleinerung nötig, Datenrate im Rahmen. */
  function isSmall(p, o) {
    var tg = target(p.w, p.h, !!p.at, o);
    return p.isMp4 && p.vcodec === 'avc' && (!p.at || p.acodec === 'aac') && !tg.scaled && p.srcBps <= cfg.tolerance * tg.total && !(p.at && o.audio === 'remove');
  }

  /** Geschätzte Dateigröße. */
  function estimate(p, o) {
    if (isSmall(p, o)) return p.size;
    var tg = target(p.w, p.h, !!p.at, o), audio = p.at && o.audio === 'keep' ? Math.min(p.abps || cfg.audioBps, AUDIO_MAX) : 0;
    return Math.min(p.size * 1.02, (tg.vbps * AIM + audio) * p.dur / 8);
  }

  /* ------------------------------------------------------------------ Lesen und Umwandeln */

  function toBlob(canvas, type, q) {
    if (canvas.convertToBlob) return canvas.convertToBlob({ type: type, quality: q });
    return new Promise(function (res) { canvas.toBlob(res, type, q); });
  }

  /** Standbild (WebP, sonst JPEG) und kleines Vorschaubild aus dem Video. */
  async function grab(M, track, w, h, t) {
    var sink = new M.CanvasSink(track, { width: w, height: h, fit: 'cover' });
    var wc = await sink.getCanvas(t);
    if (!wc) {
      var it = sink.canvases();
      wc = (await it.next()).value;
      if (it.return) await it.return();
    }
    if (!wc) return null;
    var blob = await toBlob(wc.canvas, 'image/webp', 0.82);
    if (!blob || blob.type !== 'image/webp') blob = await toBlob(wc.canvas, 'image/jpeg', 0.85); // Safari kann kein WebP schreiben
    var c = document.createElement('canvas');
    c.width = 96; c.height = Math.max(1, Math.round(96 * h / w));
    c.getContext('2d').drawImage(wc.canvas, 0, 0, c.width, c.height);
    return { blob: blob, thumb: c.toDataURL('image/jpeg', 0.7) };
  }

  /** Video lesen. Die Eingabe bleibt offen bis convert() oder dispose(). */
  async function probe(file) {
    var M = await lib();
    var input = new M.Input({ source: new M.BlobSource(file), formats: M.ALL_FORMATS });
    var p = { M: M, input: input, file: file, size: file.size };
    try {
      p.vt = await input.getPrimaryVideoTrack();
      if (!p.vt) throw new Error('Keine Videospur gefunden.');
      p.vcodec = await p.vt.getCodec();
      if (!(await p.vt.canDecode())) {
        throw new Error('Dein Browser kann dieses Video (' + (p.vcodec === 'hevc' ? 'HEVC/H.265' : (p.vcodec || 'unbekanntes Format')) + ') nicht lesen.');
      }
      p.at = await input.getPrimaryAudioTrack();
      p.acodec = p.at ? await p.at.getCodec() : null;
      if (p.at) { try { p.abps = (await p.at.computePacketStats(200)).averageBitrate || 0; } catch (e) { p.abps = 0; } }
      p.dur = await input.computeDuration();
      p.w = await p.vt.getDisplayWidth();
      p.h = await p.vt.getDisplayHeight();
      p.isMp4 = (await input.getFormat()) === M.MP4 && /^(mp4|m4v)$/.test(ext(file.name));
      var ps = await p.vt.computePacketStats(120);
      p.fps = ps && ps.averagePacketRate ? ps.averagePacketRate : 0;
      p.srcBps = p.dur > 0 ? file.size * 8 / p.dur : 0;
      var tg = target(p.w, p.h, false, { res: Math.min(1080, Math.min(p.w, p.h)), quality: cfg.quality, audio: 'remove' });
      try { p.shot = await grab(M, p.vt, tg.width, tg.height, Math.min(1, p.dur / 4)); } catch (e) { p.shot = null; }
      try { p.av1 = await M.canEncodeVideo('av1', { width: tg.width, height: tg.height, bitrate: 2000000 }); } catch (e) { p.av1 = false; }
      return p;
    } catch (e) {
      dispose(p);
      throw e;
    }
  }

  function dispose(p) { if (p && p.input) { try { p.input.dispose(); } catch (e) { /* schon frei */ } p.input = null; } }

  function stats(p, o, tg) {
    return {
      orig_name: p.file.name, orig_mime: p.file.type || '', orig_bytes: p.size, width: tg.width, height: tg.height,
      duration: p.dur, fps: p.fps, codec_in: p.vcodec || '', video_bps: tg.vbps,
      note: 'Auflösung ' + (o.res ? o.res + 'p' : 'Original') + ', ' + quality(o.quality).label + ', Ton ' + (o.audio === 'keep' ? 'an' : 'aus')
    };
  }

  /** Ton: AAC bis 160 kbit/s kopieren, sonst (und andere Codecs) nach AAC 128 kbit/s; abwählbar. */
  async function audioOptions(M, p, o) {
    if (!p.at || o.audio === 'remove') return { discard: true };
    var aac = { codec: 'aac', quality: new M.Quality({ bitrate: cfg.audioBps }) };
    if (p.acodec === 'aac' && (!p.abps || p.abps <= AUDIO_MAX)) return {};
    var can = false;
    try { can = await M.canEncodeAudio('aac', { numberOfChannels: Math.min(2, await p.at.getNumberOfChannels()), sampleRate: await p.at.getSampleRate(), bitrate: cfg.audioBps }); } catch (e) { can = false; }
    if (can) return aac;
    return p.acodec === 'aac' ? {} : aac; // AAC kopieren, wenn der Browser nicht kodieren kann; sonst meldet convert() den Fehler
  }

  /** Datenrate bei festem Quantisierer qp aus Stichproben (bis 8 × SEG s, ~30 % der Länge, mit Anfang und Ende). */
  async function sampleRate(job, p, video, qp, segs, done, part, label) {
    var M = p.M, bits = 0, secs = 0;
    for (var k = 0; k < segs.length; k++) {
      if (job.cancelled) throw canceled();
      var inp = new M.Input({ source: new M.BlobSource(p.file), formats: M.ALL_FORMATS });
      try {
        var out = new M.Output({ format: new M.Mp4OutputFormat(), target: new M.BufferTarget() });
        var v = Object.assign({}, video, { quality: new M.Quality({ quantizer: qp }) });
        var c = await M.Conversion.init({ input: inp, output: out, tracks: 'primary', video: v, audio: { discard: true }, trim: { start: segs[k][0], end: segs[k][1] } });
        if (!c.isValid) throw new Error('Stichprobe nicht möglich');
        job.conv = c;
        await c.execute();
        bits += out.target.buffer.byteLength * 8;
        secs += segs[k][1] - segs[k][0];
      } finally {
        try { inp.dispose(); } catch (e) { /* frei */ }
      }
      if (job.onProgress) job.onProgress(done + part * (k + 1) / segs.length, (label ? label + ': ' : '') + 'Bewegung wird analysiert …');
    }
    return secs ? bits / secs : 0;
  }

  /** Quantisierer, der AIM × Zielrate trifft: zwei Stichproben-Durchgänge, Steigung je Video, zur kleineren Datei gerundet. */
  async function pickQp(job, p, tg, video, label) {
    var q = QPAR[video.codec] || QPAR.avc;
    var dur = p.dur, n = Math.max(3, Math.min(8, Math.round(dur * 0.3 / SEG)));
    if (!(dur >= 1)) return null;
    var segs = dur <= n * SEG * 1.2 ? [[0, dur]] : Array.from({ length: n }, function (_, k) { var st = (dur - SEG) * k / (n - 1); return [st, st + SEG]; });
    var aim = tg.vbps * AIM;
    var rA = await sampleRate(job, p, video, q.probe, segs, 0, 0.15, label);
    if (!rA) return null;
    var qB = Math.round(q.probe + q.half * Math.log2(rA / aim));
    if (Math.abs(qB - q.probe) < q.step) qB = q.probe + (rA > aim ? q.step : -q.step);
    qB = Math.max(q.lo, Math.min(q.hi, qB));
    var rB = await sampleRate(job, p, video, qB, segs, 0.15, 0.15, label);
    var k = rB ? (Math.log2(rA) - Math.log2(rB)) / (qB - q.probe) : 0; // log2-Bits je Quantisierer-Schritt
    var exact = q.probe + (Math.log2(rA) - Math.log2(aim)) / (k > 0.3 / q.half ? k : 1 / q.half);
    return Math.max(q.lo, Math.min(q.hi, Math.ceil(exact - 0.05)));
  }

  /** Welche weiteren Fassungen für dieses Video in Frage kommen. */
  function extraKeys(p, o) {
    var keys = [], main = Math.min(p.w, p.h) > (o.res || Infinity) ? o.res : Math.min(p.w, p.h);
    if (main > MOBILE_RES) keys.push('mobile');
    if (p.av1) keys.push('av1');
    return keys;
  }

  /** Zielwerte einer weiteren Fassung. */
  function extraTarget(p, o, key) {
    if (key === 'mobile') {
      var m = target(p.w, p.h, !!p.at, { res: MOBILE_RES, quality: o.quality, audio: o.audio }), mv = Math.min(m.vbps, MOBILE_VBPS);
      return { width: m.width, height: m.height, scaled: m.scaled, vbps: mv, total: mv + (m.total - m.vbps) };
    }
    var tg = target(p.w, p.h, !!p.at, o), v = Math.round(tg.vbps * AV1_FACTOR);
    return { width: tg.width, height: tg.height, scaled: tg.scaled, vbps: v, total: v + (tg.total - tg.vbps) };
  }

  /** Eine weitere Fassung kodieren (Handy: H.264 720p, AV1: Hauptauflösung). */
  async function encodeExtra(job, p, o, key) {
    var M = p.M, tg = extraTarget(p, o, key), label = cfg.extras[key];
    var video = { width: tg.width, height: tg.height, fit: 'fill', codec: key === 'av1' ? 'av1' : 'avc', forceTranscode: true, allowTransformationMetadata: false, keyFrameInterval: KEYFRAME };
    if (p.fps > 31) video.frameRate = 30;
    var audio = await audioOptions(M, p, o);
    var qp = null;
    try { qp = await pickQp(job, p, tg, video, label); } catch (e) { if (e && e.canceled) throw e; qp = null; }
    var prog = job.onProgress;
    job.onProgress = function (x) { if (prog) prog(x, label); };
    try {
      var output = await encode(job, p, video, audio, qp, tg, qp ? 0.3 : 0);
    } finally {
      job.onProgress = prog;
    }
    var base = p.file.name.replace(/\.[^.]+$/, '');
    return { key: key, label: label, width: tg.width, height: tg.height, file: new File([output.target.buffer], base + (key === 'av1' ? '-av1' : '-mobil') + '.mp4', { type: 'video/mp4' }) };
  }

  /** Ganzes Video kodieren (qp: fester Quantisierer mit Datenrate als Ersatz; sonst Datenrate). */
  async function encode(job, p, video, audio, qp, tg, from) {
    var M = p.M;
    var input = p.input;
    if (!input || input.disposed) { input = new M.Input({ source: new M.BlobSource(p.file), formats: M.ALL_FORMATS }); p.input = input; }
    var v = Object.assign({}, video, { quality: qp ? new M.Quality({ quantizer: qp, bitrate: tg.vbps }) : new M.Quality({ bitrate: tg.vbps }) });
    var output = new M.Output({ format: new M.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new M.BufferTarget() });
    var conv = await M.Conversion.init({ input: input, output: output, tracks: 'primary', video: v, audio: audio });
    var lost = conv.discardedTracks.filter(function (d) { return d.reason !== 'discarded_by_user'; });
    if (!conv.isValid || lost.some(function (d) { return d.track.isVideoTrack(); })) {
      throw new Error('Dein Browser kann dieses Video nicht nach MP4 umwandeln.');
    }
    if (lost.length && !audio.discard) {
      throw new Error('Dein Browser kann den Ton nicht nach AAC umwandeln – mit Chrome, Edge oder Safari klappt es (oder Ton abwählen).');
    }
    job.conv = conv;
    if (job.cancelled) throw canceled();
    conv.onProgress = function (x) { if (job.onProgress) job.onProgress(from + (1 - from) * x); };
    try {
      await conv.execute();
    } catch (e) {
      if (job.cancelled || (e && e.name === 'ConversionCanceledError') || e instanceof M.ConversionCanceledError) throw canceled();
      throw e;
    }
    try { input.dispose(); } catch (e) { /* frei */ }
    p.input = null;
    return output;
  }

  /**
   * Umwandeln mit Einstellung o. force: auch dann neu kodieren, wenn die Datei schon klein genug ist.
   * job: { cancelled, onProgress(x, label), onMain(r) }. onMain bekommt die Hauptfassung, sobald sie fertig ist (Upload kann
   * starten), danach entstehen die weiteren Fassungen aus o.extras (Fehler dort brechen die Hauptfassung nicht ab).
   * @return {Promise<{file, poster, stats, unchanged, extras: Array}>}
   */
  async function convert(job, p, o, force) {
    var t0 = Date.now(), M = p.M, file = p.file, r;
    try {
      var tg = target(p.w, p.h, !!p.at, o), st = stats(p, o, tg);
      if (!force && isSmall(p, o)) {
        st.unchanged = 1; st.width = p.w; st.height = p.h;
        r = { file: file, poster: p.shot && p.shot.blob, stats: st, unchanged: true };
      } else {
        if (job.cancelled) throw canceled();
        var video = {
          width: tg.width, height: tg.height, fit: 'fill', codec: 'avc',
          forceTranscode: true, allowTransformationMetadata: false, keyFrameInterval: KEYFRAME
        };
        if (p.fps > 31) video.frameRate = 30; // 50/60 fps vom Handy: halbe Bildzahl, mehr Bits je Bild
        var audio = await audioOptions(M, p, o);
        var qp = null;
        try { qp = await pickQp(job, p, tg, video); } catch (e) { if (e && e.canceled) throw e; qp = null; } // ohne Quantisierer-Modus: Datenrate
        var output = await encode(job, p, video, audio, qp, tg, qp ? 0.3 : 0);
        // Sicherung: deutlich über dem Ziel (Stichproben nicht typisch) → ein Durchgang mit stärkerer Kompression.
        if (qp && output.target.buffer.byteLength * 8 / p.dur > tg.total * 1.05 && qp < QPAR.avc.hi) {
          if (job.onProgress) job.onProgress(0.3, 'Etwas zu groß – zweiter Durchgang …');
          output = await encode(job, p, video, audio, Math.min(QPAR.avc.hi, qp + 2), tg, 0.3);
          st.note += ', zweiter Durchgang';
        }
        if (qp) st.note += ', Quantisierer ' + qp;
        var out = new File([output.target.buffer], file.name.replace(/\.[^.]+$/, '') + '.mp4', { type: 'video/mp4', lastModified: Date.now() });
        st.ms = Date.now() - t0;
        // Eine MP4 mit H.264, die nicht kleiner wird, bleibt wie sie ist – außer man hat es ausdrücklich so gewählt.
        if (!force && p.isMp4 && p.vcodec === 'avc' && out.size >= file.size * 0.95) {
          st.unchanged = 1; st.width = p.w; st.height = p.h; st.note += ' – nicht kleiner, Original behalten';
          r = { file: file, poster: p.shot && p.shot.blob, stats: st, unchanged: true };
        } else {
          r = { file: out, poster: p.shot && p.shot.blob, stats: st, unchanged: false };
        }
      }
      r.extras = [];
      if (job.onMain) job.onMain(r);
      var keys = (o.extras || []).filter(function (k) { return extraKeys(p, o).indexOf(k) !== -1; });
      for (var k = 0; k < keys.length; k++) {
        if (job.cancelled) break;
        try {
          r.extras.push(await encodeExtra(job, p, o, keys[k]));
        } catch (e) {
          if (e && e.canceled) break;
          r.extrasNote = (r.extrasNote ? r.extrasNote + ' ' : '') + cfg.extras[keys[k]] + ' nicht möglich: ' + msg(e);
        }
      }
      return r;
    } finally {
      dispose(p);
    }
  }

  /* ------------------------------------------------------------------ Fenster unten rechts */

  var panel = null, list = null, hideTimer = null;

  function ensurePanel() {
    if (panel) { panel.hidden = false; return; }
    panel = el('section', 'rv-panel');
    panel.setAttribute('aria-label', 'Videos verkleinern');
    var head = el('div', 'rv-panel__head');
    head.appendChild(el('strong', '', 'Videos verkleinern'));
    var close = el('button', 'rv-panel__close', '×');
    close.type = 'button';
    close.setAttribute('aria-label', 'Fenster schließen');
    close.addEventListener('click', function () {
      if (working() && !window.confirm('Videos werden noch bearbeitet. Fenster trotzdem schließen? Die Arbeit läuft im Hintergrund weiter.')) return;
      panel.hidden = true;
    });
    head.appendChild(close);
    list = el('div', 'rv-panel__list');
    panel.appendChild(head);
    panel.appendChild(list);
    document.body.appendChild(panel);
  }

  function working() { return busy || active > 0 || queue.length > 0 || Object.keys(byPid).length > 0; }

  /** Zeile im Fenster für einen Auftrag. */
  function ui(job) {
    ensurePanel();
    clearTimeout(hideTimer);
    var row = el('div', 'rv-item'), thumb = el('div', 'rv-item__thumb'), body = el('div', 'rv-item__body');
    var name = el('div', 'rv-item__name', job.name), size = el('div', 'rv-item__size', job.size ? mb(job.size) : '');
    var opts = el('div', 'rv-opts'), est = el('div', 'rv-item__est'), sub = el('div', 'rv-item__sub');
    var bar = el('div', 'rv-bar'), fill = el('span'), state = el('div', 'rv-item__state'), acts = el('div', 'rv-item__actions');
    state.setAttribute('role', 'status');
    bar.appendChild(fill);
    [name, size, opts, est, bar, state, sub, acts].forEach(function (x) { body.appendChild(x); });
    opts.hidden = true; est.hidden = true; bar.hidden = true; sub.hidden = true;
    row.appendChild(thumb); row.appendChild(body);
    list.appendChild(row);
    var api = {
      row: row, opts: opts, est: est,
      state: function (t) { state.textContent = t; },
      sub: function (t) { sub.hidden = !t; sub.textContent = t || ''; },
      size: function (t) { size.textContent = t; },
      progress: function (x) { bar.hidden = false; fill.style.width = Math.round(Math.max(0, Math.min(1, x)) * 100) + '%'; },
      thumb: function (src) { thumb.innerHTML = ''; var i = el('img'); i.alt = ''; i.src = src; thumb.appendChild(i); },
      actions: function (items) {
        acts.innerHTML = '';
        (items || []).forEach(function (a) {
          var b = el('button', 'button button-small' + (a[2] ? ' button-primary' : ''), a[0]);
          b.type = 'button';
          b.addEventListener('click', a[1]);
          acts.appendChild(b);
        });
      },
      note: function (t) { var n = el('div', 'rv-item__note', t); body.insertBefore(n, acts); row.classList.add('has-note'); },
      done: function (t, kind) {
        api.actions([]); bar.hidden = true; opts.hidden = true; est.hidden = true; state.textContent = t;
        row.classList.add('is-' + (kind || 'ok')); job.finished = true; job.failed = kind === 'error';
        if (job.onFinish) job.onFinish();
        autoHide();
      },
      fail: function (t) { api.done(t, 'error'); }
    };
    return api;
  }

  /** Nach 8 s ausblenden, wenn alles glatt lief; Fehler und Hinweise bleiben stehen, bis man schließt. */
  function autoHide() {
    clearTimeout(hideTimer);
    if (!list) return;
    hideTimer = setTimeout(function () {
      if (working() || list.querySelector('.rv-item.is-error, .rv-item.has-note') || !list.children.length) return;
      panel.hidden = true;
      list.innerHTML = '';
    }, 8000);
  }

  /** Hinweis ohne Verkleinern (Browser/Format kann es nicht). */
  function note(name, text) {
    var job = { name: name, size: 0 };
    var u = ui(job);
    u.done(text, 'note');
    u.note('Wird unverändert hochgeladen.');
  }

  function enqueue(job) {
    queue.push(job);
    pump();
  }

  async function pump() {
    if (busy) return;
    var job = queue.shift();
    if (!job) { autoHide(); return; }
    busy = true;
    try { await job.run(); } catch (e) { if (job.ui && !job.finished) job.ui.fail('Fehler: ' + msg(e)); }
    busy = false;
    pump();
  }

  window.addEventListener('beforeunload', function (e) {
    if (busy || active || queue.length) { e.preventDefault(); e.returnValue = ''; }
  });

  /**
   * Auswahl im Fenster: Auflösung, Qualität, Ton, geschätzte Größe, Countdown.
   * @return {Promise<{action: 'compress'|'skip'|'cancel', opts: Object, force: boolean}>}
   */
  function choose(job, p, withSkip) {
    var o = defaults(p), u = job.ui, left = cfg.countdown, timer = null;
    return new Promise(function (resolve) {
      u.opts.innerHTML = '';
      var res = el('select'), q = el('select'), snd = el('input');
      RES.forEach(function (r) {
        if (r < Math.min(p.w, p.h)) { var op = el('option', '', r + 'p'); op.value = r; res.appendChild(op); }
      });
      var orig = el('option', '', 'Original (' + Math.min(p.w, p.h) + 'p)'); orig.value = 0; orig.title = p.w + '×' + p.h; res.appendChild(orig);
      res.value = String(o.res);
      cfg.qualities.forEach(function (x) {
        var op = el('option', '', x.label); op.value = x.key; q.appendChild(op);
      });
      q.value = o.quality;
      snd.type = 'checkbox';
      snd.checked = !!p.at && o.audio === 'keep';
      snd.disabled = !p.at;
      var lr = el('label', 'rv-opts__field'); lr.appendChild(el('span', '', 'Auflösung')); lr.appendChild(res);
      var lq = el('label', 'rv-opts__field'); lq.appendChild(el('span', '', 'Qualität')); lq.appendChild(q);
      var ls = el('label', 'rv-opts__check'); ls.appendChild(snd); ls.appendChild(document.createTextNode(p.at ? ' Ton' : ' kein Ton'));
      [lr, lq, ls].forEach(function (x) { u.opts.appendChild(x); });
      // Weitere Fassungen für den Hero: Handy (720p) und AV1 (modern, kleiner)
      var row2 = el('div', 'rv-opts__extras'), boxes = {};
      Object.keys(cfg.extras).forEach(function (key) {
        var b = el('input'), l = el('label', 'rv-opts__check');
        b.type = 'checkbox';
        b.checked = o.extras.indexOf(key) !== -1;
        boxes[key] = { box: b, label: l, text: document.createTextNode('') };
        l.appendChild(b); l.appendChild(boxes[key].text);
        row2.appendChild(l);
      });
      u.opts.appendChild(row2);
      u.opts.hidden = false; u.est.hidden = false;

      function read() {
        o = { res: parseInt(res.value, 10) || 0, quality: q.value, audio: snd.checked ? 'keep' : 'remove', extras: [] };
        var ok = extraKeys(p, o);
        Object.keys(boxes).forEach(function (key) {
          var b = boxes[key], can = ok.indexOf(key) !== -1;
          b.box.disabled = !can;
          b.text.textContent = ' ' + cfg.extras[key] + (can ? '' : key === 'av1' ? ' (Browser kann es nicht)' : ' (nicht nötig)');
          if (can && b.box.checked) o.extras.push(key);
        });
      }
      function show() {
        var e = estimate(p, o), t = '';
        if (isSmall(p, o)) t = 'Schon klein genug – bleibt unverändert (' + mb(p.size) + ')';
        else t = '≈ ' + mb(e) + ' (' + pct(1 - e / p.size) + ')';
        if (e > cfg.maxBytes) t += ' · über ' + mb(cfg.maxBytes) + ' – bitte Qualität oder Auflösung senken';
        else if (e > cfg.maxUpload) t += ' · wird in Stücken hochgeladen';
        o.extras.forEach(function (key) {
          var x = extraTarget(p, o, key);
          t += ' · ' + cfg.extras[key] + ' ≈ ' + mb((x.vbps * AIM + (x.total - x.vbps)) * p.dur / 8);
        });
        u.est.textContent = t;
        u.est.classList.toggle('is-warn', e > cfg.maxBytes);
      }
      function finish(action, force) {
        clearInterval(timer);
        u.opts.hidden = true; u.est.hidden = true;
        resolve({ action: action, opts: o, force: !!force });
      }
      function stopCountdown() {
        if (!timer) return;
        clearInterval(timer); timer = null;
        u.state('Einstellung angepasst – mit „Jetzt verkleinern“ starten.');
      }
      [res, q, snd].concat(Object.keys(boxes).map(function (k) { return boxes[k].box; })).forEach(function (x) {
        x.addEventListener('change', function () { read(); show(); stopCountdown(); });
        x.addEventListener('focus', stopCountdown);
      });
      var acts = [['Jetzt verkleinern', function () { read(); finish('compress', true); }, true]];
      if (withSkip) acts.push(['Ohne Verkleinern hochladen', function () { finish('skip'); }]);
      acts.push(['Abbrechen', function () { finish('cancel'); }]);
      u.actions(acts);
      job.cancel = function () { job.cancelled = true; finish('cancel'); };
      read(); show();
      function tick() {
        if (left <= 0) { finish('compress', false); return; }
        u.state('Startet in ' + left + ' s mit dieser Einstellung …');
        left--;
      }
      tick();
      timer = setInterval(tick, 1000);
    });
  }

  /* ------------------------------------------------------------------ Upload (Plupload) */

  function parseId(text) {
    var s = String(text || '').trim();
    if (/^\d+$/.test(s)) return parseInt(s, 10); // Medien › Datei hinzufügen (async-upload.php, short=1)
    try { var d = JSON.parse(s); return d && d.success && d.data && d.data.id ? parseInt(d.data.id, 10) : 0; } catch (e) { return 0; }
  }

  function refresh(id) {
    if (window.wp && wp.media && wp.media.attachment) {
      try { wp.media.attachment(id).fetch(); } catch (e) { /* kein Medien-Dialog */ }
    }
  }

  function summary(r, orig) {
    if (r.unchanged) return 'Fertig – unverändert hochgeladen (' + mb(r.file.size) + ').';
    return 'Fertig: ' + mb(orig) + ' → ' + mb(r.file.size) + ' (' + pct(1 - r.file.size / orig) + ').';
  }

  function stepCancel(job) {
    return function () { job.cancelled = true; if (job.conv) job.conv.cancel().catch(function () {}); };
  }

  /** Neues Video aus Plupload: lesen, Auswahl, dann in die Warteschlange zum Verkleinern. */
  async function uploadJob(up, nat) {
    var job = { up: up, file: nat, name: nat.name, size: nat.size };
    job.ui = ui(job);
    job.ui.state('Video wird gelesen …');
    job.cancel = stepCancel(job);
    job.ui.actions([['Abbrechen', function () { job.cancel(); }]]);
    job.onProgress = function (x, label) { job.ui.progress(x); job.ui.state((label || 'Wird verkleinert …') + ' ' + Math.round(x * 100) + ' %'); };
    active++;
    var p = null, choice;
    try {
      p = await probe(nat);
      if (p.shot) job.ui.thumb(p.shot.thumb);
      job.ui.size(mb(nat.size) + ' · ' + p.w + '×' + p.h + ' · ' + duration(p.dur) + (p.at ? ' · mit Ton' : ''));
      choice = job.cancelled ? { action: 'cancel' } : await choose(job, p, true);
    } catch (e) {
      // Nicht lesbar: Original hochladen (mit Hinweis), sofern es durchpasst.
      active--;
      job.ui.note('Nicht verkleinert: ' + msg(e));
      upload(job, { file: nat, poster: null, unchanged: true, stats: { orig_name: nat.name, orig_mime: nat.type || '', orig_bytes: nat.size, unchanged: 1, note: msg(e) } });
      return;
    }
    active--;
    if (choice.action === 'cancel') { dispose(p); job.ui.done('Abgebrochen – nicht hochgeladen.', 'muted'); return; }
    if (choice.action === 'skip') {
      dispose(p);
      upload(job, { file: nat, poster: p.shot && p.shot.blob, unchanged: true, stats: { orig_name: nat.name, orig_mime: nat.type || '', orig_bytes: nat.size, width: p.w, height: p.h, duration: p.dur, unchanged: 1, note: 'ohne Verkleinern hochgeladen' } });
      return;
    }
    job.cancel = stepCancel(job);
    job.ui.state('Wartet auf das Verkleinern …');
    job.ui.actions([
      ['Ohne Verkleinern hochladen', function () { job.skip = true; job.cancel(); }],
      ['Abbrechen', function () { job.cancel(); }]
    ]);
    job.run = async function () {
      var r, extrasDone;
      job.extrasP = new Promise(function (res) { extrasDone = res; });
      // Hauptfassung fertig → schon hochladen; die weiteren Fassungen entstehen währenddessen (eigene Zeile im Fenster).
      job.onMain = function (main) {
        job.mainSent = true;
        upload(job, main);
        job.onProgress = function (x, label) { job.ui.sub((label || 'Fassung') + ' … ' + Math.round(x * 100) + ' %'); };
      };
      try {
        if (job.cancelled) throw canceled();
        r = await convert(job, p, choice.opts, choice.force);
      } catch (e) {
        dispose(p);
        extrasDone([]);
        if (job.mainSent) return;
        if (job.cancelled && !job.skip) { job.ui.done('Abgebrochen – nicht hochgeladen.', 'muted'); return; }
        r = { file: nat, poster: p.shot && p.shot.blob, unchanged: true, stats: { orig_name: nat.name, orig_mime: nat.type || '', orig_bytes: nat.size, unchanged: 1, note: job.skip ? 'ohne Verkleinern hochgeladen' : msg(e) } };
        if (!job.skip) job.ui.note('Nicht verkleinert: ' + msg(e));
        upload(job, r);
        return;
      }
      if (r.extrasNote) job.ui.note(r.extrasNote);
      job.ui.sub(r.extras.length ? 'Fassungen fertig: ' + r.extras.map(function (x) { return x.label + ' ' + mb(x.file.size); }).join(' · ') : '');
      extrasDone(r.extras);
      if (!job.mainSent) upload(job, r);
    };
    enqueue(job);
  }

  /** Ergebnis in die Plupload-Warteschlange; über dem Upload-Limit in Stücken. */
  function upload(job, r) {
    var up = job.up, nat = job.file;
    job.ui.actions([]);
    if (r.file.size > cfg.maxBytes) {
      job.ui.fail((r.file === nat ? 'Zu groß' : 'Auch verkleinert noch ' + mb(r.file.size)) + ' – höchstens ' + mb(cfg.maxBytes) + '. Bitte kürzen oder eine kleinere Einstellung wählen.');
      return;
    }
    if (r.file.size > cfg.maxUpload && !(up.features && up.features.chunks)) {
      job.ui.fail('Zu groß für einen Upload (' + mb(cfg.maxUpload) + ') und dieser Browser kann nicht in Stücken hochladen.');
      return;
    }
    if (up.__royalsDead) { job.ui.fail('Das Upload-Fenster wurde geschlossen – bitte das Video erneut hochladen.'); return; }
    job.result = r;
    var how = r.file.size > cfg.maxUpload ? ' in Stücken' : '';
    job.ui.state(r.unchanged ? 'Wird unverändert' + how + ' hochgeladen …' : 'Verkleinert ' + mb(nat.size) + ' → ' + mb(r.file.size) + ' (' + pct(1 - r.file.size / nat.size) + ') – wird' + how + ' hochgeladen …');
    passed.add(r.file);
    if (r.file.size > cfg.maxUpload) big.add(r.file);
    pending.set(r.file, job);
    up.addFile(r.file);
    if (up.state !== plupload.STARTED) setTimeout(function () { if (up.state !== plupload.STARTED && up.files.length) up.start(); }, 50);
  }

  async function afterUpload(job, id) {
    var r = job.result;
    if (!id) { job.ui.done(summary(r, job.size), 'ok'); return; }
    job.ui.state('Standbild wird gespeichert …');
    try {
      var d = await post('royals_webp_video_attach', { id: id, nonce: cfg.nonceUp, stats: JSON.stringify(r.stats) }, { poster: r.poster });
      if (!d || !d.success) throw new Error(d && d.data && d.data.message ? d.data.message : 'unbekannter Fehler');
      refresh(id);
    } catch (e) {
      job.ui.note('Standbild nicht gespeichert: ' + e.message);
    }
    var extras = await (job.extrasP || Promise.resolve([]));
    if (extras.length) {
      try {
        await sendExtras(job, id, extras);
        job.ui.sub('Fassungen gespeichert: ' + extras.map(function (x) { return x.label + ' ' + mb(x.file.size); }).join(' · '));
        refresh(id);
      } catch (e) {
        job.ui.note('Fassungen nicht gespeichert: ' + msg(e));
      }
    }
    job.ui.done(summary(r, job.size), 'ok');
  }

  function hook(up) {
    if (up.__royalsVideo) return;
    up.__royalsVideo = true;
    var baseChunk = up.settings.chunk_size || 0;
    // Stücke nur für die eigenen großen Videos – alle anderen Dateien wie bisher in einem Stück.
    up.bind('BeforeUpload', function (u, f) {
      var n = f.getNative && f.getNative();
      if (n && big.has(n)) { u.settings.chunk_size = cfg.chunk; u.settings.send_file_name = true; u.settings.send_chunk_number = true; } else { u.settings.chunk_size = baseChunk; }
    }, null, 100);
    up.bind('FileFiltered', function (u, f) {
      var n = f.getNative && f.getNative(), j = n && pending.get(n);
      if (j) { byPid[f.id] = j; pending.delete(n); }
    });
    up.bind('UploadProgress', function (u, f) {
      var j = byPid[f.id];
      if (j) { j.ui.progress(f.percent / 100); j.ui.state('Wird hochgeladen … ' + f.percent + ' %'); }
    }, null, 100);
    up.bind('FileUploaded', function (u, f, res) {
      var j = byPid[f.id];
      if (!j) return;
      delete byPid[f.id];
      afterUpload(j, parseId(res && res.response));
    }, null, 100);
    // Datei aus der Warteschlange genommen oder Uploader beendet (Medien-Dialog geschlossen): Auftrag nicht hängen lassen.
    up.bind('FilesRemoved', function (u, files) {
      files.forEach(function (f) {
        var j = byPid[f.id];
        if (!j) return;
        delete byPid[f.id];
        if (!j.finished) j.ui.fail('Upload abgebrochen.');
      });
    });
    up.bind('Destroy', function (u) {
      u.__royalsDead = true;
      Object.keys(byPid).forEach(function (id) {
        var j = byPid[id];
        if (j.up !== u) return;
        delete byPid[id];
        if (!j.finished) j.ui.fail('Das Upload-Fenster wurde geschlossen – bitte das Video erneut hochladen.');
      });
    });
    up.bind('Error', function (u, err) {
      var f = err && err.file, j = f && byPid[f.id];
      if (!j && f && f.getNative) { j = pending.get(f.getNative()); if (j) pending.delete(f.getNative()); }
      if (!j) return;
      if (f) delete byPid[f.id];
      j.ui.fail(err.code === plupload.FILE_SIZE_ERROR ? 'Zu groß für den Upload (höchstens ' + mb(cfg.maxUpload) + ').' : 'Upload fehlgeschlagen: ' + (err.message || err.code));
    }, null, 100);
  }

  if (window.plupload && plupload.addFileFilter) {
    // Ersetzt den Standardfilter (gleiche Prüfung) und fängt davor die Videos ab.
    plupload.addFileFilter('max_file_size', function (maxSize, file, cb) {
      var up = this, nat = file.getNative ? file.getNative() : null;
      hook(up);
      if (nat && !passed.has(nat) && isVideo(file.name, file.type) && cfg.auto) {
        if (supported() && convertible(file.name)) {
          uploadJob(up, nat);
          cb(false); // Original nicht hochladen – die MP4 kommt nach dem Verkleinern
          return;
        }
        note(file.name, supported()
          ? 'Das Format .' + ext(file.name) + ' kann nicht umgewandelt werden. Tipp: vorher als MP4 exportieren.'
          : 'Dieser Browser kann Videos nicht verkleinern. Mit aktuellem Chrome, Edge oder Safari klappt es.');
      }
      var max = nat && big.has(nat) ? cfg.maxBytes : plupload.parseSize(maxSize);
      if (file.size !== undefined && max && file.size > max) {
        up.trigger('Error', { code: plupload.FILE_SIZE_ERROR, message: plupload.translate('File size error.'), file: file });
        cb(false);
      } else {
        cb(true);
      }
    });
  }

  /* ------------------------------------------------------------------ Bestand (Abschnitt „Videos“, Dateidetails) */

  function swap(id, data) {
    var tr = document.querySelector('tr[data-rv-row="' + id + '"]');
    if (tr && data.row) { var t = document.createElement('tbody'); t.innerHTML = data.row; tr.replaceWith(t.firstElementChild); }
    document.querySelectorAll('[data-rv-field="' + id + '"]').forEach(function (f) {
      if (!data.field) return;
      var d = document.createElement('div'); d.innerHTML = data.field; f.replaceWith(d.firstElementChild);
    });
    refresh(id);
    countBig();
  }

  /** Große Datei in Stücken an royals_webp_video_part; gibt das token zurück. */
  async function sendParts(job, file, id, nonce, scope, show) {
    var token = Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(12)), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    var n = Math.ceil(file.size / cfg.chunk);
    for (var k = 0; k < n; k++) {
      var part = new File([file.slice(k * cfg.chunk, (k + 1) * cfg.chunk)], 'stueck-' + k + '.bin', { type: 'application/octet-stream' });
      var d = await post('royals_webp_video_part', { id: id, nonce: nonce, token: token, index: k, scope: scope || '' }, { part: part });
      if (!d || !d.success) throw new Error(d && d.data && d.data.message ? d.data.message : 'Stück ' + (k + 1) + ' nicht gespeichert');
      if (show) show((k + 1) / n, k + 1, n);
    }
    return token;
  }

  /** Weitere Fassungen zu einem Video-Anhang speichern (groß: in Stücken). Gibt die letzte Antwort zurück (Zeile/Feld). */
  async function sendExtras(job, id, extras) {
    var last = null;
    for (var k = 0; k < extras.length; k++) {
      var x = extras[k], fields = { id: id, key: x.key, nonce: cfg.nonceUp, stats: JSON.stringify({ width: x.width, height: x.height }) }, files = {};
      job.ui.sub(x.label + ' wird gespeichert …');
      if (x.file.size > cfg.maxUpload) {
        fields.token = await sendParts(job, x.file, id, cfg.nonceUp, 'extra', function (f, i, n) { job.ui.sub(x.label + ' wird gespeichert … Stück ' + i + ' von ' + n); });
      } else {
        files.file = x.file;
      }
      var d = await post('royals_webp_video_extra', fields, files);
      if (!d || !d.success) throw new Error(x.label + ': ' + (d && d.data && d.data.message ? d.data.message : 'nicht gespeichert'));
      last = d.data;
    }
    return last;
  }

  /** Vorhandenes Video: laden, lesen, Auswahl, verkleinern, ersetzen. Gibt ein Promise zurück, das am Ende erfüllt ist. */
  function existingJob(btn) {
    var id = parseInt(btn.getAttribute('data-rv-compress'), 10);
    var job = { id: id, src: btn.getAttribute('data-src'), name: btn.getAttribute('data-name') || ('video-' + id + '.mp4'), size: 0 };
    var done = new Promise(function (resolve) { job.onFinish = resolve; });
    job.ui = ui(job);
    job.cancel = stepCancel(job);
    job.onProgress = function (x, label) { job.ui.progress(x); job.ui.state((label || 'Wird verkleinert …') + ' ' + Math.round(x * 100) + ' %'); };
    btn.disabled = true;
    function stop(e) {
      if (e && e.canceled) job.ui.done('Abgebrochen – nichts geändert.', 'muted');
      else job.ui.fail('Nicht verkleinert: ' + msg(e));
      btn.disabled = false;
    }
    (async function () {
      var p = null, choice;
      active++;
      try {
        job.ui.state('Video wird geladen …');
        job.ui.actions([['Abbrechen', function () { job.cancel(); }]]);
        var res = await fetch(job.src, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('Video nicht abrufbar (HTTP ' + res.status + ')');
        var blob = await res.blob();
        if (job.cancelled) throw canceled();
        job.file = new File([blob], job.name, { type: blob.type || '' });
        job.ui.state('Video wird gelesen …');
        p = await probe(job.file);
        if (p.shot) job.ui.thumb(p.shot.thumb);
        job.ui.size(mb(p.size) + ' · ' + p.w + '×' + p.h + ' · ' + duration(p.dur) + (p.at ? ' · mit Ton' : ''));
        choice = job.cancelled ? { action: 'cancel' } : await choose(job, p, false);
      } catch (e) {
        active--; dispose(p); stop(e); return;
      }
      active--;
      if (choice.action !== 'compress') { dispose(p); stop(canceled()); return; }
      job.cancel = stepCancel(job);
      job.ui.state('Wartet auf das Verkleinern …');
      job.ui.actions([['Abbrechen', function () { job.cancel(); }]]);
      job.run = async function () {
        try {
          if (job.cancelled) throw canceled();
          var r = await convert(job, p, choice.opts, choice.force);
          if (job.cancelled) throw canceled();
          if (r.unchanged) {
            // Kein Standbild bisher: wenigstens das nachtragen.
            var hasThumb = document.querySelector('tr[data-rv-row="' + id + '"] .rv-thumb img');
            if (!hasThumb && r.poster) {
              var a = await post('royals_webp_video_attach', { id: job.id, nonce: cfg.nonceUp, stats: JSON.stringify(r.stats) }, { poster: r.poster });
              if (a && a.success) swap(job.id, a.data);
            }
            if (r.extras.length) {
              var dx = await sendExtras(job, job.id, r.extras);
              if (dx) swap(job.id, dx);
              job.ui.sub('');
            }
            job.ui.done(r.extras.length ? 'Schon klein genug – Fassungen ergänzt: ' + r.extras.map(function (x) { return x.label; }).join(', ') + '.' : 'Schon klein genug – nichts zu tun.', 'ok');
            btn.disabled = false;
            return;
          }
          if (r.file.size > cfg.maxBytes) throw new Error('Auch verkleinert noch ' + mb(r.file.size) + ' – höchstens ' + mb(cfg.maxBytes) + '.');
          var fields = { id: job.id, nonce: cfg.nonce, stats: JSON.stringify(r.stats) }, files = { poster: r.poster };
          if (r.file.size + (r.poster ? r.poster.size : 0) > cfg.maxUpload) {
            job.ui.actions([['Abbrechen', function () { job.cancel(); }]]);
            fields.token = await sendParts(job, r.file, job.id, cfg.nonce, '', function (f, i, n) { job.ui.progress(f); job.ui.state('Wird gespeichert … Stück ' + i + ' von ' + n); });
          } else {
            files.file = r.file;
          }
          job.ui.actions([]);
          job.ui.progress(1);
          job.ui.state('Wird gespeichert …');
          var d = await post('royals_webp_video_replace', fields, files);
          if (!d || !d.success) throw new Error(d && d.data && d.data.message ? d.data.message : 'Speichern fehlgeschlagen');
          swap(job.id, d.data);
          var done = d.data.msg || 'Fertig.';
          if (r.extras.length) {
            try {
              var dx2 = await sendExtras(job, job.id, r.extras);
              if (dx2) swap(job.id, dx2);
              job.ui.sub('');
              done += ' · Fassungen: ' + r.extras.map(function (x) { return x.label + ' ' + mb(x.file.size); }).join(', ');
            } catch (e2) {
              job.ui.note('Fassungen nicht gespeichert: ' + msg(e2));
            }
          }
          if (r.extrasNote) job.ui.note(r.extrasNote);
          job.ui.done(done, 'ok');
        } catch (e) {
          dispose(p);
          stop(e);
        }
      };
      enqueue(job);
    })();
    return done;
  }

  function countBig() {
    var all = document.querySelector('[data-rv-all]');
    if (!all) return;
    var n = document.querySelectorAll('tr[data-rv-row][data-status="big"] [data-rv-compress]').length;
    all.textContent = 'Alle ' + n + ' zu großen Videos verkleinern';
    if (!allRunning) all.disabled = !n || !cfg.nonce || !supported();
  }

  var allRunning = false, stopAll = false;

  async function compressAll() {
    var all = document.querySelector('[data-rv-all]'), stop = document.querySelector('[data-rv-stop]');
    allRunning = true; stopAll = false;
    all.disabled = true; if (stop) stop.disabled = false;
    var ids = Array.prototype.map.call(document.querySelectorAll('tr[data-rv-row][data-status="big"]'), function (tr) { return tr.getAttribute('data-rv-row'); });
    for (var k = 0; k < ids.length && !stopAll; k++) {
      var btn = document.querySelector('tr[data-rv-row="' + ids[k] + '"] [data-rv-compress]');
      if (btn && !btn.disabled) await existingJob(btn);
    }
    allRunning = false;
    if (stop) stop.disabled = true;
    countBig();
  }

  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target : null;
    if (!t) return;
    var c = t.closest('[data-rv-compress]'), r = t.closest('[data-rv-restore]');
    if (c) {
      e.preventDefault();
      if (!supported()) { window.alert('Dieser Browser kann Videos nicht verkleinern. Bitte ein aktuelles Chrome, Edge oder Safari verwenden.'); return; }
      existingJob(c);
    } else if (r) {
      e.preventDefault();
      if (!window.confirm('Original wiederherstellen? Die verkleinerte Datei wird gelöscht, Adressen werden zurückgestellt.')) return;
      var id = parseInt(r.getAttribute('data-rv-restore'), 10);
      r.disabled = true;
      post('royals_webp_video_restore', { id: id, nonce: cfg.nonce }).then(function (d) {
        if (!d || !d.success) throw new Error(d && d.data && d.data.message ? d.data.message : 'Fehler');
        swap(id, d.data);
      }).catch(function (err) { r.disabled = false; window.alert('Wiederherstellen fehlgeschlagen: ' + err.message); });
    } else if (t.closest('[data-rv-all]')) {
      e.preventDefault();
      if (window.confirm('Alle zu großen Videos nacheinander verkleinern? Je Video kannst du die Einstellung ' + cfg.countdown + ' s lang ändern, sonst gilt die Vorgabe. Originale werden gesichert. Den Tab dabei offen lassen.')) compressAll();
    } else if (t.closest('[data-rv-stop]')) {
      e.preventDefault();
      stopAll = true;
      t.closest('[data-rv-stop]').disabled = true;
    }
  });

  function initSection() {
    var sec = document.querySelector('[data-rv-section]');
    if (!sec) return;
    if (!supported()) {
      var s = sec.querySelector('[data-rv-support]');
      if (s) { s.hidden = false; s.textContent = 'Dieser Browser kann Videos nicht verkleinern. Bitte ein aktuelles Chrome, Edge oder Safari verwenden – das Hochladen klappt trotzdem, nur ohne Verkleinern.'; }
      sec.querySelectorAll('[data-rv-compress]').forEach(function (b) { b.disabled = true; });
    }
    countBig();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initSection); else initSection();

  // Für Tests und die Konsole.
  window.RoyalsVideo = { probe: probe, convert: convert, target: target, estimate: estimate, supported: supported, lib: lib };
})();
