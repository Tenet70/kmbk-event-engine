/* KMBK Event Engine — Zero-Dependency Interactive Calendar Runtime */
(function () {
	'use strict';

	var globalCfg = window.kmbkEventEngineConfig || {};
	var browserTz = (function () {
		try {
			return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
		} catch (e) {
			return 'UTC';
		}
	})();
	var hour12 = (globalCfg.timeFormat || '12h') !== '24h';

	function esc(str) {
		var div = document.createElement('div');
		div.textContent = str == null ? '' : String(str);
		return div.innerHTML;
	}

	function pad(n) {
		return n < 10 ? '0' + n : String(n);
	}

	function toDateKeyInTz(isoUtc, tz) {
		try {
			var d = new Date(isoUtc);
			var parts = new Intl.DateTimeFormat('en-CA', {
				timeZone: tz,
				year: 'numeric',
				month: '2-digit',
				day: '2-digit'
			}).formatToParts(d);
			var y = '', m = '', day = '';
			parts.forEach(function (p) {
				if (p.type === 'year') y = p.value;
				if (p.type === 'month') m = p.value;
				if (p.type === 'day') day = p.value;
			});
			return y + '-' + m + '-' + day;
		} catch (e) {
			return String(isoUtc || '').slice(0, 10);
		}
	}

	function formatTime(isoUtc, tz) {
		try {
			return new Intl.DateTimeFormat(undefined, {
				timeZone: tz,
				hour: 'numeric',
				minute: '2-digit',
				hour12: hour12
			}).format(new Date(isoUtc));
		} catch (e) {
			return '';
		}
	}

	function formatDateTimeRange(ev, activeTz) {
		if (ev.all_day) {
			return String(ev.start_local || '').slice(0, 10) + ' · All Day';
		}
		var tz = activeTz || ev.timezone || 'UTC';
		try {
			var s = new Date(ev.start_utc);
			var e = new Date(ev.end_utc);
			var dStr = new Intl.DateTimeFormat(undefined, {
				timeZone: tz,
				weekday: 'short',
				month: 'short',
				day: 'numeric',
				year: 'numeric'
			}).format(s);
			var sT = formatTime(ev.start_utc, tz);
			var eT = formatTime(ev.end_utc, tz);
			var tzShort = '';
			try {
				var p = new Intl.DateTimeFormat(undefined, { timeZone: tz, timeZoneName: 'short' }).formatToParts(s);
				p.forEach(function (item) { if (item.type === 'timeZoneName') tzShort = item.value; });
			} catch (err) {}
			return dStr + ' · ' + sT + (eT && eT !== sT ? ' – ' + eT : '') + (tzShort ? ' ' + tzShort : '');
		} catch (err) {
			return String(ev.start_local || '').slice(0, 16) + ' (' + tz + ')';
		}
	}

	function upgradeStaticTimes() {
		document.querySelectorAll('[data-kmbkee-time="1"]').forEach(function (el) {
			var wrap = el.closest('[data-kmbkee-auto-tz]');
			var useLocal = !wrap || wrap.getAttribute('data-kmbkee-auto-tz') !== '0';
			var allDay = el.getAttribute('data-all-day') === '1';
			var startUtc = el.getAttribute('data-start-utc') || '';
			var endUtc = el.getAttribute('data-end-utc') || startUtc;
			var eventTz = el.getAttribute('data-event-tz') || globalCfg.siteTimezone || 'UTC';
			if (!startUtc || allDay) return;
			el.textContent = formatDateTimeRange(
				{ start_utc: startUtc, end_utc: endUtc, all_day: false, timezone: eventTz },
				useLocal ? browserTz : eventTz
			);
		});
	}

	function openEventModal(ev, activeTz, showAddLinks) {
		closeEventModal();
		var backdrop = document.createElement('div');
		backdrop.className = 'kmbkee-modal-backdrop';
		backdrop.setAttribute('role', 'dialog');
		backdrop.setAttribute('aria-modal', 'true');

		var html = '<div class="kmbkee-modal">' +
			'<div class="kmbkee-modal-head">' +
				'<h3>' + esc(ev.title) + '</h3>' +
				'<button type="button" class="kmbkee-modal-close" aria-label="Close">&times;</button>' +
			'</div>' +
			'<div class="kmbkee-modal-meta">' +
				'<div><strong>When:</strong> ' + esc(formatDateTimeRange(ev, activeTz)) + '</div>' +
				(ev.recurrence_summary ? '<div><strong>Repeats:</strong> ' + esc(ev.recurrence_summary) + '</div>' : '') +
				(ev.location ? '<div><strong>Location:</strong> ' + esc(ev.location) + '</div>' : '') +
				(ev.event_url ? '<div><strong>Link:</strong> <a href="' + esc(ev.event_url) + '" target="_blank" rel="noopener noreferrer">' + esc(ev.event_url) + '</a></div>' : '') +
				(ev.excerpt ? '<p style="margin:6px 0 0;">' + esc(ev.excerpt) + '</p>' : '') +
			'</div>' +
			'<div class="kmbkee-modal-actions">' +
				'<a class="kmbkee-btn kmbkee-btn--primary" href="' + esc(ev.permalink) + '">Event Details</a>' +
				(showAddLinks && ev.google_url ? '<a class="kmbkee-btn" href="' + esc(ev.google_url) + '" target="_blank" rel="noopener noreferrer">+ Google Calendar</a>' : '') +
				(showAddLinks && ev.ics_url ? '<a class="kmbkee-btn" href="' + esc(ev.ics_url) + '">+ Download .ics</a>' : '') +
			'</div>' +
		'</div>';

		backdrop.innerHTML = html;
		backdrop.addEventListener('click', function (e) {
			if (e.target === backdrop || e.target.classList.contains('kmbkee-modal-close')) {
				closeEventModal();
			}
		});
		document.body.appendChild(backdrop);
	}

	function closeEventModal() {
		document.querySelectorAll('.kmbkee-modal-backdrop').forEach(function (n) { n.remove(); });
	}

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') closeEventModal();
	});

	function mountCalendar(root) {
		var cfg;
		try {
			cfg = JSON.parse(root.getAttribute('data-kmbkee-config') || '{}');
		} catch (e) {
			return;
		}

		var now = new Date();
		var state = {
			view: cfg.view || 'month',
			year: now.getFullYear(),
			month: now.getMonth(),
			anchorDate: new Date(now.getFullYear(), now.getMonth(), now.getDate()),
			useLocalTz: cfg.autoLocalTimezone !== false,
			category: cfg.category || '',
			search: '',
			events: Array.isArray(cfg.initialEvents) ? cfg.initialEvents : [],
			loading: false
		};

		var cache = {};
		var siteTz = globalCfg.siteTimezone || 'UTC';
		var weekStart = typeof cfg.weekStart === 'number' ? cfg.weekStart : 0;
		var allowedViews = Array.isArray(cfg.allowedViews) ? cfg.allowedViews : ['month', 'list', 'agenda'];

		function activeTz() {
			return state.useLocalTz ? browserTz : siteTz;
		}

		function getRangeForState() {
			var s, e;
			if (state.view === 'month') {
				s = new Date(Date.UTC(state.year, state.month, 1) - 8 * 86400000);
				e = new Date(Date.UTC(state.year, state.month + 1, 0, 23, 59, 59) + 8 * 86400000);
			} else if (state.view === 'week') {
				var diff = (state.anchorDate.getDay() - weekStart + 7) % 7;
				var ws = new Date(state.anchorDate.getFullYear(), state.anchorDate.getMonth(), state.anchorDate.getDate() - diff);
				s = new Date(ws.getTime() - 86400000);
				e = new Date(ws.getTime() + 8 * 86400000);
			} else {
				s = new Date(Date.UTC(state.year, state.month, 1));
				e = new Date(Date.UTC(state.year, state.month + 3, 0, 23, 59, 59));
			}
			return { start: s.toISOString(), end: e.toISOString() };
		}

		function fetchEvents() {
			if (!globalCfg.restUrl) {
				render();
				return;
			}
			var r = getRangeForState();
			var key = [r.start.slice(0, 10), r.end.slice(0, 10), state.category, state.search].join('|');
			if (cache[key]) {
				state.events = cache[key];
				render();
				return;
			}
			state.loading = true;
			render();

			var url = globalCfg.restUrl + '?start=' + encodeURIComponent(r.start) +
				'&end=' + encodeURIComponent(r.end) +
				(state.category ? '&category=' + encodeURIComponent(state.category) : '') +
				(state.search ? '&search=' + encodeURIComponent(state.search) : '');

			fetch(url)
				.then(function (res) { return res.json(); })
				.then(function (data) {
					state.events = Array.isArray(data.events) ? data.events : [];
					cache[key] = state.events;
					state.loading = false;
					render();
				})
				.catch(function () {
					state.loading = false;
					render();
				});
		}

		function shiftPeriod(dir) {
			if (state.view === 'week') {
				state.anchorDate = new Date(state.anchorDate.getFullYear(), state.anchorDate.getMonth(), state.anchorDate.getDate() + dir * 7);
				state.year = state.anchorDate.getFullYear();
				state.month = state.anchorDate.getMonth();
			} else {
				var d = new Date(state.year, state.month + dir, 1);
				state.year = d.getFullYear();
				state.month = d.getMonth();
				state.anchorDate = d;
			}
			fetchEvents();
		}

		function goToday() {
			var t = new Date();
			state.year = t.getFullYear();
			state.month = t.getMonth();
			state.anchorDate = new Date(t.getFullYear(), t.getMonth(), t.getDate());
			fetchEvents();
		}

		function periodLabel() {
			if (state.view === 'week') {
				var diff = (state.anchorDate.getDay() - weekStart + 7) % 7;
				var ws = new Date(state.anchorDate.getFullYear(), state.anchorDate.getMonth(), state.anchorDate.getDate() - diff);
				var we = new Date(ws.getFullYear(), ws.getMonth(), ws.getDate() + 6);
				var f = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' });
				return f.format(ws) + ' – ' + f.format(we) + ', ' + we.getFullYear();
			}
			return new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' }).format(new Date(state.year, state.month, 1));
		}

		function groupByDateKey(events) {
			var map = {};
			var tz = activeTz();
			events.forEach(function (ev) {
				var key = ev.all_day ? String(ev.start_local || '').slice(0, 10) : toDateKeyInTz(ev.start_utc, tz);
				if (!map[key]) map[key] = [];
				map[key].push(ev);
			});
			return map;
		}

		function renderMonthView() {
			var dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
			var headHtml = '<div class="kmbkee-weekdays">';
			for (var i = 0; i < 7; i++) {
				headHtml += '<div class="kmbkee-weekday">' + dayNames[(weekStart + i) % 7] + '</div>';
			}
			headHtml += '</div>';

			var firstOfMonth = new Date(state.year, state.month, 1);
			var leading = (firstOfMonth.getDay() - weekStart + 7) % 7;
			var gridStart = new Date(state.year, state.month, 1 - leading);
			var todayKey = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
			var byDay = groupByDateKey(state.events);
			var tz = activeTz();

			var gridHtml = '<div class="kmbkee-grid">';
			for (var c = 0; c < 42; c++) {
				var cur = new Date(gridStart.getFullYear(), gridStart.getMonth(), gridStart.getDate() + c);
				var dk = cur.getFullYear() + '-' + pad(cur.getMonth() + 1) + '-' + pad(cur.getDate());
				var outside = cur.getMonth() !== state.month;
				var cls = 'kmbkee-cell' + (outside ? ' kmbkee-cell--outside' : '') + (dk === todayKey ? ' kmbkee-cell--today' : '');
				var dayEvents = byDay[dk] || [];

				gridHtml += '<div class="' + cls + '"><span class="kmbkee-day-num">' + cur.getDate() + '</span>';
				dayEvents.slice(0, 3).forEach(function (ev) {
					var timeTxt = ev.all_day ? '' : '<span class="kmbkee-chip-time">' + esc(formatTime(ev.start_utc, tz)) + '</span>';
					gridHtml += '<button type="button" class="kmbkee-chip" style="--kmbkee-ev-color:' + esc(ev.color) + ';" data-occ-id="' + esc(ev.occurrence_id) + '">' + timeTxt + esc(ev.title) + '</button>';
				});
				if (dayEvents.length > 3) {
					gridHtml += '<button type="button" class="kmbkee-more-btn" data-more-day="' + dk + '">+' + (dayEvents.length - 3) + ' more</button>';
				}
				gridHtml += '</div>';
			}
			gridHtml += '</div>';
			return headHtml + gridHtml;
		}

		function renderWeekView() {
			var diff = (state.anchorDate.getDay() - weekStart + 7) % 7;
			var ws = new Date(state.anchorDate.getFullYear(), state.anchorDate.getMonth(), state.anchorDate.getDate() - diff);
			var todayKey = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
			var byDay = groupByDateKey(state.events);
			var tz = activeTz();

			var html = '<div class="kmbkee-week-grid">';
			for (var i = 0; i < 7; i++) {
				var cur = new Date(ws.getFullYear(), ws.getMonth(), ws.getDate() + i);
				var dk = cur.getFullYear() + '-' + pad(cur.getMonth() + 1) + '-' + pad(cur.getDate());
				var label = new Intl.DateTimeFormat(undefined, { weekday: 'short', month: 'short', day: 'numeric' }).format(cur);
				var dayEvents = byDay[dk] || [];
				html += '<div class="kmbkee-week-col' + (dk === todayKey ? ' kmbkee-week-col--today' : '') + '">' +
					'<div class="kmbkee-week-head">' + esc(label) + '</div>';
				if (!dayEvents.length) {
					html += '<span style="font-size:0.78rem;color:#94a3b8;">—</span>';
				} else {
					dayEvents.forEach(function (ev) {
						var timeTxt = ev.all_day ? 'All Day' : formatTime(ev.start_utc, tz);
						html += '<button type="button" class="kmbkee-chip" style="--kmbkee-ev-color:' + esc(ev.color) + ';" data-occ-id="' + esc(ev.occurrence_id) + '">' +
							'<span class="kmbkee-chip-time">' + esc(timeTxt) + '</span> ' + esc(ev.title) + '</button>';
					});
				}
				html += '</div>';
			}
			html += '</div>';
			return html;
		}

		function renderListView() {
			if (!state.events.length) {
				return '<p class="kmbkee-empty">No events found for this period.</p>';
			}
			var tz = activeTz();
			var html = '<div class="kmbkee-list-view">';
			state.events.forEach(function (ev) {
				var dk = ev.all_day ? String(ev.start_local || '').slice(0, 10) : toDateKeyInTz(ev.start_utc, tz);
				var parts = dk.split('-');
				var dObj = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
				var mon = new Intl.DateTimeFormat(undefined, { month: 'short' }).format(dObj);
				html += '<article class="kmbkee-list-card" style="--kmbkee-ev-color:' + esc(ev.color) + ';">' +
					'<div class="kmbkee-date-badge"><span>' + esc(mon) + '</span><strong>' + dObj.getDate() + '</strong></div>' +
					'<div class="kmbkee-list-body">' +
						'<h3 class="kmbkee-list-title"><a href="' + esc(ev.permalink) + '">' + esc(ev.title) + '</a></h3>' +
						'<div class="kmbkee-list-meta">' +
							'<span>' + esc(formatDateTimeRange(ev, tz)) + '</span>' +
							(ev.recurrence_summary ? '<span>↻ ' + esc(ev.recurrence_summary) + '</span>' : '') +
							(ev.location ? '<span>📍 ' + esc(ev.location) + '</span>' : '') +
						'</div>' +
						(ev.excerpt ? '<p class="kmbkee-list-excerpt">' + esc(ev.excerpt) + '</p>' : '') +
						(cfg.showAddLinks ? '<div class="kmbkee-list-actions">' +
							'<a class="kmbkee-btn kmbkee-btn--sm" href="' + esc(ev.google_url) + '" target="_blank" rel="noopener noreferrer">+ Google</a>' +
							'<a class="kmbkee-btn kmbkee-btn--sm" href="' + esc(ev.ics_url) + '">+ .ics</a>' +
						'</div>' : '') +
					'</div>' +
				'</article>';
			});
			html += '</div>';
			return html;
		}

		function renderAgendaView() {
			if (!state.events.length) {
				return '<p class="kmbkee-empty">No events found for this period.</p>';
			}
			var byDay = groupByDateKey(state.events);
			var keys = Object.keys(byDay).sort();
			var tz = activeTz();
			var html = '<div class="kmbkee-list-view">';
			keys.forEach(function (dk) {
				var p = dk.split('-');
				var dObj = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
				var dLabel = new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }).format(dObj);
				html += '<div class="kmbkee-agenda-group"><div class="kmbkee-agenda-day">' + esc(dLabel) + '</div>';
				byDay[dk].forEach(function (ev) {
					var t = ev.all_day ? 'All Day' : formatTime(ev.start_utc, tz) + ' – ' + formatTime(ev.end_utc, tz);
					html += '<div class="kmbkee-agenda-row">' +
						'<span class="kmbkee-dot" style="background:' + esc(ev.color) + ';"></span>' +
						'<span class="kmbkee-agenda-time">' + esc(t) + '</span>' +
						'<a href="' + esc(ev.permalink) + '" style="font-weight:600;color:inherit;text-decoration:none;flex:1;">' + esc(ev.title) + '</a>' +
						(ev.location ? '<span style="font-size:0.8rem;color:#64748b;">' + esc(ev.location) + '</span>' : '') +
					'</div>';
				});
				html += '</div>';
			});
			html += '</div>';
			return html;
		}

		function render() {
			var viewLabels = { month: 'Month', week: 'Week', list: 'List', agenda: 'Agenda' };
			var switcherHtml = '';
			if (cfg.showViewSwitcher) {
				switcherHtml = '<div class="kmbkee-segmented">';
				allowedViews.forEach(function (v) {
					switcherHtml += '<button type="button" data-view="' + v + '" class="' + (state.view === v ? 'is-active' : '') + '">' + (viewLabels[v] || v) + '</button>';
				});
				switcherHtml += '</div>';
			}

			var subHtml = '';
			if (cfg.showSubscribe && cfg.icsFeedUrl) {
				subHtml = '<div class="kmbkee-sub-wrap">' +
					'<button type="button" class="kmbkee-btn" data-toggle-sub="1">Subscribe ▾</button>' +
					'<div class="kmbkee-sub-menu">' +
						'<a href="' + esc(cfg.googleSubUrl) + '" target="_blank" rel="noopener noreferrer">Google Calendar</a>' +
						'<a href="' + esc(cfg.webcalUrl) + '">Apple Calendar / Outlook</a>' +
						'<a href="' + esc(cfg.icsFeedUrl) + '">Download .ics Feed</a>' +
						'<button type="button" data-copy-ics="' + esc(cfg.icsFeedUrl) + '">Copy Feed URL</button>' +
					'</div>' +
				'</div>';
			}

			var filterHtml = '';
			if (cfg.showFilters) {
				var cats = Array.isArray(cfg.categories) ? cfg.categories : [];
				filterHtml = '<div class="kmbkee-filter-bar">' +
					'<input type="search" class="kmbkee-search-input" placeholder="Search events..." value="' + esc(state.search) + '" />' +
					'<div class="kmbkee-cat-pills">' +
						'<button type="button" class="kmbkee-cat-pill ' + (!state.category ? 'is-active' : '') + '" data-cat="">All</button>';
				cats.forEach(function (cat) {
					filterHtml += '<button type="button" class="kmbkee-cat-pill ' + (state.category === cat.slug ? 'is-active' : '') + '" data-cat="' + esc(cat.slug) + '">' +
						'<span class="kmbkee-dot" style="background:' + esc(cat.color) + ';"></span>' + esc(cat.name) + '</button>';
				});
				filterHtml += '</div></div>';
			}

			var bodyHtml = '';
			if (state.view === 'month') bodyHtml = renderMonthView();
			else if (state.view === 'week') bodyHtml = renderWeekView();
			else if (state.view === 'agenda') bodyHtml = renderAgendaView();
			else bodyHtml = renderListView();

			root.innerHTML = '<div class="kmbkee-shell' + (state.loading ? ' kmbkee-loading' : '') + '">' +
				'<div class="kmbkee-toolbar">' +
					'<div class="kmbkee-nav-group">' +
						'<button type="button" class="kmbkee-btn" data-nav="-1" aria-label="Previous">&lsaquo;</button>' +
						'<button type="button" class="kmbkee-btn" data-nav="0">Today</button>' +
						'<button type="button" class="kmbkee-btn" data-nav="1" aria-label="Next">&rsaquo;</button>' +
						'<h2 class="kmbkee-title">' + esc(periodLabel()) + '</h2>' +
					'</div>' +
					'<div class="kmbkee-controls-group">' + switcherHtml + subHtml + '</div>' +
				'</div>' +
				'<div class="kmbkee-subbar">' +
					'<div class="kmbkee-tz-toggle">' +
						'<span>Times shown in <strong>' + esc(activeTz()) + '</strong></span>' +
						(browserTz !== siteTz ? '<button type="button" class="kmbkee-tz-btn" data-toggle-tz="1">Switch to ' + esc(state.useLocalTz ? siteTz : browserTz) + '</button>' : '') +
					'</div>' +
					'<span>' + state.events.length + ' ' + (state.events.length === 1 ? 'event' : 'events') + '</span>' +
				'</div>' +
				filterHtml +
				bodyHtml +
			'</div>';

			bindEvents();
		}

		function bindEvents() {
			root.querySelectorAll('[data-nav]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					var dir = Number(btn.getAttribute('data-nav'));
					if (dir === 0) goToday();
					else shiftPeriod(dir);
				});
			});
			root.querySelectorAll('[data-view]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					state.view = btn.getAttribute('data-view');
					fetchEvents();
				});
			});
			var tzBtn = root.querySelector('[data-toggle-tz]');
			if (tzBtn) {
				tzBtn.addEventListener('click', function () {
					state.useLocalTz = !state.useLocalTz;
					render();
				});
			}
			var subBtn = root.querySelector('[data-toggle-sub]');
			var subMenu = root.querySelector('.kmbkee-sub-menu');
			if (subBtn && subMenu) {
				subBtn.addEventListener('click', function (e) {
					e.stopPropagation();
					subMenu.classList.toggle('is-open');
				});
			}
			var copyBtn = root.querySelector('[data-copy-ics]');
			if (copyBtn) {
				copyBtn.addEventListener('click', function () {
					var u = copyBtn.getAttribute('data-copy-ics');
					if (navigator.clipboard) {
						navigator.clipboard.writeText(u);
						copyBtn.textContent = 'Copied!';
						setTimeout(function () { copyBtn.textContent = 'Copy Feed URL'; }, 1500);
					}
				});
			}
			root.querySelectorAll('[data-occ-id]').forEach(function (chip) {
				chip.addEventListener('click', function () {
					var oid = Number(chip.getAttribute('data-occ-id'));
					var found = state.events.find(function (ev) { return Number(ev.occurrence_id) === oid; });
					if (found) openEventModal(found, activeTz(), cfg.showAddLinks !== false);
				});
			});
			root.querySelectorAll('[data-more-day]').forEach(function (more) {
				more.addEventListener('click', function () {
					state.view = 'agenda';
					render();
				});
			});
			root.querySelectorAll('[data-cat]').forEach(function (pill) {
				pill.addEventListener('click', function () {
					state.category = pill.getAttribute('data-cat') || '';
					fetchEvents();
				});
			});
			var searchInput = root.querySelector('.kmbkee-search-input');
			if (searchInput) {
				var timer;
				searchInput.addEventListener('input', function () {
					clearTimeout(timer);
					timer = setTimeout(function () {
						state.search = searchInput.value.trim();
						fetchEvents();
					}, 280);
				});
			}
		}

		render();
	}

	document.addEventListener('click', function () {
		document.querySelectorAll('.kmbkee-sub-menu.is-open').forEach(function (m) { m.classList.remove('is-open'); });
	});

	function boot() {
		upgradeStaticTimes();
		document.querySelectorAll('.kmbkee-calendar-root').forEach(mountCalendar);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
