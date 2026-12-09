/* West Kelowna Civic Data: Official Community Plan explorer. Leaflet only. */
(function () {
	'use strict';

	var NAVY = '#011640', PINK = '#FFD6D6', GREY = '#848484', FADE = '#e9e2dc';

	var GROUP_NOTES = {
		low: 'Mostly single detached homes, often with suites or carriage houses.',
		growth: 'Townhouses, apartments and mixed use, including the urban and neighbourhood centres.',
		employment: 'Shops, offices, tourism, industry, the business park, schools and other public buildings.',
		parks: 'Parks, open space and natural areas.',
		rural: 'Farmland, rural residential lots and resource land.',
		cda: 'Larger sites set aside for a future comprehensive plan.'
	};
	var OVERLAYS = [
		{ key: 'growth', label: 'Growth boundary', on: true, style: { color: NAVY, weight: 2.5, dashArray: '6 5', fill: false } },
		{ key: 'centres', label: 'Urban and neighbourhood centres', on: true, style: { color: NAVY, weight: 2, fillColor: NAVY, fillOpacity: 0.08 } },
		{ key: 'alr', label: 'Agricultural Land Reserve', on: false, style: { color: '#00785f', weight: 1.5, dashArray: '2 4', fillColor: '#00b894', fillOpacity: 0.12 } },
		{ key: 'bpark', label: 'Business park', on: false, style: { color: '#1b4f9c', weight: 2, dashArray: '8 3', fill: false } },
		{ key: 'dpa18', label: 'Wildfire interface DP area', on: false, style: { color: '#b23a2b', weight: 1.5, dashArray: '4 3', fillColor: '#b23a2b', fillOpacity: 0.08 } },
		{ key: 'dpa17', label: 'Aquatic ecosystem DP area', on: false, style: { color: '#1f6fb2', weight: 1.5, fillColor: '#1f6fb2', fillOpacity: 0.12 } },
		{ key: 'dpa20', label: 'Terrestrial ecosystem DP area', on: false, style: { color: '#2e7d32', weight: 1.5, fillColor: '#2e7d32', fillOpacity: 0.1 } },
		{ key: 'dpa19', label: 'Form and character DP area', on: false, style: { color: '#6a4ce2', weight: 1.5, dashArray: '3 3', fill: false } }
	];

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function num(v, d) {
		if (v === null || v === undefined || isNaN(v)) { return 'n/a'; }
		return Number(v).toLocaleString('en-CA', { maximumFractionDigits: d || 0, minimumFractionDigits: d || 0 });
	}
	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html !== undefined) { e.innerHTML = html; }
		return e;
	}

	function OCP(root) {
		this.root = root;
		this.q = function (r) { return root.querySelector('[data-role="' + r + '"]'); };
		this.view = 'landuse';
		this.only = null; // Highlight one land use group.
		this.load();
	}

	OCP.prototype.load = function () {
		var self = this;
		this.q('kpis').innerHTML = '<p class="wkcd-loading">Loading City data&hellip;</p>';
		fetch(this.root.getAttribute('data-endpoint'), { credentials: 'same-origin' })
			.then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
			.then(function (d) { self.data = d; self.build(); })
			.catch(function () {
				self.q('kpis').innerHTML = '<p class="wkcd-error">The City data could not be loaded right now. Please try again later.</p>';
			});
	};

	OCP.prototype.G = function (k) { return this.data.groups[k] || { label: k, color: GREY }; };

	OCP.prototype.build = function () {
		this.kpis();
		this.map();
		this.detail();
		this.breakdown();
		this.changes();
		this.coverage();
		this.search();
		this.foot();
	};

	OCP.prototype.kpis = function () {
		var d = this.data, c = d.coverage, box = this.q('kpis');
		var changedPct = d.compared_ha ? d.changed_ha / d.compared_ha * 100 : null;
		var items = [
			[num(d.designations.length), 'Land use designations', 'In the current OCP'],
			[num(c.growth, 1) + '%', 'Inside the growth boundary', 'Share of the city\'s land'],
			[num(c.alr, 1) + '%', 'In the Agricultural Land Reserve', 'Share of the city\'s land'],
			[changedPct === null ? 'n/a' : num(changedPct, 1) + '%', 'Changed land use group', 'Compared with the previous OCP']
		];
		box.innerHTML = '';
		items.forEach(function (k) {
			box.appendChild(el('div', 'wkcd-kpi', '<span class="wkcd-kpi-val">' + esc(k[0]) + '</span><span class="wkcd-kpi-lab">' + esc(k[1]) + '</span><span class="wkcd-kpi-note">' + esc(k[2]) + '</span>'));
		});
	};

	/* ------------------------------------------------------------------ */
	/* Map                                                                 */
	/* ------------------------------------------------------------------ */

	OCP.prototype.styleFor = function (p) {
		var g = this.G(p.g), faded = false;
		if (this.only && p.g !== this.only) { faded = true; }
		if (this.view === 'changed' && !p.x) { faded = true; }
		return { color: '#fff7f1', weight: 0.6, fillColor: faded ? FADE : g.color, fillOpacity: faded ? 0.5 : 0.62 };
	};

	OCP.prototype.restyle = function () {
		var self = this;
		this.lu.eachLayer(function (l) { l.setStyle(self.styleFor(l.feature.properties)); });
		this.legend();
	};

	OCP.prototype.map = function () {
		var self = this, L = window.L, d = this.data;
		var m = L.map(this.q('map'), { scrollWheelZoom: false, zoomSnap: 0.25 });
		this.lmap = m;
		L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors | Data: City of West Kelowna'
		}).addTo(m);

		var names = {};
		d.designations.forEach(function (x) { names[x.code] = x.name; });
		this.names = names;

		this.lu = L.geoJSON(d.landuse, {
			style: function (f) { return self.styleFor(f.properties); },
			onEachFeature: function (f, layer) {
				layer.bindTooltip(esc(names[f.properties.c] || f.properties.c) + (f.properties.x ? '<br><em>Changed group from the previous OCP</em>' : ''), { sticky: true });
				layer.on('click', function (e) { self.lookupPoint(e.latlng.lat, e.latlng.lng, 'Selected point on the map'); });
			}
		}).addTo(m);
		m.fitBounds(this.lu.getBounds(), { padding: [10, 10] });

		// Overlays.
		this.overlays = {};
		var box = this.q('layers');
		OVERLAYS.forEach(function (o) {
			var fc = d.layers[o.key];
			if (!fc || !fc.features || !fc.features.length) { return; }
			var lay = L.geoJSON(fc, {
				style: function () { return o.style; },
				interactive: o.key === 'centres',
				onEachFeature: function (f, layer) {
					if (o.key === 'centres' && f.properties && f.properties.n) {
						layer.bindTooltip(esc(f.properties.n) + ' centre', { sticky: true });
						layer.on('click', function (e) { self.lookupPoint(e.latlng.lat, e.latlng.lng, 'Selected point on the map'); });
					}
				}
			});
			self.overlays[o.key] = lay;
			if (o.on) { lay.addTo(m); }
			var id = self.root.id + '-ov-' + o.key;
			var sw = '<span class="wkcd-sw-line" style="border-color:' + o.style.color + ';border-style:' + (o.style.dashArray ? 'dashed' : 'solid') + ';background:' + (o.style.fill === false ? 'transparent' : (o.style.fillColor || 'transparent')) + '" aria-hidden="true"></span>';
			var lab = el('label', 'wkcd-toggle', '<input type="checkbox" id="' + id + '"' + (o.on ? ' checked' : '') + '> ' + sw + esc(o.label));
			lab.querySelector('input').addEventListener('change', function () {
				if (this.checked) { lay.addTo(m); } else { m.removeLayer(lay); }
			});
			box.appendChild(lab);
		});

		// View switch.
		var vbox = this.q('views');
		[['landuse', 'Current land use'], ['changed', 'What changed']].forEach(function (v) {
			var b = el('button', 'wkcd-chip', esc(v[1]));
			b.type = 'button';
			b.setAttribute('aria-pressed', v[0] === self.view ? 'true' : 'false');
			b.addEventListener('click', function () {
				self.view = v[0];
				vbox.querySelectorAll('.wkcd-chip').forEach(function (c) { c.setAttribute('aria-pressed', 'false'); });
				b.setAttribute('aria-pressed', 'true');
				self.restyle();
			});
			vbox.appendChild(b);
		});
		this.legend();
	};

	OCP.prototype.legend = function () {
		var self = this, box = this.q('legend');
		var html = '<div class="wkcd-legend-title">' + (this.view === 'changed' ? 'Areas whose land use group changed, coloured by their new group' : 'Land use group (click one to highlight it)') + '</div><div class="wkcd-legend-row">';
		Object.keys(this.data.groups).forEach(function (k) {
			var g = self.G(k);
			html += '<button type="button" class="wkcd-legend-item wkcd-legend-btn' + (self.only === k ? ' is-on' : '') + '" data-g="' + esc(k) + '" aria-pressed="' + (self.only === k) + '"><i style="background:' + g.color + '"></i>' + esc(g.label) + '</button>';
		});
		box.innerHTML = html + '</div>';
		box.querySelectorAll('[data-g]').forEach(function (b) {
			b.addEventListener('click', function () {
				var k = b.getAttribute('data-g');
				self.only = self.only === k ? null : k;
				self.restyle();
				self.detail();
			});
		});
	};

	OCP.prototype.detail = function () {
		var self = this, d = this.data, box = this.q('detail');
		var keys = this.only ? [this.only] : Object.keys(d.groups);
		var html = '<h3 class="wkcd-h3">' + (this.only ? esc(this.G(this.only).label) : 'What the colours mean') + '</h3>';
		keys.forEach(function (k) {
			var g = self.G(k);
			var list = d.designations.filter(function (x) { return x.group === k; });
			var ha = list.reduce(function (a, x) { return a + x.ha; }, 0);
			html += '<div class="wkcd-gdesc"><p><span class="wkcd-sw" style="background:' + g.color + '"></span><strong>' + esc(g.label) + '</strong> ' + esc(num(ha)) + ' ha</p>' +
				'<p class="wkcd-note">' + esc(GROUP_NOTES[k] || '') + '</p>' +
				(self.only ? '<ul class="wkcd-dlist">' + list.map(function (x) { return '<li>' + esc(x.name) + ' <span>' + esc(num(x.ha)) + ' ha</span></li>'; }).join('') + '</ul>' : '') +
				'</div>';
		});
		html += '<p class="wkcd-note">Click anywhere on the map to see what applies at that spot.</p>';
		box.innerHTML = html;
	};

	/* ------------------------------------------------------------------ */
	/* Address search and lookup                                           */
	/* ------------------------------------------------------------------ */

	OCP.prototype.search = function () {
		var self = this, input = this.q('q'), list = this.q('suggest'), timer = null, items = [], active = -1;
		function close() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
		function render() {
			list.innerHTML = items.map(function (it, i) {
				return '<li role="option" id="' + self.root.id + '-opt-' + i + '" aria-selected="' + (i === active) + '" data-i="' + i + '">' + esc(it.label) + '</li>';
			}).join('');
			list.hidden = !items.length;
			input.setAttribute('aria-expanded', items.length ? 'true' : 'false');
			if (active >= 0) { input.setAttribute('aria-activedescendant', self.root.id + '-opt-' + active); }
			list.querySelectorAll('li').forEach(function (li) {
				li.addEventListener('mousedown', function (e) { e.preventDefault(); choose(+li.getAttribute('data-i')); });
			});
		}
		function choose(i) {
			var it = items[i];
			if (!it) { return; }
			input.value = it.label;
			close();
			self.lookupPoint(it.lat, it.lon, it.label);
		}
		input.addEventListener('input', function () {
			clearTimeout(timer);
			var v = input.value.trim();
			if (v.length < 3) { items = []; render(); return; }
			timer = setTimeout(function () {
				fetch(self.root.getAttribute('data-search') + '?q=' + encodeURIComponent(v), { credentials: 'same-origin' })
					.then(function (r) { return r.ok ? r.json() : []; })
					.then(function (res) { items = Array.isArray(res) ? res : []; active = -1; render(); })
					.catch(function () { items = []; render(); });
			}, 250);
		});
		input.addEventListener('keydown', function (e) {
			if (list.hidden) { return; }
			if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(items.length - 1, active + 1); render(); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, active - 1); render(); }
			else if (e.key === 'Enter') { e.preventDefault(); choose(active < 0 ? 0 : active); }
			else if (e.key === 'Escape') { close(); }
		});
		input.addEventListener('blur', function () { setTimeout(close, 150); });
	};

	OCP.prototype.lookupPoint = function (lat, lon, label) {
		var self = this, box = this.q('result'), L = window.L;
		box.innerHTML = '<p class="wkcd-loading">Checking the City\'s maps for ' + esc(label) + '&hellip;</p>';
		if (this.marker) { this.lmap.removeLayer(this.marker); }
		this.marker = L.circleMarker([lat, lon], { radius: 8, color: '#fff7f1', weight: 3, fillColor: NAVY, fillOpacity: 1 }).addTo(this.lmap);
		this.lmap.setView([lat, lon], Math.max(this.lmap.getZoom(), 15));
		fetch(this.root.getAttribute('data-lookup') + '?lat=' + encodeURIComponent(lat) + '&lon=' + encodeURIComponent(lon), { credentials: 'same-origin' })
			.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
			.then(function (res) {
				if (!res.ok) { box.innerHTML = '<p class="wkcd-error">' + esc(res.j && res.j.error ? res.j.error : 'Lookup failed. Please try again.') + '</p>'; return; }
				self.renderResult(res.j, label);
			})
			.catch(function () { box.innerHTML = '<p class="wkcd-error">Lookup failed. Please try again.</p>'; });
	};

	OCP.prototype.renderResult = function (r, label) {
		var self = this;
		function row(t, v) { return '<div><dt>' + esc(t) + '</dt><dd>' + v + '</dd></div>'; }
		function yes(b) { return b ? 'Yes' : 'No'; }
		var ocp = r.ocp, prev = r.ocp_prev, changed = '';
		if (ocp && prev && ocp.group !== prev.group) { changed = '<span class="wkcd-badge">Changed group</span>'; }
		var ocpTxt = ocp ? '<span class="wkcd-sw" style="background:' + this.G(ocp.group).color + '"></span>' + esc(ocp.name || ocp.code) + '<small>' + esc(this.G(ocp.group).label) + '</small>' : 'Not designated';
		var html = '<div class="wkcd-card"><h4 class="wkcd-h3">' + esc(label) + '</h4><dl class="wkcd-dl">' +
			row('Neighbourhood', esc(r.neighbourhood || 'Not in a named neighbourhood')) +
			row('Current OCP land use', ocpTxt) +
			row('Previous OCP land use', (prev ? esc(prev.name || prev.code) : 'n/a') + changed) +
			row('Zoning', r.zoning ? esc(r.zoning.code) + (r.zoning.name ? '<small>' + esc(r.zoning.name) + '</small>' : '') : 'n/a') +
			row('Urban or neighbourhood centre', esc(r.centre || 'No')) +
			row('Inside the growth boundary', yes(r.in_growth)) +
			row('Agricultural Land Reserve', yes(r.in_alr)) +
			row('Development permit areas', r.dpa && r.dpa.length ? esc(r.dpa.join(', ')) : 'None') +
			(r.business_park ? row('Business park', 'Yes') : '') +
			(r.land_use_contract ? row('Land use contract', 'Yes') : '') +
			'</dl><p class="wkcd-note">From the City\'s public map data. Maps can lag behind recent bylaw changes, so confirm with the City before making decisions.</p></div>';
		this.q('result').innerHTML = html;
	};

	/* ------------------------------------------------------------------ */
	/* Breakdown, changes, coverage                                        */
	/* ------------------------------------------------------------------ */

	OCP.prototype.breakdown = function () {
		var self = this, d = this.data, sel = this.q('area');
		sel.innerHTML = '<option value="">Whole city</option>' + Object.keys(d.by_hood || {}).map(function (h) { return '<option value="' + esc(h) + '">' + esc(h) + '</option>'; }).join('');
		sel.addEventListener('change', function () { self.renderBars(sel.value); });
		this.renderBars('');
	};

	OCP.prototype.renderBars = function (hood) {
		var self = this, d = this.data, rows;
		if (!hood) {
			rows = d.designations.map(function (x) { return { name: x.name, group: x.group, ha: x.ha }; });
		} else {
			var counts = d.by_hood[hood] || {};
			rows = d.designations.filter(function (x) { return counts[x.code]; }).map(function (x) { return { name: x.name, group: x.group, ha: counts[x.code] }; });
		}
		rows.sort(function (a, b) { return b.ha - a.ha; });
		var total = rows.reduce(function (a, r) { return a + r.ha; }, 0) || 1;
		var max = rows.length ? rows[0].ha : 1;
		this.q('breakdown-title').textContent = 'How land is designated' + (hood ? ' in ' + hood : ' across the city');
		var box = this.q('bars');
		box.innerHTML = '';
		rows.forEach(function (r) {
			var g = self.G(r.group);
			var row = el('div', 'wkcd-bar wkcd-bar-static');
			row.innerHTML = '<span class="wkcd-bar-name">' + esc(r.name) + '</span>' +
				'<span class="wkcd-bar-track"><span class="wkcd-bar-fill" style="width:' + Math.max(0.6, r.ha / max * 100) + '%;background:' + g.color + '"></span></span>' +
				'<span class="wkcd-bar-val">' + esc(num(r.ha / total * 100, 1)) + '%</span>';
			row.title = r.name + ': ' + num(r.ha) + ' ha (' + g.label + ')';
			box.appendChild(row);
		});
		this.q('bars-note').textContent = hood
			? 'Share of the neighbourhood\'s designated land, estimated from a 1 hectare sample grid. Bar colours match the map groups.'
			: 'Share of all designated land, using the City\'s own polygon areas. Bar colours match the map groups.';
	};

	OCP.prototype.changes = function () {
		var self = this, d = this.data, t = d.transitions || {};
		var rows = Object.keys(t).filter(function (k) { var p = k.split('>'); return p[0] !== p[1]; })
			.map(function (k) { var p = k.split('>'); return { from: p[0], to: p[1], ha: t[k] }; })
			.sort(function (a, b) { return b.ha - a.ha; }).slice(0, 12);
		var pct = d.compared_ha ? d.changed_ha / d.compared_ha * 100 : 0;
		this.q('change-note').textContent = 'About ' + num(d.changed_ha) + ' hectares (' + num(pct, 1) + '% of the land compared) moved to a different land use group between the previous OCP (Bylaw 100) and the current one (Bylaw 300). ' +
			'Switch the map to "What changed" to see where. Figures come from a 1 hectare sample grid. The groups are my grouping of each bylaw\'s designations, so the comparison is approximate.';
		if (!rows.length) { this.q('changes').innerHTML = ''; return; }
		var h = '<table class="wkcd-table"><thead><tr><th scope="col">Previous OCP group</th><th scope="col">Current OCP group</th><th scope="col">Hectares</th></tr></thead><tbody>';
		rows.forEach(function (r) {
			h += '<tr><th scope="row"><span class="wkcd-sw" style="background:' + self.G(r.from).color + '"></span>' + esc(self.G(r.from).label) + '</th>' +
				'<td style="text-align:left"><span class="wkcd-sw" style="background:' + self.G(r.to).color + '"></span>' + esc(self.G(r.to).label) + '</td><td>' + esc(num(r.ha)) + '</td></tr>';
		});
		this.q('changes').innerHTML = h + '</tbody></table>';
	};

	OCP.prototype.coverage = function () {
		var d = this.data, c = d.coverage, names = d.dpa_names || {};
		var items = [
			['growth', 'Inside the growth boundary'],
			['centres', 'Inside an urban or neighbourhood centre'],
			['alr', 'Agricultural Land Reserve']
		];
		Object.keys(names).forEach(function (id) { if (c['dpa' + id] !== undefined) { items.push(['dpa' + id, names[id] + ' development permit area']); } });
		this.q('coverage').innerHTML = items.map(function (it) {
			return '<div class="wkcd-stage"><span class="wkcd-stage-val">' + esc(num(c[it[0]], 1)) + '%</span><span class="wkcd-stage-lab">' + esc(it[1]) + '</span></div>';
		}).join('') + '<p class="wkcd-note" style="grid-column:1/-1">Share of the city\'s land, from a 1 hectare sample grid. The slope development permit area is too detailed to map here, but the address lookup checks it.</p>';
	};

	OCP.prototype.foot = function () {
		var dt = new Date(this.data.updated);
		this.q('foot').innerHTML =
			'<p><strong>Sources:</strong> City of West Kelowna public map services: OCP Land Use Bylaw 300 and Bylaw 100, OCP centres and growth boundary, Agricultural Land Reserve, business park, development permit areas, Zoning Bylaw 0320, neighbourhoods and civic addresses. ' +
			'Data refreshes automatically each day. Last refreshed ' + esc(dt.toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' })) + '.</p>' +
			'<p><strong>Please note:</strong> this is an independent tool built by Councillor Justin Chapman from the City\'s open data. It is not an official City of West Kelowna product or consultation, and the bylaws themselves are the legal reference.</p>';
	};

	function boot() {
		document.querySelectorAll('.wkcd-ocp[data-endpoint]').forEach(function (r) {
			if (!r.__wkcd && window.L) { r.__wkcd = new OCP(r); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
