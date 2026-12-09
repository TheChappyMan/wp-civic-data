/* West Kelowna Civic Data: neighbourhood dashboard. No dependencies except Leaflet. */
(function () {
	'use strict';

	var RAMP = ['#D5DBE6', '#9EAAC2', '#66789A', '#33466F', '#011640'];
	var NODATA = '#EFE7E1';
	var NAVY = '#011640';
	var PINK = '#FFD6D6';

	var METRICS = [
		{ key: 'pop', label: 'Residents', long: 'Estimated residents (2021 Census)', fmt: 'int' },
		{ key: 'density', label: 'Density', long: 'Residents per square kilometre', fmt: 'int' },
		{ key: 'dwell', label: 'Homes', long: 'Private dwellings (2021 Census)', fmt: 'int' },
		{ key: 'park_ha_per_1000', label: 'Parkland', long: 'Municipal park hectares per 1,000 residents', fmt: 'dec' },
		{ key: 'stops', label: 'Bus stops', long: 'Bus stops', fmt: 'int' }
	];

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function safeUrl(u) {
		return /^https?:\/\//i.test(String(u || '')) ? u : '';
	}
	function fmt(v, kind) {
		if (v === null || v === undefined || isNaN(v)) { return 'n/a'; }
		if (kind === 'dec') { return Number(v).toLocaleString('en-CA', { minimumFractionDigits: 1, maximumFractionDigits: 1 }); }
		return Math.round(v).toLocaleString('en-CA');
	}
	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html !== undefined) { e.innerHTML = html; }
		return e;
	}

	function breaks(values) {
		var v = values.filter(function (x) { return x !== null && !isNaN(x); }).sort(function (a, b) { return a - b; });
		if (!v.length) { return []; }
		var out = [];
		for (var i = 1; i < RAMP.length; i++) {
			out.push(v[Math.min(v.length - 1, Math.floor(i * v.length / RAMP.length))]);
		}
		// Remove duplicate thresholds so classes stay meaningful.
		return out.filter(function (b, i) { return i === 0 || b !== out[i - 1]; });
	}
	function classOf(v, br) {
		if (v === null || v === undefined || isNaN(v)) { return -1; }
		var i = 0;
		while (i < br.length && v >= br[i]) { i++; }
		// Spread classes across the full ramp when there are fewer breaks.
		return Math.round(i * (RAMP.length - 1) / Math.max(1, br.length));
	}

	function Dashboard(root) {
		this.root = root;
		this.q = function (r) { return root.querySelector('[data-role="' + r + '"]'); };
		this.metric = METRICS[0];
		this.selected = null;
		this.layers = {};
		this.load();
	}

	Dashboard.prototype.load = function () {
		var self = this;
		this.q('kpis').innerHTML = '<p class="wkcd-loading">Loading City data&hellip;</p>';
		fetch(this.root.getAttribute('data-endpoint'), { credentials: 'same-origin' })
			.then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
			.then(function (d) { self.data = d; self.build(); })
			.catch(function () {
				self.q('kpis').innerHTML = '<p class="wkcd-error">The City data could not be loaded right now. Please try again later.</p>';
			});
	};

	Dashboard.prototype.feats = function () { return this.data.neighbourhoods.features; };

	Dashboard.prototype.build = function () {
		this.kpis();
		this.controls();
		this.map();
		this.foot();
		this.render();
		var self = this;
		this.q('toggle-table').addEventListener('click', function () {
			var t = self.q('table');
			var open = t.hasAttribute('hidden');
			if (open) { t.removeAttribute('hidden'); } else { t.setAttribute('hidden', ''); }
			this.setAttribute('aria-expanded', open ? 'true' : 'false');
			this.textContent = open ? 'Hide table' : 'View as table';
		});
	};

	Dashboard.prototype.kpis = function () {
		var t = this.data.totals;
		var items = [
			[fmt(t.pop), 'Residents', '2021 Census, placed by neighbourhood'],
			[fmt(t.dwell), 'Private dwellings', '2021 Census'],
			[fmt(t.parks), 'Municipal parks', fmt(t.park_ha, 'dec') + ' hectares'],
			[fmt(t.stops), 'Bus stops', 'Inside city neighbourhoods']
		];
		var box = this.q('kpis');
		box.innerHTML = '';
		items.forEach(function (k) {
			box.appendChild(el('div', 'wkcd-kpi',
				'<span class="wkcd-kpi-val">' + esc(k[0]) + '</span>' +
				'<span class="wkcd-kpi-lab">' + esc(k[1]) + '</span>' +
				'<span class="wkcd-kpi-note">' + esc(k[2]) + '</span>'));
		});
	};

	Dashboard.prototype.controls = function () {
		var self = this;
		var box = this.q('metrics');
		box.appendChild(el('span', 'wkcd-controls-lab', 'Colour the map by'));
		METRICS.forEach(function (m) {
			var b = el('button', 'wkcd-chip', esc(m.label));
			b.type = 'button';
			b.setAttribute('aria-pressed', m === self.metric ? 'true' : 'false');
			b.addEventListener('click', function () {
				self.metric = m;
				box.querySelectorAll('.wkcd-chip').forEach(function (c) { c.setAttribute('aria-pressed', 'false'); });
				b.setAttribute('aria-pressed', 'true');
				self.render();
			});
			box.appendChild(b);
		});
	};

	Dashboard.prototype.map = function () {
		var self = this;
		var L = window.L;
		var m = L.map(this.q('map'), { scrollWheelZoom: false, zoomSnap: 0.25 });
		this.lmap = m;
		L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors | Data: City of West Kelowna, Statistics Canada'
		}).addTo(m);

		this.geo = L.geoJSON(this.data.neighbourhoods, {
			style: function () { return { weight: 1.5, color: '#fff7f1', fillOpacity: 0.72 }; },
			onEachFeature: function (f, layer) {
				layer.on('click', function () { self.select(f.properties.name, false); });
				layer.on('mouseover', function (e) { self.tip(e.originalEvent, f.properties); layer.setStyle({ weight: 3, color: NAVY }); });
				layer.on('mousemove', function (e) { self.tip(e.originalEvent, f.properties); });
				layer.on('mouseout', function () { self.hideTip(); self.styleLayer(layer); });
			}
		}).addTo(m);
		m.fitBounds(this.geo.getBounds(), { padding: [10, 10] });

		var d = this.data;
		this.layers.parks = L.layerGroup(d.parks.map(function (p) {
			var extras = [];
			if (p.playground) { extras.push('Playground'); }
			if (p.beach) { extras.push('Swimming beach'); }
			if (p.trails) { extras.push('Trails'); }
			if (p.dogs) { extras.push('Dogs: ' + p.dogs); }
			return L.circleMarker(p.ll, { radius: 5, color: NAVY, weight: 1.5, fillColor: PINK, fillOpacity: 1 })
				.bindPopup('<strong>' + esc(p.name) + '</strong><br>' + (p.ha ? fmt(p.ha, 'dec') + ' ha' : '') +
					(extras.length ? '<br>' + esc(extras.join(' · ')) : '') +
					(safeUrl(p.link) ? '<br><a href="' + esc(p.link) + '" target="_blank" rel="noopener noreferrer">Park page</a>' : ''));
		}));
		this.layers.facilities = L.layerGroup(d.facilities.map(function (p) {
			return L.circleMarker(p.ll, { radius: 6, color: '#fff7f1', weight: 2, fillColor: NAVY, fillOpacity: 1 })
				.bindPopup('<strong>' + esc(p.name) + '</strong><br>' + esc(p.type));
		}));
		this.layers.stops = L.layerGroup(d.stops.map(function (p) {
			return L.circleMarker(p.ll, { radius: 3, color: '#848484', weight: 1, fillColor: '#ffffff', fillOpacity: 1 })
				.bindPopup('<strong>' + esc(p.name || 'Bus stop') + '</strong>' + (p.route ? '<br>Route ' + esc(p.route) : '') + (p.shelter ? '<br>Shelter' : ''));
		}));

		// Shown by default, smallest markers underneath: bus stops, then parks, then facilities on top.
		this.layers.stops.addTo(m);
		this.layers.parks.addTo(m);
		this.layers.facilities.addTo(m);

		var box = this.q('layers');
		[['parks', 'Parks', 'wkcd-sw-park'], ['facilities', 'Community facilities', 'wkcd-sw-fac'], ['stops', 'Bus stops', 'wkcd-sw-stop']].forEach(function (x) {
			var id = self.root.id + '-' + x[0];
			var count = (self.data[x[0]] || []).length;
			var lab = el('label', 'wkcd-toggle', '<input type="checkbox" checked id="' + id + '"> <span class="wkcd-sw ' + x[2] + '" aria-hidden="true"></span>' + esc(x[1]) + ' (' + fmt(count) + ')');
			lab.querySelector('input').addEventListener('change', function () {
				if (this.checked) { self.layers[x[0]].addTo(m); } else { m.removeLayer(self.layers[x[0]]); }
			});
			box.appendChild(lab);
		});
	};

	Dashboard.prototype.styleLayer = function (layer) {
		var p = layer.feature.properties;
		var c = classOf(p[this.metric.key], this.br);
		var sel = this.selected === p.name;
		layer.setStyle({
			fillColor: c < 0 ? NODATA : RAMP[c],
			color: sel ? '#E8838A' : '#fff7f1',
			weight: sel ? 4 : 1.5,
			fillOpacity: 0.72
		});
		if (sel && layer.bringToFront) { layer.bringToFront(); }
	};

	Dashboard.prototype.render = function () {
		var self = this;
		var key = this.metric.key;
		this.br = breaks(this.feats().map(function (f) { return f.properties[key]; }));
		this.geo.eachLayer(function (l) { self.styleLayer(l); });
		this.legend();
		this.bars();
		this.table();
		this.detail();
	};

	Dashboard.prototype.legend = function () {
		var br = this.br, m = this.metric;
		var html = '<div class="wkcd-legend-title">' + esc(m.long) + '</div><div class="wkcd-legend-row">';
		var n = Math.max(1, br.length);
		for (var i = 0; i <= n; i++) {
			var c = RAMP[Math.round(i * (RAMP.length - 1) / n)];
			var lo = i === 0 ? null : br[i - 1];
			var hi = i === n ? null : br[i];
			var lab = lo === null ? 'Under ' + fmt(hi, m.fmt) : hi === null ? fmt(lo, m.fmt) + '+' : fmt(lo, m.fmt) + ' to ' + fmt(hi, m.fmt);
			html += '<span class="wkcd-legend-item"><i style="background:' + c + '"></i>' + esc(lab) + '</span>';
		}
		var key = m.key;
		var hasNull = this.feats().some(function (f) { var v = f.properties[key]; return v === null || v === undefined; });
		if (hasNull) { html += '<span class="wkcd-legend-item"><i style="background:' + NODATA + '"></i>Fewer than 100 residents</span>'; }
		html += '</div>';
		this.q('legend').innerHTML = html;
	};

	Dashboard.prototype.sorted = function () {
		var key = this.metric.key;
		return this.feats().map(function (f) { return f.properties; }).sort(function (a, b) {
			var av = a[key], bv = b[key];
			if (av === null) { return 1; }
			if (bv === null) { return -1; }
			return bv - av;
		});
	};

	Dashboard.prototype.bars = function () {
		var self = this, m = this.metric, key = m.key;
		var rows = this.sorted();
		var max = Math.max.apply(null, rows.map(function (r) { return r[key] || 0; })) || 1;
		this.q('rank-title').textContent = m.long + ', by neighbourhood';
		var box = this.q('bars');
		box.innerHTML = '';
		rows.forEach(function (r) {
			var v = r[key];
			var row = el('button', 'wkcd-bar' + (self.selected === r.name ? ' is-sel' : ''));
			row.type = 'button';
			row.setAttribute('aria-label', r.name + ': ' + fmt(v, m.fmt));
			row.innerHTML = '<span class="wkcd-bar-name">' + esc(r.name) + '</span>' +
				'<span class="wkcd-bar-track"><span class="wkcd-bar-fill" style="width:' + (v ? Math.max(0.6, v / max * 100) : 0) + '%"></span></span>' +
				'<span class="wkcd-bar-val">' + esc(fmt(v, m.fmt)) + '</span>';
			row.addEventListener('click', function () { self.select(r.name, true); });
			row.addEventListener('mousemove', function (e) { self.tip(e, r); });
			row.addEventListener('mouseleave', function () { self.hideTip(); });
			box.appendChild(row);
		});
	};

	Dashboard.prototype.table = function () {
		var cols = [['name', 'Neighbourhood'], ['pop', 'Residents (est.)'], ['dwell', 'Dwellings'], ['area_km2', 'Area km²'], ['density', 'Per km²'], ['parks', 'Parks'], ['park_ha', 'Park ha'], ['playgrounds', 'Playgrounds'], ['stops', 'Bus stops'], ['facilities', 'Facilities']];
		var rows = this.sorted();
		var self = this;
		var h = '<table class="wkcd-table"><thead><tr>' + cols.map(function (c) { return '<th scope="col">' + esc(c[1]) + '</th>'; }).join('') + '</tr></thead><tbody>';
		rows.forEach(function (r) {
			h += '<tr' + (self.selected === r.name ? ' class="is-sel"' : '') + '>' + cols.map(function (c, i) {
				var v = r[c[0]];
				return i === 0 ? '<th scope="row">' + esc(v) + '</th>' : '<td>' + esc(fmt(v, c[0] === 'area_km2' || c[0] === 'park_ha' ? 'dec' : 'int')) + '</td>';
			}).join('') + '</tr>';
		});
		this.q('table').innerHTML = h + '</tbody></table>';
	};

	Dashboard.prototype.select = function (name, zoom) {
		this.selected = this.selected === name && !zoom ? null : name;
		var self = this;
		this.render();
		if (zoom && this.selected) {
			this.geo.eachLayer(function (l) {
				if (l.feature.properties.name === name) { self.lmap.fitBounds(l.getBounds(), { padding: [30, 30], maxZoom: 15 }); }
			});
			this.q('map').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
		}
	};

	Dashboard.prototype.detail = function () {
		var box = this.q('detail');
		var t = this.data.totals;
		var p = null;
		var self = this;
		this.feats().forEach(function (f) { if (f.properties.name === self.selected) { p = f.properties; } });
		if (!p) {
			box.innerHTML = '<h3 class="wkcd-h3">Pick a neighbourhood</h3>' +
				'<p>Click an area on the map or a bar below to see its numbers.</p>' +
				'<dl class="wkcd-dl">' +
				'<div><dt>Neighbourhoods</dt><dd>' + fmt(this.feats().length) + '</dd></div>' +
				'<div><dt>Mapped area</dt><dd>' + fmt(t.area_km2, 'dec') + ' km²</dd></div>' +
				'<div><dt>Community facilities</dt><dd>' + fmt(t.facilities) + '</dd></div>' +
				'</dl>';
			return;
		}
		var share = t.pop ? (p.pop / t.pop * 100) : 0;
		box.innerHTML = '<h3 class="wkcd-h3">' + esc(p.name) + '</h3>' +
			'<dl class="wkcd-dl">' +
			'<div><dt>Residents (est.)</dt><dd>' + fmt(p.pop) + '<small>' + fmt(share, 'dec') + '% of mapped total</small></dd></div>' +
			'<div><dt>Private dwellings</dt><dd>' + fmt(p.dwell) + '</dd></div>' +
			'<div><dt>Area</dt><dd>' + fmt(p.area_km2, 'dec') + ' km²</dd></div>' +
			'<div><dt>Residents per km²</dt><dd>' + fmt(p.density) + '</dd></div>' +
			'<div><dt>Municipal parks</dt><dd>' + fmt(p.parks) + '<small>' + fmt(p.park_ha, 'dec') + ' ha, ' + fmt(p.playgrounds) + ' with playgrounds</small></dd></div>' +
			'<div><dt>Park ha per 1,000 residents</dt><dd>' + fmt(p.park_ha_per_1000, 'dec') + '</dd></div>' +
			'<div><dt>Bus stops</dt><dd>' + fmt(p.stops) + '</dd></div>' +
			'<div><dt>Community facilities</dt><dd>' + fmt(p.facilities) + '</dd></div>' +
			'</dl><button type="button" class="wkcd-link" data-role="clear">Show all neighbourhoods</button>';
		box.querySelector('[data-role="clear"]').addEventListener('click', function () {
			self.selected = null;
			self.render();
			self.lmap.fitBounds(self.geo.getBounds(), { padding: [10, 10] });
		});
	};

	Dashboard.prototype.tip = function (e, p) {
		var t = this.q('tip');
		var m = this.metric;
		t.innerHTML = '<strong>' + esc(p.name) + '</strong><span>' + esc(m.long) + ': ' + esc(fmt(p[m.key], m.fmt)) + '</span>';
		t.hidden = false;
		var r = this.root.getBoundingClientRect();
		var x = e.clientX - r.left + 14, y = e.clientY - r.top + 14;
		if (x + 240 > r.width) { x = e.clientX - r.left - 250; }
		t.style.left = x + 'px';
		t.style.top = y + 'px';
	};
	Dashboard.prototype.hideTip = function () { this.q('tip').hidden = true; };

	Dashboard.prototype.foot = function () {
		var d = new Date(this.data.updated);
		this.q('foot').innerHTML =
			'<p><strong>Sources:</strong> City of West Kelowna public map data (neighbourhood boundaries, municipal parks, community facilities, bus stops) and Statistics Canada 2021 Census figures published in the City\'s map service. ' +
			'Data refreshes automatically each day. Last refreshed ' + esc(d.toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' })) + '.</p>' +
			'<p><strong>How the numbers work:</strong> census areas do not line up with neighbourhood boundaries, so resident and dwelling counts by neighbourhood are estimates. ' +
			(this.data.totals.method === 'addresses'
				? 'Each census area\'s residents and homes are split by where its civic addresses sit on the City\'s map. '
				: 'Each census area\'s residents and homes are split by the share of its land inside each neighbourhood. ') +
			'Parks, facilities and bus stops are counted where they sit on the map. Bus stops are only City-mapped stops, and parks are municipal parks only (no regional or provincial parks).</p>';
	};

	function boot() {
		if (!window.L) { return; }
		document.querySelectorAll('.wkcd[data-endpoint]').forEach(function (r) {
			if (!r.__wkcd) { r.__wkcd = new Dashboard(r); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
