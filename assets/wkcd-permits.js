/* West Kelowna Civic Data: building permits dashboard. Plain SVG charts, Leaflet for the map. */
(function () {
	'use strict';

	var NAVY = '#011640', PINK = '#FFD6D6', MID = '#4A5C7E', GREY = '#848484', BG = '#fff7f1';
	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	var MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

	var METRICS = [
		{ key: 'value', label: 'Construction value', short: 'Value', fmt: 'money' },
		{ key: 'permits', label: 'Permits issued', short: 'Permits', fmt: 'int' },
		{ key: 'units', label: 'Homes created', short: 'Homes', fmt: 'int' }
	];
	var GROUP_LABELS = {
		new_homes: 'New homes',
		residential: 'Home renovations, suites, pools and other residential',
		commercial: 'Commercial, industrial, institutional and farm',
		other: 'Signs, water services, blasting and strata'
	};
	var LIVE_GROUPS = [
		{ key: 'new', label: 'New construction', fill: NAVY, stroke: BG, r: 6 },
		{ key: 'renovation', label: 'Renovations and additions', fill: PINK, stroke: NAVY, r: 5 },
		{ key: 'pools_accessory', label: 'Pools, garages and accessory buildings', fill: MID, stroke: BG, r: 5 },
		{ key: 'demolition', label: 'Demolition', fill: '#ffffff', stroke: NAVY, r: 4 },
		{ key: 'other', label: 'Other', fill: '#ffffff', stroke: GREY, r: 3 }
	];
	var TYPE_LABELS = {
		single: 'Single detached homes', semi: 'Semi-detached homes', townhouse: 'Townhouses and row homes',
		apartment: 'Apartment, duplex and multi-unit', mobile: 'Mobile homes', non_residential: 'Non-residential buildings', unknown: 'Type not listed'
	};
	var STATUS_ORDER = ['In Plan Check', 'Ready for Issuance', 'Permit(s) Issued', 'On Hold', 'Stop Work', 'Pending'];

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function fmt(v, kind) {
		if (v === null || v === undefined || isNaN(v)) { return 'n/a'; }
		if (kind === 'money') { return '$' + Math.round(v).toLocaleString('en-CA'); }
		if (kind === 'moneyShort') {
			var a = Math.abs(v);
			if (a >= 1e6) { return '$' + (v / 1e6).toLocaleString('en-CA', { maximumFractionDigits: 1 }) + 'M'; }
			if (a >= 1e3) { return '$' + Math.round(v / 1e3).toLocaleString('en-CA') + 'K'; }
			return '$' + Math.round(v);
		}
		return Math.round(v).toLocaleString('en-CA');
	}
	function pct(a, b) {
		if (a === null || b === null || a === undefined || b === undefined || !b) { return null; }
		return (a - b) / b * 100;
	}
	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (html !== undefined) { e.innerHTML = html; }
		return e;
	}
	function niceMax(v) {
		if (!v || v <= 0) { return 1; }
		var p = Math.pow(10, Math.floor(Math.log10(v)));
		var n = v / p;
		var step = n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10;
		return step * p;
	}

	function Permits(root) {
		this.root = root;
		this.q = function (r) { return root.querySelector('[data-role="' + r + '"]'); };
		this.metric = METRICS[0];
		this.load();
	}

	Permits.prototype.load = function () {
		var self = this;
		this.q('kpis').innerHTML = '<p class="wkcd-loading">Loading City data&hellip;</p>';
		fetch(this.root.getAttribute('data-endpoint'), { credentials: 'same-origin' })
			.then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
			.then(function (d) { self.data = d; self.build(); })
			.catch(function () {
				self.q('kpis').innerHTML = '<p class="wkcd-error">The City data could not be loaded right now. Please try again later.</p>';
			});
	};

	Permits.prototype.build = function () {
		var m = this.data.monthly;
		if (m) {
			this.ly = m.latest.year;
			this.lm = m.latest.month;
			this.q('sub').textContent = 'Permits issued, construction value and new homes in West Kelowna, through ' +
				MONTHS_LONG[this.lm - 1] + ' ' + this.ly + '. Built from the City\'s monthly building statistics and live permit records.';
		}
		this.kpis();
		if (m) {
			this.controls();
			this.renderCharts();
			this.groups();
			this.table();
		} else {
			['months', 'years', 'groups'].forEach(function (r) { this.q(r).innerHTML = '<p class="wkcd-note">Monthly statistics are not available right now.</p>'; }, this);
		}
		if (this.data.live) { this.live(); } else { this.q('live-block').hidden = true; }
		this.foot();
		var self = this;
		this.q('toggle-table').addEventListener('click', function () {
			var t = self.q('table');
			var open = t.hasAttribute('hidden');
			if (open) { t.removeAttribute('hidden'); } else { t.setAttribute('hidden', ''); }
			this.setAttribute('aria-expanded', open ? 'true' : 'false');
			this.textContent = open ? 'Hide table' : 'View as table';
		});
	};

	Permits.prototype.kpis = function () {
		var box = this.q('kpis');
		box.innerHTML = '';
		var m = this.data.monthly, live = this.data.live, items = [];
		if (m) {
			var period = 'Jan to ' + MONTHS[this.lm - 1] + ' ' + this.ly;
			var y = m.ytd;
			items.push([fmt(y.value, 'moneyShort'), 'Construction value', period, pct(y.value, y.prev_value)]);
			items.push([fmt(y.permits), 'Permits issued', period, pct(y.permits, y.prev_permits)]);
			items.push([fmt(y.units), 'Homes created', period, pct(y.units, y.prev_units)]);
		}
		if (live) {
			items.push([fmt(live.active), 'Active permits', 'In review, or issued in the last 2 years', null]);
		}
		var self = this;
		items.forEach(function (k) {
			var change = '';
			if (k[3] !== null && k[3] !== undefined) {
				var up = k[3] >= 0;
				change = '<span class="wkcd-kpi-chg">' + (up ? '&#9650; ' : '&#9660; ') + Math.abs(k[3]).toLocaleString('en-CA', { maximumFractionDigits: 1 }) +
					'% vs same months ' + (self.ly - 1) + '</span>';
			}
			box.appendChild(el('div', 'wkcd-kpi',
				'<span class="wkcd-kpi-val">' + esc(k[0]) + '</span>' +
				'<span class="wkcd-kpi-lab">' + esc(k[1]) + '</span>' +
				'<span class="wkcd-kpi-note">' + esc(k[2]) + '</span>' + change));
		});
	};

	Permits.prototype.controls = function () {
		var self = this, box = this.q('metrics');
		METRICS.forEach(function (mt) {
			var b = el('button', 'wkcd-chip', esc(mt.short));
			b.type = 'button';
			b.setAttribute('aria-pressed', mt === self.metric ? 'true' : 'false');
			b.addEventListener('click', function () {
				self.metric = mt;
				box.querySelectorAll('.wkcd-chip').forEach(function (c) { c.setAttribute('aria-pressed', 'false'); });
				b.setAttribute('aria-pressed', 'true');
				self.renderCharts();
			});
			box.appendChild(b);
		});
	};

	/* Draw charts at the real on-screen width so text stays readable on phones. */
	Permits.prototype.chartWidth = function (role) {
		var w = this.q(role).clientWidth || 760;
		return Math.max(300, Math.min(900, Math.round(w)));
	};

	Permits.prototype.renderCharts = function () {
		this.monthChart();
		this.yearChart();
		var self = this;
		if (!this._resizeBound) {
			this._resizeBound = true;
			var last = this.q('months').clientWidth, timer = null;
			window.addEventListener('resize', function () {
				clearTimeout(timer);
				timer = setTimeout(function () {
					var w = self.q('months').clientWidth;
					if (Math.abs(w - last) > 30) { last = w; self.monthChart(); self.yearChart(); }
				}, 200);
			});
		}
	};

	/* Month by month: this year (navy) vs last year (pink). */
	Permits.prototype.monthChart = function () {
		var self = this, mt = this.metric, s = this.data.monthly.series;
		var cur = s[this.ly] || {}, prev = s[this.ly - 1] || {};
		var rows = [];
		for (var i = 1; i <= 12; i++) {
			rows.push({
				m: i,
				a: cur[i] ? cur[i][mt.key] : null,
				b: prev[i] ? prev[i][mt.key] : null
			});
		}
		var max = niceMax(Math.max.apply(null, rows.map(function (r) { return Math.max(r.a || 0, r.b || 0); })));
		var W = this.chartWidth('months'), small = W < 520;
		var H = small ? 240 : 300, L = small ? 44 : 64, R = 4, T = 12, B = 30, pw = W - L - R, ph = H - T - B;
		var slot = pw / 12, bw = Math.max(3, Math.min(22, (slot - (small ? 4 : 10)) / 2));
		var svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" width="100%" role="img" aria-label="' + esc(mt.label + ' by month, ' + this.ly + ' compared with ' + (this.ly - 1)) + '">';
		for (var g = 0; g <= 4; g++) {
			var gv = max * g / 4, gy = T + ph - ph * g / 4;
			svg += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + gy + '" y2="' + gy + '" stroke="' + GREY + '" stroke-opacity="' + (g === 0 ? 0.6 : 0.18) + '" stroke-width="1"/>';
			svg += '<text x="' + (L - 6) + '" y="' + (gy + 4) + '" text-anchor="end" font-size="' + (small ? 10 : 11) + '" fill="' + GREY + '">' + esc(mt.fmt === 'money' ? fmt(gv, 'moneyShort') : fmt(gv)) + '</text>';
		}
		function bar(x, v, fill, stroke) {
			if (v === null || v === undefined) { return ''; }
			var h = Math.max(v > 0 ? 1 : 0, ph * v / max), y = T + ph - h, r = Math.min(4, bw / 2, h);
			return '<path d="M' + x + ',' + (T + ph) + 'V' + (y + r) + 'Q' + x + ',' + y + ' ' + (x + r) + ',' + y + 'H' + (x + bw - r) + 'Q' + (x + bw) + ',' + y + ' ' + (x + bw) + ',' + (y + r) + 'V' + (T + ph) + 'Z" fill="' + fill + '"' + (stroke ? ' stroke="' + stroke + '" stroke-width="1"' : '') + '/>';
		}
		rows.forEach(function (r, i) {
			var x0 = L + slot * i + (slot - bw * 2 - 2) / 2;
			svg += '<g class="wkcd-hit" data-i="' + i + '">';
			svg += '<rect x="' + (L + slot * i) + '" y="' + T + '" width="' + slot + '" height="' + ph + '" fill="transparent"/>';
			svg += bar(x0, r.b, PINK, '#E8B4B4');
			svg += bar(x0 + bw + 2, r.a, NAVY);
			svg += '</g>';
			svg += '<text x="' + (L + slot * i + slot / 2) + '" y="' + (H - 10) + '" text-anchor="middle" font-size="' + (small ? 10 : 11) + '" fill="' + GREY + '">' + (slot < 26 ? MONTHS[i].charAt(0) : MONTHS[i]) + '</text>';
		});
		svg += '</svg>';
		var box = this.q('months');
		box.innerHTML = svg;
		this.q('month-title').textContent = mt.label + ' by month';
		this.q('months-legend').innerHTML =
			'<div class="wkcd-legend-row"><span class="wkcd-legend-item"><i style="background:' + NAVY + '"></i>' + this.ly + '</span>' +
			'<span class="wkcd-legend-item"><i style="background:' + PINK + '"></i>' + (this.ly - 1) + '</span></div>';
		box.querySelectorAll('.wkcd-hit').forEach(function (g) {
			var r = rows[+g.getAttribute('data-i')];
			g.addEventListener('mousemove', function (e) {
				self.tip(e, MONTHS_LONG[r.m - 1], [
					[self.ly, fmt(r.a, mt.fmt)],
					[self.ly - 1, fmt(r.b, mt.fmt)]
				]);
			});
			g.addEventListener('mouseleave', function () { self.hideTip(); });
		});
	};

	/* Year by year, using the City's year-to-date totals. */
	Permits.prototype.yearChart = function () {
		var self = this, mt = this.metric, an = this.data.monthly.annual;
		var years = Object.keys(an).map(Number).sort();
		var rows = years.map(function (y) { return { y: y, v: an[y][mt.key], through: an[y].through }; });
		var max = niceMax(Math.max.apply(null, rows.map(function (r) { return r.v || 0; })));
		var W = this.chartWidth('years'), small = W < 520;
		var H = small ? 200 : 240, L = small ? 8 : 64, R = small ? 8 : 8, T = 22, B = 30, pw = W - L - R, ph = H - T - B;
		var slot = pw / Math.max(rows.length, 1), bw = Math.min(56, slot * 0.66);
		var labelSize = small && rows.length > 6 ? 9 : 11;
		var svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" width="100%" role="img" aria-label="' + esc(mt.label + ' by year') + '">';
		svg += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + (T + ph) + '" y2="' + (T + ph) + '" stroke="' + GREY + '" stroke-opacity="0.6"/>';
		rows.forEach(function (r, i) {
			var x = L + slot * i + (slot - bw) / 2;
			var partial = r.through && r.through < 12;
			if (r.v !== null && r.v !== undefined) {
				var h = Math.max(1, ph * r.v / max), y = T + ph - h, rr = Math.min(4, h);
				svg += '<path d="M' + x + ',' + (T + ph) + 'V' + (y + rr) + 'Q' + x + ',' + y + ' ' + (x + rr) + ',' + y + 'H' + (x + bw - rr) + 'Q' + (x + bw) + ',' + y + ' ' + (x + bw) + ',' + (y + rr) + 'V' + (T + ph) + 'Z" fill="' + (partial ? MID : NAVY) + '"/>';
				svg += '<text x="' + (x + bw / 2) + '" y="' + (y - 6) + '" text-anchor="middle" font-size="' + labelSize + '" fill="rgba(0,0,0,0.8)">' + esc(mt.fmt === 'money' ? fmt(r.v, 'moneyShort') : fmt(r.v)) + '</text>';
			} else {
				svg += '<text x="' + (x + bw / 2) + '" y="' + (T + ph - 6) + '" text-anchor="middle" font-size="11" fill="' + GREY + '">n/a</text>';
			}
			svg += '<text x="' + (x + bw / 2) + '" y="' + (H - 10) + '" text-anchor="middle" font-size="' + labelSize + '" fill="' + GREY + '">' + (small && rows.length > 6 ? "'" + String(r.y).slice(2) : r.y) + (partial ? '*' : '') + '</text>';
		});
		svg += '</svg>';
		var last = rows[rows.length - 1];
		var note = last && last.through && last.through < 12 ? '<p class="wkcd-note">* ' + last.y + ' is January to ' + MONTHS_LONG[last.through - 1] + ' only. Totals use the City\'s official year-to-date figures.</p>' : '';
		if (mt.key === 'units' && rows.some(function (r) { return r.v === null; })) {
			note += '<p class="wkcd-note">Homes created is only available for years where the City\'s own yearly summary has been read.</p>';
		}
		this.q('years').innerHTML = svg + note;
		this.q('year-title').textContent = mt.label + ' by year';
	};

	Permits.prototype.groups = function () {
		var m = this.data.monthly, g = m.groups[this.ly], months = m.g_months[this.ly] || [];
		var box = this.q('groups');
		if (!g) { box.innerHTML = '<p class="wkcd-note">No breakdown available yet.</p>'; return; }
		var keys = ['new_homes', 'residential', 'commercial', 'other'];
		var max = Math.max.apply(null, keys.map(function (k) { return g[k] ? g[k].value : 0; })) || 1;
		this.q('group-title').textContent = 'What is being built in ' + this.ly;
		box.innerHTML = '';
		var self = this;
		keys.forEach(function (k) {
			var v = g[k] || { value: 0, permits: 0 };
			var row = el('div', 'wkcd-bar wkcd-bar-static');
			row.innerHTML = '<span class="wkcd-bar-name">' + esc(GROUP_LABELS[k]) + '</span>' +
				'<span class="wkcd-bar-track"><span class="wkcd-bar-fill" style="width:' + (v.value ? Math.max(0.6, v.value / max * 100) : 0) + '%"></span></span>' +
				'<span class="wkcd-bar-val">' + esc(fmt(v.value, 'moneyShort')) + '</span>';
			row.addEventListener('mousemove', function (e) { self.tip(e, GROUP_LABELS[k], [['Value', fmt(v.value, 'money')], ['Permits', fmt(v.permits)]]); });
			row.addEventListener('mouseleave', function () { self.hideTip(); });
			box.appendChild(row);
		});
		var u = m.units[this.ly] || {};
		var parts = [];
		if (u.townhouse) { parts.push(fmt(u.townhouse) + ' townhouse units'); }
		if (u.duplex) { parts.push(fmt(u.duplex) + ' duplex units'); }
		if (u.duplex_suite) { parts.push(fmt(u.duplex_suite) + ' duplex units with suites'); }
		if (u.apartment) { parts.push(fmt(u.apartment) + ' apartment units'); }
		if (u.new_suites) { parts.push(fmt(u.new_suites) + ' new homes built with a suite'); }
		if (u.added_suites) { parts.push(fmt(u.added_suites) + ' suites added to existing homes'); }
		var note = 'Construction value of permits issued';
		if (months.length < this.lm) {
			note += ', for the ' + months.length + ' months where the City\'s category rows add up to its monthly total';
		}
		note += '.';
		if (parts.length) { note += ' Homes so far this year include ' + parts.join(', ') + '.'; }
		this.q('group-note').textContent = note;
	};

	Permits.prototype.live = function () {
		var self = this, L = window.L, d = this.data.live;

		// Pipeline.
		var pipe = this.q('pipeline');
		var statuses = Object.keys(d.status).sort(function (a, b) {
			var ia = STATUS_ORDER.indexOf(a), ib = STATUS_ORDER.indexOf(b);
			return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
		});
		if (d.stale_issued) {
			var note = el('p', 'wkcd-note', esc(fmt(d.stale_issued)) + ' older permits (issued more than two years ago and still waiting on a final inspection) are left out of these counts and the map.');
			pipe.parentNode.insertBefore(note, pipe.nextSibling);
		}
		pipe.innerHTML = statuses.map(function (s) {
			return '<div class="wkcd-stage"><span class="wkcd-stage-val">' + esc(fmt(d.status[s])) + '</span><span class="wkcd-stage-lab">' + esc(s) + '</span></div>';
		}).join('');

		// Map.
		if (!L) { return; }
		var m = L.map(this.q('map'), { scrollWheelZoom: false });
		L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors | Data: City of West Kelowna'
		}).addTo(m);
		var layers = {}, all = [];
		LIVE_GROUPS.forEach(function (g) { layers[g.key] = L.layerGroup().addTo(m); });
		d.points.forEach(function (p) {
			var g = LIVE_GROUPS.filter(function (x) { return x.key === p.group; })[0] || LIVE_GROUPS[4];
			var mk = L.circleMarker(p.ll, { radius: g.r, color: g.stroke, weight: 1.5, fillColor: g.fill, fillOpacity: 1 })
				.bindPopup('<strong>' + esc(p.work || p.app) + '</strong>' +
					(p.type ? '<br>' + esc(TYPE_LABELS[p.type] || '') : '') +
					'<br>Status: ' + esc(p.status) +
					(p.date ? '<br>Applied: ' + esc(p.date) : '') +
					'<br><span style="color:' + GREY + '">' + esc(p.id) + '</span>');
			mk.addTo(layers[g.key]);
			all.push(p.ll);
		});
		if (all.length) { m.fitBounds(L.latLngBounds(all), { padding: [20, 20], maxZoom: 14 }); } else { m.setView([49.86, -119.6], 12); }

		var box = this.q('layers');
		LIVE_GROUPS.forEach(function (g) {
			var n = d.groups[g.key] || 0;
			if (!n) { return; }
			var id = self.root.id + '-lg-' + g.key;
			var lab = el('label', 'wkcd-toggle', '<input type="checkbox" checked id="' + id + '"> <span class="wkcd-sw" style="background:' + g.fill + ';border:1.5px solid ' + g.stroke + '" aria-hidden="true"></span>' + esc(g.label) + ' (' + fmt(n) + ')');
			lab.querySelector('input').addEventListener('change', function () {
				if (this.checked) { layers[g.key].addTo(m); } else { m.removeLayer(layers[g.key]); }
			});
			box.appendChild(lab);
		});

		// Side panel: new construction by type, and busiest neighbourhoods.
		var html = '';
		var types = Object.keys(d.new_types).sort(function (a, b) { return d.new_types[b] - d.new_types[a]; });
		if (types.length) {
			html += '<h3 class="wkcd-h3">New construction underway</h3><dl class="wkcd-dl">' + types.map(function (t) {
				return '<div><dt>' + esc(TYPE_LABELS[t] || t) + '</dt><dd>' + esc(fmt(d.new_types[t])) + '</dd></div>';
			}).join('') + '</dl>';
		}
		var hoods = Object.keys(d.by_hood || {}).slice(0, 6);
		if (hoods.length) {
			html += '<h3 class="wkcd-h3">Most active neighbourhoods</h3><dl class="wkcd-dl">' + hoods.map(function (h) {
				return '<div><dt>' + esc(h) + '</dt><dd>' + esc(fmt(d.by_hood[h])) + '</dd></div>';
			}).join('') + '</dl>';
		}
		this.q('detail').innerHTML = html;
	};

	Permits.prototype.table = function () {
		var s = this.data.monthly.series, ly = this.ly;
		var cur = s[ly] || {}, prev = s[ly - 1] || {};
		var h = '<table class="wkcd-table"><thead><tr><th scope="col">Month</th>' +
			'<th scope="col">Value ' + ly + '</th><th scope="col">Value ' + (ly - 1) + '</th>' +
			'<th scope="col">Permits ' + ly + '</th><th scope="col">Permits ' + (ly - 1) + '</th>' +
			'<th scope="col">Homes ' + ly + '</th><th scope="col">Homes ' + (ly - 1) + '</th></tr></thead><tbody>';
		for (var i = 1; i <= 12; i++) {
			var a = cur[i] || {}, b = prev[i] || {};
			if (!cur[i] && !prev[i]) { continue; }
			h += '<tr><th scope="row">' + MONTHS_LONG[i - 1] + '</th>' +
				'<td>' + esc(cur[i] ? fmt(a.value, 'money') : '') + '</td><td>' + esc(prev[i] ? fmt(b.value, 'money') : '') + '</td>' +
				'<td>' + esc(cur[i] ? fmt(a.permits) : '') + '</td><td>' + esc(prev[i] ? fmt(b.permits) : '') + '</td>' +
				'<td>' + esc(cur[i] ? fmt(a.units) : '') + '</td><td>' + esc(prev[i] ? fmt(b.units) : '') + '</td></tr>';
		}
		this.q('table').innerHTML = h + '</tbody></table>';
	};

	Permits.prototype.tip = function (e, title, lines) {
		var t = this.q('tip');
		t.innerHTML = '<strong>' + esc(title) + '</strong>' + lines.map(function (l) { return '<span>' + esc(l[0]) + ': ' + esc(l[1]) + '</span>'; }).join('');
		t.hidden = false;
		var r = this.root.getBoundingClientRect();
		var x = e.clientX - r.left + 14, y = e.clientY - r.top + 14;
		if (x + 240 > r.width) { x = e.clientX - r.left - 250; }
		t.style.left = x + 'px';
		t.style.top = y + 'px';
	};
	Permits.prototype.hideTip = function () { this.q('tip').hidden = true; };

	Permits.prototype.foot = function () {
		var d = new Date(this.data.updated);
		var src = /^https:\/\/www\.westkelownacity\.ca\//.test(this.data.source || '') ? this.data.source : 'https://www.westkelownacity.ca/';
		this.q('foot').innerHTML =
			'<p><strong>Sources:</strong> City of West Kelowna <a href="' + esc(src) + '" target="_blank" rel="noopener noreferrer">Building Statistics Summary</a> reports (permits issued, construction value and residential units, by month) and the City\'s public building permit map service (active permits). ' +
			'Data refreshes automatically each day. Last refreshed ' + esc(d.toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' })) + '.</p>' +
			'<p><strong>How the numbers work:</strong> construction value is the value declared on permits issued, not money spent. Every month is checked against the City\'s own total before it is shown. ' +
			'Homes created is the City\'s count of residential units created each month. Active permits are open records in the City\'s system and may include some older permits still waiting on a final inspection.</p>';
	};

	function boot() {
		document.querySelectorAll('.wkcd-permits[data-endpoint]').forEach(function (r) {
			if (!r.__wkcd) { r.__wkcd = new Permits(r); }
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
