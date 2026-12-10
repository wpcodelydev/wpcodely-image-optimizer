/**
 * WPCodely Admin JavaScript
 *
 * @package Media_Cleanup_Manager
 */

/**
 * Global Custom Dark Confirmation Modal Helper (Mockup Replica)
 */
window.pixgooShowConfirmModal = function (options) {
	options = options || {};
	var title = options.title || 'Delete item permanently?';
	var description = options.description || "This file will be permanently removed. This action can't be undone.";
	var confirmText = options.confirmText || 'Delete permanently';
	var cancelText = options.cancelText || 'Cancel';
	var onConfirm = options.onConfirm;

	var svgIcon = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="#e05d43" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' +
		'<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>' +
		'<line x1="12" y1="9" x2="12" y2="13"></line>' +
		'<line x1="12" y1="17" x2="12.01" y2="17"></line>' +
		'</svg>';

	// Clean up existing backdrops regardless of library availability
	var existingBackdrops = document.querySelectorAll('.pixgoo-fm-confirm-backdrop');
	for (var i = 0; i < existingBackdrops.length; i++) {
		if (existingBackdrops[i].parentNode) {
			existingBackdrops[i].parentNode.removeChild(existingBackdrops[i]);
		}
	}

	if (typeof jQuery !== 'undefined') {
		var $ = jQuery;
		var $backdrop = $(
			'<div class="pixgoo-fm-confirm-backdrop">' +
				'<div class="pixgoo-fm-confirm-card">' +
					'<div class="pixgoo-fm-confirm-content">' +
						'<div class="pixgoo-fm-confirm-icon-badge">' + svgIcon + '</div>' +
						'<div class="pixgoo-fm-confirm-text-group">' +
							'<h4 class="pixgoo-fm-confirm-title">' + title + '</h4>' +
							'<p class="pixgoo-fm-confirm-desc">' + description + '</p>' +
						'</div>' +
					'</div>' +
					'<div class="pixgoo-fm-confirm-actions">' +
						'<button type="button" class="pixgoo-fm-confirm-btn-cancel">' + cancelText + '</button>' +
						'<button type="button" class="pixgoo-fm-confirm-btn-destructive">' + confirmText + '</button>' +
					'</div>' +
				'</div>' +
			'</div>'
		);

		$('body').append($backdrop);

		var closeModal = function () {
			$(document).off('keydown.fmconfirmmodal');
			$backdrop.fadeOut(120, function () { $(this).remove(); });
		};

		$backdrop.find('.pixgoo-fm-confirm-btn-cancel').on('click', closeModal);

		$backdrop.on('click', function (e) {
			if ($(e.target).hasClass('pixgoo-fm-confirm-backdrop')) {
				closeModal();
			}
		});

		$(document).off('keydown.fmconfirmmodal').on('keydown.fmconfirmmodal', function (e) {
			if (e.key === 'Escape' || e.which === 27) {
				closeModal();
			}
		});

		$backdrop.find('.pixgoo-fm-confirm-btn-destructive').on('click', function () {
			var $btn = $(this);
			if (typeof onConfirm === 'function') {
				onConfirm($backdrop, closeModal, $btn);
			} else {
				closeModal();
			}
		});

		return $backdrop;
	} else {
		// Pure Vanilla JS Fallback when jQuery is unavailable
		var tempDiv = document.createElement('div');
		tempDiv.innerHTML = (
			'<div class="pixgoo-fm-confirm-backdrop">' +
				'<div class="pixgoo-fm-confirm-card">' +
					'<div class="pixgoo-fm-confirm-content">' +
						'<div class="pixgoo-fm-confirm-icon-badge">' + svgIcon + '</div>' +
						'<div class="pixgoo-fm-confirm-text-group">' +
							'<h4 class="pixgoo-fm-confirm-title">' + title + '</h4>' +
							'<p class="pixgoo-fm-confirm-desc">' + description + '</p>' +
						'</div>' +
					'</div>' +
					'<div class="pixgoo-fm-confirm-actions">' +
						'<button type="button" class="pixgoo-fm-confirm-btn-cancel">' + cancelText + '</button>' +
						'<button type="button" class="pixgoo-fm-confirm-btn-destructive">' + confirmText + '</button>' +
					'</div>' +
				'</div>' +
			'</div>'
		).trim();

		var backdropEl = tempDiv.firstChild;
		document.body.appendChild(backdropEl);

		var keydownHandler = function (e) {
			if (e.key === 'Escape' || e.keyCode === 27) {
				closeVanillaModal();
			}
		};

		var closeVanillaModal = function () {
			document.removeEventListener('keydown', keydownHandler);
			if (backdropEl && backdropEl.parentNode) {
				backdropEl.parentNode.removeChild(backdropEl);
			}
		};

		var cancelBtn = backdropEl.querySelector('.pixgoo-fm-confirm-btn-cancel');
		if (cancelBtn) {
			cancelBtn.addEventListener('click', closeVanillaModal);
		}

		backdropEl.addEventListener('click', function (e) {
			if (e.target === backdropEl) {
				closeVanillaModal();
			}
		});

		document.addEventListener('keydown', keydownHandler);

		var confirmBtn = backdropEl.querySelector('.pixgoo-fm-confirm-btn-destructive');
		if (confirmBtn) {
			confirmBtn.addEventListener('click', function () {
				if (typeof onConfirm === 'function') {
					onConfirm(backdropEl, closeVanillaModal, confirmBtn);
				} else {
					closeVanillaModal();
				}
			});
		}

		return backdropEl;
	}
};

