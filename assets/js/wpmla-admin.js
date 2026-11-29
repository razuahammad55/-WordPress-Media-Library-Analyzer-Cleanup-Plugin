/**
 * WP Media Library Analyzer & Cleanup — admin app
 *
 * Scan progress controller, result tables, detail/delete modals.
 */
(function () {
	'use strict';

	var cfg = window.wpmlaConfig || {};
	var i18n = cfg.i18n || {};

	/* -----------------------------------------------------------------
	 * Helpers
	 * --------------------------------------------------------------- */

	function esc(value) {
		if (value === null || value === undefined) {
			return '';
		}
		return String(value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function formatBytes(bytes) {
		bytes = Number(bytes) || 0;
		if (bytes < 1024) {
			return bytes + ' B';
		}
		var units = ['KB', 'MB', 'GB', 'TB'];
		var i = -1;
		do {
			bytes /= 1024;
			i++;
		} while (bytes >= 1024 && i < units.length - 1);
		return (bytes >= 10 ? bytes.toFixed(1) : bytes.toFixed(2)) + ' ' + units[i];
	}

	function $(selector, root) {
		return (root || document).querySelector(selector);
	}

	function $all(selector, root) {
		return Array.prototype.slice.call((root || document).querySelectorAll(selector));
	}

	function ajax(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg.nonce || '');

		data = data || {};
		Object.keys(data).forEach(function (key) {
			var value = data[key];
			if (Array.isArray(value)) {
				value.forEach(function (one) {
					body.append(key + '[]', one);
				});
			} else if (value !== null && value !== undefined) {
				body.append(key, value);
			}
		});

		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json.success) {
					var message = (json.data && json.data.message) || 'Request failed.';
					throw new Error(message);
				}
				return json.data;
			});
	}

	function toast(message, type) {
		var container = $('.wpmla-toasts');
		if (!container) {
			container = document.createElement('div');
			container.className = 'wpmla-toasts';
			document.body.appendChild(container);
		}
		var node = document.createElement('div');
		node.className = 'wpmla-toast' + (type ? ' is-' + type : '');
		node.textContent = message;
		container.appendChild(node);
		setTimeout(function () {
			node.style.opacity = '0';
			node.style.transition = 'opacity .3s';
			setTimeout(function () {
				node.remove();
			}, 350);
		}, 4200);
	}

	/* -----------------------------------------------------------------
	 * Scan progress controller
	 * --------------------------------------------------------------- */

	var scan = {
		running: false,
		timer: null,
		state: (cfg.state && cfg.state.status ? cfg.state : { status: 'none', progress: 0, files: 0, media: 0, stage: '', stage_label: '' })
	};

	function renderScanBar() {
		var bar = $('#wpmla-scan-bar');
		if (!bar) {
			return;
		}

		var state = scan.state;
		bar.setAttribute('data-status', state.status || 'none');

		var badge = $('#wpmla-status-badge');
		if (badge) {
			badge.textContent = statusLabel(state.status);
			badge.className = 'wpmla-status-badge status-' + (state.status || 'none');
		}

		var stage = $('#wpmla-stage-label');
		if (stage) {
			stage.textContent = state.stage_label || '';
		}

		var counts = $('#wpmla-scan-counts');
		if (counts) {
			counts.textContent =
				numberFormat(state.files || 0) + ' ' + (i18n.files || 'files') +
				' · ' + numberFormat(state.media || 0) + ' media';
		}

		var fill = $('#wpmla-progress-fill');
		if (fill) {
			fill.style.width = Math.max(0, Math.min(100, state.progress || 0)) + '%';
		}

		renderScanButtons();
	}

	function statusLabel(status) {
		var map = {
			none: '—',
			running: 'Running',
			paused: 'Paused',
			completed: 'Completed',
			cancelled: 'Cancelled',
			failed: 'Failed'
		};
		return map[status] || status || '—';
	}

	function numberFormat(num) {
		try {
			return new Intl.NumberFormat().format(num);
		} catch (e) {
			return String(num);
		}
	}

	function renderScanButtons() {
		var holder = $('.wpmla-scan-actions');
		if (!holder) {
			return;
		}

		var status = scan.state.status;
		var html = '';

		if (status === 'none' || status === 'completed' || status === 'cancelled' || status === 'failed') {
			html += '<button type="button" class="button button-primary" id="wpmla-btn-start">' + esc(i18n.startScan || 'Start new scan') + '</button>';
		}
		if (status === 'running') {
			html += '<button type="button" class="button" id="wpmla-btn-pause">' + esc(i18n.pause || 'Pause') + '</button>';
			html += '<button type="button" class="button" id="wpmla-btn-cancel">' + esc(i18n.cancel || 'Cancel') + '</button>';
		}
		if (status === 'paused') {
			html += '<button type="button" class="button button-primary" id="wpmla-btn-resume">' + esc(i18n.resume || 'Resume') + '</button>';
			html += '<button type="button" class="button" id="wpmla-btn-cancel">' + esc(i18n.cancel || 'Cancel') + '</button>';
		}

		holder.innerHTML = html;
		bindScanButtons();
	}

	function bindScanButtons() {
		var start = $('#wpmla-btn-start');
		var pause = $('#wpmla-btn-pause');
		var resume = $('#wpmla-btn-resume');
		var cancel = $('#wpmla-btn-cancel');

		if (start) {
			start.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmStart || '')) {
					return;
				}
				start.disabled = true;
				ajax('wpmla_scan_start', {})
					.then(function (state) {
						scan.state = state;
						renderScanBar();
						scheduleStep(50);
					})
					.catch(function (error) {
						start.disabled = false;
						toast(error.message, 'error');
					});
			});
		}

		if (pause) {
			pause.addEventListener('click', function () {
				ajax('wpmla_scan_pause', {})
					.then(function (state) {
						scan.running = false;
						scan.state = state;
						renderScanBar();
					})
					.catch(function (error) {
						toast(error.message, 'error');
					});
			});
		}

		if (resume) {
			resume.addEventListener('click', function () {
				ajax('wpmla_scan_resume', {})
					.then(function (state) {
						scan.state = state;
						renderScanBar();
						scheduleStep(50);
					})
					.catch(function (error) {
						toast(error.message, 'error');
					});
			});
		}

		if (cancel) {
			cancel.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmCancel || '')) {
					return;
				}
				ajax('wpmla_scan_cancel', {})
					.then(function (state) {
						scan.running = false;
						scan.state = state;
						renderScanBar();
						toast(i18n.scanCancelled || 'Scan cancelled.', 'success');
						refreshAfterScan();
					})
					.catch(function (error) {
						toast(error.message, 'error');
					});
			});
		}
	}

	function scheduleStep(delay) {
		if (scan.timer) {
			clearTimeout(scan.timer);
		}
		scan.timer = setTimeout(runStep, delay || 150);
	}

	function runStep() {
		ajax('wpmla_scan_step', {})
			.then(function (state) {
				var previous = scan.state.status;
				scan.state = state;
				renderScanBar();

				if (state.status === 'running') {
					scan.running = true;
					scheduleStep(120);
				} else {
					scan.running = false;
					if (previous === 'running') {
						if (state.status === 'completed') {
							toast(i18n.scanComplete || 'Scan complete.', 'success');
						} else if (state.status === 'failed') {
							toast(state.error || i18n.scanFailed || 'Scan failed.', 'error');
						}
						refreshAfterScan();
					}
				}
			})
			.catch(function (error) {
				scan.running = false;
				toast(error.message, 'error');
			});
	}

	function refreshAfterScan() {
		if (table) {
			table.reload();
		}
		// Overview cards are server-rendered — refresh them shortly after.
		var panel = $('#wpmla-data-panel');
		if (!panel && cfg.tab === 'overview') {
			setTimeout(function () {
				window.location.reload();
			}, 900);
		}
	}

	/* -----------------------------------------------------------------
	 * Result table
	 * --------------------------------------------------------------- */

	var table = null;

	function ResultTable(panel) {
		this.panel = panel;
		this.tab = panel.getAttribute('data-tab');
		this.scanId = parseInt(panel.getAttribute('data-scan'), 10) || 0;
		this.isLatest = panel.getAttribute('data-latest') === '1';
		this.paged = 1;
		this.perPage = 50;
		this.total = 0;
		this.pages = 0;
		this.items = [];
		this.selected = {};
		this.selectedCount = 0;
		this.loading = false;

		this.tbody = $('#wpmla-tbody');
		this.pagination = $('#wpmla-pagination');
		this.summary = $('#wpmla-table-summary');
		this.selectedLabel = $('#wpmla-selected-count');

		this.bindFilters();
		this.bindBulk();
		this.bindExport();
		this.load();
	}

	ResultTable.prototype.filters = function () {
		return {
			search: ($('#wpmla-filter-search') && $('#wpmla-filter-search').value.trim()) || '',
			media_type: ($('#wpmla-filter-type') && $('#wpmla-filter-type').value) || '',
			status: ($('#wpmla-filter-status') && $('#wpmla-filter-status').value) || 'unused',
			confidence: ($('#wpmla-filter-confidence') && $('#wpmla-filter-confidence').value) || '',
			min_size_kb: ($('#wpmla-filter-min') && $('#wpmla-filter-min').value) || '',
			max_size_kb: ($('#wpmla-filter-max') && $('#wpmla-filter-max').value) || '',
			sort: ($('#wpmla-filter-sort') && $('#wpmla-filter-sort').value) || 'size',
			order: ($('#wpmla-filter-dir') && $('#wpmla-filter-dir').value) || 'desc',
			include_deleted: ($('#wpmla-filter-deleted') && $('#wpmla-filter-deleted').checked) ? 1 : 0
		};
	};

	ResultTable.prototype.bindFilters = function () {
		var self = this;
		var searchTimer = null;

		var search = $('#wpmla-filter-search');
		if (search) {
			search.addEventListener('input', function () {
				clearTimeout(searchTimer);
				searchTimer = setTimeout(function () {
					self.paged = 1;
					self.load();
				}, 380);
			});
		}

		$all('#wpmla-filter-type, #wpmla-filter-status, #wpmla-filter-confidence, #wpmla-filter-sort, #wpmla-filter-dir').forEach(function (node) {
			node.addEventListener('change', function () {
				self.paged = 1;
				self.load();
			});
		});

		$all('#wpmla-filter-min, #wpmla-filter-max').forEach(function (node) {
			node.addEventListener('change', function () {
				self.paged = 1;
				self.load();
			});
		});

		var deleted = $('#wpmla-filter-deleted');
		if (deleted) {
			deleted.addEventListener('change', function () {
				self.paged = 1;
				self.load();
			});
		}

		var reset = $('#wpmla-filter-reset');
		if (reset) {
			reset.addEventListener('click', function () {
				if (search) search.value = '';
				var type = $('#wpmla-filter-type');
				if (type) type.value = '';
				var status = $('#wpmla-filter-status');
				if (status) status.value = 'unused';
				var conf = $('#wpmla-filter-confidence');
				if (conf) conf.value = '';
				var min = $('#wpmla-filter-min');
				if (min) min.value = '';
				var max = $('#wpmla-filter-max');
				if (max) max.value = '';
				var sort = $('#wpmla-filter-sort');
				if (sort) sort.value = 'size';
				var dir = $('#wpmla-filter-dir');
				if (dir) dir.value = 'desc';
				if (deleted) deleted.checked = false;
				self.paged = 1;
				self.load();
			});
		}

		var checkAll = $('#wpmla-check-all');
		if (checkAll) {
			checkAll.addEventListener('change', function () {
				$all('.wpmla-row-check', self.tbody).forEach(function (box) {
					box.checked = checkAll.checked;
					self.setRowSelected(box.value, checkAll.checked, box);
				});
				self.updateBulkBar();
			});
		}
	};

	ResultTable.prototype.bindExport = function () {
		var self = this;
		var link = $('#wpmla-export-csv');
		if (!link) {
			return;
		}

		link.addEventListener('click', function (event) {
			event.preventDefault();
			var params = new URLSearchParams();
			var filters = self.filters();

			params.set('page', 'wpmla');
			params.set('tab', self.tab);
			params.set('wpmla_export', '1');
			params.set('scan_id', String(self.scanId));
			params.set('_wpnonce', self.exportNonce());

			if (filters.search) params.set('search', filters.search);
			if (filters.media_type) params.set('media_type', filters.media_type);
			if (self.tab === 'unused' && filters.status) params.set('status', filters.status);
			if (filters.min_size_kb) params.set('min_size_kb', filters.min_size_kb);
			if (filters.max_size_kb) params.set('max_size_kb', filters.max_size_kb);

			window.location.href = cfg.exportUrl.split('?')[0] + '?' + params.toString();
		});
	};

	ResultTable.prototype.exportNonce = function () {
		var match = (cfg.exportUrl || '').match(/_wpnonce=([^&]+)/);
		return match ? match[1] : '';
	};

	ResultTable.prototype.bindBulk = function () {
		var self = this;

		var deleteBtn = $('#wpmla-bulk-delete');
		if (deleteBtn) {
			deleteBtn.addEventListener('click', function () {
				var ids = self.selectedIds();
				if (!ids.length) {
					toast(i18n.nothingSelected || 'Select at least one file first.', 'error');
					return;
				}
				openDeleteModal(ids);
			});
		}

		var excludeBtn = $('#wpmla-bulk-exclude');
		if (excludeBtn) {
			excludeBtn.addEventListener('click', function () {
				var ids = self.selectedIds();
				if (!ids.length) {
					toast(i18n.nothingSelected || 'Select at least one file first.', 'error');
					return;
				}
				ajax('wpmla_item_exclude', { ids: ids, exclude: 1 })
					.then(function (data) {
						toast(data.message || i18n.excludedOk, 'success');
						self.clearSelection();
						self.load();
					})
					.catch(function (error) {
						toast(error.message, 'error');
					});
			});
		}
	};

	ResultTable.prototype.selectedIds = function () {
		return Object.keys(this.selected).filter(function (id) {
			return this.selected[id];
		}, this);
	};

	ResultTable.prototype.setRowSelected = function (id, selected, checkbox) {
		if (selected) {
			this.selected[id] = true;
		} else {
			delete this.selected[id];
		}
		this.selectedCount = Object.keys(this.selected).length;

		if (checkbox) {
			var row = checkbox.closest('tr');
			if (row) {
				row.classList.toggle('is-selected', selected);
			}
		}
	};

	ResultTable.prototype.clearSelection = function () {
		this.selected = {};
		this.selectedCount = 0;
		$all('.wpmla-row-check', this.tbody).forEach(function (box) {
			box.checked = false;
		});
		var checkAll = $('#wpmla-check-all');
		if (checkAll) {
			checkAll.checked = false;
		}
		this.updateBulkBar();
	};

	ResultTable.prototype.updateBulkBar = function () {
		var label = $('#wpmla-selected-count');
		var deleteBtn = $('#wpmla-bulk-delete');
		var excludeBtn = $('#wpmla-bulk-exclude');
		var count = this.selectedCount;

		if (label) {
			label.textContent = count + ' ' + (i18n.selected || 'selected');
		}
		if (deleteBtn) {
			deleteBtn.disabled = count === 0;
		}
		if (excludeBtn) {
			excludeBtn.disabled = count === 0;
		}
	};

	ResultTable.prototype.load = function () {
		var self = this;
		if (this.loading) {
			return;
		}
		this.loading = true;

		if (this.tbody) {
			this.tbody.innerHTML = '<tr class="wpmla-loading-row"><td colspan="9">' + esc(i18n.loading || 'Loading…') + '</td></tr>';
		}

		var payload = this.filters();
		payload.tab = this.tab;
		payload.scan_id = this.scanId;
		payload.paged = this.paged;
		payload.per_page = this.perPage;

		ajax('wpmla_items_list', payload)
			.then(function (data) {
				self.loading = false;
				self.items = data.items || [];
				self.total = data.total || 0;
				self.pages = data.pages || 0;
				self.scanId = data.scan_id || self.scanId;
				self.render(data);
			})
			.catch(function (error) {
				self.loading = false;
				if (self.tbody) {
					self.tbody.innerHTML = '<tr class="wpmla-empty-row"><td colspan="9">' + esc(error.message) + '</td></tr>';
				}
			});
	};

	ResultTable.prototype.reload = function () {
		this.clearSelection();
		this.load();
	};

	ResultTable.prototype.render = function (data) {
		var self = this;

		if (!this.tbody) {
			return;
		}

		if (!this.items.length) {
			this.tbody.innerHTML = '<tr class="wpmla-empty-row"><td colspan="9">' + esc(i18n.noResults || 'No files match the current filters.') + '</td></tr>';
		} else {
			this.tbody.innerHTML = this.items.map(function (item) {
				return self.rowHtml(item);
			}).join('');
		}

		this.bindRows();
		this.renderPagination();
		this.updateBulkBar();

		if (this.summary) {
			var from = this.total === 0 ? 0 : (this.paged - 1) * this.perPage + 1;
			var to = Math.min(this.total, this.paged * this.perPage);
			this.summary.textContent =
				(i18n.page || 'Page') + ' ' + this.paged + ' ' + (i18n.of || 'of') + ' ' + this.pages +
				' · ' + numberFormat(from) + '–' + numberFormat(to) + ' ' + (i18n.files || 'files') +
				' · ' + (i18n.of || 'of') + ' ' + numberFormat(this.total);
		}
	};

	ResultTable.prototype.rowHtml = function (item) {
		var thumb;
		var isImage = item.media_type === 'image';

		if (isImage && item.url) {
			thumb = '<img class="wpmla-thumb" src="' + esc(item.url) + '" alt="" loading="lazy" onerror="this.outerHTML=\'<span class=&quot;wpmla-thumb-placeholder&quot;>🖼</span>\'" />';
		} else {
			thumb = '<span class="wpmla-thumb-placeholder">' + (item.media_type === 'video' ? '🎬' : item.media_type === 'audio' ? '🎵' : item.media_type === 'document' ? '📄' : '🖼') + '</span>';
		}

		var dims = item.width && item.height ? item.width + '×' + item.height : '—';
		var reasons = (item.reasons || []).map(function (reason) {
			return reason.text;
		});
		var firstReason = reasons.length ? reasons[0] : '';
		var reasonTitle = reasons.join(' | ');

		var recText = item.recommendation && item.recommendation.text ? item.recommendation.text : '—';

		var chips = '';
		chips += '<span class="wpmla-badge ' + (item.in_library ? 'wpmla-badge-lib' : 'wpmla-badge-nolib') + '">' +
			esc(item.in_library ? (i18n.inLibrary || 'In Media Library') : (i18n.notInLibrary || 'Not in library')) + '</span> ';
		if (item.is_oversized) {
			chips += '<span class="wpmla-badge wpmla-badge-oversized">' + esc(i18n.oversizedYes || 'Oversized') + '</span>';
		}
		if (item.is_derivative) {
			chips += '<span class="wpmla-badge wpmla-badge-type-document" title="' + esc(item.base_name || '') + '">thumb</span>';
		}

		var statusClass = 'st-' + item.usage_status;
		var confClass = item.confidence ? 'c-' + item.confidence : 'c-none';
		var confText = item.confidence_text || '—';

		var actions = '';
		actions += '<button type="button" class="button button-small wpmla-action-details" data-id="' + item.id + '">' + esc(i18n.viewDetails || 'Details') + '</button> ';
		actions += '<button type="button" class="button button-small wpmla-action-rescan" data-id="' + item.id + '">' + esc(i18n.rescan || 'Rescan') + '</button> ';

		if (item.excluded) {
			actions += '<button type="button" class="button button-small wpmla-action-unexclude" data-id="' + item.id + '">' + esc(i18n.unexclude || 'Un-exclude') + '</button> ';
		} else {
			actions += '<button type="button" class="button button-small wpmla-action-exclude" data-id="' + item.id + '">' + esc(i18n.exclude || 'Exclude') + '</button> ';
		}

		var canDelete = !item.excluded && !item.deleted && item.deletable &&
			(item.usage_status === 'unused' || item.usage_status === 'orphan' ||
				item.usage_status === 'missing' || item.usage_status === 'used');
		if (canDelete) {
			actions += '<button type="button" class="button button-small wpmla-btn-danger wpmla-action-delete" data-id="' + item.id + '">' + esc(i18n.delete || 'Delete') + '</button>';
		} else if (!item.deletable && !item.deleted) {
			actions += '<span class="wpmla-reasons">' + esc(i18n.notDeletable || 'Review only') + '</span>';
		}

		var nameHtml = '<span class="wpmla-file-name">' + esc(item.file_name) + '</span>' +
			'<span class="wpmla-file-path">' + esc(item.rel_path) + '</span>';

		return '' +
			'<tr class="' + (item.deleted ? 'wpmla-row-deleted' : '') + (item.excluded ? ' wpmla-row-excluded' : '') + '" data-id="' + item.id + '">' +
				'<td class="col-check"><input type="checkbox" class="wpmla-row-check" value="' + item.id + '" ' + (item.deleted ? 'disabled' : '') + ' /></td>' +
				'<td class="col-thumb">' + thumb + '</td>' +
				'<td class="col-name">' + nameHtml + '<span class="wpmla-reasons" title="' + esc(reasonTitle) + '">' + esc(firstReason) + '</span></td>' +
				'<td class="col-size">' + esc(item.file_size_text) + '</td>' +
				'<td class="col-dims">' + esc(dims) + '<br /><span class="wpmla-badge wpmla-badge-type-' + esc(item.media_type) + '">' + esc(item.format || item.media_type) + '</span></td>' +
				'<td class="col-status"><span class="wpmla-status-chip ' + statusClass + '">' + esc(item.status_text) + '</span><br />' + chips + '</td>' +
				'<td class="col-confidence"><span class="wpmla-conf ' + confClass + '">' + esc(confText) + '</span></td>' +
				'<td class="col-rec"><span class="wpmla-rec">' + esc(recText) + '</span></td>' +
				'<td class="col-actions"><div class="wpmla-row-actions">' + actions + '</div></td>' +
			'</tr>';
	};

	ResultTable.prototype.bindRows = function () {
		var self = this;

		$all('.wpmla-row-check', this.tbody).forEach(function (box) {
			box.addEventListener('change', function () {
				self.setRowSelected(box.value, box.checked, box);
				self.updateBulkBar();
			});
		});

		$all('.wpmla-action-details', this.tbody).forEach(function (button) {
			button.addEventListener('click', function () {
				openDetailModal(parseInt(button.getAttribute('data-id'), 10));
			});
		});

		$all('.wpmla-action-rescan', this.tbody).forEach(function (button) {
			button.addEventListener('click', function () {
				button.disabled = true;
				ajax('wpmla_item_rescan', { id: button.getAttribute('data-id') })
					.then(function () {
						toast(i18n.rescanDone || 'File re-analysed.', 'success');
						self.load();
					})
					.catch(function (error) {
						button.disabled = false;
						toast(error.message, 'error');
					});
			});
		});

		$all('.wpmla-action-exclude, .wpmla-action-unexclude', this.tbody).forEach(function (button) {
			button.addEventListener('click', function () {
				var exclude = button.classList.contains('wpmla-action-exclude') ? 1 : 0;
				button.disabled = true;
				ajax('wpmla_item_exclude', { ids: [button.getAttribute('data-id')], exclude: exclude })
					.then(function (data) {
						toast(data.message || (exclude ? i18n.excludedOk : i18n.unexcludedOk), 'success');
						self.load();
					})
					.catch(function (error) {
						button.disabled = false;
						toast(error.message, 'error');
					});
			});
		});

		$all('.wpmla-action-delete', this.tbody).forEach(function (button) {
			button.addEventListener('click', function () {
				openDeleteModal([parseInt(button.getAttribute('data-id'), 10)]);
			});
		});
	};

	ResultTable.prototype.renderPagination = function () {
		if (!this.pagination) {
			return;
		}

		var self = this;
		var html = '';

		if (this.pages <= 1) {
			this.pagination.innerHTML = '';
			return;
		}

		html += '<button type="button" class="button button-small" data-page="' + (this.paged - 1) + '" ' + (this.paged <= 1 ? 'disabled' : '') + '>' + esc(i18n.prev || 'Previous') + '</button>';

		var start = Math.max(1, this.paged - 2);
		var end = Math.min(this.pages, this.paged + 2);

		if (start > 1) {
			html += '<button type="button" class="button button-small page-numbers" data-page="1">1</button>';
			if (start > 2) {
				html += '<span>…</span>';
			}
		}
		for (var page = start; page <= end; page++) {
			html += '<button type="button" class="button button-small page-numbers ' + (page === this.paged ? 'button-primary' : '') + '" data-page="' + page + '">' + page + '</button>';
		}
		if (end < this.pages) {
			if (end < this.pages - 1) {
				html += '<span>…</span>';
			}
			html += '<button type="button" class="button button-small page-numbers" data-page="' + this.pages + '">' + this.pages + '</button>';
		}

		html += '<button type="button" class="button button-small" data-page="' + (this.paged + 1) + '" ' + (this.paged >= this.pages ? 'disabled' : '') + '>' + esc(i18n.next || 'Next') + '</button>';

		this.pagination.innerHTML = html;

		$all('button[data-page]', this.pagination).forEach(function (button) {
			button.addEventListener('click', function () {
				var page = parseInt(button.getAttribute('data-page'), 10);
				if (!page || page < 1 || page > self.pages || page === self.paged) {
					return;
				}
				self.paged = page;
				self.load();
				var wrap = $('.wpmla-table-wrap');
				if (wrap) {
					wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
				}
			});
		});
	};

	/* -----------------------------------------------------------------
	 * Modals
	 * --------------------------------------------------------------- */

	function openModal(title, bodyHtml, footHtml, onOpen) {
		closeModal();

		var overlay = document.createElement('div');
		overlay.className = 'wpmla-modal-overlay';
		overlay.id = 'wpmla-modal-overlay';

		overlay.innerHTML =
			'<div class="wpmla-modal" role="dialog" aria-modal="true">' +
				'<div class="wpmla-modal-head"><h2>' + esc(title) + '</h2>' +
				'<button type="button" class="wpmla-modal-close" aria-label="Close">&times;</button></div>' +
				'<div class="wpmla-modal-body">' + bodyHtml + '</div>' +
				'<div class="wpmla-modal-foot">' + footHtml + '</div>' +
			'</div>';

		document.body.appendChild(overlay);

		// Force reflow so the transition runs.
		void overlay.offsetWidth;
		overlay.classList.add('wpmla-open');

		overlay.querySelector('.wpmla-modal-close').addEventListener('click', closeModal);
		overlay.addEventListener('click', function (event) {
			if (event.target === overlay) {
				closeModal();
			}
		});

		if (onOpen) {
			onOpen(overlay);
		}

		return overlay;
	}

	function closeModal() {
		var overlay = $('#wpmla-modal-overlay');
		if (overlay) {
			overlay.classList.remove('wpmla-open');
			setTimeout(function () {
				overlay.remove();
			}, 180);
		}
	}

	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			closeModal();
		}
	});

	/* ----- Details modal --------------------------------------------- */

	function openDetailModal(id) {
		var body = '<p>' + esc(i18n.loading || 'Loading…') + '</p>';
		var overlay = openModal(i18n.detailsTitle || 'File details', body, '<button type="button" class="button" data-close="1">' + esc(i18n.cancelButton || 'Close') + '</button>');

		overlay.querySelector('[data-close]').addEventListener('click', closeModal);

		ajax('wpmla_item_detail', { id: id })
			.then(function (item) {
				var bodyEl = overlay.querySelector('.wpmla-modal-body');
				if (!bodyEl) {
					return;
				}

				var html = '';

				if (item.media_type === 'image' && item.url) {
					html += '<img class="wpmla-detail-preview" src="' + esc(item.url) + '" alt="" onerror="this.remove()" />';
				}

				html += '<dl class="wpmla-detail-grid">';
				html += '<dt>' + esc(i18n.path || 'Location') + '</dt><dd>' + esc(item.rel_path) + '</dd>';
				html += '<dt>' + esc('Size') + '</dt><dd>' + esc(item.file_size_text) + '</dd>';
				html += '<dt>' + esc('Dimensions') + '</dt><dd>' + esc(item.width && item.height ? item.width + '×' + item.height : '—') + '</dd>';
				html += '<dt>' + esc('Format') + '</dt><dd>' + esc(item.format || '—') + ' (' + esc(item.media_type) + ')</dd>';
				html += '<dt>' + esc('Media Library') + '</dt><dd>' + esc(item.in_library ? (i18n.inLibrary || 'In Media Library') + (item.attachment_id ? ' #' + item.attachment_id : '') : (i18n.notInLibrary || 'Not in library')) + '</dd>';
				html += '<dt>' + esc('Status') + '</dt><dd><span class="wpmla-status-chip st-' + esc(item.usage_status) + '">' + esc(item.status_text) + '</span></dd>';
				html += '<dt>' + esc('Confidence') + '</dt><dd><span class="wpmla-conf ' + (item.confidence ? 'c-' + item.confidence : 'c-none') + '">' + esc(item.confidence_text || '—') + '</span></dd>';
				html += '<dt>' + esc(i18n.recommendation || 'Recommended action') + '</dt><dd>' + esc(item.recommendation.text) + '</dd>';
				html += '</dl>';

				html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.reasons || 'Why') + '</h4>';
				if (item.reasons && item.reasons.length) {
					html += '<ul class="wpmla-reason-list">' + item.reasons.map(function (reason) {
						return '<li>' + esc(reason.text) + '</li>';
					}).join('') + '</ul>';
				} else {
					html += '<p>—</p>';
				}

				html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.checksTitle || 'Checks performed') + '</h4>';
				html += '<ul class="wpmla-check-list">' + (item.checks || []).map(function (check) {
					return '<li><span class="' + (check.done ? 'check-yes' : 'check-no') + '">' + (check.done ? '✓' : '○') + '</span>' +
						'<span>' + esc(check.label) + (check.detail ? ' <span class="wpmla-file-sub">(' + esc(check.detail) + ')</span>' : '') + '</span></li>';
				}).join('') + '</ul>';

				html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.refsTitle || 'References found') + '</h4>';
				if (item.refs && item.refs.length) {
					html += '<ul class="wpmla-reason-list">' + item.refs.map(function (ref) {
						return '<li>' + esc(ref.type) + ' — ' + esc(ref.source) + '</li>';
					}).join('') + '</ul>';
				} else {
					html += '<p>' + esc(i18n.noRefs || 'No references found.') + '</p>';
				}

				if (item.related && item.related.length) {
					html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.relatedTitle || 'Related files') + '</h4>';
					html += '<ul class="wpmla-reason-list">' + item.related.map(function (rel) {
						return '<li>' + esc(rel.file_name) + ' — ' + esc(rel.status) + '</li>';
					}).join('') + '</ul>';
				}

				bodyEl.innerHTML = html;
			})
			.catch(function (error) {
				var bodyEl = overlay.querySelector('.wpmla-modal-body');
				if (bodyEl) {
					bodyEl.innerHTML = '<p>' + esc(error.message) + '</p>';
				}
			});
	}

	/* ----- Delete modal ---------------------------------------------- */

	function openDeleteModal(ids) {
		var body = '<p>' + esc(i18n.loading || 'Loading…') + '</p>';
		var foot =
			'<span class="wpmla-modal-foot-left" id="wpmla-delete-total"></span>' +
			'<button type="button" class="button" id="wpmla-delete-cancel">' + esc(i18n.cancelButton || 'Cancel') + '</button>' +
			'<button type="button" class="button button-primary" id="wpmla-delete-confirm" disabled>' + esc(i18n.confirmButton || 'Delete permanently') + '</button>';

		var overlay = openModal(i18n.deleteTitle || 'Confirm deletion', body, foot);

		overlay.querySelector('#wpmla-delete-cancel').addEventListener('click', closeModal);

		ajax('wpmla_delete_preview', { ids: ids })
			.then(function (plan) {
				renderDeletePlan(overlay, plan, ids);
			})
			.catch(function (error) {
				var bodyEl = overlay.querySelector('.wpmla-modal-body');
				if (bodyEl) {
					bodyEl.innerHTML = '<div class="wpmla-danger-note">' + esc(error.message) + '</div>';
				}
			});
	}

	function renderDeletePlan(overlay, plan, requestedIds) {
		var bodyEl = overlay.querySelector('.wpmla-modal-body');
		var confirmBtn = overlay.querySelector('#wpmla-delete-confirm');
		var totalEl = overlay.querySelector('#wpmla-delete-total');
		if (!bodyEl || !confirmBtn) {
			return;
		}

		var eligible = [];
		var needsConfirm = [];
		var blocked = [];

		(plan.items || []).forEach(function (entry) {
			if (entry.eligible && !entry.needs_confirm) {
				eligible.push(entry);
			} else if (entry.needs_confirm && !entry.blockers.length) {
				needsConfirm.push(entry);
			} else {
				blocked.push(entry);
			}
		});

		if (!eligible.length && !needsConfirm.length) {
			bodyEl.innerHTML = '<div class="wpmla-danger-note">' +
				(blocked.length ? esc(i18n.blockedHeading || 'Blocked by safety checks:') : esc(i18n.nothingSelected || 'Nothing to delete.')) +
				'</div>' + blockedListHtml(blocked);
			confirmBtn.disabled = true;
			return;
		}

		var html = '<div class="wpmla-danger-note">' +
			esc(i18n.confirmDelete || 'Delete the selected files? This cannot be undone.') +
			' ' + esc(i18n.bulkNote || '') +
			'</div>';

		if (eligible.length) {
			html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.deleteHeading || 'The following files will be deleted:') + '</h4>';
			html += deleteListHtml(eligible, false);
		}

		if (needsConfirm.length) {
			html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.needsConfirmHeading || 'Requires individual confirmation:') + '</h4>';
			html += deleteListHtml(needsConfirm, true);
		}

		if (blocked.length) {
			html += '<h4 class="wpmla-modal-section-title">' + esc(i18n.blockedHeading || 'Blocked by safety checks:') + '</h4>';
			html += blockedListHtml(blocked);
		}

		html += '<label class="wpmla-confirm-row"><input type="checkbox" id="wpmla-backup-check" ' + (cfg.settings && cfg.settings.backupDefault ? 'checked' : '') + ' /> <span>' + esc(i18n.backupLabel || 'Create a backup before deleting (recommended)') + '</span></label>';
		html += '<label class="wpmla-confirm-row"><input type="checkbox" id="wpmla-understood-check" /> <span>' + esc(i18n.understoodLabel || 'I understand these files will be permanently deleted.') + '</span></label>';

		bodyEl.innerHTML = html;

		if (totalEl) {
			totalEl.textContent = (i18n.totalRecover || 'Total space to recover:') + ' ' + formatBytes(plan.total_bytes);
		}

		var understood = overlay.querySelector('#wpmla-understood-check');
		if (understood) {
			understood.addEventListener('change', function () {
				confirmBtn.disabled = !understood.checked;
			});
		}

		confirmBtn.disabled = true;

		confirmBtn.addEventListener('click', function () {
			var backup = overlay.querySelector('#wpmla-backup-check');
			var confirmedIds = $all('.wpmla-confirm-item:checked', overlay).map(function (box) {
				return box.value;
			});

			confirmBtn.disabled = true;
			confirmBtn.textContent = '…';

			var executeIds = eligible.map(function (entry) { return entry.id; })
				.concat(needsConfirm.map(function (entry) { return entry.id; }));

			ajax('wpmla_delete_execute', {
				ids: executeIds,
				backup: backup && backup.checked ? 1 : 0,
				confirmed: confirmedIds,
				understood: 1
			})
				.then(function (result) {
					closeModal();
					reportDeleteResult(result);
					if (table) {
						table.reload();
					}
				})
				.catch(function (error) {
					confirmBtn.disabled = false;
					confirmBtn.textContent = i18n.confirmButton || 'Delete permanently';
					toast(error.message, 'error');
				});
		});
	}

	function deleteListHtml(entries, withCheckbox) {
		return '<ul class="wpmla-delete-list">' + entries.map(function (entry) {
			var checkbox = withCheckbox
				? '<input type="checkbox" class="wpmla-confirm-item" value="' + entry.id + '" /> '
				: '';
			var warnings = (entry.warnings || []).map(function (warning) {
				return warning.text;
			}).join(' ');

			return '<li>' +
				'<span class="file-main">' + checkbox + '<strong>' + esc(entry.file_name) + '</strong>' +
				'<span class="file-sub">' + esc(entry.rel_path) + (warnings ? ' — ' + esc(warnings) : '') + '</span></span>' +
				'<span>' + esc(formatBytes(entry.bytes)) + '</span>' +
			'</li>';
		}).join('') + '</ul>';
	}

	function blockedListHtml(entries) {
		if (!entries.length) {
			return '';
		}
		return '<ul class="wpmla-blocked-list">' + entries.map(function (entry) {
			var reasons = (entry.blockers || []).map(function (blocker) {
				return blocker.text || blocker.code;
			}).join(' ');
			return '<li><strong>' + esc(entry.file_name) + '</strong> — ' + esc(reasons) + '</li>';
		}).join('') + '</ul>';
	}

	function reportDeleteResult(result) {
		var results = result.results || [];
		var okCount = 0;
		var failCount = 0;
		var messages = [];

		Object.keys(results).forEach(function (key) {
			var entry = results[key];
			if (entry.success) {
				okCount++;
			} else {
				failCount++;
				var text = entry.message;
				if (!text && entry.blockers && entry.blockers.length) {
					text = entry.blockers.map(function (blocker) {
						return blocker.text || blocker.code;
					}).join(' ');
				}
				if (!text && entry.error) {
					text = entry.error;
				}
				messages.push(text || 'error');
			}
		});

		if (okCount) {
			toast(
				okCount + ' ' + (i18n.deletedOk || 'deleted') + ' — ' +
				(i18n.deletedBytes || 'Space freed:') + ' ' + formatBytes(result.bytes_freed) +
				(result.backup ? ' · ' + (i18n.backupOn || 'Backup created') + ': ' + (result.backup.dir_rel || '') : ''),
				'success'
			);
		}
		if (failCount) {
			toast((i18n.errorsHeading || 'Not deleted:') + ' ' + messages.join(' · '), 'error');
		}
	}

	/* -----------------------------------------------------------------
	 * Init
	 * --------------------------------------------------------------- */

	function init() {
		renderScanButtons();

		var panel = $('#wpmla-data-panel');
		if (panel) {
			table = new ResultTable(panel);
		}

		// Continue an already-running scan.
		if (scan.state.status === 'running') {
			scan.running = true;
			scheduleStep(300);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
