/* Hover card of a main character (#368). Fetches the fragment on first
   mouseenter per player, caches it, shows it next to the hovered trigger.
   The card stays open while the pointer moves from trigger to card. */
(function () {
	'use strict';

	var script = document.currentScript;
	var base = script ? script.getAttribute('data-url') : '';
	if (!base) { return; }

	var HIDE_DELAY = 150;
	var cache = {};
	var tip = null;
	var current = null;   // player id being hovered
	var anchor = null;    // trigger currently hovered
	var timer = null;

	function url(id) {
		return base.replace(/\/0\/card/, '/' + id + '/card');
	}

	function cancelHide() {
		if (timer) { clearTimeout(timer); timer = null; }
	}

	function hideSoon() {
		cancelHide();
		timer = setTimeout(function () {
			current = null;
			anchor = null;
			if (tip) { tip.style.display = 'none'; }
		}, HIDE_DELAY);
	}

	function place(el) {
		var r = el.getBoundingClientRect();
		var left = r.left + window.pageXOffset;
		var maxLeft = window.pageXOffset + document.documentElement.clientWidth - tip.offsetWidth - 8;
		var below = r.bottom + window.pageYOffset + 6;
		var above = r.top + window.pageYOffset - tip.offsetHeight - 6;
		var overflows = r.bottom + 6 + tip.offsetHeight > document.documentElement.clientHeight;
		tip.style.top = ((overflows && above > window.pageYOffset) ? above : below) + 'px';
		tip.style.left = Math.max(window.pageXOffset + 4, Math.min(left, maxLeft)) + 'px';
	}

	function ensureTip() {
		if (tip) { return; }
		tip = document.createElement('div');
		tip.className = 'bbguild-card-tip';
		tip.addEventListener('mouseenter', cancelHide);
		tip.addEventListener('mouseleave', hideSoon);
		document.body.appendChild(tip);
	}

	function show(el, html) {
		ensureTip();
		tip.innerHTML = html; // server-escaped fragment of our own route
		tip.style.display = 'block';
		place(el);
		// bbTips / Wowhead links in the fragment
		if (window.$WowheadPower && window.$WowheadPower.refreshLinks) {
			window.$WowheadPower.refreshLinks();
		}
	}

	function enter(e) {
		var el = e.currentTarget;
		var id = el.getAttribute('data-bbguild-card');
		if (!/^\d+$/.test(id || '')) { return; }
		cancelHide();
		current = id;
		anchor = el;

		if (cache[id] !== undefined) {
			if (cache[id] !== null) { show(el, cache[id]); }
			return;
		}
		cache[id] = null; // in flight / failed: no repeat requests
		var xhr = new XMLHttpRequest();
		xhr.open('GET', url(id));
		xhr.onload = function () {
			if (xhr.status !== 200) { delete cache[id]; return; }
			cache[id] = xhr.responseText;
			// late response: only if still hovering this player, at the
			// trigger hovered now (several posts can share a player)
			if (current === id && anchor) { show(anchor, cache[id]); }
		};
		xhr.onerror = function () { delete cache[id]; };
		xhr.send();
	}

	var nodes = document.querySelectorAll('[data-bbguild-card]');
	for (var i = 0; i < nodes.length; i++) {
		nodes[i].addEventListener('mouseenter', enter);
		nodes[i].addEventListener('mouseleave', hideSoon);
	}
})();