jQuery(document).ready(function ($) {
	'use strict';

	// State variables
	var state = {
		status: 'active',
		type: 'all',
		search: '',
		dateFrom: '',
		dateTo: '',
		page: 1,
		view: 'grid',
		selectedIds: []
	};

	// DOM Cache
	var $container = $('#pixgoo-media-container');
	var $paginationInfo = $('#pixgoo-pagination-info');
	var $paginationLinks = $('#pixgoo-pagination-links');

	/**
	 * Initialize plugin UI events.
	 */
	function init() {
		loadMedia();

		// Tab switching
		$('.pixgoo-nav-tabs .nav-tab').on('click', function (e) {
			e.preventDefault();
			$('.pixgoo-nav-tabs .nav-tab').removeClass('nav-tab-active');
			$(this).addClass('nav-tab-active');

			var targetStatus = $(this).data('status');
			state.status = targetStatus;
			state.page = 1;
			state.selectedIds = [];
			$('#pixgoo-select-all').prop('checked', false);

			if (targetStatus === 'settings') {
				$('#pixgoo-tab-content-media').hide();
				$('#pixgoo-tab-content-settings').show();
			} else {
				$('#pixgoo-tab-content-settings').hide();
				$('#pixgoo-tab-content-media').show();

				// Toggle toolbar buttons based on tab
				if (targetStatus === 'trash') {
					$('#pixgoo-btn-delete-all').hide();
					$('#pixgoo-btn-empty-trash').show();
					$('.pixgoo-opt-active-only').hide();
					$('.pixgoo-opt-trash-only').show();
				} else {
					$('#pixgoo-btn-delete-all').show();
					$('#pixgoo-btn-empty-trash').hide();
					$('.pixgoo-opt-active-only').show();
					$('.pixgoo-opt-trash-only').hide();
				}

				loadMedia();
			}
		});

		// View mode toggle
		$('.pixgoo-view-btn').on('click', function () {
			$('.pixgoo-view-btn').removeClass('active');
			$(this).addClass('active');
			state.view = $(this).data('view');
			if (state.view === 'list') {
				$container.removeClass('pixgoo-grid-view').addClass('pixgoo-list-view');
			} else {
				$container.removeClass('pixgoo-list-view').addClass('pixgoo-grid-view');
			}
		});

		// Filter button
		$('#pixgoo-btn-filter').on('click', function () {
			state.type = $('#pixgoo-filter-type').val();
			state.search = $('#pixgoo-search-input').val();
			state.dateFrom = $('#pixgoo-date-from').val();
			state.dateTo = $('#pixgoo-date-to').val();
			state.page = 1;
			loadMedia();
		});

		// Reset Filter button
		$('#pixgoo-btn-reset-filter').on('click', function () {
			$('#pixgoo-filter-type').val('all');
			$('#pixgoo-search-input').val('');
			$('#pixgoo-date-from').val('');
			$('#pixgoo-date-to').val('');
			state.type = 'all';
			state.search = '';
			state.dateFrom = '';
			state.dateTo = '';
			state.page = 1;
			loadMedia();
		});

		// Select All Checkbox
		$('#pixgoo-select-all').on('change', function () {
			var isChecked = $(this).is(':checked');
			$('.pixgoo-item-checkbox').prop('checked', isChecked);
			updateSelectedIds();
		});

		// Individual Item Checkbox
		$container.on('change', '.pixgoo-item-checkbox', function () {
			updateSelectedIds();
		});

		// Bulk Apply Action
		$('#pixgoo-btn-apply-bulk').on('click', function () {
			var action = $('#pixgoo-bulk-action').val();
			if (!action) {
				showToast('Please select a bulk action.', 'error');
				return;
			}
			if (state.selectedIds.length === 0) {
				showToast(pixgoo_data.i18n.select_items, 'error');
				return;
			}

			if (action === 'delete_permanent') {
				var count = state.selectedIds.length;
				var title = count === 1 ? 'Delete selected file permanently?' : 'Delete ' + count + ' items permanently?';
				var desc = count === 1 ? 'This file will be permanently removed. This action can\'t be undone.' : 'These ' + count + ' files will be permanently removed. This action can\'t be undone.';

				window.pixgooShowConfirmModal({
					title: title,
					description: desc,
					confirmText: 'Delete permanently',
					onConfirm: function ($modal, closeModal) {
						closeModal();
						performBulkAction(action, state.selectedIds);
					}
				});
				return;
			}

			performBulkAction(action, state.selectedIds);
		});

		// Single Item Move to Trash / Restore / Delete
		$container.on('click', '.pixgoo-action-trash', function () {
			var id = $(this).data('id');
			performAction('pixgoo_move_to_trash', { id: id });
		});

		$container.on('click', '.pixgoo-action-restore', function () {
			var id = $(this).data('id');
			performAction('pixgoo_restore_media', { id: id });
		});

		$container.on('click', '.pixgoo-action-delete', function () {
			var id = $(this).data('id');
			var $card = $(this).closest('.pixgoo-media-card, .pixgoo-media-row, tr, .pixgoo-item');
			var filename = $card.find('.pixgoo-media-title, .pixgoo-filename, h4').text().trim() || 'this file';

			window.pixgooShowConfirmModal({
				title: 'Delete "' + filename + '" permanently?',
				description: 'This file will be permanently removed. This action can\'t be undone.',
				confirmText: 'Delete permanently',
				onConfirm: function ($modal, closeModal) {
					closeModal();
					performAction('pixgoo_delete_permanently', { id: id });
				}
			});
		});

		// Delete All Modal triggers
		$('#pixgoo-btn-delete-all').on('click', function () {
			$('#pixgoo-modal-delete-all').addClass('active').show();
			$('#pixgoo-confirm-delete-input').val('');
		});

		// Scan Button Trigger -> Opens Safety Checklist Modal
		$('#pixgoo-btn-scan').on('click', function () {
			$('#pixgoo-safety-modal').addClass('active').show();
			$('#pixgoo-chk-backup, #pixgoo-chk-responsibility').prop('checked', false);
			$('#pixgoo-btn-understand').prop('disabled', true);
		});

		// Safety Checkboxes change listener
		$('#pixgoo-chk-backup, #pixgoo-chk-responsibility').on('change', function () {
			var bothChecked = $('#pixgoo-chk-backup').is(':checked') && $('#pixgoo-chk-responsibility').is(':checked');
			$('#pixgoo-btn-understand').prop('disabled', !bothChecked);
		});

		// Click "I Understand" -> Executes Scan
		$('#pixgoo-btn-understand').on('click', function () {
			$('#pixgoo-safety-modal').removeClass('active').hide();
			showToast('Scanning media library for unused files...', 'success');
			loadMedia();
		});

		$('.pixgoo-modal-close').on('click', function () {
			$('.pixgoo-modal, #pixgoo-safety-modal, .pixgoo-modal-overlay').removeClass('active').hide();
		});

		// Confirm Delete All Button
		$('#pixgoo-btn-confirm-delete-all').on('click', function () {
			var confirmText = $('#pixgoo-confirm-delete-input').val().trim();
			var targetType = $('input[name="pixgoo_delete_all_target"]:checked').val();

			if (confirmText !== 'DELETE') {
				showToast(pixgoo_data.i18n.type_delete_error, 'error');
				return;
			}

			var data = {
				action: 'pixgoo_delete_all',
				nonce: pixgoo_data.nonce,
				confirm_text: confirmText,
				target_type: targetType,
				status_scope: state.status
			};

			showLoading();
			$.post(pixgoo_data.ajax_url, data, function (response) {
				$('.pixgoo-modal').removeClass('active');
				if (response.success) {
					showToast(response.data.message, 'success');
					updateStats(response.data.stats);
					state.page = 1;
					loadMedia();
				} else {
					showToast(response.data.message || 'An error occurred.', 'error');
				}
			});
		});

		// Empty Trash Button
		$('#pixgoo-btn-empty-trash').on('click', function () {
			var count = state.selectedIds.length || $('.pixgoo-item-checkbox').length || 0;
			var title = count > 0 ? 'Empty Trash Bin permanently?' : 'Empty Trash Bin permanently?';
			var desc = 'All items in the trash bin will be permanently removed. This action can\'t be undone.';

			window.pixgooShowConfirmModal({
				title: title,
				description: desc,
				confirmText: 'Delete permanently',
				onConfirm: function ($modal, closeModal) {
					closeModal();
					performAction('pixgoo_empty_trash', {});
				}
			});
		});

		// Save Settings Form
		$('#pixgoo-settings-form').on('submit', function (e) {
			e.preventDefault();
			var days = $('#pixgoo_trash_days_input').val();

			var data = {
				action: 'pixgoo_save_settings',
				nonce: pixgoo_data.nonce,
				trash_days: days
			};

			$.post(pixgoo_data.ajax_url, data, function (response) {
				if (response.success) {
					showToast(response.data.message, 'success');
				} else {
					showToast(response.data.message || 'Error saving settings', 'error');
				}
			});
		});

		// Run Cron Now Button
		$('#pixgoo-btn-run-cron-now').on('click', function () {
			var data = {
				action: 'pixgoo_run_cron_now',
				nonce: pixgoo_data.nonce
			};

			$(this).prop('disabled', true).text(pixgoo_data.i18n.processing);

			$.post(pixgoo_data.ajax_url, data, function (response) {
				$('#pixgoo-btn-run-cron-now').prop('disabled', false).html('<span class="dashicons dashicons-clock"></span> Run Auto-Purge Cron Now');
				if (response.success) {
					showToast(response.data.message, 'success');
					updateStats(response.data.stats);
					if (state.status === 'trash') {
						loadMedia();
					}
				} else {
					showToast(response.data.message || 'Error running cron.', 'error');
				}
			});
		});
	}

	/**
	 * Update track of selected item IDs.
	 */
	function updateSelectedIds() {
		state.selectedIds = [];
		$('.pixgoo-item-checkbox:checked').each(function () {
			state.selectedIds.push($(this).val());
		});
	}

	/**
	 * Fetch media list from server.
	 */
	function loadMedia() {
		showLoading();

		var data = {
			action: 'pixgoo_fetch_media',
			nonce: pixgoo_data.nonce,
			status: state.status,
			type: state.type,
			search: state.search,
			date_from: state.dateFrom,
			date_to: state.dateTo,
			page: state.page
		};

		$.post(pixgoo_data.ajax_url, data, function (response) {
			if (response.success) {
				renderMediaItems(response.data.items);
				renderPagination(response.data.total, response.data.pages, response.data.page);
				updateStats(response.data.stats);
			} else {
				$container.html('<div class="pixgoo-empty-notice"><p>Error loading media items.</p></div>');
			}
		});
	}

	/**
	 * Show loading state in media container.
	 */
	function showLoading() {
		$container.html(
			'<div class="pixgoo-loading-spinner">' +
			'<span class="spinner is-active"></span>' +
			'<span>Scanning Media Library...</span>' +
			'</div>'
		);
	}

	/**
	 * Render Media Items DOM Cards / List rows.
	 */
	function renderMediaItems(items) {
		if (!items || items.length === 0) {
			$container.html(
				'<div class="pixgoo-empty-notice">' +
				'<span class="dashicons dashicons-portfolio"></span>' +
				'<h3>No media items found</h3>' +
				'<p>Try adjusting your search query or filters.</p>' +
				'</div>'
			);
			return;
		}

		var html = '';

		$.each(items, function (index, item) {
			var iconClass = getCategoryIcon(item.category);
			var isTrashed = state.status === 'trash';

			html += '<div class="pixgoo-card-item" data-id="' + item.id + '">';

			// Checkbox
			html += '<div class="pixgoo-item-select">';
			html += '<input type="checkbox" class="pixgoo-item-checkbox" value="' + item.id + '" />';
			html += '</div>';

			// Preview / Thumbnail
			html += '<div class="pixgoo-item-preview">';
			if (item.thumb_url) {
				html += '<img src="' + item.thumb_url + '" alt="' + escapeHtml(item.title) + '" />';
			} else {
				html += '<div class="pixgoo-file-icon"><span class="dashicons ' + iconClass + '"></span><span class="pixgoo-ext">' + item.extension.toUpperCase() + '</span></div>';
			}

			// Badges
			html += '<div class="pixgoo-badges-container">';
			if (item.in_use) {
				html += '<span class="pixgoo-badge-tag pixgoo-badge-use" title="' + escapeHtml(item.use_reasons.join(', ')) + '">In Use</span>';
			} else {
				html += '<span class="pixgoo-badge-tag pixgoo-badge-unattached">Unattached</span>';
			}
			html += '</div>';

			html += '</div>'; // end preview

			// Details
			html += '<div class="pixgoo-item-details">';
			html += '<h4 class="pixgoo-item-title" title="' + escapeHtml(item.title) + '">' + escapeHtml(item.title || item.filename) + '</h4>';
			html += '<p class="pixgoo-item-meta">';
			html += '<span class="pixgoo-file-name">' + escapeHtml(item.filename) + '</span> • ';
			html += '<span class="pixgoo-file-size">' + item.formatted_size + '</span>';
			html += '</p>';
			html += '<p class="pixgoo-item-date">Uploaded: ' + item.upload_date + '</p>';

			if (isTrashed) {
				html += '<p class="pixgoo-trashed-info">Trashed: ' + item.trashed_date + ' (' + item.days_in_trash + 'd ago)</p>';
			}

			html += '</div>'; // end details

			// Quick Action Bar
			html += '<div class="pixgoo-item-actions">';
			if (isTrashed) {
				html += '<button type="button" class="button button-small pixgoo-action-restore" data-id="' + item.id + '">Restore</button>';
				html += '<button type="button" class="button button-small button-link-delete pixgoo-action-delete" data-id="' + item.id + '">Delete</button>';
			} else {
				html += '<button type="button" class="button button-small pixgoo-action-trash" data-id="' + item.id + '" title="Move to Trash"><span class="dashicons dashicons-trash"></span> Trash</button>';
				html += '<button type="button" class="button button-small button-link-delete pixgoo-action-delete" data-id="' + item.id + '" title="Delete Permanently"><span class="dashicons dashicons-no-alt"></span> Delete</button>';
			}
			html += '</div>';

			html += '</div>'; // end card item
		});

		$container.html(html);
	}

	/**
	 * Get Dashicon class based on file category.
	 */
	function getCategoryIcon(category) {
		switch (category) {
			case 'fonts':
				return 'dashicons-editor-customchar';
			case 'documents':
				return 'dashicons-document';
			case 'audio':
				return 'dashicons-media-audio';
			case 'video':
				return 'dashicons-media-video';
			case 'images':
				return 'dashicons-format-image';
			default:
				return 'dashicons-default-media';
		}
	}

	/**
	 * Render Pagination Controls.
	 */
	function renderPagination(total, pages, currentPage) {
		if (total === 0) {
			$paginationInfo.html('');
			$paginationLinks.html('');
			return;
		}

		$paginationInfo.html('Showing page ' + currentPage + ' of ' + pages + ' (' + total + ' items total)');

		var linksHtml = '';
		if (pages > 1) {
			if (currentPage > 1) {
				linksHtml += '<button type="button" class="button pixgoo-page-btn" data-page="' + (currentPage - 1) + '">&laquo; Prev</button> ';
			}
			for (var i = 1; i <= pages; i++) {
				if (i === currentPage) {
					linksHtml += '<span class="pixgoo-page-current">' + i + '</span> ';
				} else if (i === 1 || i === pages || Math.abs(i - currentPage) <= 2) {
					linksHtml += '<button type="button" class="button pixgoo-page-btn" data-page="' + i + '">' + i + '</button> ';
				}
			}
			if (currentPage < pages) {
				linksHtml += '<button type="button" class="button pixgoo-page-btn" data-page="' + (currentPage + 1) + '">Next &raquo;</button>';
			}
		}

		$paginationLinks.html(linksHtml);

		// Pagination click event
		$('.pixgoo-page-btn').off('click').on('click', function () {
			state.page = $(this).data('page');
			loadMedia();
		});
	}

	/**
	 * Perform single item AJAX action.
	 */
	function performAction(actionName, extraData) {
		showLoading();

		var data = $.extend({
			action: actionName,
			nonce: pixgoo_data.nonce
		}, extraData);

		$.post(pixgoo_data.ajax_url, data, function (response) {
			if (response.success) {
				showToast(response.data.message, 'success');
				updateStats(response.data.stats);
				loadMedia();
			} else {
				showToast(response.data.message || 'Action failed.', 'error');
				loadMedia();
			}
		});
	}

	/**
	 * Perform bulk action for selected IDs.
	 */
	function performBulkAction(bulkAction, ids) {
		showLoading();

		var data = {
			action: 'pixgoo_bulk_action',
			nonce: pixgoo_data.nonce,
			bulk_action: bulkAction,
			ids: ids
		};

		$.post(pixgoo_data.ajax_url, data, function (response) {
			if (response.success) {
				showToast(response.data.message, 'success');
				updateStats(response.data.stats);
				state.selectedIds = [];
				$('#pixgoo-select-all').prop('checked', false);
				loadMedia();
			} else {
				showToast(response.data.message || 'Bulk action failed.', 'error');
				loadMedia();
			}
		});
	}

	/**
	 * Update top stats widgets & tab badges.
	 */
	function updateStats(stats) {
		if (!stats) return;

		$('#pixgoo-stat-active-count').text(stats.active_count);
		$('#pixgoo-stat-active-size').text(stats.active_size_formatted);
		$('#pixgoo-stat-trash-count').text(stats.trashed_count);
		$('#pixgoo-stat-trash-size').text(stats.trashed_size_formatted);

		$('#pixgoo-tab-active-badge').text(stats.active_count);
		$('#pixgoo-tab-trash-badge').text(stats.trashed_count);
	}

	/**
	 * Display Toast Notification.
	 */
	function showToast(message, type) {
		var $toast = $('#pixgoo-toast');
		$toast.removeClass('pixgoo-toast-success pixgoo-toast-error')
			.addClass(type === 'error' ? 'pixgoo-toast-error' : 'pixgoo-toast-success')
			.text(message)
			.addClass('show');

		setTimeout(function () {
			$toast.removeClass('show');
		}, 3500);
	}

	/**
	 * Escape string for HTML injection.
	 */
	function escapeHtml(text) {
		if (!text) return '';
		return text.toString()
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	// Run init
	init();
});
