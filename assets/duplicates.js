(function(){
'use strict';
var C = window.royalsDupes || {}, T = C.i18n || {}, ajax = C.ajax, nonce = C.nonce;
var $ = function(s, c){ return (c||document).querySelector(s); }, $$ = function(s, c){ return Array.prototype.slice.call((c||document).querySelectorAll(s)); };
function post(action, data){ var fd = new FormData(); fd.append('action', action); fd.append('nonce', nonce); Object.keys(data||{}).forEach(function(k){ fd.append(k, data[k]); }); return fetch(ajax, {method:'POST', credentials:'same-origin', body:fd}).then(function(r){ return r.json(); }); }

var scan = $('#rd-scan');
scan.addEventListener('click', function(){
	scan.disabled = true;
	var st = $('#rd-scan-status');
	(function step(){
		post('royals_dupes_scan').then(function(d){
			if(!d.success){ st.textContent = T.error + ' ' + (d.data||T.unknown); scan.disabled = false; return; }
			if(d.data.phase === 'fp'){ st.textContent = T.checking.replace('%1$d', d.data.total - d.data.left).replace('%2$d', d.data.total); step(); return; }
			st.textContent = T.doneGroups.replace('%d', d.data.groups); location.reload();
		}).catch(function(e){ st.textContent = T.network + ' ' + e; scan.disabled = false; });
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
		post('royals_dupes_ignore', {ids: g.dataset.ids}).then(function(d){ if(d.success){ g.classList.add('is-done'); $('.rd-pick', g).checked = false; $('.rd-result', g).textContent = T.ignored; } });
	});
});

var merge = $('#rd-merge');
if(merge){ merge.addEventListener('click', function(){
	var todo = $$('.rd-group:not(.is-done)').filter(function(g){ return $('.rd-pick', g).checked; });
	if(!todo.length){ alert(T.pickFirst); return; }
	if(!confirm(T.confirmMerge.replace('%d', todo.length))) return;
	merge.disabled = true;
	var st = $('#rd-merge-status'), n = 0;
	(function next(){
		var g = todo.shift();
		if(!g){ st.textContent = T.mergedN.replace('%d', n); setTimeout(function(){ location.reload(); }, 1200); return; }
		var keep = ($('input[type=radio]:checked', g)||{}).value;
		var dups = g.dataset.ids.split(',').filter(function(id){ return id !== keep; });
		st.textContent = T.merging.replace('%d', n+1);
		post('royals_dupes_merge', {keep: keep, dups: dups.join(',')}).then(function(d){
			var ok = d.success && d.data.items.every(function(i){ return i.status === 'ok'; });
			$('.rd-result', g).textContent = d.success ? d.data.items.map(function(i){ return '#' + i.id + ' ' + i.msg; }).join(' · ') : (T.error + ' ' + d.data);
			if(ok){ g.classList.add('is-done'); n++; }
			next();
		}).catch(function(e){ $('.rd-result', g).textContent = T.network + ' ' + e; next(); });
	})();
}); }

$$('.rd-undo').forEach(function(b){
	b.addEventListener('click', function(){
		b.disabled = true;
		post('royals_dupes_undo', {id: b.dataset.id}).then(function(d){ b.closest('tr').querySelector('td:nth-child(3)').textContent = d.success ? d.data.items[0].msg : T.error; b.remove(); });
	});
});
var undoAll = $('#rd-undo-all');
if(undoAll){ undoAll.addEventListener('click', function(){
	if(!confirm(T.confirmUndoAll)) return;
	undoAll.disabled = true;
	var st = $('#rd-undo-status');
	(function step(){
		post('royals_dupes_undo', {id: 'all'}).then(function(d){
			if(!d.success){ st.textContent = T.error; return; }
			st.textContent = T.remaining.replace('%d', d.data.remaining);
			if(d.data.remaining > 0 && d.data.items.length){ step(); } else { st.textContent = T.done; setTimeout(function(){ location.reload(); }, 1000); }
		});
	})();
}); }
		})();
