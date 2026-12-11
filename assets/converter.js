(function () {
	'use strict';
	if (typeof royalsWebp === 'undefined') { return; }
	var actions = { batch: 'royals_webp_batch', restore: 'royals_webp_restore', sizes: 'royals_webp_sizes' };
	var totals = royalsWebp.totals;
	var done = 0;
	var running = false;
	var mode = 'batch';
	var cursor = 0;
	var failed = [];
	var byId = function (id) { return document.getElementById(id); };
	var buttons = ['rw-start', 'rw-restore', 'rw-sizes'];
	function log(message) {
		var element = byId('rw-log');
		element.hidden = false;
		element.textContent += message + '\n';
		element.scrollTop = element.scrollHeight;
	}
	function post(action, extra) {
		var form = new FormData();
		form.append('action', action);
		form.append('nonce', royalsWebp.nonce);
		Object.keys(extra || {}).forEach(function (key) { form.append(key, extra[key]); });
		return fetch(royalsWebp.ajax, { method: 'POST', credentials: 'same-origin', body: form }).then(function (response) { return response.json(); });
	}
	function stop(reload) {
		running = false;
		byId('rw-stop').disabled = true;
		if (reload) { window.setTimeout(function () { window.location.reload(); }, 1200); }
		else { buttons.forEach(function (id) { byId(id).disabled = false; }); }
	}
	function step() {
		if (!running) { return; }
		post(actions[mode], { after: cursor, exclude: failed.join(',') }).then(function (response) {
			if (!response.success) { log('Fehler: ' + (response.data || 'unbekannt')); stop(); return; }
			response.data.items.forEach(function (item) { done++; log('#' + item.id + ' ' + (item.file || '') + ' – ' + item.status + (item.msg ? ': ' + item.msg : '')); });
			if (response.data.cursor) { cursor = response.data.cursor; }
			var remaining = 'remaining' in response.data ? response.data.remaining : (response.data.more ? Math.max(1, totals[mode] - done) : 0);
			var percent = done + remaining ? Math.round(done / (done + remaining) * 100) : 100;
			byId('rw-bar').style.width = percent + '%';
			byId('rw-bar').setAttribute('aria-valuenow', percent);
			byId('rw-status').textContent = done + ' erledigt, ' + remaining + ' offen';
			if (remaining > 0 && response.data.items.length) { step(); }
			else { log('Fertig.'); stop(true); }
		}).catch(function (error) { log('Netzwerkfehler: ' + error); stop(); });
	}
	function start(nextMode) {
		mode = nextMode; running = true; done = 0; cursor = 0; failed = [];
		byId('rw-progress').hidden = false;
		buttons.forEach(function (id) { byId(id).disabled = true; });
		byId('rw-stop').disabled = false;
		log({ batch: 'Starte Umstellung …', restore: 'Starte Wiederherstellung …', sizes: 'Ergänze fehlende Größen …' }[mode]);
		step();
	}
	byId('rw-start').addEventListener('click', function () { if (window.confirm('Alle JPEG/PNG-Bilder und unbewegten GIFs nach WebP umstellen? Originale werden gesichert.')) { start('batch'); } });
	byId('rw-restore').addEventListener('click', function () { if (window.confirm('Alle umgestellten Bilder aus der Sicherung wiederherstellen?')) { start('restore'); } });
	byId('rw-sizes').addEventListener('click', function () { start('sizes'); });
	byId('rw-stop').addEventListener('click', function () { log('Gestoppt – Fortsetzen jederzeit mit dem jeweiligen Knopf.'); stop(); });
	byId('rw-analyze').addEventListener('click', function () { this.disabled = true; post('royals_webp_analyze').then(function () { window.location.reload(); }); });
	var quality = byId('quality');
	if (quality) { quality.addEventListener('input', function () { byId('rw-q').textContent = this.value; }); }
}());
