/* Hover card of a main character (#368). Fetches the fragment on first
   mouseenter per player, caches it, shows it next to the trigger. */
(function () {
	'use strict';

	var script = document.currentScript;
	var base = script ? script.getAttribute('data-url') : '';
	if (!base) { return; }

	var cache = {};
	var tip = null;
	var current = null;

	function url(id) {
		return base.replace(/\/0\/card/, '/' + id + '/card');
	}

	function place(el) {
		var r = el.getBoundingClientRect();
		var top = r.bottom + window.pageYOffset + 6;
		var left = r.left + window.pageXOffset;
		var maxLeft = window.pageXOffset + document.documentElement.clientWidth - tip.offsetWidth - 8;
		tip.style.top = top + 'px';
		tip.style.left = Math.max(window.pageXOffset + 4, Math.min(left, maxLeft)) + 'px';
	}

	function show(el, html) {
		if (!tip) {
			tip = document.createElement('div');
			tip.className = 'bbguild-card-tip';
			document.body.appendChild(tip);
		}
		tip.innerHTML = html; // server-escaped fragment of our own route
		tip.style.display = 'block';
		place(el);
		// bbTips / Wowhead links in the fragment
		if (window.$WowheadPower && window.$WowheadPower.refreshLinks) {
			window.$WowheadPower.refreshLinks();
		}
	}

	function hide() {
		current = null;
		if (tip) { tip.style.display = 'none'; }
	}

	function enter(e) {
		var el = e.currentTarget;
		var id = el.getAttribute('data-bbguild-card');
		if (!/^\d+$/.test(id || '')) { return; }
		current = id;

		if (cache[id] !== undefined) {
			if (cache[id] !== null) { show(el, cache[id]); }
			return;
		}
		cache[id] = null; // in flight / failed: no repeat requests
		var xhr = new XMLHttpRequest();
		xhr.open('GET', url(id));
		xhr.onload = function () {
			if (xhr.status !== 200) { return; }
			cache[id] = xhr.responseText;
			if (current === id) { show(el, cache[id]); }
		};
		xhr.send();
	}

	var nodes = document.querySelectorAll('[data-bbguild-card]');
	for (var i = 0; i < nodes.length; i++) {
		nodes[i].addEventListener('mouseenter', enter);
		nodes[i].addEventListener('mouseleave', hide);
	}
})();
