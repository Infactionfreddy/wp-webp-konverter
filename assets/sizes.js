(function(){
'use strict';
var T = window.royalsWebpSizes || {};
document.addEventListener('click', function(e){
	var b = e.target.closest && e.target.closest('.rwu-copy');
	if(!b) return;
	e.preventDefault();
	var u = b.getAttribute('data-url');
	(navigator.clipboard ? navigator.clipboard.writeText(u) : Promise.reject()).then(function(){
		b.textContent = T.copied;
		setTimeout(function(){ b.textContent = T.copy; }, 1500);
	}, function(){ window.prompt(T.prompt, u); });
});
})();
