/**
 * WPCodely File Manager JavaScript
 *
 * Fast, lazy-loaded frontend tree navigation, folder caching, and file table listing.
 *
 * @package WPCodely
 * @subpackage FileManager
 */

(function ($) {
	'use strict';

	// Immediately apply UI theme on documentElement from server settings
	try {
		var _serverTheme = (window.pixgoo_data && window.pixgoo_data.settings && window.pixgoo_data.settings.fileManagerTheme) || (window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.fileManagerTheme) || (window.pixgooData && window.pixgooData.settings && window.pixgooData.settings.fileManagerTheme) || 'light';
		var _effectiveTheme = ['light', 'dark', 'auto'].indexOf(_serverTheme) !== -1 ? _serverTheme : 'light';
		if (_effectiveTheme === 'auto') {
			var _isDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
			_effectiveTheme = _isDark ? 'dark' : 'light';
		}
		document.documentElement.setAttribute('data-fm-theme', _effectiveTheme);
	} catch (e) {}

	var FM_CM_ICONS = {
		open: '<path d="M6 3H3v10h10v-3"/><path d="M9 3h4v4"/><path d="M13 3 7 9"/>',
		preview: '<path d="M1 8s2.5-4.5 7-4.5S15 8 15 8s-2.5 4.5-7 4.5S1 8 1 8Z"/><circle cx="8" cy="8" r="2"/>',
		view: '<path d="M1 8s2.5-4.5 7-4.5S15 8 15 8s-2.5 4.5-7 4.5S1 8 1 8Z"/><circle cx="8" cy="8" r="2"/>',
		edit: '<path d="M10.5 2.5 13.5 5.5 5 14 1.5 14.5 2 11Z"/>',
		'resize-rotate': '<path d="M2 6V2h4"/><path d="M14 10v4h-4"/><rect x="4.5" y="4.5" width="7" height="7" rx="1"/>',
		download: '<path d="M8 2v8"/><path d="M4.5 7 8 10.5 11.5 7"/><path d="M2.5 13.5h11"/>',
		upload: '<path d="M8 14V6"/><path d="M4.5 9 8 5.5 11.5 9"/><path d="M2.5 13.5h11"/>',
		unzip: '<rect x="2.5" y="3" width="11" height="10" rx="1"/><path d="M2.5 6h11"/><path d="M8 9V6"/><path d="M6 8l2-2 2 2"/>',
		copy: '<rect x="5.5" y="5.5" width="8" height="8" rx="1"/><path d="M3 10.5V3a1 1 0 0 1 1-1h7.5"/>',
		cut: '<circle cx="4" cy="4" r="1.8"/><circle cx="4" cy="12" r="1.8"/><path d="M5.5 5.2 13 12.5"/><path d="M13 3.5 5.5 10.8"/>',
		duplicate: '<rect x="2.5" y="2.5" width="8" height="8" rx="1"/><rect x="5.5" y="5.5" width="8" height="8" rx="1"/>',
		rename: '<path d="M2 8.3 8.3 2h4.2a1 1 0 0 1 1 1v4.2L7.2 13.5 2 14Z"/><circle cx="9.7" cy="5.8" r="0.9" fill="currentColor" stroke="none"/>',
		'new-folder': '<path d="M2 4.5a1 1 0 0 1 1-1h3l1.4 1.6H13a1 1 0 0 1 1 1V12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1Z"/>',
		archive: '<rect x="2.5" y="3" width="11" height="10" rx="1"/><path d="M2.5 6h11"/><path d="M7 9h2"/>',
		'select-all': '<rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/><rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/>',
		'invert-selection': '<path d="M3 5.5h7"/><path d="M8 3l2.5 2.5L8 8"/><path d="M13 10.5H6"/><path d="M8 13l-2.5-2.5L8 8"/>',
		info: '<circle cx="8" cy="8" r="6"/><path d="M8 7.3v4"/><circle cx="8" cy="5" r="0.9" fill="currentColor" stroke="none"/>',
		delete: '<path d="M3 4.5h10"/><path d="M6.3 4.5V3a1 1 0 0 1 1-1h1.4a1 1 0 0 1 1 1v1.5"/><path d="M4.5 4.5 5.2 13a1 1 0 0 0 1 .9h3.6a1 1 0 0 0 1-.9l0.7-8.5"/><path d="M6.7 7v4"/><path d="M9.3 7v4"/>',
		'empty-folder': '<path d="M2 4.5a1 1 0 0 1 1-1h3l1.4 1.6H13a1 1 0 0 1 1 1V12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1Z"/><path d="M6 9.5l4 3"/><path d="M10 9.5l-4 3"/>',
		paste: '<rect x="4" y="3" width="8" height="11" rx="1"/><rect x="6" y="1.5" width="4" height="2.5" rx="0.5"/>',
		back: '<path d="M10 3.5 5 8l5 4.5"/>',
		'nav-up': '<path d="M8 12.5v-8"/><path d="M4.5 8 8 4.5 11.5 8"/><path d="M3 13.5h10"/>',
		reload: '<path d="M13 8A5 5 0 1 1 11 4"/><path d="M13 2v4h-4"/>',
		'new-file': '<path d="M4 2h5l3 3v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V3a1 1 0 0 1 1-1Z"/><path d="M9 2v3h3"/>',
		chevron: '<path d="M6 3.5 10.5 8 6 12.5"/>',
		lock: '<rect x="4" y="7" width="8" height="6.5" rx="1.2"/><path d="M5.5 7V5a2.5 2.5 0 0 1 5 0v2"/>'
	};

	function fmCmIcon(key) {
		var d = FM_CM_ICONS[key] || '';
		return '<svg class="fm-cm-icon" viewBox="0 0 16 16" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">' + d + '</svg>';
	}

	var fmSubmenuCloseTimer = null;

	var PixGooFM = {
		currentPath: '',
		treeCache: {},         // In-memory cache for folder children: { path: [folders] }
		dirTableCache: {},     // In-memory cache for main directory table view: { cacheKey: { timestamp, data } }
		folderSizeCache: {},   // Cache for folder sizes: { path: { size_formatted, size_bytes } }

		/**
		 * Invalidate directory table cache and treeCache upon any write action
		 */
		invalidateDirCache: function (path) {
			this.dirTableCache = {};
			if (typeof path === 'string') {
				delete this.treeCache[path];
			} else {
				this.treeCache = {};
			}
		},

		/**
		 * Triggers custom window event to notify React to open File Manager Trash Bin modal.
		 */
		openTrashModal: function () {
			if (this.isOpForbidden('trash')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var event = new CustomEvent('pixgoo_fm_open_trash');
			window.dispatchEvent(event);
		},
		selectedPaths: [],     // Currently checked file/folder paths in table
		tableItems: [],        // Items currently loaded in workspace table
		displayedItems: [],    // Currently rendered & sorted table items
		currentPage: 1,
		perPage: 200,
		totalItems: 0,
		totalPages: 1,
		sortColumn: 'name',
		sortOrder: 'asc',
		autoCalcFolderSize: false,
		lastSelectedIndex: -1,
		lightboxFullImageListCache: {},

		historyStack: [''],
		historyIndex: 0,
		clipboard: null,
		viewMode: 'list',
		sidebarCollapsed: false,

		currentFolderPerm: null,
		lockedExtensions: ['php', 'htaccess', 'env', 'sh', 'sql'],
		myRestrictions: {
			loaded: false,
			is_admin: false,
			forbidden: [],
			toolbar_disabled: false,
			context_menu_disabled: false
		},

		/**
		 * Fetch effective permission level for current folder and Global Locked Extensions
		 */
		fetchCurrentFolderPermission: function (path, callback) {
			var self = this;
			if (!window.pixgooFmData || !window.pixgooFmData.ajax_url) {
				if (callback) callback();
				return;
			}

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: 'pixgoo_fm_get_my_permission',
					path: path || '',
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success && res.data) {
						self.currentFolderPerm = res.data;
						if (res.data.locked_extensions && Array.isArray(res.data.locked_extensions)) {
							self.lockedExtensions = res.data.locked_extensions.map(function (e) {
								return (e || '').toLowerCase().replace(/^\./, '');
							});
						}
					}
					self.applyFolderPermissionUI();
					if (callback) callback();
				},
				error: function () {
					if (callback) callback();
				}
			});
		},

		/**
		 * Apply permission-based visual state to toolbar buttons
		 */
		applyFolderPermissionUI: function () {
			this.updateToolbarButtons();
		},

		/**
		 * Checks if a filename or path matches any of the Global Read-Only Locked Extensions
		 */
		isExtensionLocked: function (filenameOrPath) {
			if (!filenameOrPath || !this.lockedExtensions || !this.lockedExtensions.length) {
				return false;
			}
			var lower = (filenameOrPath || '').toLowerCase().split('/').pop();
			var ext = lower.indexOf('.') !== -1 ? lower.split('.').pop() : '';
			if (ext && this.lockedExtensions.indexOf(ext) !== -1) {
				return true;
			}
			var cleanName = lower.replace(/^\./, '');
			if (this.lockedExtensions.indexOf(cleanName) !== -1) {
				return true;
			}
			return false;
		},

		uploadQueue: [],
		pendingCompletedUploads: [],
		uploadFlushInterval: null,
		isUploading: false,
		uploadToastDismissTimer: null,
		activeJobPollers: {}, // Tracks active polling timers by jobId: { [jobId]: { interval, dismissTimer, card, cancelAutoDismiss, startAutoDismiss } }

		/**
		 * Destroy and clean up all active timers, polling loops, and global listeners
		 */
		destroy: function () {
			// Clear all active background job pollers and auto dismiss timers
			if (this.activeJobPollers) {
				for (var jId in this.activeJobPollers) {
					if (Object.prototype.hasOwnProperty.call(this.activeJobPollers, jId)) {
						var poller = this.activeJobPollers[jId];
						if (poller.interval) clearInterval(poller.interval);
						if (poller.dismissTimer) clearTimeout(poller.dismissTimer);
					}
				}
				this.activeJobPollers = {};
			}

			if (this.uploadFlushInterval) {
				clearInterval(this.uploadFlushInterval);
				this.uploadFlushInterval = null;
			}
			if (this.uploadToastDismissTimer) {
				clearTimeout(this.uploadToastDismissTimer);
				this.uploadToastDismissTimer = null;
			}
			$('#fm-job-widget-container').remove();
		},

		isSearching: false,
		searchQuery: '',
		searchStartPath: '',
		searchTypeFilter: 'all',
		searchResults: [],
		searchCache: {},
		pendingHighlightPath: null,
		isSearchLoading: false,
		uiThemeChoice: 'light',
		_themeMediaBound: false,

		/**
		 * Retrieve stored UI theme choice ('dark', 'light', or 'auto')
		 */
		getUITheme: function () {
			try {
				var serverTheme = (window.pixgoo_data && window.pixgoo_data.settings && window.pixgoo_data.settings.fileManagerTheme) || (window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.fileManagerTheme) || (window.pixgooData && window.pixgooData.settings && window.pixgooData.settings.fileManagerTheme) || 'light';
				return ['light', 'dark', 'auto'].indexOf(serverTheme) !== -1 ? serverTheme : 'light';
			} catch (e) {
				return 'light';
			}
		},

		/**
		 * Apply selected theme on document.documentElement
		 */
		applyUITheme: function (themeChoice) {
			if (!themeChoice) {
				themeChoice = this.getUITheme();
			}
			this.uiThemeChoice = themeChoice;

			var effectiveTheme = themeChoice;
			if (themeChoice === 'auto') {
				var isOsDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
				effectiveTheme = isOsDark ? 'dark' : 'light';
			}

			document.documentElement.setAttribute('data-fm-theme', effectiveTheme);

			// Setup OS prefers-color-scheme listener if auto
			if (!this._themeMediaBound && window.matchMedia) {
				this._themeMediaBound = true;
				var mq = window.matchMedia('(prefers-color-scheme: dark)');
				var self = this;
				var handleMqChange = function (e) {
					if (self.uiThemeChoice === 'auto') {
						document.documentElement.setAttribute('data-fm-theme', e.matches ? 'dark' : 'light');
					}
				};
				if (mq.addEventListener) {
					mq.addEventListener('change', handleMqChange);
				} else if (mq.addListener) {
					mq.addListener(handleMqChange);
				}
			}
		},

		/**
		 * Fetch effective operation restrictions once at initial load
		 */
		fetchMyRestrictions: function (callback) {
			var self = this;
			var done = false;
			var finish = function () {
				if (!done) {
					done = true;
					if (typeof callback === 'function') {
						try {
							callback();
						} catch (e) {
							if (window.console && console.error) {
								console.error('WPCodely FM: first load failed', e);
							}
						}
					}
				}
			};

			if (!window.pixgooFmData || !window.pixgooFmData.ajax_url) {
				finish();
				return;
			}

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				timeout: 5000,
				data: {
					action: 'pixgoo_fm_get_my_restrictions',
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success && res.data) {
						self.myRestrictions = {
							loaded: true,
							is_admin: !!res.data.is_admin,
							forbidden: Array.isArray(res.data.forbidden_operations) ? res.data.forbidden_operations : [],
							toolbar_disabled: !!res.data.toolbar_disabled,
							context_menu_disabled: !!res.data.context_menu_disabled
						};
						self.updateToolbarButtons();
					}
					finish();
				},
				error: function () {
					// Fail-open default: no toast, no retry
					finish();
				}
			});
		},

		/**
		 * Helper: Check if an operation is forbidden for current user
		 */
		isOpForbidden: function (key) {
			return !!(this.myRestrictions && !this.myRestrictions.is_admin && $.inArray(key, this.myRestrictions.forbidden) !== -1);
		},

		/**
		 * Helper: Check if a UI restriction flag is enabled for current user
		 */
		isUiFlagOn: function (name) {
			return !!(this.myRestrictions && !this.myRestrictions.is_admin && this.myRestrictions[name]);
		},

		/**
		 * Initialize component
		 */
		init: function () {
			// Apply saved theme on documentElement before anything renders
			this.applyUITheme();

			// Default Files View Mode from Settings > File Manager ('grid' = icons). Set before the first render.
			try {
				var serverSettings = (window.pixgoo_data && window.pixgoo_data.settings) || (window.pixgooFmData && window.pixgooFmData.settings) || (window.pixgooData && window.pixgooData.settings) || {};
				this.viewMode = serverSettings.fileManagerViewMode === 'grid' ? 'icons' : 'list';
				$('#btn-fm-view-list').toggleClass('active', this.viewMode === 'list');
				$('#btn-fm-view-icons').toggleClass('active', this.viewMode === 'icons');
			} catch (e) {
				this.viewMode = 'list';
			}

			if (!$('#pixgoo-fm-container').length) {
				return;
			}

			if (this.initialized) {
				this.destroy();
			}
			this.initialized = true;

			if (!$('#pixgoo-fm-context-menu').length) {
				$('body').append('<div id="pixgoo-fm-context-menu" class="pixgoo-fm-context-menu"></div>');
			}

			if (!$('#pixgoo-fm-file-input').length) {
				$('body').append('<input type="file" id="pixgoo-fm-file-input" multiple style="display:none !important;" />');
			}

			var self = this;
			var firstLoaded = false;
			var triggerFirstLoad = function () {
				if (!firstLoaded) {
					firstLoaded = true;
					if (self.initialized) {
						self.loadDirectory('');
					}
				}
			};

			this.initToolbar();
			this.bindEvents();
			this.initDragAndDrop();
			this.loadRootTree();
			this.resumeActiveJobs();

			this.fetchMyRestrictions(function () {
				triggerFirstLoad();
			});
		},

		/**
		 * Build and verify macOS Finder-style toolbar inside container
		 * Targets DOM container: #pixgoo-fm-workspace (Right panel of WPCodely File Manager)
		 */
		initToolbar: function () {
			try {
				// Target Workspace Container: #pixgoo-fm-workspace
				var $workspace = $('#pixgoo-fm-workspace');
				if (!$workspace.length) {
					console.warn('WPCodely FM Diagnostic: #pixgoo-fm-workspace container element is not present in the DOM.');
					return;
				}

				var $existingToolbar = $('#pixgoo-fm-toolbar');

				// If toolbar element is missing or contains old legacy actions, construct and prepend Finder Toolbar
				if (!$existingToolbar.length || $existingToolbar.find('.pixgoo-fm-actions').length > 0) {
					if ($existingToolbar.length) {
						$existingToolbar.remove();
					}

					var toolbarMarkup = 
						'<div id="pixgoo-fm-toolbar" class="pixgoo-fm-toolbar">' +
							'<div class="fm-toolbar-left">' +
								'<!-- Group 1: Navigation -->' +
								'<div class="fm-toolbar-group" data-group="nav">' +
									'<button type="button" id="btn-fm-back" class="fm-tb-btn" title="Back" disabled>' +
										'<span class="dashicons dashicons-arrow-left-alt2"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-forward" class="fm-tb-btn" title="Forward" disabled>' +
										'<span class="dashicons dashicons-arrow-right-alt2"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-up" class="fm-tb-btn" title="Enclosing Folder (Up)" disabled>' +
										'<span class="dashicons dashicons-arrow-up-alt2"></span>' +
									'</button>' +
								'</div>' +

								'<div class="fm-toolbar-divider"></div>' +

								'<!-- Group 2: Create / Transfer -->' +
								'<div class="fm-toolbar-group" data-group="create">' +
									'<button type="button" id="btn-fm-new-folder" class="fm-tb-btn" title="New Folder">' +
										'<span class="dashicons dashicons-category"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-new-file" class="fm-tb-btn" title="New File">' +
										'<span class="dashicons dashicons-media-document"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-upload" class="fm-tb-btn" title="Upload Files">' +
										'<span class="dashicons dashicons-upload"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-download" class="fm-tb-btn" title="Download Selected" disabled>' +
										'<span class="dashicons dashicons-download"></span>' +
									'</button>' +
								'</div>' +

								'<div class="fm-toolbar-divider"></div>' +

								'<!-- Group 3: Edit Actions -->' +
								'<div class="fm-toolbar-group" data-group="edit">' +
									'<button type="button" id="btn-fm-undo" class="fm-tb-btn" title="Undo (Not available)" disabled>' +
										'<span class="dashicons dashicons-undo"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-redo" class="fm-tb-btn" title="Redo (Not available)" disabled>' +
										'<span class="dashicons dashicons-redo"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-copy" class="fm-tb-btn" title="Copy" disabled>' +
										'<span class="dashicons dashicons-admin-page"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-cut" class="fm-tb-btn" title="Cut" disabled>' +
										'<span class="dashicons dashicons-editor-cut"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-paste" class="fm-tb-btn" title="Paste" disabled>' +
										'<span class="dashicons dashicons-clipboard"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-delete" class="fm-tb-btn fm-tb-btn-danger" title="Delete" disabled>' +
										'<span class="dashicons dashicons-trash"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-duplicate" class="fm-tb-btn" title="Duplicate" disabled>' +
										'<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="fm-tb-svg-icon"><rect width="13" height="13" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/><line x1="14.5" y1="11.5" x2="14.5" y2="17.5"/><line x1="11.5" y1="14.5" x2="17.5" y2="14.5"/></svg>' +
									'</button>' +
									'<button type="button" id="btn-fm-resize-rotate" class="fm-tb-btn" title="Resize & Rotate" disabled>' +
										'<span class="dashicons dashicons-image-crop"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-select-all" class="fm-tb-btn" title="Select All">' +
										'<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="fm-tb-svg-icon"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>' +
									'</button>' +
									'<button type="button" id="btn-fm-invert-selection" class="fm-tb-btn" title="Invert Selection">' +
										'<span class="dashicons dashicons-randomize"></span>' +
									'</button>' +
								'</div>' +

								'<div class="fm-toolbar-divider"></div>' +

								'<!-- Group 4: View Options -->' +
								'<div class="fm-toolbar-group" data-group="view">' +
									'<button type="button" id="btn-fm-view-list" class="fm-tb-btn active" title="List View">' +
										'<span class="dashicons dashicons-list-view"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-view-icons" class="fm-tb-btn" title="Icon View">' +
										'<span class="dashicons dashicons-grid-view"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-view-columns" class="fm-tb-btn" title="Column View (Not available)" disabled>' +
										'<span class="dashicons dashicons-columns"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-preview" class="fm-tb-btn" title="Quick Look Preview" disabled>' +
										'<span class="dashicons dashicons-visibility"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-info" class="fm-tb-btn" title="Get Info">' +
										'<span class="dashicons dashicons-info"></span>' +
									'</button>' +
								'</div>' +
							'</div>' +

							'<div class="fm-toolbar-right">' +
								'<!-- Inline Search Field -->' +
								'<div class="fm-search-wrapper" id="btn-fm-search-wrapper">' +
									'<button type="button" id="btn-fm-search-toggle" class="fm-tb-btn" title="Search Everywhere (Enter)">' +
										'<span class="dashicons dashicons-search"></span>' +
									'</button>' +
									'<input type="search" id="pixgoo-fm-search-input" class="fm-search-input" placeholder="Search files... (Enter for global)" />' +
								'</div>' +

								'<div class="fm-toolbar-divider"></div>' +

								'<!-- Group 5: Tools & Settings -->' +
								'<div class="fm-toolbar-group" data-group="tools">' +
									'<!-- Sort Dropdown -->' +
									'<div class="fm-dropdown-wrapper">' +
										'<button type="button" id="btn-fm-sort" class="fm-tb-btn" title="Sort Items">' +
											'<span class="dashicons dashicons-sort"></span>' +
										'</button>' +
										'<div id="fm-sort-dropdown" class="fm-dropdown-menu">' +
											'<div class="fm-dropdown-header">Sort By</div>' +
											'<button type="button" class="fm-dropdown-item" data-sort="name">Name</button>' +
											'<button type="button" class="fm-dropdown-item" data-sort="modified">Modified</button>' +
											'<button type="button" class="fm-dropdown-item" data-sort="size">Size</button>' +
											'<button type="button" class="fm-dropdown-item" data-sort="kind">Kind</button>' +
											'<div class="fm-dropdown-divider"></div>' +
											'<button type="button" class="fm-dropdown-item" data-order="asc">Ascending</button>' +
											'<button type="button" class="fm-dropdown-item" data-order="desc">Descending</button>' +
										'</div>' +
									'</div>' +

									'<button type="button" id="btn-fm-trash-bin" class="fm-tb-btn fm-tb-btn-labeled" title="File Manager Trash Bin">' +
										'<span class="dashicons dashicons-trash"></span> Trash' +
									'</button>' +

									'<button type="button" id="btn-fm-toggle-sidebar" class="fm-tb-btn active" title="Toggle Directory Tree Sidebar">' +
										'<span class="dashicons dashicons-format-aside"></span>' +
									'</button>' +
									'<button type="button" id="btn-fm-settings" class="fm-tb-btn" title="Root Scope & Settings">' +
										'<span class="dashicons dashicons-admin-generic"></span>' +
									'</button>' +
								'</div>' +
							'</div>' +
						'</div>';

					$workspace.prepend(toolbarMarkup);
				}

				this.updateToolbarButtons();
			} catch (error) {
				console.error('WPCodely FM Toolbar Initialization Error:', error);
			}
		},

		/**
		 * Bind DOM Event Listeners
		 */
		bindEvents: function () {
			var self = this;

			// Browser-level navigation protection (refresh / tab close / URL navigation) when editor has unsaved changes
			window.addEventListener('beforeunload', function (e) {
				if (self.editorIsDirty) {
					e.preventDefault();
					e.returnValue = 'You have unsaved changes that will be lost if you leave.';
					return e.returnValue;
				}
			});

			// Unbind all previous PixGooFM namespace listeners to prevent duplicate handler accumulation
			$(document).off('.pixgooFM');
			$('#pixgoo-fm-tree').off('.pixgooFM');
			$('#pixgoo-fm-breadcrumb').off('.pixgooFM');
			$('#pixgoo-fm-table').off('.pixgooFM');

			// Delegated click handler for toast archive download links
			$(document).on('click.pixgooFM', '.fm-dl-archive', function (e) {
				e.preventDefault();
				var dlPath = $(this).data('path');
				if (dlPath) {
					self.downloadFile(dlPath);
				}
			});

			// Tree expand/collapse click (arrow)
			$('#pixgoo-fm-tree').on('click.pixgooFM', '.fm-tree-toggle', function (e) {
				e.stopPropagation();
				var $node = $(this).closest('.fm-tree-li');
				self.toggleTreeNode($node);
			});

			// Tree folder name click
			$('#pixgoo-fm-tree').on('click.pixgooFM', '.fm-tree-item', function (e) {
				e.stopPropagation();
				var path = $(this).data('path');
				self.selectTreeNode(path);
			});

			// Breadcrumb navigation click
			$('#pixgoo-fm-breadcrumb').on('click.pixgooFM', '.breadcrumb-item', function (e) {
				e.preventDefault();
				var path = $(this).data('path');
				self.selectTreeNode(path);
			});

			// Sort column headers
			$('#pixgoo-fm-table').on('click', 'th.sortable-col', function () {
				var col = $(this).data('col');
				self.handleSort(col);
			});

			// Table row click selection (single, Ctrl/Cmd click, Shift click)
			$('#pixgoo-fm-table').on('click', 'tbody tr', function (e) {
				if ($(e.target).is('input[type="checkbox"]') || $(e.target).is('button') || $(e.target).is('.btn-calc-size')) {
					return;
				}
				var index = $(this).index();
				self.handleRowClick(index, e);
			});

			// Table row double-click (Folder -> Navigate, File -> Open/Edit, Search -> Navigate to containing folder)
			$('#pixgoo-fm-table').on('dblclick', 'tbody tr', function () {
				var path = $(this).data('path');
				var type = $(this).data('type');
				if (self.isSearching) {
					if (type === 'folder') {
						self.clearSearch();
						self.selectTreeNode(path);
					} else {
						self.navigateToContainingFolder(path);
					}
					return;
				}
				if (type === 'folder') {
					self.selectTreeNode(path);
				} else if (type === 'file') {
					self.triggerFileAction(path, 'open');
				}
			});

			// Context Menu right-click on table row
			$('#pixgoo-fm-table').on('contextmenu', 'tbody tr', function (e) {
				e.preventDefault();
				e.stopPropagation();
				var path = $(this).data('path');
				var index = $(this).index();
				self.handleContextMenu(e, path, index);
			});

			// Context Menu right-click on empty workspace area
			$('#pixgoo-fm-workspace, #pixgoo-fm-table').on('contextmenu', function (e) {
				if ($(e.target).closest('tr[data-path], .fm-tree-node, input, button, textarea, #pixgoo-fm-toolbar').length) {
					return;
				}
				e.preventDefault();
				e.stopPropagation();
				self.handleContextMenu(e, null, -1);
			});

			// Hide Context Menu on document click or Esc key
			$(document).off('click.fmContextMenu keydown.fmContextMenu').on('click.fmContextMenu keydown.fmContextMenu', function (e) {
				if (e.type === 'keydown' && e.which !== 27) return;
				$('#pixgoo-fm-context-menu').hide();
				$('.fm-cm-submenu-visible').removeClass('fm-cm-submenu-visible');
				if (fmSubmenuCloseTimer) clearTimeout(fmSubmenuCloseTimer);
			});

			// Context Menu Submenu Hover-Intent & Boundary Handling
			$(document).off('mouseenter.fmSubmenu mouseleave.fmSubmenu', '.fm-cm-has-submenu, .fm-cm-submenu');

			$(document).on('mouseenter.fmSubmenu', '.fm-cm-has-submenu', function () {
				clearTimeout(fmSubmenuCloseTimer);
				var $parentItem = $(this);
				$('.fm-cm-submenu').not($parentItem.children('.fm-cm-submenu')).removeClass('fm-cm-submenu-visible');
				var $sub = $parentItem.children('.fm-cm-submenu');
				if (!$sub.length) return;

				// Make visible off-screen first to measure real dimensions
				$sub.css({ top: '-9999px', left: '-9999px' }).addClass('fm-cm-submenu-visible');

				var itemRect = $parentItem[0].getBoundingClientRect();
				var subW = $sub.outerWidth();
				var subH = $sub.outerHeight();
				var winW = window.innerWidth;
				var winH = window.innerHeight;
				var GAP = 10;

				// Horizontal: default to the right of the parent menu; flip left if it would overflow
				var left;
				var parentMenuRect = $parentItem.closest('.pixgoo-fm-context-menu, .fm-cm-submenu')[0].getBoundingClientRect();
				if (parentMenuRect.right + GAP + subW <= winW) {
					left = parentMenuRect.right + GAP;
				} else {
					left = Math.max(GAP, parentMenuRect.left - GAP - subW);
				}

				// Vertical: align top with the parent ITEM's top, then clamp fully inside the viewport
				var top = itemRect.top;
				if (top + subH > winH - GAP) {
					top = winH - GAP - subH;
				}
				if (top < GAP) {
					top = GAP;
				}

				$sub.css({ top: top + 'px', left: left + 'px' });
			});

			$(document).on('mouseleave.fmSubmenu', '.fm-cm-has-submenu', function () {
				fmSubmenuCloseTimer = setTimeout(function () {
					$('.fm-cm-submenu-visible').removeClass('fm-cm-submenu-visible');
				}, 300);
			});

			$(document).on('mouseenter.fmSubmenu', '.fm-cm-submenu', function () {
				clearTimeout(fmSubmenuCloseTimer);
			});

			$(document).on('mouseleave.fmSubmenu', '.fm-cm-submenu', function () {
				var $this = $(this);
				fmSubmenuCloseTimer = setTimeout(function () {
					$this.removeClass('fm-cm-submenu-visible');
				}, 300);
			});

			// Context menu item action click
			$('#pixgoo-fm-context-menu').off('click.fmCmItem', '.fm-cm-item').on('click.fmCmItem', '.fm-cm-item', function (e) {
				e.stopPropagation();
				if ($(this).hasClass('disabled') || $(this).hasClass('fm-cm-has-submenu')) {
					return;
				}
				var action = $(this).data('action');
				$('#pixgoo-fm-context-menu').hide();
				$('.fm-cm-submenu-visible').removeClass('fm-cm-submenu-visible');
				if (fmSubmenuCloseTimer) clearTimeout(fmSubmenuCloseTimer);
				if (action) {
					self.handleContextAction(action);
				}
			});

			// Calculate individual folder size click
			$('#pixgoo-fm-table').on('click', '.btn-calc-size', function (e) {
				e.stopPropagation();
				if (self.isOpForbidden('info')) {
					return;
				}
				var path = $(this).data('path');
				var $td = $(this).closest('td');
				self.calculateFolderSize(path, $td);
			});

			// Search input filtering & Global recursive search triggers
			$(document).on('keydown', '#pixgoo-fm-search-input', function (e) {
				if (e.which === 13) {
					e.preventDefault();
					if (self.isOpForbidden('search')) {
						self.showToast('This action is not available for your account', 'error');
						return;
					}
					$('#fm-search-pill').hide();
					self.performGlobalSearch();
				}
			});

			$(document).on('input keyup search', '#pixgoo-fm-search-input', function (e) {
				if (self.isOpForbidden('search')) {
					$(this).val('');
					return;
				}
				if (e.which === 13) return; // Handled in keydown
				var val = ($(this).val() || '').trim();

				// If in global search mode and user cleared the box, return to current folder
				if (!val && self.isSearching) {
					self.clearSearch();
					return;
				}

				// Display "Search everywhere" pill if 2+ characters typed
				if (val.length >= 2 && !self.isSearching) {
					var $wrapper = $('#btn-fm-search-wrapper');
					var $pill = $('#fm-search-pill');
					if (!$pill.length) {
						$pill = $('<div id="fm-search-pill" class="fm-search-pill">' +
							'<span class="dashicons dashicons-admin-site-alt3"></span> Press <kbd>Enter</kbd> or <span class="fm-search-pill-action">Search everywhere</span>' +
						'</div>');
						$wrapper.append($pill);
					}
					$pill.css('display', 'flex');
				} else {
					$('#fm-search-pill').hide();
				}

				// Local instant filter (untouched behavior)
				if (!self.isSearching) {
					self.filterTable(val.toLowerCase());
				}
			});

			$(document).on('click', '#fm-search-pill', function (e) {
				e.preventDefault();
				e.stopPropagation();
				$(this).hide();
				if (self.isOpForbidden('search')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}
				self.performGlobalSearch();
			});

			$(document).on('click', '#btn-fm-clear-search', function (e) {
				e.preventDefault();
				self.clearSearch();
			});

			$(document).on('click', '#btn-fm-search-toggle', function () {
				if (self.isOpForbidden('search')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}
				var val = ($('#pixgoo-fm-search-input').val() || '').trim();
				if (val.length > 0) {
					self.performGlobalSearch();
				} else {
					$('#pixgoo-fm-search-input').focus();
				}
			});

			$(document).on('click', function (e) {
				if (!$(e.target).closest('#btn-fm-search-wrapper').length) {
					$('#fm-search-pill').hide();
				}
			});

			// Checkbox selection in table
			$('#pixgoo-fm-table').on('change', '.fm-select-checkbox', function () {
				self.updateSelections();
			});

			// Select all checkbox
			$('#pixgoo-fm-table').on('change', '#fm-select-all', function () {
				var isChecked = $(this).is(':checked');
				$('#pixgoo-fm-table .fm-select-checkbox').prop('checked', isChecked);
				self.updateSelections();
			});

			// Pagination button clicks
			$('#pixgoo-fm-container').on('click', '.fm-page-btn', function () {
				var page = parseInt($(this).data('page'), 10);
				if (page && page !== self.currentPage) {
					self.loadDirectory(self.currentPath, page);
				}
			});

			// Calculate size toggle
			$('#pixgoo-fm-container').on('change', '#fm-calc-size-toggle', function () {
				self.autoCalcFolderSize = $(this).is(':checked');
				if (self.autoCalcFolderSize) {
					self.autoCalculateVisibleFolderSizes();
				}
			});

			// Toolbar Button Actions (Group 1: Nav) - Delegated with .pixgooFM namespace
			$(document).on('click.pixgooFM', '#btn-fm-back, #btn-pixgoo-fm-back', function () { self.navigateHistory(-1); });
			$(document).on('click.pixgooFM', '#btn-fm-forward, #btn-pixgoo-fm-forward', function () { self.navigateHistory(1); });
			$(document).on('click.pixgooFM', '#btn-fm-up, #btn-pixgoo-fm-up', function () { self.navigateUp(); });

			// Group 2: Create / Transfer - Delegated
			$(document).on('click.pixgooFM', '#btn-fm-new-folder, #btn-pixgoo-fm-new-folder', function () { self.handleNewFolder(); });
			$(document).on('click.pixgooFM', '#btn-fm-new-file, #btn-pixgoo-fm-new-file', function () { self.handleNewFile(); });
			$(document).on('click.pixgooFM', '#btn-fm-upload, #btn-pixgoo-fm-upload', function () { self.openUploadModal(); });
			$(document).on('click.pixgooFM', '#btn-fm-download, #btn-pixgoo-fm-download', function () { self.handleDownload(); });

			// Group 3: Edit - Delegated
			$(document).on('click.pixgooFM', '#btn-fm-undo', function () { self.showToast('Undo is not available.', 'info'); });
			$(document).on('click.pixgooFM', '#btn-fm-redo', function () { self.showToast('Redo is not available.', 'info'); });
			$(document).on('click.pixgooFM', '#btn-fm-copy, #btn-pixgoo-fm-copy', function () { self.handleCopyCut('copy'); });
			$(document).on('click.pixgooFM', '#btn-fm-cut', function () { self.handleCopyCut('cut'); });
			$(document).on('click.pixgooFM', '#btn-fm-paste', function () { self.handlePaste(); });
			$(document).on('click.pixgooFM', '#btn-fm-delete, #btn-pixgoo-fm-delete', function () { self.handleDelete(); });
			$(document).on('click.pixgooFM', '#btn-fm-duplicate', function () { self.handleDuplicate(); });
			$(document).on('click.pixgooFM', '#btn-fm-resize-rotate', function () { self.handleResizeRotate(); });

			// Group 4: View - Delegated
			$(document).on('click.pixgooFM', '#btn-fm-view-list', function () { self.setViewMode('list'); });
			$(document).on('click.pixgooFM', '#btn-fm-view-icons', function () { self.setViewMode('icons'); });
			$(document).on('click.pixgooFM', '#btn-fm-view-columns', function () { self.showToast('Column View is not available.', 'info'); });
			$(document).on('click.pixgooFM', '#btn-fm-preview', function () { self.handleQuickLookPreview(); });
			$(document).on('click.pixgooFM', '#btn-fm-info', function () { self.handleGetInfo(); });

			// Group 5: Tools & Right - Delegated (Redundant handlers for #btn-fm-sort, #btn-fm-toggle-sidebar, and #btn-fm-activity-log removed in favor of React onClick handlers)
			$(document).on('click.pixgooFM', '#fm-sort-dropdown .fm-dropdown-item', function (e) {
				e.stopPropagation();
				var sort = $(this).data('sort');
				var order = $(this).data('order');
				if (sort) self.sortColumn = sort;
				if (order) self.sortOrder = order;
				$('#fm-sort-dropdown').removeClass('show');
				if (self.viewMode === 'icons') {
					self.renderIconGrid(self.tableItems);
				} else {
					self.renderTable(self.tableItems);
				}
			});

			$(document).on('click.pixgooFM', '#btn-fm-trash-bin, #btn-pixgoo-fm-trash-bin', function (e) {
				e.preventDefault();
				self.openTrashModal();
			});

			$(document).on('click.pixgooFM', '#btn-fm-settings, #btn-pixgoo-fm-settings', function () { self.handleSettings(); });

			// Code Editor Theme Setting Live Preview Listener
			$(document).on('change.pixgooFM', '#codeEditorTheme, select[name="codeEditorTheme"]', function () {
				self.setEditorTheme($(this).val());
			});
			
			// Activity Log Viewer Controls (globally delegated with namespace)
			$(document).on('click.pixgooFM', '#fm-log-btn-close', function (e) {
				e.preventDefault();
				self.closeActivityLogView();
			});

			$(document).on('click.pixgooFM', '#pixgoo-fm-activity-log-drawer .fm-activity-log-backdrop', function (e) {
				e.preventDefault();
				self.closeActivityLogView();
			});

			$(document).on('click.pixgooFM', '#fm-log-btn-refresh', function (e) {
				e.preventDefault();
				self.fetchActivityLogs();
			});

			$(document).on('change.pixgooFM', '#fm-log-filter-action', function () {
				self.activityLogAction = $(this).val();
				self.activityLogPage = 1;
				self.fetchActivityLogs();
			});

			$(document).on('change.pixgooFM', '#fm-log-filter-date-start', function () {
				self.activityLogDateStart = $(this).val();
				self.activityLogPage = 1;
				self.fetchActivityLogs();
			});

			$(document).on('change.pixgooFM', '#fm-log-filter-date-end', function () {
				self.activityLogDateEnd = $(this).val();
				self.activityLogPage = 1;
				self.fetchActivityLogs();
			});

			$(document).on('input.pixgooFM', '#fm-log-filter-search', function () {
				self.activityLogSearch = $(this).val().trim();
				self.activityLogPage = 1;
				clearTimeout(self._logSearchTimer);
				self._logSearchTimer = setTimeout(function () {
					self.fetchActivityLogs();
				}, 300);
			});

			$(document).on('click.pixgooFM', '.fm-log-page-btn', function (e) {
				e.preventDefault();
				var p = parseInt($(this).data('page'), 10);
				if (p && p > 0) {
					self.activityLogPage = p;
					self.fetchActivityLogs();
				}
			});

			// Standalone bindings for Select All & Invert Selection (isolated from CRUD & upload handlers)
			$(document).on('click.pixgooFM', '#btn-fm-select-all, #btn-pixgoo-fm-select-all', function () {
				self.handleSelectAll();
			});

			$(document).on('click.pixgooFM', '#btn-fm-invert-selection, #btn-pixgoo-fm-invert-selection', function () {
				self.invertSelection();
			});

			$(document).on('click.pixgooFM', '#btn-fm-search-toggle', function () {
				$('#pixgoo-fm-search-input').focus();
			});

			// File input selection
			$(document).on('change.pixgooFM', '#pixgoo-fm-file-input', function () {
				if (self.isOpForbidden('upload')) {
					self.showToast('This action is not available for your account', 'error');
					$(this).val('');
					return;
				}
				if (this.files && this.files.length) {
					self.handleFilesSelected(this.files);
					$(this).val('');
				}
			});

			// Prevent row dragging when cut is forbidden
			$(document).on('dragstart.pixgooFM', '#pixgoo-fm-table tbody tr', function (e) {
				if (self.isOpForbidden('cut')) {
					e.preventDefault();
					return false;
				}
			});

			// File Action Event listener (Double-click or Custom event -> Open/Edit)
			$(document).on('pixgoo_fm_file_action', function (e, data) {
				if (data && data.path && (data.action === 'open' || data.action === 'edit')) {
					var ext = data.path.split('.').pop().toLowerCase();
					var editableExts = ['php', 'js', 'css', 'html', 'txt', 'json', 'xml', 'md', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log', 'yml', 'yaml', 'env', 'svg'];

					if (editableExts.indexOf(ext) !== -1) {
						self.openFileEditor(data.path);
					} else {
						var fileUrl = self.buildFileUrl(data.path);
						window.open(fileUrl, '_blank');
					}
				}
			});
		},

		/**
		 * Display Toast Notification
		 */
		showToast: function (msg, type, actionHtml) {
			type = type || 'info';
			var icon = type === 'success' ? 'yes-alt' : (type === 'error' ? 'dismiss' : (type === 'warning' ? 'warning' : 'info'));

			var $container = $('#pixgoo-fm-toast-container');
			if (!$container.length) {
				$container = $('<div id="pixgoo-fm-toast-container" class="pixgoo-fm-toast-container"></div>');
				$('body').append($container);
			}

			var typeClasses = 'pixgoo-fm-type-' + type + ' pixgoo-fm-toast-' + type;
			var actionMarkup = actionHtml ? '<span class="pixgoo-fm-toast-action" style="margin-left:8px;">' + actionHtml + '</span>' : '';

			var $toast = $(
				'<div class="pixgoo-fm-toast ' + typeClasses + '">' +
				'<span class="dashicons dashicons-' + icon + '"></span>' +
				'<span class="pixgoo-fm-toast-msg">' + (msg ? this.escapeHtml(msg) : '') + actionMarkup + '</span>' +
				'<button type="button" class="pixgoo-fm-toast-close">&times;</button>' +
				'</div>'
			);

			$container.append($toast);

			var removeToast = function () {
				$toast.fadeOut(200, function () { $(this).remove(); });
			};

			$toast.find('.pixgoo-fm-toast-close').on('click', removeToast);
			var displayDuration = (type === 'error' || type === 'warning') ? 6000 : 3500;
			setTimeout(removeToast, displayDuration);
		},

		/**
		 * Open Modal Dialog
		 */
		openModal: function (options) {
			var self = this;
			$('.pixgoo-fm-modal-backdrop').remove();

			var title = options.title || 'Dialog';
			var bodyHtml = options.bodyHtml || '';
			var confirmText = (options.confirmText !== undefined) ? options.confirmText : 'Confirm';
			var cancelText = (options.cancelText !== undefined) ? options.cancelText : 'Cancel';
			var confirmClass = options.confirmClass || 'button-primary';
			var dialogClass = options.dialogClass || '';
			var customHeaderHtml = options.customHeaderHtml || false;

			var headerInnerHtml = customHeaderHtml ? customHeaderHtml : (
				'<h3 class="pixgoo-fm-modal-title">' + title + '</h3>' +
				'<button type="button" class="pixgoo-fm-modal-close">&times;</button>'
			);

			var footerHtml = '';
			if (options.customFooterHtml) {
				footerHtml = '<div class="pixgoo-fm-modal-footer">' + options.customFooterHtml + '</div>';
			} else if (cancelText || confirmText) {
				footerHtml = '<div class="pixgoo-fm-modal-footer">' +
					(cancelText ? '<button type="button" class="button button-secondary fm-modal-cancel">' + cancelText + '</button>' : '') +
					(confirmText ? '<button type="button" class="button ' + confirmClass + ' fm-modal-confirm">' + confirmText + '</button>' : '') +
					'</div>';
			}

			var $backdrop = $(
				'<div class="pixgoo-fm-modal-backdrop' + (options.backdropClass ? ' ' + options.backdropClass : '') + '">' +
				'<div class="pixgoo-fm-modal-dialog ' + dialogClass + '">' +
				'<div class="pixgoo-fm-modal-header">' + headerInnerHtml + '</div>' +
				'<div class="pixgoo-fm-modal-body">' + bodyHtml + '</div>' +
				footerHtml +
				'</div>' +
				'</div>'
			);

			if (options.backdropCss) {
				$backdrop.css(options.backdropCss);
			}

			$('body').append($backdrop);

			var closeModal = function () {
				$(document).off('keydown.fmmodal');
				$backdrop.fadeOut(150, function () { $(this).remove(); });
			};

			$backdrop.find('.pixgoo-fm-modal-close, .fm-modal-cancel').on('click', closeModal);

			// Backdrop click closes modal
			$backdrop.on('click', function (e) {
				if ($(e.target).hasClass('pixgoo-fm-modal-backdrop')) {
					closeModal();
				}
			});

			// Escape key closes modal
			$(document).off('keydown.fmmodal').on('keydown.fmmodal', function (e) {
				if (e.key === 'Escape' || e.which === 27) {
					closeModal();
				}
			});

			$backdrop.find('.fm-modal-confirm').on('click', function () {
				if (typeof options.onConfirm === 'function') {
					options.onConfirm($backdrop, closeModal);
				}
			});

			// Enter key inside modal input triggers confirm
			$backdrop.find('.fm-input').on('keydown', function (e) {
				if (e.which === 13) {
					e.preventDefault();
					$backdrop.find('.fm-modal-confirm').trigger('click');
				} else if (e.which === 27) {
					closeModal();
				}
			});

			setTimeout(function () {
				$backdrop.find('.fm-input').first().focus().select();
			}, 100);

			return $backdrop;
		},

		/**
		 * Open Custom Dark Confirmation Modal (Mockup Replica)
		 */
		openConfirmModal: function (options) {
			if (typeof window.pixgooShowConfirmModal === 'function') {
				return window.pixgooShowConfirmModal(options);
			}
			return this.openModal({
				title: options.title || 'Confirm',
				bodyHtml: '<p style="color:#334155; font-size:13px; line-height:1.5;">' + (options.description || 'Are you sure?') + '</p>',
				confirmText: options.confirmText || 'Delete permanently',
				cancelText: options.cancelText || 'Cancel',
				confirmClass: 'button-primary fm-btn-danger',
				onConfirm: function ($modal, closeModal) {
					if (typeof options.onConfirm === 'function') {
						options.onConfirm($modal, closeModal, $modal.find('.fm-modal-confirm'));
					} else {
						closeModal();
					}
				}
			});
		},

		/**
		 * Get or Create Background Job Widget Container in Bottom-Right Corner
		 */
		getJobWidgetContainer: function () {
			var $container = $('#fm-job-widget-container');
			if (!$container.length) {
				$container = $('<div id="fm-job-widget-container" class="fm-job-widget-container" aria-live="polite"></div>');
				$('body').append($container);
			}
			return $container;
		},

		/**
		 * Start Polling Progress for Background Job in a Non-Blocking Floating Corner Widget
		 */
		startJobProgress: function (jobId, actionType, closeConfirmModal, onComplete, initialData) {
			var self = this;
			var initialOptions = {};
			if (closeConfirmModal && typeof closeConfirmModal === 'object') {
				initialOptions = closeConfirmModal;
				closeConfirmModal = null;
			} else if (typeof closeConfirmModal === 'function') {
				closeConfirmModal();
			}

			var configMap = {
				'delete': { title: 'Deleting items', icon: 'dashicons-trash', unit: 'items' },
				'move':   { title: 'Moving items', icon: 'dashicons-external', unit: 'items' },
				'copy':   { title: 'Copying items', icon: 'dashicons-admin-page', unit: 'items' },
				'zip':    { title: 'Creating archive', icon: 'dashicons-media-archive', unit: 'bytes' }
			};
			var cfg = configMap[actionType] || { title: 'Background operation', icon: 'dashicons-update', unit: 'items' };
			var displayTitle = (initialOptions && initialOptions.customTitle) ? initialOptions.customTitle : cfg.title;
			var archiveName = (initialOptions && initialOptions.archiveName) ? initialOptions.archiveName : '';

			var $container = this.getJobWidgetContainer();
			var cardId = 'fm-job-card-' + jobId;

			// If card already exists for this job, clear its previous poller and remove element
			if (this.activeJobPollers && this.activeJobPollers[jobId]) {
				if (this.activeJobPollers[jobId].interval) clearInterval(this.activeJobPollers[jobId].interval);
				if (this.activeJobPollers[jobId].dismissTimer) clearTimeout(this.activeJobPollers[jobId].dismissTimer);
				delete this.activeJobPollers[jobId];
			}
			$('#' + cardId).remove();

			var initialPct = 0;
			var initialStatusText = archiveName ? ('Preparing archive "' + archiveName + '" in background...') : ('Job #' + jobId + ' queued in background...');
			var initialItemsText = '0 of 1 items processed';

			if (initialData) {
				var initTotal = initialData.total_items || 1;
				var initCompleted = initialData.completed_items || 0;
				initialPct = Math.min(100, Math.round((initCompleted / initTotal) * 100));
				if (cfg.unit === 'bytes' && initialData.total_bytes && initialData.total_bytes > 0) {
					var initCompBytes = initialData.completed_bytes || Math.round((initCompleted / initTotal) * initialData.total_bytes);
					initialItemsText = self.formatBytes(initCompBytes) + ' of ' + self.formatBytes(initialData.total_bytes);
				} else {
					initialItemsText = initCompleted + ' of ' + initTotal + ' items processed';
				}

				if (initialData.status === 'building_manifest') {
					initialStatusText = 'Scanning folders and building manifest...';
				} else if (initialData.status === 'processing') {
					initialStatusText = 'Processing items in background...';
				}
			}

			var cardHtml = '<div id="' + cardId + '" class="fm-job-card" data-job-id="' + jobId + '">' +
				'<div class="fm-job-card-header">' +
					'<div class="fm-job-card-title-group">' +
						'<span class="fm-job-card-icon dashicons ' + cfg.icon + '"></span>' +
						'<span class="fm-job-card-title">' + self.escapeHtml(displayTitle) + '</span>' +
						'<span class="fm-job-pill-pct">' + initialPct + '%</span>' +
					'</div>' +
					'<div class="fm-job-card-controls">' +
						'<button type="button" class="fm-job-btn-icon fm-job-btn-minimize" title="Minimize / Expand" aria-label="Minimize">' +
							'<span class="dashicons dashicons-minus"></span>' +
						'</button>' +
						'<button type="button" class="fm-job-btn-icon fm-job-btn-close" title="Dismiss" aria-label="Close">' +
							'<span class="dashicons dashicons-no-alt"></span>' +
						'</button>' +
					'</div>' +
				'</div>' +
				'<div class="fm-job-card-body">' +
					'<div class="fm-job-status-line">' + self.escapeHtml(initialStatusText) + '</div>' +
					'<div class="fm-job-progress-track">' +
						'<div class="fm-job-progress-fill" style="width:' + initialPct + '%;"></div>' +
					'</div>' +
					'<div class="fm-job-footer-stats">' +
						'<span class="fm-job-items-count">' + self.escapeHtml(initialItemsText) + '</span>' +
						'<span class="fm-job-percentage">' + initialPct + '%</span>' +
					'</div>' +
					'<div class="fm-job-action-wrap" style="display:none;"></div>' +
				'</div>' +
			'</div>';

			var $card = $(cardHtml);
			$container.prepend($card);

			var autoDismissTimer = null;
			var pollInterval = null;
			var isJobCompleted = false;
			var consecutiveErrors = 0;
			var MAX_CONSECUTIVE_ERRORS = 5;
			var isHardFailed = false;

			var cancelAutoDismiss = function () {
				if (autoDismissTimer) {
					clearTimeout(autoDismissTimer);
					autoDismissTimer = null;
				}
				if (self.activeJobPollers[jobId]) {
					self.activeJobPollers[jobId].dismissTimer = null;
				}
			};

			var startAutoDismiss = function (delayMs) {
				cancelAutoDismiss();
				// If card is currently minimized, do not auto-dismiss! Keep it until manual interaction.
				if ($card.hasClass('is-minimized')) {
					return;
				}
				autoDismissTimer = setTimeout(dismissJob, delayMs);
				if (self.activeJobPollers[jobId]) {
					self.activeJobPollers[jobId].dismissTimer = autoDismissTimer;
				}
			};

			var dismissJob = function () {
				cancelAutoDismiss();
				if (pollInterval) {
					clearInterval(pollInterval);
					pollInterval = null;
				}
				if (self.activeJobPollers[jobId]) {
					delete self.activeJobPollers[jobId];
				}
				$card.fadeOut(200, function () {
					$(this).remove();
					if ($container.children().length === 0) {
						$container.remove();
					}
				});
			};

			// Minimize / Expand Handler
			$card.find('.fm-job-btn-minimize').on('click', function (e) {
				e.stopPropagation();
				var isMin = $card.hasClass('is-minimized');
				$card.toggleClass('is-minimized');
				var $icon = $(this).find('.dashicons');
				if (isMin) {
					$icon.removeClass('dashicons-plus').addClass('dashicons-minus');
					$(this).attr('title', 'Minimize');
					// Expanding card: if job was already finished, resume auto-dismiss timer
					if (isJobCompleted && !isHardFailed) {
						startAutoDismiss(actionType === 'zip' ? 15000 : 4000);
					}
				} else {
					$icon.removeClass('dashicons-minus').addClass('dashicons-plus');
					$(this).attr('title', 'Expand');
					// Minimizing card: cancel/pause auto-dismiss timer so it stays visible as a pill
					cancelAutoDismiss();
				}
			});

			// Clicking anywhere on the header when minimized expands it
			$card.find('.fm-job-card-header').on('click', function (e) {
				if ($card.hasClass('is-minimized') && !$(e.target).closest('.fm-job-btn-close').length) {
					$card.removeClass('is-minimized');
					$card.find('.fm-job-btn-minimize .dashicons').removeClass('dashicons-plus').addClass('dashicons-minus');
					$card.find('.fm-job-btn-minimize').attr('title', 'Minimize');
					if (isJobCompleted && !isHardFailed) {
						startAutoDismiss(actionType === 'zip' ? 15000 : 4000);
					}
				}
			});

			$card.find('.fm-job-btn-close').on('click', function (e) {
				e.stopPropagation();
				dismissJob();
			});

			var runPoll = function () {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'GET',
					timeout: 30000, // Safe 30s timeout: prevents premature abort if fallback driver processes a chunk
					data: {
						action: 'pixgoo_fm_get_job_status',
						job_id: jobId,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (!res || !res.success || !res.data) {
							handlePollError('Invalid server response');
							return;
						}

						// Reset consecutive error counter upon success
						consecutiveErrors = 0;
						if ($card.hasClass('is-poll-warning')) {
							$card.removeClass('is-poll-warning');
						}

						var data = res.data;
						var status = data.status;
						var total = data.total_items || 1;
						var completed = data.completed_items || 0;
						var pct = Math.min(100, Math.round((completed / total) * 100));

						$card.find('.fm-job-progress-fill').css('width', pct + '%');
						$card.find('.fm-job-percentage').text(pct + '%');
						$card.find('.fm-job-pill-pct').text(pct + '%');

						// Format item or byte text
						var progressDetailText = '';
						if (cfg.unit === 'bytes' && data.total_bytes && data.total_bytes > 0) {
							var compBytes = data.completed_bytes || Math.round((completed / total) * data.total_bytes);
							progressDetailText = self.formatBytes(compBytes) + ' of ' + self.formatBytes(data.total_bytes);
						} else {
							progressDetailText = completed + ' of ' + total + ' items processed';
						}
						$card.find('.fm-job-items-count').text(progressDetailText);

						if (status === 'queued') {
							$card.find('.fm-job-status-line').text('Job queued in background...');
						} else if (status === 'building_manifest') {
							$card.find('.fm-job-status-line').text('Scanning folders and building manifest...');
						} else if (status === 'processing') {
							$card.find('.fm-job-status-line').text('Processing items in background...');
						} else if (status === 'complete' || status === 'complete_with_errors') {
							if (pollInterval) {
								clearInterval(pollInterval);
								pollInterval = null;
							}
							isJobCompleted = true;

							if (actionType === 'zip') {
								// Immediately remove/dismiss corner progress card upon completion
								dismissJob();

								var successMsg = 'Archive created successfully';
								if (data.warning) {
									successMsg = data.warning;
								}

								var downloadAction = self.buildArchiveDownloadHtml(data.path);

								self.showToast(successMsg, 'success', downloadAction);

								self.invalidateDirCache(self.currentPath);
								var createdZipName = data.zip_name || archiveName || '';
								var createdZipPath = data.path || (createdZipName ? (self.currentPath ? (self.currentPath.replace(/\/+$/, '') + '/' + createdZipName) : createdZipName) : '');
								self.loadDirectory(self.currentPath, 1, createdZipPath);
								self.loadRootTree();
							} else {
								$card.addClass('is-success');
								$card.find('.fm-job-progress-fill').css('width', '100%');
								$card.find('.fm-job-percentage').text('100%');
								$card.find('.fm-job-pill-pct').text('100%');
								$card.find('.fm-job-card-icon').removeClass(cfg.icon).addClass('dashicons-yes-alt');

								var finishedTitle = actionType === 'delete' ? 'Items deleted' : (actionType === 'move' ? 'Items moved' : 'Items copied');
								$card.find('.fm-job-card-title').text(finishedTitle);
								$card.find('.fm-job-status-line').text('Operation completed successfully.');

								if (typeof onComplete === 'function') {
									onComplete(data);
								}
								self.invalidateDirCache(self.currentPath);
								self.loadDirectory(self.currentPath);
								self.loadRootTree();

								// Auto-dismiss standard completed jobs after 4 seconds if not minimized
								startAutoDismiss(4000);
							}
						} else if (status === 'failed_permission' || status === 'failed') {
							if (pollInterval) {
								clearInterval(pollInterval);
								pollInterval = null;
							}
							isJobCompleted = true;
							isHardFailed = true;

							if (actionType === 'zip') {
								dismissJob();
								var errMsg = (data && data.message) ? data.message : 'Failed to create archive.';
								self.showToast(errMsg, 'error');
							} else {
								$card.addClass('is-error');
								$card.find('.fm-job-card-icon').removeClass(cfg.icon).addClass('dashicons-warning');
								$card.find('.fm-job-card-title').text('Operation failed');
								$card.find('.fm-job-status-line').text('Operation failed or permission denied.');
								// Auto-dismiss error card after 8 seconds if not minimized
								startAutoDismiss(8000);
							}
						}
					},
					error: function (xhr, textStatus, errorThrown) {
						var errMsg = (xhr && xhr.status === 403) ? 'Session/nonce expired' : (textStatus || errorThrown || 'Network error');
						handlePollError(errMsg);
					}
				});
			};

			var handlePollError = function (reason) {
				consecutiveErrors++;
				if (consecutiveErrors < MAX_CONSECUTIVE_ERRORS) {
					$card.addClass('is-poll-warning');
					$card.find('.fm-job-status-line').text('Connection issue (' + reason + ') — retrying (' + consecutiveErrors + '/' + MAX_CONSECUTIVE_ERRORS + ')...');
				} else {
					// Exceeded maximum retry threshold
					if (pollInterval) {
						clearInterval(pollInterval);
						pollInterval = null;
					}
					isHardFailed = true;
					$card.removeClass('is-poll-warning').addClass('is-error');
					$card.find('.fm-job-card-icon').removeClass(cfg.icon).addClass('dashicons-warning');
					$card.find('.fm-job-card-title').text('Polling stopped');
					$card.find('.fm-job-status-line').text('Lost connection to server after ' + MAX_CONSECUTIVE_ERRORS + ' attempts (' + reason + ').');
					
					var $actionWrap = $card.find('.fm-job-action-wrap');
					$actionWrap.html(
						'<button type="button" class="fm-job-retry-btn" style="margin-right: 8px;">' +
							'<span class="dashicons dashicons-update"></span> Retry' +
						'</button>' +
						'<button type="button" class="fm-job-dismiss-btn">' +
							'Dismiss' +
						'</button>'
					).show();

					$actionWrap.find('.fm-job-retry-btn').on('click', function () {
						consecutiveErrors = 0;
						isHardFailed = false;
						$card.removeClass('is-error');
						$card.find('.fm-job-card-icon').removeClass('dashicons-warning').addClass(cfg.icon);
						$card.find('.fm-job-card-title').text(cfg.title);
						$card.find('.fm-job-status-line').text('Reconnecting...');
						$actionWrap.hide().empty();
						runPoll();
						pollInterval = setInterval(runPoll, 2000);
						if (self.activeJobPollers[jobId]) {
							self.activeJobPollers[jobId].interval = pollInterval;
						}
					});

					$actionWrap.find('.fm-job-dismiss-btn').on('click', function () {
						dismissJob();
					});
				}
			};

			pollInterval = setInterval(runPoll, 2000);

			// Register active poller for lifecycle cleanup
			self.activeJobPollers[jobId] = {
				interval: pollInterval,
				dismissTimer: null,
				card: $card,
				cancelAutoDismiss: cancelAutoDismiss,
				startAutoDismiss: startAutoDismiss
			};

			// Execute initial poll immediately so progress and status line populate without delay
			runPoll();
		},

		/**
		 * Check and resume active background jobs from a previous session on page load
		 */
		resumeActiveJobs: function () {
			var self = this;
			if (!window.pixgooFmData || !window.pixgooFmData.ajax_url) {
				return;
			}

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'GET',
				data: {
					action: 'pixgoo_fm_get_active_jobs',
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success && res.data && Array.isArray(res.data.jobs) && res.data.jobs.length > 0) {
						res.data.jobs.forEach(function (job) {
							var jobId = job.job_id;
							var actionType = job.job_type || 'delete';
							// Prevent duplicate widget registration if already tracked
							if (self.activeJobPollers && self.activeJobPollers[jobId]) {
								return;
							}
							// Re-create corner widget card with existing status/progress and resume polling
							self.startJobProgress(jobId, actionType, null, null, job);
						});
					}
				}
			});
		},

		/**
		 * Set Button Spinner Loading State
		 */
		setButtonSpinner: function ($btn, loading) {
			if (!$btn.length) return;

			if (loading) {
				$btn.data('orig-html', $btn.html());
				$btn.prop('disabled', true);
				var $icon = $btn.find('.dashicons');
				if ($icon.length) {
					$icon.addClass('dashicons-update spin');
				} else {
					$btn.prepend('<span class="dashicons dashicons-update spin"></span> ');
				}
			} else {
				if ($btn.data('orig-html')) {
					$btn.html($btn.data('orig-html'));
				}
				$btn.removeData('orig-html');
			}
		},

		validateFolderName: function (rawName) {
			var trimmed = (rawName || '').trim();
			if (!trimmed) {
				return 'Enter a name.';
			}
			if (/[/\\:*?"<>|\x00-\x1F]/.test(trimmed)) {
				return 'Names can\'t contain / \\ : * ? " < > |';
			}
			if (trimmed === '.' || trimmed === '..' || trimmed.indexOf('..') !== -1) {
				return 'Names can\'t contain \'..\'.';
			}
			if (trimmed.length > 255) {
				return 'Name is too long (255 characters max).';
			}
			if (/\s/.test(trimmed)) {
				return 'Use dashes or underscores instead of spaces.';
			}
			return null;
		},

		validateFileName: function (rawName) {
			var trimmed = (rawName || '').trim();
			if (!trimmed) {
				return 'Enter a name.';
			}
			if (/[/\\:*?"<>|\x00-\x1F]/.test(trimmed)) {
				return 'Names can\'t contain / \\ : * ? " < > |';
			}
			if (trimmed === '.' || trimmed === '..' || trimmed.indexOf('..') !== -1) {
				return 'Names can\'t contain \'..\'.';
			}
			if (trimmed.length > 255) {
				return 'Name is too long (255 characters max).';
			}
			return null;
		},

		/**
		 * Handle New Folder Action
		 */
		handleNewFolder: function () {
			if (this.isOpForbidden('mkdir')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var $btn = $('#btn-pixgoo-fm-new-folder');
			var currentPathDisplay = self.currentPath ? '/' + self.escapeHtml(self.currentPath) : '/';

			var customHeaderHtml =
				'<div class="flex items-center gap-3" style="display: flex; align-items: center; gap: 12px;">' +
					'<div class="p-2.5 bg-[#A61E69]/15 border border-[#A61E69]/30 text-[#e0559f] rounded-xl flex items-center justify-center shrink-0" style="width:40px; height:40px; background-color: rgba(166,30,105,0.15); border: 1px solid rgba(166,30,105,0.3); color: #e0559f; border-radius: 12px; padding: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-sizing: border-box;">' +
						'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 13h6m-3-3v6m-9 1V7a2 2 0 012-2h3.93a2 2 0 011.66.9l.82 1.2a2 2 0 001.66.9H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2z"></path>' +
						'</svg>' +
					'</div>' +
					'<div>' +
						'<h3 class="font-bold text-base text-white font-sans m-0" style="color: #ffffff; font-weight: 700; font-size: 16px; margin: 0; line-height: 1.2;">Create New Folder</h3>' +
						'<p class="text-xs text-[#8f97a9] font-sans m-0 mt-0.5" style="color: #8f97a9; font-size: 12px; margin: 2px 0 0 0;">Add a folder inside the current directory</p>' +
					'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close p-1.5 text-[#8f97a9] hover:text-white rounded-lg cursor-pointer transition-colors border-0 bg-transparent flex items-center justify-center" aria-label="Close dialog" style="color: #8f97a9; background: transparent; border: none; cursor: pointer; padding: 6px; display: flex; align-items: center; justify-content: center;">' +
					'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
						'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>' +
					'</svg>' +
				'</button>';

			var bodyHtml =
				'<div>' +
					'<label for="fm-modal-input" class="fm-form-label">FOLDER NAME</label>' +
					'<input type="text" id="fm-modal-input" class="fm-input" placeholder="e.g. my-new-folder" value="" />' +
					'<div id="fm-modal-error" class="fm-form-error"><svg style="width:14px; height:14px; flex-shrink:0;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg><span class="fm-error-msg"></span></div>' +
					'<p class="fm-form-hint">Letters, numbers, dashes, and underscores only.</p>' +
					'<div class="fm-form-location"><svg class="w-3.5 h-3.5 text-[#8f97a9] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:14px; height:14px; color:#8f97a9; flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"></path></svg><span>Location:</span> <code class="fm-path-val">' + currentPathDisplay + '</code></div>' +
				'</div>';

			var customFooterHtml =
				'<div class="flex items-center justify-end gap-3 w-full" style="display: flex; align-items: center; justify-content: flex-end; gap: 10px; width: 100%;">' +
					'<button type="button" class="button button-secondary fm-modal-cancel fm-btn-cancel">Cancel</button>' +
					'<button type="button" class="button button-primary fm-modal-confirm fm-btn-primary">' +
						'<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>' +
						'<span>Create Folder</span>' +
					'</button>' +
				'</div>';

			var $modal = this.openModal({
				customHeaderHtml: customHeaderHtml,
				bodyHtml: bodyHtml,
				customFooterHtml: customFooterHtml,
				dialogClass: 'fm-dialog-form',
				backdropCss: {
					'position': 'fixed',
					'inset': '0',
					'background': 'rgba(17, 24, 39, 0.65)',
					'backdrop-filter': 'blur(5px)',
					'-webkit-backdrop-filter': 'blur(5px)',
					'display': 'flex',
					'align-items': 'center',
					'justify-content': 'center',
					'z-index': '100000100'
				},
				onConfirm: function ($modal, closeModal) {
					var rawName = $modal.find('#fm-modal-input').val();
					var $errorDiv = $modal.find('#fm-modal-error');
					var $input = $modal.find('#fm-modal-input');

					function showError(msg) {
						$errorDiv.find('.fm-error-msg').text(msg);
						$errorDiv.addClass('is-visible');
						$input.addClass('fm-input-error').focus();
					}

					var err = self.validateFolderName(rawName);
					if (err) {
						showError(err);
						return;
					}

					var name = rawName.trim();
					var $confirmBtn = $modal.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).html('Creating...');
					self.setButtonSpinner($btn, true);

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_create_folder',
							path: self.currentPath,
							name: name,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							self.setButtonSpinner($btn, false);
							if (res && res.success) {
								self.showToast('Folder "' + name + '" created successfully.', 'success');
								closeModal();
								self.invalidateDirCache(self.currentPath);
								self.loadDirectory(self.currentPath);
								self.loadRootTree();
							} else {
								var errMsg = (res && res.data && res.data.message) ? res.data.message : 'Failed to create folder';
								showError(errMsg);
								$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg><span>Create Folder</span>');
							}
						},
						error: function () {
							self.setButtonSpinner($btn, false);
							showError('Server error while creating folder.');
							$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg><span>Create Folder</span>');
						}
					});
				}
			});

			$modal.find('#fm-modal-input').on('input', function () {
				$modal.find('#fm-modal-error').removeClass('is-visible');
				$(this).removeClass('fm-input-error');
			});
		},

		/**
		 * Handle New File Action
		 */
		handleNewFile: function (defaultName, initialContent) {
			if (this.isOpForbidden('mkfile')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var $btn = $('#btn-pixgoo-fm-new-file');
			defaultName = defaultName || '';
			initialContent = (typeof initialContent === 'string') ? initialContent : '';
			var currentPathDisplay = self.currentPath ? '/' + self.escapeHtml(self.currentPath) : '/';

			var customHeaderHtml =
				'<div class="flex items-center gap-3" style="display: flex; align-items: center; gap: 12px;">' +
					'<div class="p-2.5 bg-[#A61E69]/15 border border-[#A61E69]/30 text-[#e0559f] rounded-xl flex items-center justify-center shrink-0" style="width:40px; height:40px; background-color: rgba(166,30,105,0.15); border: 1px solid rgba(166,30,105,0.3); color: #e0559f; border-radius: 12px; padding: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-sizing: border-box;">' +
						'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>' +
						'</svg>' +
					'</div>' +
					'<div>' +
						'<h3 class="font-bold text-base text-white font-sans m-0" style="color: #ffffff; font-weight: 700; font-size: 16px; margin: 0; line-height: 1.2;">Create New File</h3>' +
						'<p class="text-xs text-[#8f97a9] font-sans m-0 mt-0.5" style="color: #8f97a9; font-size: 12px; margin: 2px 0 0 0;">Add an empty file inside the current directory</p>' +
					'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close p-1.5 text-[#8f97a9] hover:text-white rounded-lg cursor-pointer transition-colors border-0 bg-transparent flex items-center justify-center" aria-label="Close dialog" style="color: #8f97a9; background: transparent; border: none; cursor: pointer; padding: 6px; display: flex; align-items: center; justify-content: center;">' +
					'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
						'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>' +
					'</svg>' +
				'</button>';

			var bodyHtml =
				'<div>' +
					'<label for="fm-modal-input" class="fm-form-label">FILE NAME</label>' +
					'<input type="text" id="fm-modal-input" class="fm-input" placeholder="e.g. index.php or styles.css" value="' + self.escapeHtml(defaultName) + '" />' +
					'<div id="fm-modal-error" class="fm-form-error"><svg style="width:14px; height:14px; flex-shrink:0;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg><span class="fm-error-msg"></span></div>' +
					'<p class="fm-form-hint">Include the extension, for example notes.txt.</p>' +
					'<div class="fm-form-location"><svg class="w-3.5 h-3.5 text-[#8f97a9] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:14px; height:14px; color:#8f97a9; flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"></path></svg><span>Location:</span> <code class="fm-path-val">' + currentPathDisplay + '</code></div>' +
				'</div>';

			var customFooterHtml =
				'<div class="flex items-center justify-end gap-3 w-full" style="display: flex; align-items: center; justify-content: flex-end; gap: 10px; width: 100%;">' +
					'<button type="button" class="button button-secondary fm-modal-cancel fm-btn-cancel">Cancel</button>' +
					'<button type="button" class="button button-primary fm-modal-confirm fm-btn-primary">' +
						'<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>' +
						'<span>Create File</span>' +
					'</button>' +
				'</div>';

			var $modal = this.openModal({
				customHeaderHtml: customHeaderHtml,
				bodyHtml: bodyHtml,
				customFooterHtml: customFooterHtml,
				dialogClass: 'fm-dialog-form',
				backdropCss: {
					'position': 'fixed',
					'inset': '0',
					'background': 'rgba(17, 24, 39, 0.65)',
					'backdrop-filter': 'blur(5px)',
					'-webkit-backdrop-filter': 'blur(5px)',
					'display': 'flex',
					'align-items': 'center',
					'justify-content': 'center',
					'z-index': '100000100'
				},
				onConfirm: function ($modal, closeModal) {
					var rawName = $modal.find('#fm-modal-input').val();
					var $errorDiv = $modal.find('#fm-modal-error');
					var $input = $modal.find('#fm-modal-input');

					function showError(msg) {
						$errorDiv.find('.fm-error-msg').text(msg);
						$errorDiv.addClass('is-visible');
						$input.addClass('fm-input-error').focus();
					}

					var err = self.validateFileName(rawName);
					if (err) {
						showError(err);
						return;
					}

					var name = rawName.trim();
					var $confirmBtn = $modal.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).html('Creating...');
					self.setButtonSpinner($btn, true);

					var postData = {
						action: 'pixgoo_fm_create_file',
						path: self.currentPath,
						name: name,
						_ajax_nonce: window.pixgooFmData.nonce
					};
					if (initialContent) {
						postData.content = initialContent;
					}

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: postData,
						success: function (res) {
							self.setButtonSpinner($btn, false);
							if (res && res.success) {
								self.showToast('File "' + name + '" created successfully.', 'success');
								closeModal();
								self.loadDirectory(self.currentPath);
							} else {
								var errMsg = (res && res.data && res.data.message) ? res.data.message : 'Failed to create file';
								showError(errMsg);
								$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg><span>Create File</span>');
							}
						},
						error: function () {
							self.setButtonSpinner($btn, false);
							showError('Server error while creating file.');
							$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg><span>Create File</span>');
						}
					});
				}
			});

			$modal.find('#fm-modal-input').on('input', function () {
				$modal.find('#fm-modal-error').removeClass('is-visible');
				$(this).removeClass('fm-input-error');
			});
		},

		/**
		 * Handle Rename Action
		 */
		handleRename: function () {
			if (this.isOpForbidden('rename')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			if (this.selectedPaths.length !== 1) return;

			var target = this.selectedPaths[0];
			var oldPath = target.path;
			var parts = oldPath.split('/');
			var oldName = parts[parts.length - 1];

			var $btn = $('#btn-pixgoo-fm-rename');

			this.openModal({
				title: '<span class="dashicons dashicons-edit"></span> Rename Item',
				bodyHtml: '<label for="fm-modal-input">New Name:</label>' +
					'<input type="text" id="fm-modal-input" class="fm-input" value="' + self.escapeHtml(oldName) + '" />',
				confirmText: 'Rename',
				onConfirm: function ($modal, closeModal) {
					var newName = $modal.find('#fm-modal-input').val().trim();
					if (!newName) {
						self.showToast('New name cannot be empty.', 'error');
						return;
					}

					if (newName === oldName) {
						closeModal();
						return;
					}

					var $confirmBtn = $modal.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).text('Renaming...');
					self.setButtonSpinner($btn, true);

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_rename',
							path: oldPath,
							new_name: newName,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							self.setButtonSpinner($btn, false);
							if (res && res.success) {
								self.showToast('Renamed successfully to "' + newName + '".', 'success');
								closeModal();
								self.invalidateDirCache(self.currentPath);
								self.loadDirectory(self.currentPath);
								self.loadRootTree();
							} else {
								self.showToast((res && res.data && res.data.message) ? res.data.message : 'Failed to rename item', 'error');
								$confirmBtn.prop('disabled', false).text('Rename');
							}
						},
						error: function () {
							self.setButtonSpinner($btn, false);
							self.showToast('Server error while renaming item.', 'error');
							$confirmBtn.prop('disabled', false).text('Rename');
						}
					});
				}
			});
		},

		/**
		 * Handle Delete Action
		 */
		handleDelete: function () {
			if (this.isOpForbidden('delete')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			if (!this.selectedPaths.length) return;

			var paths = this.selectedPaths.map(function (s) { return s.path; });
			var $btn = $('#btn-fm-delete, #btn-pixgoo-fm-delete');

			var isSingle = paths.length === 1;
			var filename = isSingle ? (paths[0].split('/').pop() || paths[0]) : paths.length + ' items';
			var title = isSingle ? 'Delete "' + filename + '" permanently?' : 'Delete ' + paths.length + ' items permanently?';
			var description = isSingle
				? 'This file will be permanently removed. This action can\'t be undone.'
				: 'These ' + paths.length + ' files will be permanently removed. This action can\'t be undone.';

			var executeDelete = function (extraFlags, $btnToDisable, btnResetText) {
				extraFlags = extraFlags || {};
				if ($btnToDisable) {
					$btnToDisable.prop('disabled', true).text('Deleting...');
				}
				self.setButtonSpinner($btn, true);

				var postData = {
					action: 'pixgoo_fm_delete',
					paths: JSON.stringify(paths),
					_ajax_nonce: window.pixgooFmData.nonce
				};

				if (extraFlags.skip_used) {
					postData.skip_used = 'true';
				}
				if (extraFlags.override_used) {
					postData.override_used = 'true';
				}

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: postData,
					success: function (res) {
						self.setButtonSpinner($btn, false);
						if (res && res.success) {
							if (res.data && res.data.background) {
								$('.pixgoo-fm-confirm-backdrop, .pixgoo-fm-modal-backdrop').remove();
								self.startJobProgress(res.data.job_id, 'delete');
								return;
							}

							// Check if database usage pre-check intercepted used files
							if (res.data && (res.data.has_used_files || res.data.scan_incomplete)) {
								$('.pixgoo-fm-confirm-backdrop, .pixgoo-fm-modal-backdrop').remove();
								openUsedFilesWarningModal(res.data);
								return;
							}

							var deletedList = (res.data && Array.isArray(res.data.deleted)) ? res.data.deleted : [];
							var succCount = deletedList.length;
							var failedItems = (res.data && Array.isArray(res.data.failed)) ? res.data.failed : [];
							var failedCount = failedItems.length;

							if (failedCount > 0 && succCount > 0) {
								var hasTimeout = failedItems.some(function (f) {
									return f.reason && f.reason.indexOf('time limit') !== -1;
								});
								var suffix = hasTimeout ? ' (time budget reached)' : '';
								self.showToast(succCount + ' item(s) deleted, ' + failedCount + ' item(s) remaining' + suffix + ' — please retry.', 'warning');
								var failedPaths = failedItems.map(function (f) { return f.path; });
								self.selectedPaths = self.selectedPaths.filter(function (s) {
									return failedPaths.indexOf(s.path) !== -1;
								});
							} else if (failedCount > 0 && succCount === 0) {
								var firstReason = (failedItems[0] && failedItems[0].reason) ? ': ' + failedItems[0].reason : '';
								self.showToast('Failed to delete items' + firstReason, 'error');
							} else if (succCount > 0) {
								self.showToast('Deleted ' + succCount + ' item(s) successfully.', 'success');
								self.selectedPaths = [];
							} else {
								var emptyMsg = (res.data && res.data.message) ? res.data.message : 'No items were deleted.';
								self.showToast(emptyMsg, 'info');
							}

							$('.pixgoo-fm-confirm-backdrop, .pixgoo-fm-modal-backdrop').remove();
							self.invalidateDirCache(self.currentPath);
							self.loadDirectory(self.currentPath);
							self.loadRootTree();
						} else {
							var errMsg = (res && res.data && res.data.message) ? res.data.message : 'Failed to delete items';
							self.showToast(errMsg, 'error');
							if ($btnToDisable) {
								$btnToDisable.prop('disabled', false).text(btnResetText || 'Delete permanently');
							}
						}
					},
					error: function (xhr) {
						self.setButtonSpinner($btn, false);
						var errMsg = 'Server error while deleting items.';
						if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errMsg = xhr.responseJSON.data.message;
						}
						self.showToast(errMsg, 'error');
						if ($btnToDisable) {
							$btnToDisable.prop('disabled', false).text(btnResetText || 'Delete permanently');
						}
					}
				});
			};

			var openUsedFilesWarningModal = function (usedData) {
				var usedCount = usedData.used_count || (usedData.used_files ? usedData.used_files.length : 0);
				var usedFilesList = usedData.used_files || [];
				var isIncomplete = !!usedData.scan_incomplete;

				var listItemsHtml = usedFilesList.map(function (fileItem) {
					var locStr = '';
					if (fileItem.locations && fileItem.locations.length > 0) {
						locStr = ' <span style="color:#94a3b8; font-weight:normal;">(' + self.escapeHtml(fileItem.locations.slice(0, 3).join(', ')) + ')</span>';
					}
					return '<li style="margin-bottom: 4px; word-break: break-all;"><strong>' + self.escapeHtml(fileItem.path) + '</strong>' + locStr + '</li>';
				}).join('');

				var mainWarningMsg = usedCount > 0
					? ('⚠️ ' + usedCount + ' of these files are currently used on your live site. Deleting anyway may cause broken images.')
					: '⚠️ Usage scan reached time limit before all files could be checked.';

				var incompleteNoticeHtml = isIncomplete
					? '<div style="background:#fef3c7; border:1px solid #f59e0b; color:#92400e; padding:8px 10px; border-radius:6px; font-size:11px; margin-bottom:10px; line-height:1.4;">' +
					'<span class="dashicons dashicons-clock" style="vertical-align:middle; margin-right:4px;"></span>' +
					'<strong>Scan Incomplete:</strong> Execution time budget was reached. Not all files could be checked.' +
					'</div>'
					: '';

				var listSectionHtml = usedFilesList.length > 0
					? ('<div style="max-height: 140px; overflow-y: auto; background: #1e293b; border: 1px solid #334155; padding: 8px 12px; border-radius: 6px; font-size: 11px; margin-bottom: 12px; color: #f8fafc;">' +
						'<ul style="margin: 0; padding-left: 16px; list-style-type: disc;">' + listItemsHtml + '</ul>' +
						'</div>')
					: '';

				self.openModal({
					title: '<span class="dashicons dashicons-warning" style="color:#f59e0b;"></span> Used Files Warning: ' + self.escapeHtml(filename),
					bodyHtml: '<p style="margin-bottom: 10px; color:#dc2626; font-weight:600; font-size:13px;">' + mainWarningMsg + '</p>' +
						incompleteNoticeHtml +
						listSectionHtml +
						'<p style="margin: 0; font-size: 12px; color: #475569;">How would you like to proceed?</p>',
					customFooterHtml: '<div style="display:flex; gap:8px; justify-content:flex-end; align-items:center; width:100%; flex-wrap:wrap;">' +
						'<button type="button" class="button button-secondary fm-modal-cancel">Cancel</button>' +
						'<button type="button" class="button button-primary fm-modal-skip-used">Skip used files and delete the rest</button>' +
						'<button type="button" class="button button-link-delete fm-modal-override-used">Delete everything anyway</button>' +
						'</div>'
				});

				var $modal = $('.pixgoo-fm-modal-backdrop');
				$modal.find('.fm-modal-skip-used').on('click', function () {
					executeDelete({ skip_used: true }, $(this), 'Skip used files and delete the rest');
				});
				$modal.find('.fm-modal-override-used').on('click', function () {
					executeDelete({ override_used: true }, $(this), 'Delete everything anyway');
				});
			};

			this.openConfirmModal({
				title: title,
				description: description,
				confirmText: 'Delete permanently',
				onConfirm: function ($modal, closeModal, $confirmBtn) {
					executeDelete({}, $confirmBtn, 'Delete permanently');
				}
			});
		},

		/**
		 * Handle Move or Copy Action with Folder Picker Modal
		 */
		handleMoveCopy: function (actionType) {
			var checkOp = (actionType === 'move') ? 'cut' : 'copy';
			if (this.isOpForbidden(checkOp)) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			if (!this.selectedPaths.length) return;

			var paths = this.selectedPaths.map(function (s) { return s.path; });
			var $btn = actionType === 'move' ? $('#btn-pixgoo-fm-move') : $('#btn-pixgoo-fm-copy');
			var actionTitle = actionType === 'move' ? 'Move' : 'Copy';
			var targetDestPath = '';

			var bodyHtml = '<div class="fm-picker-dest-info">Targeting <strong>' + paths.length + '</strong> item(s) to ' + actionTitle.toLowerCase() + '. Select destination folder below:</div>' +
				'<div id="fm-modal-tree-picker" class="fm-tree-picker-container"></div>' +
				'<div class="fm-picker-dest-info" style="margin-top:10px;">Selected Destination: <strong id="fm-picker-dest-path">public_html (root)</strong></div>';

			var $modal = this.openModal({
				title: '<span class="dashicons dashicons-' + (actionType === 'move' ? 'move' : 'admin-page') + '"></span> ' + actionTitle + ' Items',
				bodyHtml: bodyHtml,
				confirmText: actionTitle + ' Here',
				onConfirm: function ($m, closeModal) {
					var $confirmBtn = $m.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).text(actionTitle + 'ing...');
					self.setButtonSpinner($btn, true);

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_' + actionType,
							paths: JSON.stringify(paths),
							destination: targetDestPath,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							self.setButtonSpinner($btn, false);
							if (res && res.success) {
								if (res.data && res.data.background) {
									self.startJobProgress(res.data.job_id, actionType, closeModal);
								} else {
									var succArray = actionType === 'move' ? (res.data && res.data.moved) : (res.data && res.data.copied);
									var succCount = Array.isArray(succArray) ? succArray.length : paths.length;
									var failedItems = (res.data && Array.isArray(res.data.failed)) ? res.data.failed : [];
									var failedCount = failedItems.length;

									if (failedCount > 0 && succCount > 0) {
										var hasTimeout = failedItems.some(function (f) {
											return f.reason && f.reason.indexOf('time limit') !== -1;
										});
										var suffix = hasTimeout ? ' (time budget reached)' : '';
										self.showToast(succCount + ' item(s) ' + actionTitle.toLowerCase() + 'd, ' + failedCount + ' item(s) remaining' + suffix + ' — please retry.', 'warning');
										// Retain remaining/failed items in selection for immediate retry
										var failedPaths = failedItems.map(function (f) { return f.path; });
										self.selectedPaths = self.selectedPaths.filter(function (s) {
											return failedPaths.indexOf(s.path) !== -1;
										});
									} else if (failedCount > 0 && succCount === 0) {
										var firstReason = (failedItems[0] && failedItems[0].reason) ? ': ' + failedItems[0].reason : '';
										self.showToast('Failed to ' + actionType + ' items' + firstReason, 'error');
									} else {
										self.showToast(actionTitle + 'd ' + succCount + ' item(s) successfully.', 'success');
										self.selectedPaths = [];
									}
									closeModal();
									self.invalidateDirCache(self.currentPath);
									self.invalidateDirCache(targetDestPath);
									self.loadDirectory(self.currentPath);
									self.loadRootTree();
								}
							} else {
								self.showToast((res && res.data && res.data.message) ? res.data.message : 'Failed to ' + actionType + ' items', 'error');
								$confirmBtn.prop('disabled', false).text(actionTitle + ' Here');
							}
						},
						error: function () {
							self.setButtonSpinner($btn, false);
							self.showToast('Server error while ' + actionType + 'ing items.', 'error');
							$confirmBtn.prop('disabled', false).text(actionTitle + ' Here');
						}
					});
				}
			});

			// Render miniature folder picker tree inside modal
			this.renderFolderPickerTree($('#fm-modal-tree-picker'), function (selectedPath) {
				targetDestPath = selectedPath;
				var label = selectedPath ? selectedPath : 'public_html (root)';
				$('#fm-picker-dest-path').text(label);
			});
		},

		/**
		 * Render miniature tree picker inside modal dialog
		 */
		renderFolderPickerTree: function ($pickerContainer, onSelect) {
			var self = this;
			$pickerContainer.html('<div class="fm-tree-loading"><span class="dashicons dashicons-update spin"></span> Loading folders...</div>');

			this.fetchDirectory('', 1, 1000, function (err, data) {
				if (err) {
					$pickerContainer.html('<div class="fm-tree-loading" style="color:#ef4444;">Failed to load folders</div>');
					return;
				}

				var folders = (data.items || []).filter(function (i) { return i.type === 'folder'; });
				var $ul = $('<ul class="fm-tree-ul"></ul>');

				var $rootLi = $('<li class="fm-tree-li" data-path=""></li>');
				var $rootItem = $(
					'<div class="fm-tree-item is-selected" data-path="">' +
					'<span class="fm-tree-toggle dashicons dashicons-arrow-down-alt2"></span>' +
					'<span class="fm-tree-icon dashicons dashicons-category"></span>' +
					'<span class="fm-tree-label">public_html (root)</span>' +
					'</div>'
				);
				$rootLi.append($rootItem);

				var $childrenUl = $('<ul class="fm-tree-children is-expanded"></ul>');
				folders.forEach(function (f) {
					$childrenUl.append(self.createTreeNodeElement(f));
				});

				$rootLi.append($childrenUl);
				$ul.append($rootLi);
				$pickerContainer.html('').append($ul);

				// Click handler for picker tree
				$pickerContainer.off('click').on('click', '.fm-tree-item', function (e) {
					e.stopPropagation();
					$pickerContainer.find('.fm-tree-item').removeClass('is-selected');
					$(this).addClass('is-selected');
					var path = $(this).data('path');
					onSelect(path);
				});

				$pickerContainer.on('click', '.fm-tree-toggle', function (e) {
					e.stopPropagation();
					var $node = $(this).closest('.fm-tree-li');
					self.toggleTreeNode($node);
				});
			});
		},

		/**
		 * Handle Download Action
		 */
		handleDownload: function () {
			if (this.isOpForbidden('download')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			if (!this.selectedPaths.length) return;

			var self = this;
			var count = this.selectedPaths.length;
			var first = this.selectedPaths[0];

			if (count === 1 && first.type === 'file') {
				this.downloadFile(first.path);
				this.showToast('Starting file download...', 'info');
			} else {
				this.handleZip(true);
			}
		},

		/**
		 * Helper: Generate Create Archive Submenu HTML with capability checks
		 */
		getArchiveSubmenuHtml: function (singleFileOnly) {
			if (this.isOpForbidden('archive')) {
				return '';
			}
			var formats = (window.pixgooFmData && window.pixgooFmData.archive_formats) ? window.pixgooFmData.archive_formats : {
				'zip': true,
				'tar': true,
				'tar.gz': true,
				'tar.bz2': false,
				'tar.xz': false,
				'gz': false,
				'bz2': false
			};

			var zipDisabled = !formats['zip'];
			var tarDisabled = !formats['tar'];
			var gzDisabled = !formats['tar.gz'];
			var bz2Disabled = !formats['tar.bz2'];

			var bz2Title = bz2Disabled ? 'Requires bz2 PHP extension' : 'Bzip2 compressed archive (.tar.bz2)';
			var xzTitle = 'XZ compression is not natively supported by PHP';

			var singleGzDisabled = !formats['gz'];
			var singleBz2Disabled = !formats['bz2'];
			var singleBz2Title = singleBz2Disabled ? 'Requires bz2 PHP extension' : 'Bzip2 compressed file (.bz2)';

			var lockIconHtml = '<span class="fm-cm-lock" style="margin-left: auto; color: #64748b; display: inline-flex; align-items: center;">' + fmCmIcon('lock') + '</span>';

			var html = '<div class="fm-cm-item fm-cm-has-submenu">' + fmCmIcon('archive') + ' <span>Create Archive</span> <span class="fm-cm-arrow">' + fmCmIcon('chevron') + '</span>';
			html += '<div class="fm-cm-submenu">';
			html += '<div class="fm-cm-item' + (zipDisabled ? ' disabled' : '') + '" data-action="archive-zip" title="Standard Zip archive (.zip)">' + fmCmIcon('archive') + ' <span>Zip Archive (.zip)</span></div>';
			html += '<div class="fm-cm-item' + (tarDisabled ? ' disabled' : '') + '" data-action="archive-tar" title="Plain Tar archive (.tar)">' + fmCmIcon('archive') + ' <span>Tar Archive (.tar)</span></div>';
			html += '<div class="fm-cm-item' + (gzDisabled ? ' disabled' : '') + '" data-action="archive-gz" title="Gzip Compressed Tar (.tar.gz)">' + fmCmIcon('archive') + ' <span>Gzip Archive (.tar.gz)</span></div>';
			html += '<div class="fm-cm-item' + (bz2Disabled ? ' disabled' : '') + '" data-action="archive-bz2" title="' + bz2Title + '">' + fmCmIcon('archive') + ' <span>Bzip2 Archive (.tar.bz2)</span>' + (bz2Disabled ? lockIconHtml : '') + '</div>';
			if (singleFileOnly) {
				html += '<div class="fm-cm-item' + (singleGzDisabled ? ' disabled' : '') + '" data-action="archive-single-gz" title="Gzip compressed file (.gz)">' + fmCmIcon('archive') + ' <span>Gzip File (.gz)</span></div>';
				html += '<div class="fm-cm-item' + (singleBz2Disabled ? ' disabled' : '') + '" data-action="archive-single-bz2" title="' + singleBz2Title + '">' + fmCmIcon('archive') + ' <span>Bzip2 File (.bz2)</span>' + (singleBz2Disabled ? lockIconHtml : '') + '</div>';
			}
			html += '<div class="fm-cm-item disabled" data-action="archive-xz" title="' + xzTitle + '">' + fmCmIcon('archive') + ' <span>XZ Archive (.tar.xz)</span>' + lockIconHtml + '</div>';
			html += '</div></div>';

			return html;
		},

		/**
		 * Helper: Compute Smart Default Archive Filename
		 */
		getDefaultArchiveName: function (selectedPaths, chosenExt) {
			var self = this;
			var baseName = '';

			var sanitizeBase = function (str) {
				if (!str) return '';
				// Strip leading directory paths if any
				str = str.replace(/^.*[\\\/]/, '');
				// Replace unsafe/illegal filename characters (\ / : * ? " < > | and control chars) with underscore
				str = str.replace(/[\\/:*?"<>|\x00-\x1F]/g, '_');
				// Trim spaces and dots from ends
				str = str.replace(/^[.\s]+|[.\s]+$/g, '');
				if (str.length > 100) {
					str = str.substring(0, 100).trim();
				}
				return str;
			};

			if (selectedPaths && selectedPaths.length === 1) {
				// 1. SINGLE ITEM SELECTED (file or folder)
				var sel = selectedPaths[0];
				var itemPath = sel.path || '';

				var foundItem = null;
				if (self.displayedItems && Array.isArray(self.displayedItems)) {
					foundItem = self.displayedItems.find(function (it) { return it.path === itemPath; });
				}

				var isDir = (sel.type === 'folder' || sel.type === 'dir') ||
				            (foundItem && (foundItem.is_dir || foundItem.type === 'folder' || foundItem.type === 'dir'));

				var rawName = (foundItem && (foundItem.name || foundItem.filename)) || sel.name || itemPath.split(/[\\/]/).pop() || '';

				if (isDir) {
					// Folder selected -> use folder name directly
					baseName = sanitizeBase(rawName);
				} else {
					// File selected -> remove file extension
					var rawBase = rawName;
					if (/\.(tar\.gz|tar\.bz2|tar\.xz)$/i.test(rawBase)) {
						rawBase = rawBase.replace(/\.(tar\.gz|tar\.bz2|tar\.xz)$/i, '');
					} else {
						rawBase = rawBase.replace(/\.[^/.]+$/, '');
					}
					baseName = sanitizeBase(rawBase);
				}
			} else if (selectedPaths && selectedPaths.length > 1) {
				// 2. MULTIPLE ITEMS SELECTED
				var parentFolder = '';
				if (self.currentPath) {
					var parts = self.currentPath.replace(/\\/g, '/').replace(/\/+$/, '').split('/');
					parentFolder = parts.pop() || '';
				}

				var sanitizedParent = sanitizeBase(parentFolder);
				if (sanitizedParent && sanitizedParent !== '.' && sanitizedParent !== '/') {
					baseName = sanitizedParent;
				} else {
					baseName = 'Archive_' + selectedPaths.length + '_items';
				}
			}

			if (!baseName) {
				baseName = 'archive_' + Math.floor(Date.now() / 1000);
			}

			// 5. HANDLE NAME COLLISIONS
			var candidateName = baseName + chosenExt;
			var existingNames = [];
			var itemsList = self.displayedItems || self.items || [];
			if (Array.isArray(itemsList)) {
				existingNames = itemsList.map(function (it) {
					var name = it.name || it.filename || (it.path ? it.path.split(/[\\/]/).pop() : '');
					return name ? name.toLowerCase() : '';
				}).filter(Boolean);
			}

			if (existingNames.indexOf(candidateName.toLowerCase()) !== -1) {
				var counter = 1;
				while (existingNames.indexOf((baseName + ' (' + counter + ')' + chosenExt).toLowerCase()) !== -1) {
					counter++;
					if (counter > 1000) break;
				}
				candidateName = baseName + ' (' + counter + ')' + chosenExt;
			}

			return candidateName;
		},

		/**
		 * Handle Archive Creation Action (Supports Zip, Tar, Gzip, and Bzip2)
		 */
		handleZip: function (autoDownload, format) {
			if (autoDownload) {
				if (this.isOpForbidden('download') || this.isOpForbidden('archive')) {
					this.showToast('This action is not available for your account', 'error');
					return;
				}
			} else {
				if (this.isOpForbidden('archive')) {
					this.showToast('This action is not available for your account', 'error');
					return;
				}
			}
			var self = this;
			if (!this.selectedPaths.length) return;

			format = format || 'zip';
			var extMap = {
				'zip': '.zip',
				'tar': '.tar',
				'tar.gz': '.tar.gz',
				'tar.bz2': '.tar.bz2',
				'gz': '.gz',
				'bz2': '.bz2'
			};
			var labelMap = {
				'zip': 'Zip Archive',
				'tar': 'Tar Archive',
				'tar.gz': 'Gzip Archive (.tar.gz)',
				'tar.bz2': 'Bzip2 Archive (.tar.bz2)',
				'gz': 'Gzip File (.gz)',
				'bz2': 'Bzip2 File (.bz2)'
			};

			var chosenExt = extMap[format] || '.zip';
			var chosenLabel = labelMap[format] || 'Zip Archive';

			var paths = this.selectedPaths.map(function (s) { return s.path; });
			var $btn = $('#btn-pixgoo-fm-zip');
			var defaultZipName = this.getDefaultArchiveName(this.selectedPaths, chosenExt);

			// Strip trailing extension if present so input shows base name and suffix badge shows chosenExt
			var baseZipName = defaultZipName;
			if (format === 'gz' || format === 'bz2') {
				var singleSel = (this.selectedPaths && this.selectedPaths.length === 1) ? this.selectedPaths[0] : null;
				if (singleSel) {
					var rawFileName = singleSel.name || (singleSel.path ? singleSel.path.split(/[\\/]/).pop() : '');
					if (rawFileName) {
						baseZipName = rawFileName;
					}
				}
			} else if (chosenExt && baseZipName.toLowerCase().endsWith(chosenExt.toLowerCase())) {
				baseZipName = baseZipName.slice(0, -chosenExt.length);
			}

			var customHeaderHtml =
				'<div class="flex items-center gap-3" style="display: flex; align-items: center; gap: 12px;">' +
					'<div class="p-2.5 bg-[#A61E69]/15 border border-[#A61E69]/30 text-[#e0559f] rounded-xl flex items-center justify-center shrink-0" style="background-color: rgba(166,30,105,0.15); border: 1px solid rgba(166,30,105,0.3); color: #e0559f; border-radius: 12px; padding: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">' +
						'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 01-2-2V5a2 2 0 012-2h14a2 2 0 012 2v1a2 2 0 01-2 2M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"></path>' +
						'</svg>' +
					'</div>' +
					'<div>' +
						'<h3 class="font-bold text-base text-white font-sans m-0" style="color: #ffffff; font-weight: 700; font-size: 16px; margin: 0; line-height: 1.2;">Create ' + self.escapeHtml(chosenLabel) + '</h3>' +
						'<p class="text-xs text-[#8f97a9] font-sans m-0 mt-0.5" style="color: #8f97a9; font-size: 12px; margin: 2px 0 0 0;">Compress selected items into one file</p>' +
					'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close p-1.5 text-[#8f97a9] hover:text-white rounded-lg cursor-pointer transition-colors border-0 bg-transparent flex items-center justify-center" aria-label="Close dialog" style="color: #8f97a9; background: transparent; border: none; cursor: pointer; padding: 6px; display: flex; align-items: center; justify-content: center;">' +
					'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
						'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>' +
					'</svg>' +
				'</button>';

			var bodyHtml =
				'<div class="fm-zip-modal-body-content" style="display: flex; flex-direction: column; gap: 16px;">' +
					'<div>' +
						'<label for="fm-modal-input" class="text-[#737b8d] text-[11px] tracking-wide uppercase font-semibold block mb-2 font-sans" style="color: #737b8d; font-size: 11px; letter-spacing: 0.05em; text-transform: uppercase; font-weight: 600; display: block; margin-bottom: 8px;">ARCHIVE FILE NAME</label>' +
						'<div class="relative flex items-center w-full" style="position: relative; display: flex; align-items: center; width: 100%;">' +
							'<input type="text" id="fm-modal-input" class="fm-input fm-zip-input w-full bg-[#181b25] border border-white/8 rounded-[10px] text-white text-sm font-mono px-3.5 py-2.5 pr-16 outline-none transition-all" value="' + self.escapeHtml(baseZipName) + '" placeholder="Archive_name" style="width: 100%; background-color: #181b25; border: 1px solid rgba(255,255,255,0.08); border-radius: 10px; color: #ffffff; font-size: 14px; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; padding: 10px 64px 10px 14px; outline: none; box-sizing: border-box;" />' +
							'<span class="absolute right-2.5 bg-[#232838] text-[#8f97a9] text-xs font-semibold rounded-md px-2 py-0.5 select-none pointer-events-none font-mono" style="position: absolute; right: 10px; background-color: #232838; color: #8f97a9; font-size: 12px; font-weight: 600; border-radius: 6px; padding: 2px 8px; user-select: none; pointer-events: none; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;">' + self.escapeHtml(chosenExt) + '</span>' +
						'</div>' +
					'</div>' +
					'<div class="bg-[#181b25] border border-white/5 rounded-[10px] p-3 flex items-start gap-2.5" style="background-color: #181b25; border: 1px solid rgba(255,255,255,0.05); border-radius: 10px; padding: 12px; display: flex; align-items: flex-start; gap: 10px;">' +
						'<svg class="w-4 h-4 text-[#5b93ff] shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width: 16px; height: 16px; color: #5b93ff; flex-shrink: 0; margin-top: 2px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>' +
						'</svg>' +
						'<span class="text-[#8f97a9] text-xs leading-relaxed font-sans" style="color: #8f97a9; font-size: 12px; line-height: 1.5;">Selected items will be compressed into one ' + self.escapeHtml(chosenExt) + ' file in the current folder.</span>' +
					'</div>' +
				'</div>';

			var customFooterHtml =
				'<div class="flex items-center justify-end gap-3 w-full" style="display: flex; align-items: center; justify-content: flex-end; gap: 12px; width: 100%;">' +
					'<button type="button" class="fm-modal-cancel px-5 h-[42px] text-xs font-semibold text-[#d4d7df] border border-white/15 bg-transparent hover:bg-[#202433] rounded-[10px] cursor-pointer transition-colors" style="padding: 0 20px; height: 42px; font-size: 12px; font-weight: 600; color: #d4d7df; border: 1px solid rgba(255,255,255,0.15); background: transparent; border-radius: 10px; cursor: pointer;">Cancel</button>' +
					'<button type="button" class="fm-modal-confirm px-5 h-[42px] text-xs font-semibold text-white bg-[#A61E69] hover:bg-[#8F1B5A] rounded-[10px] cursor-pointer shadow-sm flex items-center gap-2 transition-all active:scale-98 border-none" style="padding: 0 20px; height: 42px; font-size: 12px; font-weight: 600; color: #ffffff; background-color: #A61E69; border-radius: 10px; cursor: pointer; border: none; display: flex; align-items: center; gap: 8px;">' +
						'<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:16px; height:16px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 01-2-2V5a2 2 0 012-2h14a2 2 0 012 2v1a2 2 0 01-2 2M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"></path>' +
						'</svg>' +
						'<span>Create Archive</span>' +
					'</button>' +
				'</div>';

			this.openModal({
				customHeaderHtml: customHeaderHtml,
				bodyHtml: bodyHtml,
				customFooterHtml: customFooterHtml,
				dialogClass: 'fm-dialog-create-zip',
				backdropCss: {
					'position': 'fixed',
					'inset': '0',
					'background': 'rgba(17, 24, 39, 0.65)',
					'backdrop-filter': 'blur(5px)',
					'-webkit-backdrop-filter': 'blur(5px)',
					'display': 'flex',
					'align-items': 'center',
					'justify-content': 'center',
					'z-index': '100000100',
					'padding': '30px'
				},
				onConfirm: function ($modal, closeModal) {
					var rawInput = $modal.find('#fm-modal-input').val().trim();
					if (!rawInput) {
						self.showToast('Please enter a valid archive filename.', 'error');
						return;
					}

					var zipName = rawInput;
					if (chosenExt && !zipName.toLowerCase().endsWith(chosenExt.toLowerCase())) {
						zipName += chosenExt;
					}

					// 1. IMMEDIATE DIALOG CLOSE: Close modal right away when confirmed
					closeModal();
					self.setButtonSpinner($btn, true);

					// 2. CORNER WIDGET INITIALIZATION: Create bottom-right corner progress card immediately
					var tempJobId = 'zip_init_' + Date.now();
					var $container = self.getJobWidgetContainer();
					var cardId = 'fm-job-card-' + tempJobId;

					var cardHtml = '<div id="' + cardId + '" class="fm-job-card" data-job-id="' + tempJobId + '">' +
						'<div class="fm-job-card-header">' +
							'<div class="fm-job-card-title-group">' +
								'<span class="fm-job-card-icon dashicons dashicons-media-archive"></span>' +
								'<span class="fm-job-card-title">Creating archive</span>' +
								'<span class="fm-job-pill-pct">0%</span>' +
							'</div>' +
							'<div class="fm-job-card-controls">' +
								'<button type="button" class="fm-job-btn-icon fm-job-btn-minimize" title="Minimize / Expand" aria-label="Minimize">' +
									'<span class="dashicons dashicons-minus"></span>' +
								'</button>' +
								'<button type="button" class="fm-job-btn-icon fm-job-btn-close" title="Dismiss" aria-label="Close">' +
									'<span class="dashicons dashicons-no-alt"></span>' +
								'</button>' +
							'</div>' +
						'</div>' +
						'<div class="fm-job-card-body">' +
							'<div class="fm-job-status-line">Preparing archive "' + self.escapeHtml(zipName) + '"...</div>' +
							'<div class="fm-job-progress-track">' +
								'<div class="fm-job-progress-fill" style="width:15%;"></div>' +
							'</div>' +
							'<div class="fm-job-footer-stats">' +
								'<span class="fm-job-items-count">Starting compression...</span>' +
								'<span class="fm-job-percentage">15%</span>' +
							'</div>' +
							'<div class="fm-job-action-wrap" style="display:none;"></div>' +
						'</div>' +
					'</div>';

					var $card = $(cardHtml);
					$container.prepend($card);

					var tempDismiss = function () {
						$card.fadeOut(200, function () {
							$(this).remove();
							if ($container.children().length === 0) {
								$container.remove();
							}
						});
					};

					$card.find('.fm-job-btn-close').on('click', function (e) {
						e.stopPropagation();
						tempDismiss();
					});

					$card.find('.fm-job-btn-minimize').on('click', function (e) {
						e.stopPropagation();
						$card.toggleClass('is-minimized');
						var isMin = $card.hasClass('is-minimized');
						$(this).find('.dashicons').toggleClass('dashicons-minus', !isMin).toggleClass('dashicons-plus', isMin);
					});

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_zip',
							paths: JSON.stringify(paths),
							destination: self.currentPath,
							zip_name: zipName,
							format: format,
							download_only: autoDownload ? 1 : 0,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							self.setButtonSpinner($btn, false);
							if (res && res.success && res.data) {
								if (res.data.background) {
									// Hand off seamlessly to the live background job poller
									$card.remove();
									self.startJobProgress(res.data.job_id, 'zip', {
										customTitle: 'Creating archive "' + zipName + '"',
										archiveName: zipName
									});
								} else {
									// Synchronous fast path: dismiss progress widget immediately
									tempDismiss();

									var successMsg = 'Archive created successfully';
									if (res.data && res.data.warning) {
										successMsg = res.data.warning;
									}

									self.invalidateDirCache(self.currentPath);
									var createdPath = res.data.path || (self.currentPath ? (self.currentPath.replace(/\/+$/, '') + '/' + (res.data.zip_name || zipName)) : (res.data.zip_name || zipName));
									self.loadDirectory(self.currentPath, 1, createdPath);

									var downloadAction = self.buildArchiveDownloadHtml(res.data && res.data.path);

									if (autoDownload) {
										var zipPath = (res.data && res.data.path) ? res.data.path : '';
										var normZip = zipPath.replace(/\\/g, '/').replace(/^\/+/, '');
										var isTempZip = (normZip.indexOf('wp-content/uploads/pixgoo/') === 0 || normZip.indexOf('uploads/pixgoo/') === 0 || normZip.indexOf('pixgoo/temp/') !== -1 || normZip.indexOf('/pixgoo/temp/') !== -1);
										var isAdminUser = (self.myRestrictions && self.myRestrictions.is_admin) || (self.currentFolderPerm && self.currentFolderPerm.is_admin);

										if (zipPath && (!isTempZip || isAdminUser)) {
											self.downloadFile(zipPath);
										} else {
											var autoDlErr = (res.data && res.data.warning) ? res.data.warning : 'Archive was created but cannot be downloaded directly. Please contact an administrator.';
											self.showToast(autoDlErr, 'error');
										}
									}

									self.showToast(successMsg, 'success', downloadAction);
								}
							} else {
								tempDismiss();
								var errorMsg = (res && res.data && res.data.message) ? res.data.message : 'Failed to create archive';
								self.showToast(errorMsg, 'error');
							}
						},
						error: function (xhr, textStatus, errorThrown) {
							self.setButtonSpinner($btn, false);
							tempDismiss();
							var errMsg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message)
								? xhr.responseJSON.data.message
								: (errorThrown || 'Server error while creating archive.');
							self.showToast(errMsg, 'error');
						}
					});
				}
			});
		},

		/**
		 * Render skeleton placeholder for tree
		 */
		renderTreeSkeleton: function () {
			return (
				'<div class="fm-tree-skeleton fm-skeleton-pulse">' +
					'<div class="fm-tree-skeleton-row">' +
						'<div class="fm-tree-skeleton-icon" style="background:#059669;"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 75px;"></div>' +
					'</div>' +
					'<div class="fm-tree-skeleton-row" style="padding-left: 18px;">' +
						'<div class="fm-tree-skeleton-icon"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 90px;"></div>' +
					'</div>' +
					'<div class="fm-tree-skeleton-row" style="padding-left: 18px;">' +
						'<div class="fm-tree-skeleton-icon"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 65px;"></div>' +
					'</div>' +
					'<div class="fm-tree-skeleton-row" style="padding-left: 36px;">' +
						'<div class="fm-tree-skeleton-icon"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 80px;"></div>' +
					'</div>' +
					'<div class="fm-tree-skeleton-row" style="padding-left: 18px;">' +
						'<div class="fm-tree-skeleton-icon"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 105px;"></div>' +
					'</div>' +
					'<div class="fm-tree-skeleton-row" style="padding-left: 18px;">' +
						'<div class="fm-tree-skeleton-icon"></div>' +
						'<div class="fm-tree-skeleton-bar" style="width: 70px;"></div>' +
					'</div>' +
				'</div>'
			);
		},

		/**
		 * Render skeleton placeholder for table
		 */
		renderTableSkeleton: function () {
			var rows = '';
			var widths = ['180px', '240px', '140px', '200px', '160px', '220px', '190px'];
			for (var i = 0; i < 7; i++) {
				var nameWidth = widths[i % widths.length];
				rows +=
					'<div class="fm-table-skeleton-row">' +
						'<div class="fm-table-skeleton-check"></div>' +
						'<div class="fm-table-skeleton-icon"></div>' +
						'<div class="fm-table-skeleton-name" style="width: ' + nameWidth + ';"></div>' +
						'<div class="fm-table-skeleton-col" style="width: 60px;"></div>' +
						'<div class="fm-table-skeleton-col" style="width: 50px;"></div>' +
						'<div class="fm-table-skeleton-col" style="width: 70px;"></div>' +
						'<div class="fm-table-skeleton-col" style="width: 90px;"></div>' +
					'</div>';
			}
			return '<div class="fm-table-skeleton fm-skeleton-pulse">' + rows + '</div>';
		},

		/**
		 * Fetch and render root-level tree folders
		 */
		loadRootTree: function () {
			var self = this;
			var $treeContent = $('#pixgoo-fm-tree-content');
			$treeContent.html(self.renderTreeSkeleton());

			this.fetchDirectory('', 1, 1000, function (err, data) {
				if (err) {
					$treeContent.html('<div class="fm-tree-loading" style="color:#ef4444;">Failed to load tree</div>');
					return;
				}

				var folders = (data.items || []).filter(function (item) {
					return item.type === 'folder';
				});

				self.treeCache[''] = folders;

				var $ul = $('<ul class="fm-tree-ul fm-fade-in"></ul>');

				// Add Root Node ("public_html")
				var $rootLi = $('<li class="fm-tree-li" data-path=""></li>');
				var $rootItem = $(
					'<div class="fm-tree-item is-selected" data-path="">' +
					'<span class="fm-tree-toggle dashicons dashicons-arrow-down-alt2"></span>' +
					'<span class="fm-tree-icon dashicons dashicons-category"></span>' +
					'<span class="fm-tree-label">' + (window.pixgooFmData.root_label || 'public_html') + '</span>' +
					'</div>'
				);
				$rootLi.append($rootItem);

				var $childrenUl = $('<ul class="fm-tree-children is-expanded"></ul>');
				folders.forEach(function (folder) {
					$childrenUl.append(self.createTreeNodeElement(folder));
				});

				$rootLi.append($childrenUl);
				$ul.append($rootLi);
				$treeContent.html('').append($ul);
			});
		},

		/**
		 * Create HTML element for a single folder tree node
		 */
		createTreeNodeElement: function (folder) {
			var $li = $('<li class="fm-tree-li" data-path="' + folder.path + '"></li>');
			var $item = $(
				'<div class="fm-tree-item" data-path="' + folder.path + '">' +
				'<span class="fm-tree-toggle dashicons dashicons-arrow-right-alt2"></span>' +
				'<span class="fm-tree-icon dashicons dashicons-portfolio"></span>' +
				'<span class="fm-tree-label">' + this.escapeHtml(folder.name) + '</span>' +
				'</div>'
			);

			$li.append($item);
			return $li;
		},

		/**
		 * Expand or Collapse a folder node in the tree
		 */
		toggleTreeNode: function ($node) {
			var self = this;
			var path = $node.data('path');
			var $item = $node.children('.fm-tree-item');
			var $arrow = $item.find('.fm-tree-toggle');
			var $childrenContainer = $node.children('.fm-tree-children');

			// If already rendered & expanded, collapse it
			if ($childrenContainer.length && $childrenContainer.hasClass('is-expanded')) {
				$childrenContainer.removeClass('is-expanded').hide();
				$arrow.removeClass('dashicons-arrow-down-alt2').addClass('dashicons-arrow-right-alt2');
				return;
			}

			// If already rendered but collapsed, expand it
			if ($childrenContainer.length && $childrenContainer.children().length > 0) {
				$childrenContainer.addClass('is-expanded').show();
				$arrow.removeClass('dashicons-arrow-right-alt2').addClass('dashicons-arrow-down-alt2');
				return;
			}

			// If cached in memory, render immediately without AJAX
			if (this.treeCache[path]) {
				this.renderChildrenBranch($node, this.treeCache[path]);
				return;
			}

			// Lazy-load via AJAX
			$arrow.removeClass('dashicons-arrow-right-alt2').addClass('dashicons-update spin');

			this.fetchDirectory(path, 1, 1000, function (err, data) {
				$arrow.removeClass('dashicons-update spin');

				if (err) {
					$arrow.addClass('dashicons-arrow-right-alt2');
					return;
				}

				var folders = (data.items || []).filter(function (item) {
					return item.type === 'folder';
				});

				self.treeCache[path] = folders;
				self.renderChildrenBranch($node, folders);
			});
		},

		/**
		 * Render child folder nodes under target tree node
		 */
		renderChildrenBranch: function ($node, folders) {
			var self = this;
			var $arrow = $node.children('.fm-tree-item').find('.fm-tree-toggle');
			var $childrenUl = $node.children('.fm-tree-children');

			if (!$childrenUl.length) {
				$childrenUl = $('<ul class="fm-tree-children"></ul>');
				$node.append($childrenUl);
			}

			$childrenUl.empty();

			if (folders.length === 0) {
				$childrenUl.append('<li class="fm-tree-loading" style="font-style:italic;">(Empty)</li>');
			} else {
				folders.forEach(function (folder) {
					$childrenUl.append(self.createTreeNodeElement(folder));
				});
			}

			$childrenUl.addClass('is-expanded').show();
			$arrow.removeClass('dashicons-arrow-right-alt2').addClass('dashicons-arrow-down-alt2');
		},

		/**
		 * Select tree node, update active styling & view folder contents
		 */
		selectTreeNode: function (path, isHistoryNav) {
			path = path || '';
			$('.fm-tree-item').removeClass('is-selected');

			var $selectedItem = $('.fm-tree-item[data-path="' + path + '"]');

			// If not immediately found in tree DOM (e.g. collapsed branch), expand ancestor nodes down to target
			if (!$selectedItem.length && path) {
				var segments = path.split('/');
				var currAccum = '';
				for (var i = 0; i < segments.length; i++) {
					currAccum = currAccum ? currAccum + '/' + segments[i] : segments[i];
					var $ancestorLi = $('.fm-tree-li[data-path="' + currAccum + '"]');
					if ($ancestorLi.length) {
						var $children = $ancestorLi.children('.fm-tree-children');
						if ($children.length && !$children.hasClass('is-expanded')) {
							$children.addClass('is-expanded').show();
							$ancestorLi.children('.fm-tree-item').find('.fm-tree-toggle')
								.removeClass('dashicons-arrow-right-alt2')
								.addClass('dashicons-arrow-down-alt2');
						}
					}
				}
				$selectedItem = $('.fm-tree-item[data-path="' + path + '"]');
			}

			if ($selectedItem.length) {
				$selectedItem.addClass('is-selected');
				if ($selectedItem[0] && $selectedItem[0].scrollIntoView) {
					$selectedItem[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
				}
			}

			this.currentPath = path;
			if (!isHistoryNav) {
				this.pushHistory(path);
			} else {
				this.updateToolbarButtons();
			}
			this.renderBreadcrumbs(path);
			this.loadDirectory(path, 1);
		},

		/**
		 * Push folder path to navigation history stack
		 */
		pushHistory: function (path) {
			if (this.historyStack[this.historyIndex] === path) {
				this.updateToolbarButtons();
				return;
			}
			this.historyStack = this.historyStack.slice(0, this.historyIndex + 1);
			this.historyStack.push(path);
			this.historyIndex = this.historyStack.length - 1;
			this.updateToolbarButtons();
		},

		/**
		 * Navigate history back (-1) or forward (+1)
		 */
		navigateHistory: function (dir) {
			var targetIdx = this.historyIndex + dir;
			if (targetIdx >= 0 && targetIdx < this.historyStack.length) {
				this.historyIndex = targetIdx;
				var targetPath = this.historyStack[this.historyIndex];
				this.selectTreeNode(targetPath, true);
			}
		},

		/**
		 * Navigate up to parent directory
		 */
		navigateUp: function () {
			if (!this.currentPath) return;
			var cleanPath = this.currentPath.replace(/\/+$/, '');
			if (!cleanPath) return;
			var lastSlash = cleanPath.lastIndexOf('/');
			var parentPath = lastSlash !== -1 ? cleanPath.substring(0, lastSlash) : '';
			this.selectTreeNode(parentPath);
		},

		/**
		 * Fetch directory listing from server
		 */
		fetchDirectory: function (path, page, perPage, callback) {
			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: 'pixgoo_fm_list_dir',
					path: path,
					page: page || 1,
					per_page: perPage || 200,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success) {
						callback(null, res.data);
					} else {
						callback((res && res.data && res.data.message) ? res.data.message : 'Error listing directory');
					}
				},
				error: function (xhr) {
					var msg = 'AJAX Error';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						msg = xhr.responseJSON.data.message;
					}
					callback(msg);
				}
			});
		},

		/**
		 * Load directory items into right-hand workspace table (with short-lived cache support)
		 */
		loadDirectory: function (path, page, targetFile, forceRefresh) {
			var self = this;
			var $tableContainer = $('#pixgoo-fm-table');

			page = page || 1;
			this.currentPage = page;
			var perPage = this.perPage || 200;
			var cacheKey = (path || '') + '|p:' + page + '|n:' + perPage;

			if (targetFile) {
				self.pendingHighlightPath = targetFile;
			}

			// Check directory table cache (30-second TTL) if not forcing refresh or navigating to target item
			if (!forceRefresh && !targetFile && this.dirTableCache[cacheKey]) {
				var cached = this.dirTableCache[cacheKey];
				if (Date.now() - cached.timestamp < 30000) {
					self.processDirectoryData(cached.data, path, page, targetFile);
					return;
				}
			}

			$tableContainer.html(self.renderTableSkeleton());
			this.selectedPaths = [];
			this.lastSelectedIndex = -1;
			this.updateToolbarButtons();
			this.fetchCurrentFolderPermission(path);

			this.fetchDirectory(path, page, perPage, function (err, data) {
				if (err) {
					$tableContainer.html('<div class="fm-empty-state" style="color:#ef4444;">' + self.escapeHtml(err) + '</div>');
					self.renderPaginationBar(0);
					return;
				}

				// Store fetched response in directory table cache
				self.dirTableCache[cacheKey] = {
					timestamp: Date.now(),
					data: data
				};

				self.processDirectoryData(data, path, page, targetFile);
			});
		},

		/**
		 * Process and render directory data into workspace table or icon grid
		 */
		processDirectoryData: function (data, path, page, targetFile) {
			var self = this;
			this.tableItems = data.items || [];
			this.totalItems = data.total || self.tableItems.length;
			this.totalPages = data.total_pages || Math.ceil(self.totalItems / self.perPage) || 1;
			this.isLoadingMore = false;
			this.currentDirInfo = {
				path: data.path || path,
				mtime: data.mtime,
				permissions: data.permissions
			};

			var foundOnCurrentPage = false;
			if (targetFile && self.tableItems.length) {
				foundOnCurrentPage = self.tableItems.some(function (it) { return it.path === targetFile; });
			}

			if (targetFile && !foundOnCurrentPage && self.totalPages > 1 && page < self.totalPages) {
				self.loadDirectory(path, page + 1, targetFile);
				return;
			}

			if (self.viewMode === 'icons') {
				self.renderIconGrid(self.tableItems);
			} else {
				self.renderTable(self.tableItems);
			}

			self.initInfiniteScroll();

			if (self.tableItems.length >= self.totalItems) {
				self.renderEndFolderNotice();
			}

			// Non-blocking asynchronous lazy loading for missing image thumbnails
			self.lazyLoadThumbnails(self.tableItems);
		},

		/**
		 * Non-blocking async batch fetch for missing image thumbnails (processes all missing items in paced batches of 30)
		 */
		lazyLoadThumbnails: function (items) {
			var self = this;
			if (!items || !items.length) return;

			var missingThumbPaths = [];
			items.forEach(function (it) {
				if (it.type === 'file' && it.is_image && !it.thumbnail_url && (it.extension || '').toLowerCase() !== 'svg') {
					missingThumbPaths.push(it.path);
				}
			});

			if (!missingThumbPaths.length) return;

			var processBatch = function (paths) {
				if (!paths || !paths.length) return;

				var chunk = paths.slice(0, 30);
				var remaining = paths.slice(30);

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_get_thumbnails_batch',
						paths: chunk,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (res && res.success && res.data && res.data.thumbnails) {
							res.data.thumbnails.forEach(function (thumb) {
								var item = self.tableItems.find(function (it) { return it.path === thumb.path; });
								if (item) {
									item.thumbnail_url = thumb.thumbnail_url;
									item.has_thumb = true;
								}

								var escapedPath = self.escapeHtml(thumb.path);
								var $rowImg = $('#pixgoo-fm-table tr[data-path="' + escapedPath + '"] img, .fm-grid-item[data-path="' + escapedPath + '"] img');
								if ($rowImg.length) {
									$rowImg.attr('src', thumb.thumbnail_url);
								} else if (item) {
									var $rowCell = $('#pixgoo-fm-table tr[data-path="' + escapedPath + '"] .file-name-cell, .fm-grid-item[data-path="' + escapedPath + '"] .fm-grid-icon');
									if ($rowCell.length) {
										$rowCell.html(self.getFileVisualMediaHtml(item, self.viewMode === 'icons' ? 'grid' : 'list'));
									}
								}
							});

							// Update cached directory table data
							var cacheKey = (self.currentPath || '') + '|p:' + self.currentPage + '|n:' + (self.perPage || 200);
							if (self.dirTableCache[cacheKey]) {
								self.dirTableCache[cacheKey].data.items = self.tableItems;
							}
						}

						// If there are more missing thumbnails on the page, process the next batch after 400ms delay
						if (remaining.length) {
							setTimeout(function () {
								processBatch(remaining);
							}, 400);
						}
					},
					error: function () {
						// On error, continue processing remaining batches after a 1000ms pause
						if (remaining.length) {
							setTimeout(function () {
								processBatch(remaining);
							}, 1000);
						}
					}
				});
			};

			processBatch(missingThumbPaths);
		},

		/**
		 * Build table row HTML string for a single item (DRY helper)
		 */
		renderTableRowHtml: function (item, idx) {
			var self = this;
			var visualMediaHtml = self.getFileVisualMediaHtml(item, 'list');
			var isLocked = self.isExtensionLocked(item.name || item.path);
			var lockBadge = isLocked ? '<span class="fm-lock-badge" title="This file type is protected and cannot be edited." style="display:inline-flex;align-items:center;margin-left:5px;color:#d63638;vertical-align:middle;"><span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;line-height:14px;"></span></span>' : '';
			var protectedBadge = item.is_protected ? '<span class="badge-protected">PROTECTED</span>' : '';
			var editableBadge = item.is_editable ? '<span class="badge-editable">EDITABLE</span>' : '';
			var isSelected = self.isPathSelected(item.path);

			var sizeHtml = '-';
			if (item.type === 'folder') {
				if (self.isOpForbidden('info')) {
					sizeHtml = '-';
				} else if (self.folderSizeCache[item.path]) {
					sizeHtml = self.escapeHtml(self.folderSizeCache[item.path].size_formatted);
				} else if (item.size_formatted && item.size_formatted !== '-') {
					sizeHtml = self.escapeHtml(item.size_formatted);
				} else {
					sizeHtml = '<button type="button" class="btn-calc-size" data-path="' + self.escapeHtml(item.path) + '">Calculate</button>';
				}
			} else {
				sizeHtml = self.escapeHtml(item.size_formatted || '0 B');
			}

			var kindText = item.type === 'folder' ? 'Folder' : (item.extension ? item.extension.toUpperCase() + ' File' : 'File');

			return '<tr class="' + (isSelected ? 'is-selected' : '') + '" data-path="' + self.escapeHtml(item.path) + '" data-type="' + item.type + '" data-idx="' + idx + '" draggable="' + (self.isOpForbidden('cut') ? 'false' : 'true') + '">' +
				'<td style="text-align: center;"><input type="checkbox" class="fm-select-checkbox" data-path="' + self.escapeHtml(item.path) + '" data-type="' + item.type + '" ' + (isSelected ? 'checked' : '') + ' /></td>' +
				'<td>' +
				'<div class="file-name-cell" data-path="' + self.escapeHtml(item.path) + '" data-type="' + item.type + '">' +
				visualMediaHtml +
				'<div class="fm-file-info-col">' +
				'<div class="fm-file-title-wrap"><span>' + self.escapeHtml(item.name) + '</span>' + lockBadge + protectedBadge + editableBadge + '</div>' +
				(self.isSearching ? ('<div class="fm-search-result-path" title="Containing folder: ' + self.escapeHtml(item.parent_path || (item.path.indexOf('/') !== -1 ? item.path.substring(0, item.path.lastIndexOf('/')) : (window.pixgooFmData.root_label || 'root'))) + '"><span class="dashicons dashicons-category"></span> ' + self.escapeHtml(item.parent_path || (item.path.indexOf('/') !== -1 ? item.path.substring(0, item.path.lastIndexOf('/')) : (window.pixgooFmData.root_label || 'root'))) + '</div>') : '') +
				'</div>' +
				'</div>' +
				'</td>' +
				'<td>' + self.escapeHtml(kindText) + '</td>' +
				'<td class="size-cell" data-path="' + self.escapeHtml(item.path) + '">' + sizeHtml + '</td>' +
				'<td><span class="fm-perm-chip"><code>' + self.escapeHtml(item.permissions) + '</code></span></td>' +
				'<td>' + self.formatDate(item.modified) + '</td>' +
				'</tr>';
		},

		/**
		 * Build grid item HTML string for a single item (DRY helper)
		 */
		renderGridItemHtml: function (item, idx) {
			var self = this;
			var visualMediaHtml = self.getFileVisualMediaHtml(item, 'grid');
			var isLocked = self.isExtensionLocked(item.name || item.path);
			var lockGridBadge = isLocked ? '<span class="fm-grid-lock-badge" title="This file type is protected and cannot be edited." style="position:absolute;top:4px;right:4px;color:#d63638;background:rgba(255,255,255,0.9);border-radius:50%;padding:2px;display:flex;align-items:center;box-shadow:0 1px 3px rgba(0,0,0,0.15);"><span class="dashicons dashicons-lock" style="font-size:14px;width:14px;height:14px;line-height:14px;"></span></span>' : '';
			var isSelected = self.isPathSelected(item.path);
			var sizeText = item.type === 'folder' ? 'Folder' : (item.size_formatted || '');

			var locationGridHtml = '';
			if (self.isSearching) {
				var parentFolder = item.parent_path || (item.path.indexOf('/') !== -1 ? item.path.substring(0, item.path.lastIndexOf('/')) : (window.pixgooFmData.root_label || 'root'));
				locationGridHtml = '<div class="fm-grid-location" title="In folder: ' + self.escapeHtml(parentFolder) + '">' + self.escapeHtml(parentFolder) + '</div>';
			}

			return '<div class="fm-grid-item ' + (isSelected ? 'selected' : '') + '" data-path="' + self.escapeHtml(item.path) + '" data-type="' + item.type + '" data-idx="' + idx + '">' +
				'<div class="fm-grid-icon" style="position:relative;">' + visualMediaHtml + lockGridBadge + '</div>' +
				'<div class="fm-grid-name" title="' + self.escapeHtml(item.name) + '">' + self.escapeHtml(item.name) + '</div>' +
				locationGridHtml +
				'<div class="fm-grid-size">' + self.escapeHtml(sizeText) + '</div>' +
				'</div>';
		},

		/**
		 * Initialize infinite scrolling listener on #pixgoo-fm-table container
		 */
		initInfiniteScroll: function () {
			var self = this;
			var $container = $('#pixgoo-fm-table');
			if (!$container.length) return;

			$container.off('scroll.fmInfinite');
			$container.on('scroll.fmInfinite', function () {
				if (self.scrollDebounceTimer) {
					clearTimeout(self.scrollDebounceTimer);
				}

				self.scrollDebounceTimer = setTimeout(function () {
					var scrollTop = $container.scrollTop();
					var containerHeight = $container.innerHeight();
					var scrollHeight = $container[0].scrollHeight;

					// Scroll DOWN trigger
					if (scrollTop + containerHeight >= scrollHeight - 250) {
						if (!self.isLoadingMore && self.tableItems && self.tableItems.length < self.totalItems) {
							self.loadNextPage();
						}
					}

					// Scroll UP trigger (re-insert trimmed top items)
					if (scrollTop < 300 && typeof self.renderedStartIndex === 'number' && self.renderedStartIndex > 0 && !self.isReinsertingTop) {
						self.reinsertTopRows();
					}
				}, 150);
			});
		},

		/**
		 * Re-insert top trimmed items when user scrolls back up near the top of rendered DOM
		 */
		reinsertTopRows: function () {
			if (typeof this.renderedStartIndex !== 'number' || this.renderedStartIndex <= 0) return;
			this.isReinsertingTop = true;

			var self = this;
			var $container = $('#pixgoo-fm-table');
			var batchSize = 200;
			var newStartIndex = Math.max(0, this.renderedStartIndex - batchSize);
			var itemsToPrepend = this.displayedItems.slice(newStartIndex, this.renderedStartIndex);

			if (!itemsToPrepend.length) {
				this.isReinsertingTop = false;
				return;
			}

			var oldScrollHeight = $container[0].scrollHeight;
			var oldScrollTop = $container.scrollTop();

			if (this.viewMode === 'icons') {
				var $grid = $container.find('.pixgoo-fm-icon-grid');
				if ($grid.length) {
					var gridHtml = '';
					itemsToPrepend.forEach(function (item, offset) {
						gridHtml += self.renderGridItemHtml(item, newStartIndex + offset);
					});
					var $newElements = $(gridHtml);
					$grid.prepend($newElements);
					$newElements.on('click', function (e) {
						var idx = parseInt($(this).data('idx'), 10);
						self.handleRowClick(idx, e);
					});
				}
			} else {
				var $tbody = $container.find('tbody');
				if ($tbody.length) {
					var tableHtml = '';
					itemsToPrepend.forEach(function (item, offset) {
						tableHtml += self.renderTableRowHtml(item, newStartIndex + offset);
					});
					$tbody.prepend(tableHtml);
				}
			}

			this.renderedStartIndex = newStartIndex;

			// Seamless scroll compensation to prevent visual jumping
			var newScrollHeight = $container[0].scrollHeight;
			$container.scrollTop(oldScrollTop + (newScrollHeight - oldScrollHeight));

			// Trim excess bottom elements if live DOM exceeds window (e.g. 1000)
			var maxDOMRows = 1000;
			if (this.viewMode === 'icons') {
				var $gridItems = $container.find('.fm-grid-item');
				if ($gridItems.length > maxDOMRows) {
					var excessG = $gridItems.length - maxDOMRows;
					$gridItems.slice(-excessG).remove();
					this.renderedEndIndex -= excessG;
				}
			} else {
				var $rows = $container.find('tbody tr').not('.fm-infinite-status-row, .fm-infinite-end-row');
				if ($rows.length > maxDOMRows) {
					var excessR = $rows.length - maxDOMRows;
					$rows.slice(-excessR).remove();
					this.renderedEndIndex -= excessR;
				}
			}

			this.isReinsertingTop = false;
		},

		/**
		 * Fetch and append the next page of items for infinite scroll
		 */
		loadNextPage: function () {
			var self = this;
			if (this.isLoadingMore) return;
			if (this.tableItems && this.tableItems.length >= this.totalItems) return;

			this.isLoadingMore = true;

			var $container = $('#pixgoo-fm-table');
			$container.find('.fm-infinite-status-row, .fm-infinite-status-grid').remove();

			var loadingMsg = '<span class="dashicons dashicons-update fm-spin"></span> Loading more items...';
			var $tbody = $container.find('tbody');
			var $grid = $container.find('.pixgoo-fm-icon-grid');

			if ($tbody.length) {
				$tbody.append('<tr class="fm-infinite-status-row"><td colspan="6" style="text-align:center; padding: 12px; color: #94a3b8; font-size: 12px;">' + loadingMsg + '</td></tr>');
			} else if ($grid.length) {
				$grid.append('<div class="fm-infinite-status-grid" style="grid-column: 1 / -1; text-align:center; padding: 16px; color: #94a3b8; font-size: 12px;">' + loadingMsg + '</div>');
			}

			var nextPage = this.currentPage + 1;

			this.fetchDirectory(this.currentPath, nextPage, this.perPage, function (err, data) {
				$container.find('.fm-infinite-status-row, .fm-infinite-status-grid').remove();
				self.isLoadingMore = false;

				if (err || !data || !Array.isArray(data.items) || !data.items.length) {
					return;
				}

				self.currentPage = nextPage;
				var newItems = data.items;

				self.tableItems = self.tableItems.concat(newItems);
				self.totalItems = data.total || self.tableItems.length;
				self.totalPages = data.total_pages || Math.ceil(self.totalItems / self.perPage) || 1;

				if (self.viewMode === 'icons') {
					self.appendItemsToIconGrid(newItems);
				} else {
					self.appendItemsToTable(newItems);
				}

				self.trimDOMRowsIfNeeded();
				self.renderPaginationBar();

				if (self.tableItems.length >= self.totalItems) {
					self.renderEndFolderNotice();
				}
			});
		},

		/**
		 * Append new table rows to DOM for infinite scroll
		 */
		appendItemsToTable: function (newItems) {
			var self = this;
			var $tbody = $('#pixgoo-fm-table tbody');
			if (!$tbody.length) return;

			var startIdx = this.displayedItems ? this.displayedItems.length : 0;
			if (!this.displayedItems) this.displayedItems = [];

			var html = '';
			newItems.forEach(function (item, offset) {
				var idx = startIdx + offset;
				self.displayedItems.push(item);
				html += self.renderTableRowHtml(item, idx);
			});

			$tbody.append(html);
			this.renderedEndIndex = this.displayedItems.length - 1;
		},

		/**
		 * Append new icon grid elements to DOM for infinite scroll
		 */
		appendItemsToIconGrid: function (newItems) {
			var self = this;
			var $grid = $('#pixgoo-fm-table .pixgoo-fm-icon-grid');
			if (!$grid.length) return;

			var startIdx = this.displayedItems ? this.displayedItems.length : 0;
			if (!this.displayedItems) this.displayedItems = [];

			var html = '';
			newItems.forEach(function (item, offset) {
				var idx = startIdx + offset;
				self.displayedItems.push(item);
				html += self.renderGridItemHtml(item, idx);
			});

			$grid.append(html);
			this.renderedEndIndex = this.displayedItems.length - 1;
		},

		/**
		 * Cap DOM node count at 800 live elements to preserve UI performance
		 */
		trimDOMRowsIfNeeded: function () {
			var maxDOMRows = 800;
			if (typeof this.renderedStartIndex !== 'number') {
				this.renderedStartIndex = 0;
			}

			if (this.viewMode === 'icons') {
				var $grid = $('#pixgoo-fm-table .pixgoo-fm-icon-grid');
				var $items = $grid.find('.fm-grid-item');
				if ($items.length > maxDOMRows) {
					var excessGrid = $items.length - maxDOMRows;
					$items.slice(0, excessGrid).remove();
					this.renderedStartIndex += excessGrid;
				}
			} else {
				var $tbody = $('#pixgoo-fm-table tbody');
				var $rows = $tbody.find('tr').not('.fm-infinite-status-row, .fm-infinite-end-row');
				if ($rows.length > maxDOMRows) {
					var excessTable = $rows.length - maxDOMRows;
					$rows.slice(0, excessTable).remove();
					this.renderedStartIndex += excessTable;
				}
			}
		},

		/**
		 * Render end of folder notice when all items are loaded
		 */
		renderEndFolderNotice: function () {
			var $container = $('#pixgoo-fm-table');
			$container.find('.fm-infinite-end-row, .fm-infinite-end-grid').remove();

			var endMsg = '<span class="dashicons dashicons-yes-alt" style="color:#10b981; font-size:13px; vertical-align:middle; margin-right:4px;"></span> End of folder — ' + this.totalItems + ' total items loaded';

			var $tbody = $container.find('tbody');
			var $grid = $container.find('.pixgoo-fm-icon-grid');

			if ($tbody.length) {
				$tbody.append('<tr class="fm-infinite-end-row"><td colspan="6" style="text-align:center; padding: 12px; color: #64748b; font-size: 11px;">' + endMsg + '</td></tr>');
			} else if ($grid.length) {
				$grid.append('<div class="fm-infinite-end-grid" style="grid-column: 1 / -1; text-align:center; padding: 16px; color: #64748b; font-size: 11px;">' + endMsg + '</div>');
			}
		},

		/**
		 * Sort items array client-side based on current sort settings
		 */
		sortItems: function (items) {
			var self = this;
			var col = this.sortColumn;
			var order = this.sortOrder === 'asc' ? 1 : -1;

			return items.slice().sort(function (a, b) {
				// Group folders first unless sorting by kind/type
				if (col !== 'kind' && col !== 'type' && a.type !== b.type) {
					return a.type === 'folder' ? -1 : 1;
				}

				var valA, valB;
				if (col === 'name') {
					valA = (a.name || '').toLowerCase();
					valB = (b.name || '').toLowerCase();
				} else if (col === 'permissions') {
					valA = a.permissions || '';
					valB = b.permissions || '';
				} else if (col === 'modified') {
					valA = a.modified || 0;
					valB = b.modified || 0;
				} else if (col === 'size') {
					valA = a.type === 'folder' ? (self.folderSizeCache[a.path] ? self.folderSizeCache[a.path].size_bytes : -1) : (a.size_bytes || 0);
					valB = b.type === 'folder' ? (self.folderSizeCache[b.path] ? self.folderSizeCache[b.path].size_bytes : -1) : (b.size_bytes || 0);
				} else if (col === 'kind' || col === 'type') {
					valA = a.type === 'folder' ? 'folder' : (a.extension || 'file').toLowerCase();
					valB = b.type === 'folder' ? 'folder' : (b.extension || 'file').toLowerCase();
				}

				if (valA < valB) return -1 * order;
				if (valA > valB) return 1 * order;
				return 0;
			});
		},

		/**
		 * Handle column sort click
		 */
		handleSort: function (col) {
			if (this.sortColumn === col) {
				this.sortOrder = this.sortOrder === 'asc' ? 'desc' : 'asc';
			} else {
				this.sortColumn = col;
				this.sortOrder = 'asc';
			}
			this.renderTable(this.tableItems);
		},

		/**
		 * Render workspace table HTML
		 */
		renderTable: function (items) {
			var self = this;
			var $container = $('#pixgoo-fm-table');

			if (!items || items.length === 0) {
				$container.html('<div class="fm-empty-state"><span class="dashicons dashicons-format-image"></span> This folder is empty.</div>');
				this.renderPaginationBar(0);
				return;
			}

			var sorted = this.sortItems(items);
			this.displayedItems = sorted;
			this.renderedStartIndex = 0;
			this.renderedEndIndex = sorted.length - 1;

			var getSortIcon = function (col) {
				if (self.sortColumn !== col) return '';
				var icon = self.sortOrder === 'asc' ? 'dashicons-arrow-up-alt2' : 'dashicons-arrow-down-alt2';
				return '<span class="dashicons ' + icon + ' sort-icon"></span>';
			};

			var getSortPageNotice = function (col) {
				if (col !== 'name' && self.sortColumn === col && self.totalPages > 1) {
					var count = items ? items.length : 200;
					return ' <span class="fm-sort-page-notice" title="Sorting applies to the current page only (' + count + ' of ' + self.totalItems + ' items). Navigate pages to see more."><span class="dashicons dashicons-info"></span></span>';
				}
				return '';
			};

			var html = '<table class="pixgoo-fm-table fm-fade-in">' +
				'<thead>' +
				'<tr>' +
				'<th style="width: 32px; text-align: center;"><input type="checkbox" id="fm-select-all" /></th>' +
				'<th class="sortable-col" data-col="name">Name' + getSortIcon('name') + '</th>' +
				'<th class="sortable-col" data-col="kind">Kind' + getSortIcon('kind') + getSortPageNotice('kind') + '</th>' +
				'<th class="sortable-col" data-col="size">Size' + getSortIcon('size') + getSortPageNotice('size') + '</th>' +
				'<th class="sortable-col" data-col="permissions">Permissions' + getSortIcon('permissions') + getSortPageNotice('permissions') + '</th>' +
				'<th class="sortable-col" data-col="modified">Modified' + getSortIcon('modified') + getSortPageNotice('modified') + '</th>' +
				'</tr>' +
				'</thead>' +
				'<tbody>';

			sorted.forEach(function (item, idx) {
				html += self.renderTableRowHtml(item, idx);
			});

			html += '</tbody></table>';
			$container.html(html);

			this.renderPaginationBar(sorted.length);

			if (this.autoCalcFolderSize) {
				this.autoCalculateVisibleFolderSizes();
			}

			if (this.pendingHighlightPath) {
				var targetHighlight = this.pendingHighlightPath;
				this.pendingHighlightPath = null;
				setTimeout(function () {
					var $row = $('#pixgoo-fm-table tbody tr[data-path="' + self.escapeHtml(targetHighlight) + '"]');
					if ($row.length) {
						self.selectedPaths = [{ path: targetHighlight, type: 'file' }];
						self.updateRowSelectionStyles();
						self.updateToolbarButtons();
						if ($row[0].scrollIntoView) {
							$row[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
						}
						$row.addClass('fm-row-highlight');
						setTimeout(function () {
							$row.removeClass('fm-row-highlight');
						}, 2500);
					}
				}, 120);
			}
		},

		/**
		 * Render bottom pagination controls bar
		 */
		renderPaginationBar: function () {
			var $bar = $('#pixgoo-fm-pagination-bar');
			if (!$bar.length) {
				$bar = $('<div id="pixgoo-fm-pagination-bar" class="pixgoo-fm-pagination"></div>');
				$('#pixgoo-fm-table').after($bar);
			}

			var start = (this.currentPage - 1) * this.perPage + 1;
			var end = Math.min(this.currentPage * this.perPage, this.totalItems);
			if (this.totalItems === 0) { start = 0; end = 0; }

			var pageSortBadge = '';
			if (this.totalPages > 1 && this.sortColumn !== 'name') {
				var count = this.tableItems ? this.tableItems.length : 200;
				pageSortBadge = ' <span class="fm-page-sort-badge" title="Sorting applies to the current page only (' + count + ' of ' + this.totalItems + ' items). Navigate pages to see more."><span class="dashicons dashicons-info"></span> Page-only sort (' + this.escapeHtml(this.sortColumn) + ')</span>';
			}

			var html = '<div class="fm-pagination-info">' +
				'<span>Showing ' + start + '–' + end + ' of ' + this.totalItems + ' items</span>' +
				pageSortBadge +
				'<label class="fm-size-toggle-wrap">' +
				'<input type="checkbox" id="fm-calc-size-toggle" ' + (this.autoCalcFolderSize ? 'checked' : '') + ' />' +
				'Calculate folder sizes' +
				'</label>' +
				'</div>' +
				'<div class="fm-pagination-controls">' +
				'<span class="fm-page-indicator-pill">Page <strong>' + this.currentPage + '</strong> of <strong>' + this.totalPages + '</strong></span>' +
				'<button type="button" class="fm-page-btn" data-page="1" ' + (this.currentPage <= 1 ? 'disabled' : '') + '>First</button>' +
				'<button type="button" class="fm-page-btn" data-page="' + (this.currentPage - 1) + '" ' + (this.currentPage <= 1 ? 'disabled' : '') + '>Prev</button>' +
				'<button type="button" class="fm-page-btn" data-page="' + (this.currentPage + 1) + '" ' + (this.currentPage >= this.totalPages ? 'disabled' : '') + '>Next</button>' +
				'<button type="button" class="fm-page-btn" data-page="' + this.totalPages + '" ' + (this.currentPage >= this.totalPages ? 'disabled' : '') + '>Last</button>' +
				'</div>';

			$bar.html(html);
		},

		/**
		 * Handle table row click (support single click, Ctrl/Cmd click, Shift range selection)
		 */
		handleRowClick: function (index, e) {
			if (index < 0 || !this.displayedItems || !this.displayedItems[index]) return;

			var item = this.displayedItems[index];

			if (e.shiftKey && this.lastSelectedIndex !== -1) {
				var start = Math.min(this.lastSelectedIndex, index);
				var end = Math.max(this.lastSelectedIndex, index);

				if (!e.ctrlKey && !e.metaKey) {
					this.selectedPaths = [];
				}

				for (var i = start; i <= end; i++) {
					var targetItem = this.displayedItems[i];
					if (!this.isPathSelected(targetItem.path)) {
						this.selectedPaths.push({ path: targetItem.path, type: targetItem.type });
					}
				}
			} else if (e.ctrlKey || e.metaKey) {
				if (this.isPathSelected(item.path)) {
					this.selectedPaths = this.selectedPaths.filter(function (s) { return s.path !== item.path; });
				} else {
					this.selectedPaths.push({ path: item.path, type: item.type });
				}
				this.lastSelectedIndex = index;
			} else {
				this.selectedPaths = [{ path: item.path, type: item.type }];
				this.lastSelectedIndex = index;
			}

			this.updateRowSelectionStyles();
			this.updateToolbarButtons();
		},

		/**
		 * Check if a path is currently selected
		 */
		isPathSelected: function (path) {
			return this.selectedPaths.some(function (s) { return s.path === path; });
		},

		/**
		 * Synchronize row classes and checkboxes with selectedPaths array
		 */
		updateRowSelectionStyles: function () {
			var self = this;
			$('#pixgoo-fm-table tbody tr').each(function () {
				var path = $(this).data('path');
				var isSelected = self.isPathSelected(path);
				$(this).toggleClass('is-selected', isSelected);
				$(this).find('.fm-select-checkbox').prop('checked', isSelected);
			});

			$('.fm-grid-item').each(function () {
				var path = $(this).data('path');
				var isSelected = self.isPathSelected(path);
				$(this).toggleClass('selected', isSelected);
			});

			var totalRows = $('#pixgoo-fm-table tbody tr').length;
			var checkedRows = $('#pixgoo-fm-table .fm-select-checkbox:checked').length;
			$('#fm-select-all').prop('checked', totalRows > 0 && totalRows === checkedRows);
		},

		/**
		 * Toggle selection of all items (select all or deselect all if all already selected)
		 */
		handleSelectAll: function () {
			var self = this;
			var items = (this.displayedItems && this.displayedItems.length) ? this.displayedItems : (this.tableItems || []);
			if (!items.length) return;

			var allSelected = items.every(function (item) { return self.isPathSelected(item.path); });
			if (allSelected) {
				this.selectedPaths = [];
			} else {
				this.selectedPaths = items.map(function (item) {
					return { path: item.path, type: item.type || 'file' };
				});
			}
			this.updateRowSelectionStyles();
			this.updateToolbarButtons();
		},

		/**
		 * Invert current selection of items
		 */
		invertSelection: function () {
			var self = this;
			var newSelectedPaths = [];
			var items = (this.displayedItems && this.displayedItems.length) ? this.displayedItems : (this.tableItems || []);

			items.forEach(function (item) {
				if (item && item.path && !self.isPathSelected(item.path)) {
					newSelectedPaths.push({ path: item.path, type: item.type || 'file' });
				}
			});

			this.selectedPaths = newSelectedPaths;
			this.updateRowSelectionStyles();
			this.updateToolbarButtons();
		},

		/**
		 * Read-Only Viewer for files (view content without edit/save capability)
		 */
		handleViewReadOnly: function (path) {
			if (!path && this.selectedPaths && this.selectedPaths.length === 1) {
				path = this.selectedPaths[0].path;
			}
			if (!path) {
				this.showToast('Select a file to view.', 'info');
				return;
			}

			var category = this.getFileCategory(path);

			if (category === 'text') {
				this.openFileEditor(path, true);
			} else if (category === 'image') {
				this.openImageLightbox(path);
			} else if (category === 'pdf' || category === 'video' || category === 'audio') {
				this.openMediaLightbox(path, category);
			} else {
				this.handleQuickLookPreview();
			}
		},
		/**
		 * Clean up stray/adjacent separators and empty group labels from context menu HTML
		 */
		cleanContextMenuHtml: function (html) {
			if (!html) return '';
			var $wrap = $('<div>').html(html);

			// Remove group labels that have no items before the next group label or divider or end
			$wrap.find('.fm-cm-group-label').each(function () {
				var $next = $(this).next();
				if (!$next.length || $next.hasClass('fm-cm-divider') || $next.hasClass('fm-cm-group-label')) {
					$(this).remove();
				}
			});

			// Remove adjacent/duplicate dividers
			$wrap.find('.fm-cm-divider').each(function () {
				var $prev = $(this).prev();
				if (!$prev.length || $prev.hasClass('fm-cm-divider') || $prev.hasClass('fm-cm-group-label')) {
					$(this).remove();
				}
			});

			// Remove trailing dividers or labels
			while ($wrap.children().length && ($wrap.children().last().hasClass('fm-cm-divider') || $wrap.children().last().hasClass('fm-cm-group-label'))) {
				$wrap.children().last().remove();
			}

			// Remove leading dividers
			while ($wrap.children().length && $wrap.children().first().hasClass('fm-cm-divider')) {
				$wrap.children().first().remove();
			}

			if ($wrap.find('.fm-cm-item').length === 0) {
				return '';
			}

			return $wrap.html();
		},

		/**
		 * Display and position the context menu based on real rendered dimensions and viewport bounds
		 */
		showContextMenu: function (e, html) {
			if (this.isUiFlagOn('context_menu_disabled')) {
				$('#pixgoo-fm-context-menu').hide();
				return;
			}
			var cleanedHtml = this.cleanContextMenuHtml(html);
			var $cm = $('#pixgoo-fm-context-menu');
			if (!cleanedHtml) {
				$cm.hide();
				return;
			}
			$cm.removeClass('open-left open-up').html(cleanedHtml);

			// Permission-aware context menu item restrictions for non-admin users
			if (this.currentFolderPerm && !this.currentFolderPerm.is_admin) {
				var eff = this.currentFolderPerm.effective_level;
				var viewBlocked = ['upload', 'new-folder', 'new-file', 'rename', 'delete', 'cut', 'copy', 'paste', 'unzip', 'empty-folder', 'duplicate', 'edit', 'resize-rotate', 'archive'];
				var editBlocked = ['delete', 'empty-folder', 'unzip'];

				$cm.find('.fm-cm-item').each(function () {
					var act = $(this).data('action');
					if (eff === 'view' && viewBlocked.indexOf(act) !== -1) {
						$(this).addClass('disabled').attr('title', 'You have view-only access to this folder').css({ 'opacity': '0.45', 'cursor': 'not-allowed' });
					} else if (eff === 'edit' && editBlocked.indexOf(act) !== -1) {
						$(this).addClass('disabled').attr('title', 'You do not have permission to delete or extract in this folder').css({ 'opacity': '0.45', 'cursor': 'not-allowed' });
					}
				});
			}

			$('.fm-cm-submenu-visible').removeClass('fm-cm-submenu-visible');
			if (fmSubmenuCloseTimer) clearTimeout(fmSubmenuCloseTimer);

			// Render off-screen to accurately measure real rendered width and height
			$cm.css({
				top: '-9999px',
				left: '-9999px',
				display: 'block'
			});

			var menuW = $cm.outerWidth();
			var menuH = $cm.outerHeight();

			var posX = (e && typeof e.clientX !== 'undefined') ? e.clientX : ((e && e.pageX) ? e.pageX - $(window).scrollLeft() : 100);
			var posY = (e && typeof e.clientY !== 'undefined') ? e.clientY : ((e && e.pageY) ? e.pageY - $(window).scrollTop() : 100);

			var winW = $(window).width();
			var winH = $(window).height();

			var topPos, leftPos;
			var openUp = false;
			var openLeft = false;

			// Vertical overflow check
			if (winH - posY < menuH) {
				if (posY >= menuH) {
					topPos = posY - menuH;
					openUp = true;
				} else {
					topPos = Math.max(10, winH - menuH - 10);
				}
			} else {
				topPos = posY;
			}

			// Horizontal overflow check
			if (winW - posX < menuW) {
				if (posX >= menuW) {
					leftPos = posX - menuW;
					openLeft = true;
				} else {
					leftPos = Math.max(10, winW - menuW - 10);
				}
			} else {
				leftPos = posX;
			}

			if (openLeft) $cm.addClass('open-left');
			if (openUp) $cm.addClass('open-up');

			$cm.css({
				top: Math.max(0, topPos) + 'px',
				left: Math.max(0, leftPos) + 'px',
				display: 'block'
			});
		},

		handleContextMenu: function (e, path, index) {
			if (this.isUiFlagOn('context_menu_disabled')) {
				$('#pixgoo-fm-context-menu').hide();
				return;
			}
			var self = this;

			if (!path) {
				// Blank workspace context menu
				this.selectedPaths = [];
				this.lastSelectedIndex = -1;
				this.updateRowSelectionStyles();
				this.updateToolbarButtons();

				var currentPath = this.currentPath || 'public_html';
				var isRoot = !currentPath || currentPath === '.' || currentPath === '/' || currentPath === 'wp-content/uploads';
				var hasClipboard = this.clipboard && this.clipboard.paths && this.clipboard.paths.length > 0;

				var html = '';

				// Group 1: Navigation
				html += '<div class="fm-cm-item' + (this.historyIndex <= 0 ? ' disabled' : '') + '" data-action="back">' + fmCmIcon('back') + ' Back</div>';
				html += '<div class="fm-cm-item' + (isRoot ? ' disabled' : '') + '" data-action="nav-up">' + fmCmIcon('nav-up') + ' Go to Parent Folder</div>';
				html += '<div class="fm-cm-item" data-action="reload">' + fmCmIcon('reload') + ' Reload</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 2: Create / Upload
				html += '<div class="fm-cm-group-label">Create, Upload & Paste</div>';
				if (!this.isOpForbidden('upload')) {
					html += '<div class="fm-cm-item" data-action="upload">' + fmCmIcon('upload') + ' Upload Files</div>';
				}
				if (!this.isOpForbidden('mkdir')) {
					html += '<div class="fm-cm-item" data-action="new-folder">' + fmCmIcon('new-folder') + ' New Folder</div>';
				}
				if (!this.isOpForbidden('mkfile')) {
					html += '<div class="fm-cm-item fm-cm-has-submenu">' + fmCmIcon('new-file') + ' <span>New File</span> <span class="fm-cm-arrow">' + fmCmIcon('chevron') + '</span>';
					html += '<div class="fm-cm-submenu">';
					html += '<div class="fm-cm-item" data-action="new-file-txt">' + fmCmIcon('new-file') + ' TXT: Plain text</div>';
					html += '<div class="fm-cm-item" data-action="new-file-css">' + fmCmIcon('new-file') + ' CSS: Cascading style sheet</div>';
					html += '<div class="fm-cm-item" data-action="new-file-html">' + fmCmIcon('new-file') + ' HTML: HTML document</div>';
					html += '</div></div>';
				}
				if (hasClipboard && !this.isOpForbidden('paste')) {
					html += '<div class="fm-cm-item" data-action="paste">' + fmCmIcon('paste') + ' Paste (' + this.clipboard.paths.length + ')</div>';
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 3: Danger zone (Empty Folder)
				if (!this.isOpForbidden('delete')) {
					html += '<div class="fm-cm-item danger" data-action="empty-folder">' + fmCmIcon('empty-folder') + ' Empty the Folder</div>';
					html += '<div class="fm-cm-divider"></div>';
				}

				// Group 4: Selection
				html += '<div class="fm-cm-group-label">Selection</div>';
				html += '<div class="fm-cm-item" data-action="select-all">' + fmCmIcon('select-all') + ' Select All</div>';
				html += '<div class="fm-cm-item" data-action="invert-selection">' + fmCmIcon('invert-selection') + ' Invert Selection</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 5: Info / Utility
				html += '<div class="fm-cm-group-label">Folder Info</div>';
				html += '<div class="fm-cm-item" data-action="info">' + fmCmIcon('info') + ' Get Folder Info</div>';

				this.showContextMenu(e, html);
				return;
			}

			// File / Folder row context menu
			if (!this.isPathSelected(path)) {
				var foundItem = null;
				if (typeof index === 'number' && index >= 0 && this.displayedItems && this.displayedItems[index] && this.displayedItems[index].path === path) {
					foundItem = this.displayedItems[index];
				} else if (this.displayedItems) {
					foundItem = this.displayedItems.find(function (it) { return it.path === path; });
				} else if (this.tableItems) {
					foundItem = this.tableItems.find(function (it) { return it.path === path; });
				}

				if (foundItem) {
					this.selectedPaths = [{ path: foundItem.path, type: foundItem.type }];
				} else if (path) {
					var ext = path.indexOf('.') !== -1 ? path.split('.').pop() : '';
					this.selectedPaths = [{ path: path, type: ext ? 'file' : 'folder' }];
				}
				this.lastSelectedIndex = typeof index === 'number' ? index : -1;
				this.updateRowSelectionStyles();
				this.updateToolbarButtons();
			}

			var count = this.selectedPaths.length;
			var firstItem = this.selectedPaths[0];
			var editableExts = ['php', 'js', 'css', 'html', 'txt', 'json', 'xml', 'md', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log', 'yml', 'yaml', 'env', 'svg'];

			var html = '';

			if (count === 1 && firstItem) {
				var itemPath = firstItem.path || '';
				var itemExt = itemPath.indexOf('.') !== -1 ? itemPath.split('.').pop().toLowerCase() : '';

				// Group 1: Primary actions
				if (firstItem.type === 'folder') {
					html += '<div class="fm-cm-item" data-action="open">' + fmCmIcon('open') + ' Open Folder</div>';
					if (!this.isOpForbidden('download') && !this.isOpForbidden('archive')) {
						html += '<div class="fm-cm-item" data-action="download">' + fmCmIcon('download') + ' Download (Zip)</div>';
					}
				} else {
					html += '<div class="fm-cm-item" data-action="open">' + fmCmIcon('open') + ' Open</div>';
					html += '<div class="fm-cm-item" data-action="preview">' + fmCmIcon('preview') + ' Preview</div>';
					if (editableExts.indexOf(itemExt) !== -1) {
						html += '<div class="fm-cm-item" data-action="view">' + fmCmIcon('view') + ' View</div>';
						if (!this.isOpForbidden('edit')) {
							html += '<div class="fm-cm-item" data-action="edit">' + fmCmIcon('edit') + ' Code Editor</div>';
						}
					}
					var rasterExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
					if (!this.isOpForbidden('resize') && rasterExts.indexOf(itemExt) !== -1) {
						html += '<div class="fm-cm-item" data-action="resize-rotate">' + fmCmIcon('resize-rotate') + ' Resize & Rotate</div>';
					}
					if (!this.isOpForbidden('download')) {
						html += '<div class="fm-cm-item" data-action="download">' + fmCmIcon('download') + ' Download</div>';
					}
					var lowerPath = itemPath.toLowerCase();
					var isExtractable = lowerPath.endsWith('.zip') || lowerPath.endsWith('.tar') || lowerPath.endsWith('.tar.gz') || lowerPath.endsWith('.tgz') || lowerPath.endsWith('.tar.bz2') || lowerPath.endsWith('.gz') || lowerPath.endsWith('.bz2');
					if (!this.isOpForbidden('extract') && isExtractable) {
						html += '<div class="fm-cm-item" data-action="unzip">' + fmCmIcon('unzip') + ' Extract Archive Files</div>';
					}
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 2: Clipboard / Organize
				html += '<div class="fm-cm-group-label">Clipboard & Organization</div>';
				if (!this.isOpForbidden('copy')) {
					html += '<div class="fm-cm-item" data-action="copy">' + fmCmIcon('copy') + ' Copy</div>';
				}
				if (!this.isOpForbidden('cut')) {
					html += '<div class="fm-cm-item" data-action="cut">' + fmCmIcon('cut') + ' Cut</div>';
				}
				if (!this.isOpForbidden('duplicate')) {
					html += '<div class="fm-cm-item" data-action="duplicate">' + fmCmIcon('duplicate') + ' Duplicate</div>';
				}
				if (!this.isOpForbidden('rename')) {
					html += '<div class="fm-cm-item" data-action="rename">' + fmCmIcon('rename') + ' Rename</div>';
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 3: Create / Archive
				html += '<div class="fm-cm-group-label">Creation & Compression</div>';
				if (!this.isOpForbidden('mkdir')) {
					html += '<div class="fm-cm-item" data-action="new-folder">' + fmCmIcon('new-folder') + ' New Folder</div>';
				}
				if (!this.isOpForbidden('archive')) {
					html += this.getArchiveSubmenuHtml(firstItem.type !== 'folder');
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 4: Selection
				html += '<div class="fm-cm-group-label">Selection</div>';
				html += '<div class="fm-cm-item" data-action="select-all">' + fmCmIcon('select-all') + ' Select All</div>';
				html += '<div class="fm-cm-item" data-action="invert-selection">' + fmCmIcon('invert-selection') + ' Invert Selection</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 5: Info
				html += '<div class="fm-cm-item" data-action="info">' + fmCmIcon('info') + ' Get Info</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 6: Destructive
				if (!this.isOpForbidden('delete')) {
					html += '<div class="fm-cm-item danger" data-action="delete">' + fmCmIcon('delete') + ' Delete</div>';
				}

			} else {
				// Multi-selection (2+ items)
				if (!this.isOpForbidden('download') && !this.isOpForbidden('archive')) {
					html += '<div class="fm-cm-item" data-action="download">' + fmCmIcon('download') + ' Download Selected (Zip)</div>';
					html += '<div class="fm-cm-divider"></div>';
				}

				// Group 2: Clipboard / Organize
				html += '<div class="fm-cm-group-label">Clipboard</div>';
				if (!this.isOpForbidden('copy')) {
					html += '<div class="fm-cm-item" data-action="copy">' + fmCmIcon('copy') + ' Copy Selected</div>';
				}
				if (!this.isOpForbidden('cut')) {
					html += '<div class="fm-cm-item" data-action="cut">' + fmCmIcon('cut') + ' Cut Selected</div>';
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 3: Create / Archive
				html += '<div class="fm-cm-group-label">Creation & Compression</div>';
				if (!this.isOpForbidden('mkdir')) {
					html += '<div class="fm-cm-item" data-action="new-folder">' + fmCmIcon('new-folder') + ' New Folder</div>';
				}
				if (!this.isOpForbidden('archive')) {
					html += this.getArchiveSubmenuHtml();
				}
				html += '<div class="fm-cm-divider"></div>';

				// Group 4: Selection
				html += '<div class="fm-cm-group-label">Selection</div>';
				html += '<div class="fm-cm-item" data-action="select-all">' + fmCmIcon('select-all') + ' Select All</div>';
				html += '<div class="fm-cm-item" data-action="invert-selection">' + fmCmIcon('invert-selection') + ' Invert Selection</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 5: Info
				html += '<div class="fm-cm-item" data-action="info">' + fmCmIcon('info') + ' Get Info</div>';
				html += '<div class="fm-cm-divider"></div>';

				// Group 6: Destructive
				if (!this.isOpForbidden('delete')) {
					html += '<div class="fm-cm-item danger" data-action="delete">' + fmCmIcon('delete') + ' Delete Selected (' + count + ')</div>';
				}
			}

			this.showContextMenu(e, html);
		},

		/**
		 * Dispatch action chosen from context menu
		 */
		handleContextAction: function (action) {
			var self = this;

			// Global / Blank Area actions
			switch (action) {
				case 'back':
					this.navigateHistory(-1);
					return;
				case 'nav-up':
					this.navigateUp();
					return;
				case 'reload':
					this.loadDirectory(this.currentPath);
					return;
				case 'upload':
					this.openUploadModal();
					return;
				case 'new-folder':
					this.handleNewFolder();
					return;
				case 'new-file':
					this.handleNewFile();
					return;
				case 'new-file-txt':
					this.handleNewFile('untitled.txt', '');
					return;
				case 'new-file-css':
					this.handleNewFile('untitled.css', '');
					return;
				case 'new-file-html':
					this.handleNewFile('untitled.html', '<!DOCTYPE html><html><head><title></title></head><body></body></html>');
					return;
				case 'paste':
					this.handlePaste();
					return;
				case 'empty-folder':
					this.handleEmptyCurrentFolder();
					return;
				case 'toggle-view':
					this.setViewMode(this.viewMode === 'list' ? 'icons' : 'list');
					return;
				case 'sort-name':
					this.sortColumn = 'name';
					this.sortOrder = 'asc';
					this.renderFileTable(this.tableItems);
					return;
				case 'sort-size':
					this.sortColumn = 'size';
					this.sortOrder = 'desc';
					this.renderFileTable(this.tableItems);
					return;
				case 'sort-modified':
					this.sortColumn = 'modified';
					this.sortOrder = 'desc';
					this.renderFileTable(this.tableItems);
					return;
				case 'sort-type':
					this.sortColumn = 'kind';
					this.sortOrder = 'asc';
					this.renderFileTable(this.tableItems);
					return;
				case 'select-all':
					this.handleSelectAll();
					return;
				case 'invert-selection':
					this.invertSelection();
					return;
			}

			// Actions that require selected items or folder context
			if (!this.selectedPaths.length) {
				if (action === 'info') {
					this.handleGetInfo(this.currentPath);
				}
				return;
			}

			var first = this.selectedPaths[0];

			switch (action) {
				case 'open':
					if (first.type === 'folder') {
						this.selectTreeNode(first.path);
					} else {
						var path = first.path || '';
						var ext = path.split('.').pop().toLowerCase();
						var editableExts = ['php', 'js', 'css', 'html', 'txt', 'json', 'xml', 'md', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log'];

						if (editableExts.indexOf(ext) !== -1) {
							this.openFileEditor(first.path);
						} else {
							var fileUrl = this.buildFileUrl(first.path);
							window.open(fileUrl, '_blank');
						}
					}
					break;
				case 'preview':
					var path = first.path || '';
					var category = this.getFileCategory(path);
					if (category === 'image') {
						this.openImageLightbox(path);
					} else if (category === 'pdf' || category === 'video' || category === 'audio') {
						this.openMediaLightbox(path, category);
					} else {
						this.handleQuickLookPreview();
					}
					break;
				case 'view':
					if (first && first.path) {
						var path = first.path || '';
						var ext = path.split('.').pop().toLowerCase();
						var editableExts = ['php', 'js', 'css', 'html', 'txt', 'json', 'xml', 'md', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log', 'yml', 'yaml', 'env', 'svg'];
						if (editableExts.indexOf(ext) !== -1) {
							this.openFileEditor(first.path, true);
						} else {
							this.handleViewReadOnly(first.path);
						}
					}
					break;
				case 'edit':
					this.openFileEditor(first.path, false);
					break;
				case 'resize-rotate':
					this.handleResizeRotate(first ? first.path : null);
					break;
				case 'download':
					if (first.type === 'file' && this.selectedPaths.length === 1) {
						this.downloadFile(first.path);
					} else {
						this.handleZip(true);
					}
					break;
				case 'unzip':
					this.handleUnzip(first.path);
					break;
				case 'rename':
					this.handleRename();
					break;
				case 'duplicate':
					this.handleDuplicate();
					break;
				case 'info':
					this.handleGetInfo(this.selectedPaths.length === 1 ? null : this.currentPath);
					break;
				case 'copy':
					this.handleCopyCut('copy');
					break;
				case 'cut':
				case 'move':
					this.handleCopyCut('cut');
					break;
				case 'zip':
				case 'archive-zip':
					this.handleZip(false, 'zip');
					break;
				case 'archive-tar':
					this.handleZip(false, 'tar');
					break;
				case 'archive-gz':
					this.handleZip(false, 'tar.gz');
					break;
				case 'archive-bz2':
					this.handleZip(false, 'tar.bz2');
					break;
				case 'archive-single-gz':
					this.handleZip(false, 'gz');
					break;
				case 'archive-single-bz2':
					this.handleZip(false, 'bz2');
					break;
				case 'archive-xz':
					this.showToast('XZ compression is not natively supported by PHP.', 'info');
					break;
				case 'delete':
					this.handleDelete();
					break;
			}
		},

		/**
		 * Empty all contents of the current directory (moves items to Trash)
		 */
		handleEmptyCurrentFolder: function () {
			if (this.isOpForbidden('delete')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var currentPath = this.currentPath || '';
			var rawItems = this.tableItems || [];

			if (rawItems.length === 0) {
				this.showToast('Current folder is already empty.', 'info');
				return;
			}

			// Requirement 3: Exclude protected security stub files (.htaccess, index.php, index.html, etc.)
			var protectedNames = ['.htaccess', 'index.php', 'index.html', 'index.htm', 'wp-config.php', '.env', '.git', '.user.ini'];
			var itemsToMove = rawItems.filter(function (item) {
				var name = (item.name || item.path || '').split('/').pop().toLowerCase();
				return protectedNames.indexOf(name) === -1;
			});

			if (itemsToMove.length === 0) {
				this.showToast('Folder contains only protected security/system stub files (.htaccess, index.php) which cannot be deleted.', 'info');
				return;
			}

			var itemCount = itemsToMove.length;
			var folderName = currentPath ? currentPath.split('/').pop() : 'Current Folder';

			// Requirement 2: Restrict / Warn on Folder Scope if outside wp-content/uploads
			var cleanPath = currentPath.replace(/^\/+/, '').replace(/\\/g, '/');
			var isOutsideUploads = cleanPath && !cleanPath.startsWith('uploads') && !cleanPath.startsWith('wp-content/uploads');

			var scopeWarningHtml = '';
			if (isOutsideUploads) {
				scopeWarningHtml = '<div class="fm-scope-warning" style="background:#fff7ed; border:1px solid #f97316; color:#9a3412; padding:10px 12px; border-radius:6px; margin:12px 0; font-size:12px; line-height:1.4;">' +
					'<span class="dashicons dashicons-warning" style="color:#ea580c; vertical-align:middle; margin-right:6px;"></span>' +
					'<strong>Warning:</strong> This folder is outside your media uploads directory. Emptying it may affect site functionality, not just media.' +
				'</div>';
			}

			var pathsToMove = itemsToMove.map(function (item) { return item.path; });

			var sendDeleteRequest = function (extraParams, $btnToDisable, btnResetText) {
				if ($btnToDisable) {
					$btnToDisable.prop('disabled', true).text('Moving to Trash...');
				}

				var postData = {
					action: 'pixgoo_fm_delete',
					paths: JSON.stringify(pathsToMove),
					_ajax_nonce: window.pixgooFmData.nonce
				};

				if (extraParams) {
					$.extend(postData, extraParams);
				}

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: postData,
					success: function (res) {
						if (res && res.success) {
							// Requirement 1: Usage Pre-Check response trigger
							if (res.data && res.data.has_used_files) {
								openUsedFilesWarningModal(res.data);
								return;
							}

							// Requirement 4: Handle partial vs complete execution
							var isPartial = res.data && (res.data.status === 'partial' || res.data.is_partial);
							var succCount = (res.data && res.data.moved_count !== undefined) ? res.data.moved_count : ((res.data && Array.isArray(res.data.deleted)) ? res.data.deleted.length : itemCount);
							var totalCount = (res.data && res.data.total_count) ? res.data.total_count : itemCount;

							if (isPartial) {
								var partialMsg = (res.data && res.data.message)
									? res.data.message
									: ('Moved ' + succCount + ' of ' + totalCount + ' items to Trash before stopping — folder isn\'t fully empty yet. Run Empty Folder again to continue.');
								self.showToast(partialMsg, 'warning');
							} else {
								var succMsg = (res.data && res.data.message)
									? res.data.message
									: ('Successfully moved ' + succCount + ' item(s) to Trash.');
								self.showToast(succMsg, 'success');
							}

							$('.pixgoo-fm-modal-backdrop').remove();
							self.selectedPaths = [];
							self.invalidateDirCache(self.currentPath);
							self.loadDirectory(self.currentPath);
							self.loadRootTree();
						} else {
							var msg = (res && res.data && res.data.message) ? res.data.message : 'Failed to empty folder.';
							self.showToast(msg, 'error');
							if ($btnToDisable) {
								$btnToDisable.prop('disabled', false).text(btnResetText);
							}
						}
					},
					error: function (xhr) {
						var msg = 'Server error while emptying folder.';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							msg = xhr.responseJSON.data.message;
						}
						self.showToast(msg, 'error');
						if ($btnToDisable) {
							$btnToDisable.prop('disabled', false).text(btnResetText);
						}
					}
				});
			};

			// Requirement 1: Second Confirmation Modal for Used Files Warning
			var openUsedFilesWarningModal = function (usedData) {
				var usedCount = usedData.used_count || (usedData.used_files ? usedData.used_files.length : 0);
				var usedFilesList = usedData.used_files || [];
				var isIncomplete = !!usedData.scan_incomplete;

				var listItemsHtml = usedFilesList.map(function (fileItem) {
					var locStr = '';
					if (fileItem.locations && fileItem.locations.length > 0) {
						locStr = ' <span style="color:#94a3b8; font-weight:normal;">(' + self.escapeHtml(fileItem.locations.slice(0, 3).join(', ')) + ')</span>';
					}
					return '<li style="margin-bottom: 4px; word-break: break-all;"><strong>' + self.escapeHtml(fileItem.path) + '</strong>' + locStr + '</li>';
				}).join('');

				var mainWarningMsg = usedCount > 0
					? ('⚠️ ' + usedCount + ' of these files are currently used on your live site. Emptying anyway may cause broken images.')
					: '⚠️ Usage scan reached time limit before all nested files could be checked.';

				var incompleteNoticeHtml = isIncomplete
					? '<div style="background:#fef3c7; border:1px solid #f59e0b; color:#92400e; padding:8px 10px; border-radius:6px; font-size:11px; margin-bottom:10px; line-height:1.4;">' +
					'<span class="dashicons dashicons-clock" style="vertical-align:middle; margin-right:4px;"></span>' +
					'<strong>Scan Incomplete:</strong> Execution time budget was reached. Not all subfolder items could be checked.' +
					'</div>'
					: '';

				var listSectionHtml = usedFilesList.length > 0
					? ('<div style="max-height: 140px; overflow-y: auto; background: #1e293b; border: 1px solid #334155; padding: 8px 12px; border-radius: 6px; font-size: 11px; margin-bottom: 12px; color: #f8fafc;">' +
						'<ul style="margin: 0; padding-left: 16px; list-style-type: disc;">' + listItemsHtml + '</ul>' +
						'</div>')
					: '';

				self.openModal({
					title: '<span class="dashicons dashicons-warning" style="color:#f59e0b;"></span> Used Files Warning: ' + self.escapeHtml(folderName),
					bodyHtml: '<p style="margin-bottom: 10px; color:#dc2626; font-weight:600; font-size:13px;">' + mainWarningMsg + '</p>' +
						incompleteNoticeHtml +
						listSectionHtml +
						'<p style="margin: 0; font-size: 12px; color: #475569;">How would you like to proceed?</p>',
					customFooterHtml: '<div style="display:flex; gap:8px; justify-content:flex-end; align-items:center; width:100%; flex-wrap:wrap;">' +
						'<button type="button" class="button button-secondary fm-modal-cancel">Cancel</button>' +
						'<button type="button" class="button button-primary fm-modal-skip-used">Skip used files and empty the rest</button>' +
						'<button type="button" class="button button-link-delete fm-modal-override-used">Empty everything anyway</button>' +
						'</div>'
				});

				var $modal = $('.pixgoo-fm-modal-backdrop');
				$modal.find('.fm-modal-skip-used').on('click', function () {
					sendDeleteRequest({ skip_used: true }, $(this), 'Skip used files and empty the rest');
				});
				$modal.find('.fm-modal-override-used').on('click', function () {
					sendDeleteRequest({ override_used: true }, $(this), 'Empty everything anyway');
				});
			};

			// Initial Confirmation Modal
			self.openModal({
				title: '<span class="dashicons dashicons-trash" style="color:#f87171;"></span> Empty Folder: ' + self.escapeHtml(folderName),
				bodyHtml: '<p style="margin-bottom: 10px;">Are you sure you want to move <strong>all ' + itemCount + ' item(s)</strong> in <strong>' + self.escapeHtml(folderName) + '</strong> to the Trash Bin?</p>' +
					scopeWarningHtml +
					'<p style="color: #94a3b8; font-size: 12px; margin: 0;">Items can be restored from the Trash Bin tab if needed. Protected security files (.htaccess, index.php) will be kept in place.</p>',
				confirmText: 'Empty Folder (' + itemCount + ' items)',
				confirmClass: 'button-link-delete',
				onConfirm: function ($modal, closeModal) {
					var $confirmBtn = $modal.find('.fm-modal-confirm');
					sendDeleteRequest(null, $confirmBtn, 'Empty Folder (' + itemCount + ' items)');
				}
			});
		},

		/**
		 * Handle Unzip Action (Extract archive in-place)
		 */
		handleUnzip: function (zipPath) {
			if (this.isOpForbidden('extract')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var path = zipPath || (this.selectedPaths.length === 1 ? this.selectedPaths[0].path : '');
			if (!path) return;

			var customHeaderHtml =
				'<div class="flex items-center gap-3" style="display: flex; align-items: center; gap: 12px;">' +
					'<div class="p-2.5 bg-[#A61E69]/15 border border-[#A61E69]/30 text-[#e0559f] rounded-xl flex items-center justify-center shrink-0" style="background-color: rgba(166,30,105,0.15); border: 1px solid rgba(166,30,105,0.3); color: #e0559f; border-radius: 12px; padding: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">' +
						'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 01-2-2V5a2 2 0 012-2h14a2 2 0 012 2v1a2 2 0 01-2 2M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"></path>' +
						'</svg>' +
					'</div>' +
					'<div>' +
						'<h3 class="font-bold text-base text-white font-sans m-0" style="color: #ffffff; font-weight: 700; font-size: 16px; margin: 0; line-height: 1.2;">Extract Archive</h3>' +
						'<p class="text-xs text-[#8f97a9] font-sans m-0 mt-0.5" style="color: #8f97a9; font-size: 12px; margin: 2px 0 0 0;">Extract files into the current folder</p>' +
					'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close p-1.5 text-[#8f97a9] hover:text-white rounded-lg cursor-pointer transition-colors border-0 bg-transparent flex items-center justify-center" aria-label="Close dialog" style="color: #8f97a9; background: transparent; border: none; cursor: pointer; padding: 6px; display: flex; align-items: center; justify-content: center;">' +
					'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
						'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>' +
					'</svg>' +
				'</button>';

			var bodyHtml =
				'<div class="fm-zip-modal-body-content" style="display: flex; flex-direction: column; gap: 16px;">' +
					'<div>' +
						'<label class="text-[#737b8d] text-[11px] tracking-wide uppercase font-semibold block mb-2 font-sans" style="color: #737b8d; font-size: 11px; letter-spacing: 0.05em; text-transform: uppercase; font-weight: 600; display: block; margin-bottom: 8px;">ARCHIVE FILE</label>' +
						'<div style="width: 100%; background-color: #181b25; border: 1px solid rgba(255,255,255,0.08); border-radius: 10px; color: #ffffff; font-size: 14px; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; padding: 10px 14px; box-sizing: border-box; word-break: break-all;">' + self.escapeHtml(path) + '</div>' +
					'</div>' +
					'<div>' +
						'<label class="text-[#737b8d] text-[11px] tracking-wide uppercase font-semibold block mb-2 font-sans" style="color: #737b8d; font-size: 11px; letter-spacing: 0.05em; text-transform: uppercase; font-weight: 600; display: block; margin-bottom: 8px;">EXTRACT TO</label>' +
						'<div style="width: 100%; background-color: #181b25; border: 1px solid rgba(255,255,255,0.08); border-radius: 10px; color: #ffffff; font-size: 14px; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; padding: 10px 14px; box-sizing: border-box; word-break: break-all;">' + self.escapeHtml(self.currentPath || 'public_html') + '</div>' +
					'</div>' +
					'<div class="bg-[#181b25] border border-white/5 rounded-[10px] p-3 flex items-start gap-2.5" style="background-color: #181b25; border: 1px solid rgba(255,255,255,0.05); border-radius: 10px; padding: 12px; display: flex; align-items: flex-start; gap: 10px;">' +
						'<svg class="w-4 h-4 text-[#5b93ff] shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width: 16px; height: 16px; color: #5b93ff; flex-shrink: 0; margin-top: 2px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>' +
						'</svg>' +
						'<span class="text-[#8f97a9] text-xs leading-relaxed font-sans" style="color: #8f97a9; font-size: 12px; line-height: 1.5;">Files that already exist will ask for your confirmation. Protected files such as wp-config.php and .htaccess are never replaced.</span>' +
					'</div>' +
				'</div>';

			var customFooterHtml =
				'<div class="flex items-center justify-end gap-3 w-full" style="display: flex; align-items: center; justify-content: flex-end; gap: 12px; width: 100%;">' +
					'<button type="button" class="fm-modal-cancel px-5 h-[42px] text-xs font-semibold text-[#d4d7df] border border-white/15 bg-transparent hover:bg-[#202433] rounded-[10px] cursor-pointer transition-colors" style="padding: 0 20px; height: 42px; font-size: 12px; font-weight: 600; color: #d4d7df; border: 1px solid rgba(255,255,255,0.15); background: transparent; border-radius: 10px; cursor: pointer;">Cancel</button>' +
					'<button type="button" class="fm-modal-confirm px-5 h-[42px] text-xs font-semibold text-white bg-[#A61E69] hover:bg-[#8F1B5A] rounded-[10px] cursor-pointer shadow-sm flex items-center gap-2 transition-all active:scale-98 border-none" style="padding: 0 20px; height: 42px; font-size: 12px; font-weight: 600; color: #ffffff; background-color: #A61E69; border-radius: 10px; cursor: pointer; border: none; display: flex; align-items: center; gap: 8px;">' +
						'<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:16px; height:16px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 01-2-2V5a2 2 0 012-2h14a2 2 0 012 2v1a2 2 0 01-2 2M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"></path>' +
						'</svg>' +
						'<span class="fm-modal-confirm-label">Extract Archive</span>' +
					'</button>' +
				'</div>';

			this.openModal({
				customHeaderHtml: customHeaderHtml,
				bodyHtml: bodyHtml,
				customFooterHtml: customFooterHtml,
				dialogClass: 'fm-dialog-create-zip',
				backdropCss: {
					'position': 'fixed',
					'inset': '0',
					'background': 'rgba(17, 24, 39, 0.65)',
					'backdrop-filter': 'blur(5px)',
					'-webkit-backdrop-filter': 'blur(5px)',
					'display': 'flex',
					'align-items': 'center',
					'justify-content': 'center',
					'z-index': '100000100',
					'padding': '30px'
				},
				onConfirm: function ($modal, closeModal) {
					var $confirmBtn = $modal.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).find('.fm-modal-confirm-label').text('Checking...');

					var sendFinalRequest = function (defAction, overridesMap) {
						$confirmBtn.prop('disabled', true).find('.fm-modal-confirm-label').text('Extracting...');
						var postData = {
							action: 'pixgoo_fm_unzip',
							path: path,
							destination: self.currentPath,
							default_action: defAction || 'skip',
							_ajax_nonce: window.pixgooFmData.nonce
						};
						if (overridesMap && Object.keys(overridesMap).length > 0) {
							postData.overrides = JSON.stringify(overridesMap);
						}

						$.ajax({
							url: window.pixgooFmData.ajax_url,
							type: 'POST',
							data: postData,
							success: function (res) {
								if (res && res.success) {
									var d = res.data || {};
									var count = d.file_count ? d.file_count : 0;
									var hasWarning = (d.partial === true || Number(d.skipped_count) > 0 || Number(d.failed_count) > 0);
									var hasCustom = (Number(d.replaced_count) > 0 || Number(d.renamed_count) > 0 || Number(d.user_skipped_count) > 0);

									if (hasWarning && typeof d.message === 'string' && d.message !== '') {
										self.showToast(d.message, 'warning');
									} else if (hasCustom && typeof d.message === 'string' && d.message !== '') {
										self.showToast(d.message, 'success');
									} else {
										self.showToast('Successfully extracted ' + count + ' file(s).', 'success');
									}

									closeModal();
									self.invalidateDirCache(self.currentPath);
									self.loadDirectory(self.currentPath);
									self.loadRootTree();
								} else {
									var msg = (res && res.data && res.data.message) ? res.data.message : 'Extraction failed';
									self.showToast(msg, 'error');
									$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
								}
							},
							error: function (xhr) {
								var msg = 'Server error during extraction.';
								if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
									msg = xhr.responseJSON.data.message;
								}
								self.showToast(msg, 'error');
								$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
							}
						});
					};

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_unzip',
							path: path,
							destination: self.currentPath,
							preview: '1',
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							if (res && res.success) {
								var data = res.data || {};
								var conflictCount = Number(data.conflict_count) || 0;
								var conflicts = Array.isArray(data.conflicts) ? data.conflicts : [];
								var isTooMany = !!data.too_many_conflicts || conflictCount > 200;

								if (conflictCount === 0 && !data.too_many_conflicts) {
									sendFinalRequest('skip', {});
								} else if (isTooMany) {
									self.showUnzipConflictDialog({
										summaryCount: conflictCount,
										onChoice: function (action, applyAll) {
											sendFinalRequest(action, {});
										},
										onCancel: function () {
											self.showToast('Extraction cancelled. Nothing was extracted.', 'info');
											$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
										}
									});
								} else {
									var overrides = {};
									var defaultAction = 'skip';
									var conflictIdx = 0;

									var askNext = function () {
										if (conflictIdx >= conflicts.length) {
											sendFinalRequest(defaultAction, overrides);
											return;
										}

										var entryName = conflicts[conflictIdx];
										self.showUnzipConflictDialog({
											fileName: entryName,
											conflictDetails: (data.conflict_details && data.conflict_details[entryName]) ? data.conflict_details[entryName] : null,
											onChoice: function (action, applyAll) {
												if (applyAll) {
													defaultAction = action;
													sendFinalRequest(defaultAction, overrides);
												} else {
													overrides[entryName] = action;
													conflictIdx++;
													askNext();
												}
											},
											onCancel: function () {
												self.showToast('Extraction cancelled. Nothing was extracted.', 'info');
												$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
											}
										});
									};

									askNext();
								}
							} else {
								var msg = (res && res.data && res.data.message) ? res.data.message : 'Extraction failed';
								self.showToast(msg, 'error');
								$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
							}
						},
						error: function (xhr) {
							var msg = 'Server error during extraction.';
							if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
								msg = xhr.responseJSON.data.message;
							}
							self.showToast(msg, 'error');
							$confirmBtn.prop('disabled', false).find('.fm-modal-confirm-label').text('Extract Archive');
						}
					});
				}
			});
		},

		/**
		 * Show Dark-Themed Unzip Conflict Dialog (WinRAR-style replace confirmation)
		 */
		showUnzipConflictDialog: function (options) {
			var self = this;
			options = options || {};
			var fileName = options.fileName || '';
			var summaryCount = Number(options.summaryCount) || 0;
			var isSummary = summaryCount > 0;

			$('#fm-unzip-conflict-backdrop').remove();

			var bodyHtml = '';
			var footerHtml = '';

			// Button common styles
			var primaryBtnStyle = 'display: inline-flex; align-items: center; justify-content: center; padding: 8px 16px; background: #A61E69; color: #ffffff; border: 1px solid #A61E69; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.15s ease;';
			var secondaryBtnStyle = 'display: inline-flex; align-items: center; justify-content: center; padding: 8px 16px; background: transparent; color: #d4d7df; border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.15s ease;';

			var primaryBtnHover = "this.style.background='#8F1B5A'; this.style.borderColor='#8F1B5A';";
			var primaryBtnOut = "this.style.background='#A61E69'; this.style.borderColor='#A61E69';";
			var secondaryBtnHover = "this.style.background='rgba(255,255,255,0.06)'; this.style.color='#ffffff';";
			var secondaryBtnOut = "this.style.background='transparent'; this.style.color='#d4d7df';";

			if (isSummary) {
				bodyHtml = '<div style="background: rgba(245, 158, 11, 0.03); border: 1px solid rgba(245, 158, 11, 0.15); border-radius: 12px; padding: 16px; display: flex; align-items: start; gap: 12px; margin-bottom: 4px;">' +
					'<div style="padding: 6px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.2); color: #f59e0b; border-radius: 8px; display: flex; align-items: center; justify-content: center; shrink-0: 0;">' +
					'<span class="dashicons dashicons-warning" style="font-size: 18px; width: 18px; height: 18px; line-height: 18px;"></span>' +
					'</div>' +
					'<div style="display: flex; flex-direction: column; gap: 4px;">' +
					'<span style="font-size: 13.5px; font-weight: 600; color: #ffffff;">Multiple Conflicts Detected</span>' +
					'<span style="font-size: 12.5px; color: #8f97a9; line-height: 1.5;">' + summaryCount + ' files already exist in this folder. Please select how you want to handle these collisions.</span>' +
					'</div>' +
					'</div>';

				footerHtml = '<div style="display: flex; justify-content: flex-end; align-items: center; gap: 8px; width: 100%;">' +
					'<button type="button" id="fm-unzip-btn-yes-all" style="' + primaryBtnStyle + '" onmouseover="' + primaryBtnHover + '" onmouseout="' + primaryBtnOut + '">Yes to All</button>' +
					'<button type="button" id="fm-unzip-btn-rename-all" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">Rename All</button>' +
					'<button type="button" id="fm-unzip-btn-no-all" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">No to All</button>' +
					'</div>';
			} else {
				// Get File Type Icon details
				var iconInfo = self.getFileTypeIcon(fileName);

				// Prepare dates and sizes for existing and incoming files
				var existSize = 'Unknown size';
				var existMtime = 'Unknown date';
				var newSize = 'Unknown size';
				var newMtime = 'Unknown date';

				if (options.conflictDetails) {
					existSize = self.formatBytes(options.conflictDetails.exist_size);
					existMtime = 'modified on ' + self.formatDate(options.conflictDetails.exist_mtime);
					newSize = self.formatBytes(options.conflictDetails.new_size);
					newMtime = 'modified on ' + self.formatDate(options.conflictDetails.new_mtime);
				} else {
					var foundItem = self.tableItems ? self.tableItems.find(function (i) { return i.name === fileName || i.path === fileName; }) : null;
					if (foundItem) {
						existSize = foundItem.size_formatted || self.formatBytes(foundItem.size || 0);
						existMtime = 'modified on ' + self.formatDate(foundItem.modified);
					}
				}

				bodyHtml = '<p style="margin: 0 0 6px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">The following file already exists:</p>' +
					'<div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; padding: 10px 14px; margin-bottom: 16px; font-family: monospace; font-size: 12.5px; color: #f1f5f9; word-break: break-all;">' +
					self.escapeHtml(fileName) +
					'</div>' +
					'<p style="margin: 0 0 10px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">Would you like to replace the existing file:</p>' +
					
					// Existing File Box
					'<div style="background: rgba(255, 255, 255, 0.02); border: 1px solid rgba(255, 255, 255, 0.05); border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 14px; margin-bottom: 14px;">' +
					'<div style="padding: 10px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; shrink-0: 0;">' +
					'<span class="dashicons ' + iconInfo.icon + ' ' + iconInfo.colorClass + '" style="font-size: 24px; width: 24px; height: 24px; line-height: 24px;"></span>' +
					'</div>' +
					'<div style="display: flex; flex-direction: column; gap: 2px;">' +
					'<span style="font-size: 13.5px; font-weight: 600; color: #ffffff;">' + existSize + '</span>' +
					'<span style="font-size: 12px; color: #8f97a9;">' + existMtime + '</span>' +
					'</div>' +
					'</div>' +

					'<p style="margin: 0 0 10px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">with this one?</p>' +

					// New File Box
					'<div style="background: rgba(255, 255, 255, 0.02); border: 1px solid rgba(255, 255, 255, 0.05); border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 14px; margin-bottom: 4px;">' +
					'<div style="padding: 10px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; shrink-0: 0;">' +
					'<span class="dashicons ' + iconInfo.icon + ' ' + iconInfo.colorClass + '" style="font-size: 24px; width: 24px; height: 24px; line-height: 24px;"></span>' +
					'</div>' +
					'<div style="display: flex; flex-direction: column; gap: 2px;">' +
					'<span style="font-size: 13.5px; font-weight: 600; color: #ffffff;">' + newSize + '</span>' +
					'<span style="font-size: 12px; color: #8f97a9;">' + newMtime + '</span>' +
					'</div>' +
					'</div>';

				footerHtml = '<div style="display: flex; flex-direction: column; gap: 10px; width: 100%;">' +
					'<div style="display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; width: 100%;">' +
					'<button type="button" id="fm-unzip-btn-yes" style="' + primaryBtnStyle + '" onmouseover="' + primaryBtnHover + '" onmouseout="' + primaryBtnOut + '">Yes</button>' +
					'<button type="button" id="fm-unzip-btn-yes-all" style="' + primaryBtnStyle + '" onmouseover="' + primaryBtnHover + '" onmouseout="' + primaryBtnOut + '">Yes to All</button>' +
					'<button type="button" id="fm-unzip-btn-rename" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">Rename</button>' +
					'<button type="button" id="fm-unzip-btn-rename-all" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">Rename All</button>' +
					'</div>' +
					'<div style="display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; width: 100%;">' +
					'<button type="button" id="fm-unzip-btn-no" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">No</button>' +
					'<button type="button" id="fm-unzip-btn-no-all" style="' + secondaryBtnStyle + '" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">No to All</button>' +
					'</div>' +
					'</div>';
			}

			var $dialog = $(
				'<div id="fm-unzip-conflict-backdrop" class="pixgoo-fm-modal-backdrop pixgoo-fm-wrapper" style="position: fixed; inset: 0; background: rgba(17,24,39,0.65); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 100000200 !important; font-family: Red Hat Display, Inter, -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif;">' +
				'<div class="pixgoo-fm-modal-dialog" style="background: #0f1118; color: #ffffff; width: 500px; max-width: 95vw; border-radius: 16px; box-shadow: 0 30px 70px rgba(0,0,0,0.45); border: 1px solid rgba(255,255,255,0.05); overflow: hidden; display: flex; flex-direction: column;">' +
				// Header
				'<div style="display: flex; align-items: center; justify-content: space-between; padding: 18px 24px; border-bottom: 1px solid rgba(255, 255, 255, 0.05); background: #111421;">' +
				'<div style="display: flex; align-items: center; gap: 12px;">' +
				'<div style="padding: 8px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.2); color: #f59e0b; border-radius: 12px; display: flex; align-items: center; justify-content: center;">' +
				'<span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px; line-height: 20px; color: #f59e0b;"></span>' +
				'</div>' +
				'<div>' +
				'<h3 style="margin: 0; font-size: 16px; font-weight: 700; color: #ffffff; line-height: 1.2;">Confirm file replace</h3>' +
				'<p style="margin: 2px 0 0 0; font-size: 11.5px; color: #8f97a9;">File conflict detected during extraction</p>' +
				'</div>' +
				'</div>' +
				'<button type="button" id="fm-unzip-close-btn" title="Cancel" style="background: none; border: none; font-size: 22px; line-height: 1; color: #8f97a9; cursor: pointer; padding: 4px; margin: 0; transition: color 0.15s;" onmouseover="this.style.color=\'#ffffff\'" onmouseout="this.style.color=\'#8f97a9\'">&times;</button>' +
				'</div>' +
				// Body
				'<div style="padding: 24px 24px 20px 24px; font-size: 13.5px; color: #f3f4f6; line-height: 1.5; background: #0f1118;">' +
				bodyHtml +
				'</div>' +
				// Footer
				'<div style="padding: 18px 24px; border-top: 1px solid rgba(255, 255, 255, 0.05); background: rgba(17, 20, 33, 0.9);">' +
				footerHtml +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($dialog);

			var closeDialog = function (callback) {
				$dialog.fadeOut(120, function () {
					$(this).remove();
					if (typeof callback === 'function') {
						callback();
					}
				});
			};

			$dialog.find('#fm-unzip-close-btn').on('click', function () {
				closeDialog(options.onCancel);
			});

			if (isSummary) {
				$dialog.find('#fm-unzip-btn-yes-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('replace', true);
					});
				});

				$dialog.find('#fm-unzip-btn-rename-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('rename', true);
					});
				});

				$dialog.find('#fm-unzip-btn-no-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('skip', true);
					});
				});
			} else {
				$dialog.find('#fm-unzip-btn-yes').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('replace', false);
					});
				});

				$dialog.find('#fm-unzip-btn-yes-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('replace', true);
					});
				});

				$dialog.find('#fm-unzip-btn-rename').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('rename', false);
					});
				});

				$dialog.find('#fm-unzip-btn-rename-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('rename', true);
					});
				});

				$dialog.find('#fm-unzip-btn-no').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('skip', false);
					});
				});

				$dialog.find('#fm-unzip-btn-no-all').on('click', function () {
					closeDialog(function () {
						if (typeof options.onChoice === 'function') options.onChoice('skip', true);
					});
				});
			}
		},

		/**
		 * Calculate size of a specific folder
		 */
		calculateFolderSize: function (path, $td) {
			if (this.isOpForbidden('info')) {
				return;
			}
			var self = this;
			if (this.folderSizeCache[path]) {
				$td.text(this.folderSizeCache[path].size_formatted);
				return;
			}

			$td.html('<span class="dashicons dashicons-update spin"></span>');

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: 'pixgoo_fm_folder_size',
					path: path,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success && res.data) {
						self.folderSizeCache[path] = res.data;
						$td.text(res.data.size_formatted);
					} else {
						$td.text('Error');
					}
				},
				error: function () {
					$td.text('Error');
				}
			});
		},

		/**
		 * Auto calculate size for all currently visible folder rows
		 */
		autoCalculateVisibleFolderSizes: function () {
			if (this.isOpForbidden('info')) {
				return;
			}
			var self = this;
			$('#pixgoo-fm-table tbody tr[data-type="folder"]').each(function () {
				var path = $(this).data('path');
				var $td = $(this).find('.size-cell');
				if (!self.folderSizeCache[path]) {
					self.calculateFolderSize(path, $td);
				}
			});
		},

		/**
		 * Trigger custom file action event (used for editor / viewer)
		 */
		triggerFileAction: function (path, action) {
			$(document).trigger('pixgoo_fm_file_action', { path: path, action: action });
		},

		/**
		 * Download single file
		 */
		downloadTempArchive: function (token) {
			var url = window.pixgooFmData.ajax_url + '?action=pixgoo_fm_download_temp&token=' + encodeURIComponent(token) + '&_ajax_nonce=' + window.pixgooFmData.nonce;
			window.location.href = url;
		},
		downloadFile: function (path) {
			var url = window.pixgooFmData.ajax_url + '?action=pixgoo_fm_download&path=' + encodeURIComponent(path) + '&_ajax_nonce=' + window.pixgooFmData.nonce;
			window.location.href = url;
		},

		/**
		 * Build safe archive download link for success toasts
		 */
		buildArchiveDownloadHtml: function (relPath) {
			if (!relPath || this.isOpForbidden('download') || this.isOpForbidden('archive')) {
				return '';
			}
			var norm = (relPath || '').replace(/\\/g, '/').replace(/^\/+/, '');
			var isTempOnly = (norm.indexOf('wp-content/uploads/pixgoo/') === 0 || norm.indexOf('uploads/pixgoo/') === 0 || norm.indexOf('pixgoo/temp/') !== -1 || norm.indexOf('/pixgoo/temp/') !== -1);
			var isAdmin = (this.myRestrictions && this.myRestrictions.is_admin) || (this.currentFolderPerm && this.currentFolderPerm.is_admin);
			if (isTempOnly && !isAdmin) {
				return '';
			}
			return '<a href="#" class="fm-toast-link fm-dl-archive" data-path="' + this.escapeHtml(relPath) + '" style="color:#34d399;font-weight:600;text-decoration:underline;margin-left:6px;">Download</a>';
		},

		/**
		 * Comprehensive file-type icon mapping system (cPanel / OS Explorer style)
		 * Returns { icon: 'dashicons-...', colorClass: 'fm-icon-...', label: '...' }
		 */
		getFileTypeIcon: function (fileNameOrExt) {
			var str = (fileNameOrExt || '').toLowerCase();
			var ext = '';

			// Handle compound extensions first (e.g. .tar.gz, .tar.bz2)
			if (str.indexOf('.tar.gz') !== -1 || str.indexOf('.tgz') !== -1) {
				ext = 'tar.gz';
			} else if (str.indexOf('.tar.bz2') !== -1 || str.indexOf('.tbz2') !== -1) {
				ext = 'tar.bz2';
			} else if (str.indexOf('.tar.xz') !== -1) {
				ext = 'tar.xz';
			} else if (str.indexOf('.') !== -1) {
				ext = str.split('.').pop();
			} else {
				ext = str;
			}

			// 1. Documents
			if (ext === 'pdf') {
				return { icon: 'dashicons-pdf', colorClass: 'fm-icon-pdf', label: 'PDF Document' };
			}
			if (['doc', 'docx', 'odt', 'rtf', 'pages', 'wpd'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-document', colorClass: 'fm-icon-doc', label: 'Word Document' };
			}
			if (['xls', 'xlsx', 'csv', 'tsv', 'ods', 'numbers'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-spreadsheet', colorClass: 'fm-icon-spreadsheet', label: 'Spreadsheet' };
			}
			if (['ppt', 'pptx', 'odp', 'key', 'pps'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-slides', colorClass: 'fm-icon-presentation', label: 'Presentation' };
			}
			if (['txt', 'log', 'md', 'markdown', 'readme', 'nfo', 'rst'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-text', colorClass: 'fm-icon-text', label: 'Text Document' };
			}

			// 2. Code / Developer Files
			if (ext === 'php' || ext === 'phtml' || ext === 'php7' || ext === 'php8') {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-php', label: 'PHP Script' };
			}
			if (['js', 'jsx', 'mjs', 'cjs'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-js', label: 'JavaScript' };
			}
			if (['ts', 'tsx'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-ts', label: 'TypeScript' };
			}
			if (['css', 'scss', 'sass', 'less'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-css', label: 'Stylesheet' };
			}
			if (['html', 'htm', 'xhtml', 'shtml'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-html', label: 'HTML Document' };
			}
			if (['json', 'jsonld', 'webmanifest'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-json', label: 'JSON Data' };
			}
			if (['xml', 'rss', 'atom', 'kml', 'xaml', 'plist'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-xml', label: 'XML File' };
			}
			if (['sql', 'db', 'sqlite', 'sqlite3', 'mysql', 'pgsql'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-database', colorClass: 'fm-icon-sql', label: 'SQL Database' };
			}
			if (['py', 'pyc', 'pyw'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-media-code', colorClass: 'fm-icon-python', label: 'Python Script' };
			}
			if (['sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-editor-code', colorClass: 'fm-icon-shell', label: 'Shell Script' };
			}
			if (['yml', 'yaml', 'env', 'htaccess', 'ini', 'conf', 'cfg', 'config', 'properties', 'toml'].indexOf(ext) !== -1 || str === '.htaccess' || str === '.env') {
				return { icon: 'dashicons-admin-generic', colorClass: 'fm-icon-config', label: 'Config File' };
			}

			// 3. Archives & Compressed Packages
			if (['zip', 'rar', '7z', 'tar', 'gz', 'tar.gz', 'tar.bz2', 'tar.xz', 'bz2', 'xz', 'iso', 'dmg', 'pkg', 'deb', 'rpm'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-archive', colorClass: 'fm-icon-archive', label: 'Compressed Archive' };
			}

			// 4. Media: Audio
			if (['mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac', 'wma', 'aiff'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-format-audio', colorClass: 'fm-icon-audio', label: 'Audio File' };
			}

			// 4. Media: Video
			if (['mp4', 'mov', 'avi', 'webm', 'mkv', 'flv', 'wmv', 'm4v', '3gp'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-format-video', colorClass: 'fm-icon-video', label: 'Video File' };
			}

			// 5. Images (Fallback / Vector)
			if (ext === 'svg') {
				return { icon: 'dashicons-format-image', colorClass: 'fm-icon-svg', label: 'SVG Vector' };
			}
			if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'ico', 'bmp', 'avif', 'tiff', 'tif'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-format-image', colorClass: 'fm-icon-image', label: 'Image File' };
			}

			// 6. Fonts
			if (['ttf', 'otf', 'woff', 'woff2', 'eot'].indexOf(ext) !== -1) {
				return { icon: 'dashicons-editor-customchar', colorClass: 'fm-icon-font', label: 'Web Font' };
			}

			// Default Unknown File
			return { icon: 'dashicons-media-default', colorClass: 'fm-icon-generic', label: 'Generic File' };
		},

		/**
		 * Get Dashicon class based on file extension (backward compatibility)
		 */
		getFileIconClass: function (ext) {
			var iconInfo = this.getFileTypeIcon(ext);
			return iconInfo.icon;
		},

		/**
		 * Render visual media element (image thumbnail, PDF icon, or extension icon)
		 */
		getFileVisualMediaHtml: function (item, viewType) {
			var self = this;
			if (item.type === 'folder') {
				var folderClass = viewType === 'grid' ? 'dashicons-portfolio fm-icon-folder' : 'dashicons-portfolio folder fm-icon-folder';
				return '<span class="dashicons ' + folderClass + ' file-icon" title="Folder"></span>';
			}

			var ext = (item.extension || '').toLowerCase();
			var isImg = item.is_image || ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif', 'ico'].indexOf(ext) !== -1;
			var thumbUrl = item.thumbnail_url || item.url;
			var iconInfo = self.getFileTypeIcon(item.name || ext);

			if (isImg && thumbUrl) {
				var imgClass = viewType === 'grid' ? 'fm-file-thumb-grid' : 'fm-file-thumb-list';
				var fallbackClass = iconInfo.icon + ' ' + iconInfo.colorClass + ' file-icon';
				return '<img src="' + self.escapeHtml(thumbUrl) + '" ' +
					'alt="' + self.escapeHtml(item.name || 'Image thumbnail') + '" ' +
					'class="' + imgClass + '" ' +
					'loading="lazy" ' +
					'onerror="this.onerror=null; this.outerHTML=\'<span class=\\\x27dashicons ' + fallbackClass + '\\\x27 title=\\\x27' + self.escapeHtml(iconInfo.label) + '\\\x27></span>\';" />';
			}

			var iconElClass = viewType === 'grid' 
				? iconInfo.icon + ' ' + iconInfo.colorClass 
				: iconInfo.icon + ' ' + iconInfo.colorClass + ' file-icon';

			return '<span class="dashicons ' + iconElClass + '" title="' + self.escapeHtml(iconInfo.label) + '"></span>';
		},

		/**
		 * Filter main workspace table rows by search keyword
		 */
		filterTable: function (keyword) {
			if (!keyword) {
				this.renderTable(this.tableItems);
				return;
			}
			var filtered = this.tableItems.filter(function (item) {
				return item.name.toLowerCase().indexOf(keyword) !== -1;
			});
			this.renderTable(filtered);
		},

		/**
		 * Perform server-side global recursive search across folders
		 */
		performGlobalSearch: function (overrideQuery) {
			if (this.isOpForbidden('search')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var query = typeof overrideQuery === 'string' ? overrideQuery : ($('#pixgoo-fm-search-input').val() || '').trim();
			if (!query) {
				self.showToast('Please enter a search keyword.', 'warning');
				return;
			}

			$('#fm-search-pill').hide();

			// Hardcoded to Entire Root scope and All Files (no type filtering)
			var startPath = '';
			var typeFilter = 'all';

			var cacheKey = 'root|all|' + query.toLowerCase();
			if (self.searchCache[cacheKey]) {
				self.displaySearchResults(self.searchCache[cacheKey], query, startPath, typeFilter);
				return;
			}

			var $container = $('#pixgoo-fm-table');
			$container.html(
				'<div class="fm-empty-state" style="padding: 48px 20px;">' +
					'<div class="fm-search-spinner"></div>' +
					'<p style="margin-top: 16px; font-size: 13.5px; color: #94a3b8;">Searching recursively for "<strong>' + self.escapeHtml(query) + '</strong>"...</p>' +
					'<p style="margin-top: 6px; font-size: 11.5px; color: #64748b;">Scanning folders and files safely with timeout and depth limits.</p>' +
				'</div>'
			);

			self.isSearchLoading = true;

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'pixgoo_fm_search',
					query: query,
					start_path: startPath,
					type_filter: typeFilter,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					self.isSearchLoading = false;
					if (res && res.success && res.data) {
						self.searchCache[cacheKey] = res.data;
						self.displaySearchResults(res.data, query, startPath, typeFilter);
					} else {
						var msg = (res && res.data && res.data.message) ? res.data.message : 'Search failed.';
						self.showToast(msg, 'error');
						$container.html('<div class="fm-empty-state" style="color:#ef4444;"><span class="dashicons dashicons-warning"></span> ' + self.escapeHtml(msg) + '</div>');
					}
				},
				error: function (xhr) {
					self.isSearchLoading = false;
					var msg = 'Search request failed.';
					if (xhr.status === 429) {
						msg = 'Search rate limit reached (20/min). Please wait a few moments before scanning again.';
					} else if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						msg = xhr.responseJSON.data.message;
					}
					self.showToast(msg, 'error');
					$container.html('<div class="fm-empty-state" style="color:#ef4444;"><span class="dashicons dashicons-warning"></span> ' + self.escapeHtml(msg) + '</div>');
				}
			});
		},

		/**
		 * Display recursive search results in the UI
		 */
		displaySearchResults: function (data, query, startPath, typeFilter) {
			var self = this;
			self.isSearching = true;
			self.searchQuery = query;
			self.searchStartPath = startPath;
			self.searchTypeFilter = typeFilter;
			self.searchResults = data.items || [];

			self.tableItems = self.searchResults;
			self.totalItems = data.total || self.tableItems.length;
			self.totalPages = 1;
			self.currentPage = 1;

			self.renderSearchBanner(data, query, startPath, typeFilter);

			if (self.viewMode === 'icons') {
				self.renderIconGrid(self.tableItems);
			} else {
				self.renderTable(self.tableItems);
			}
		},

		/**
		 * Render banner above results showing query, scope, count, and clear button
		 */
		renderSearchBanner: function (data, query, startPath, typeFilter) {
			var self = this;
			$('#fm-search-banner').remove();

			var scopeLabel = startPath ? startPath : (window.pixgooFmData.root_label || 'Entire Root');
			var typeBadgeHtml = '';
			if (typeFilter && typeFilter !== 'all') {
				typeBadgeHtml = '<span class="fm-search-type-badge">' + self.escapeHtml(typeFilter.toUpperCase()) + '</span>';
			}

			var truncHtml = '';
			if (data.is_truncated) {
				if (data.truncate_reason === 'max_results') {
					truncHtml = '<span class="fm-search-banner-truncated" title="Search capped at maximum 200 items"><span class="dashicons dashicons-warning"></span> Max 200 results reached. Refine keyword for more.</span>';
				} else if (data.truncate_reason === 'timeout') {
					truncHtml = '<span class="fm-search-banner-truncated" title="Search timed out after 6 seconds"><span class="dashicons dashicons-clock"></span> Timed out (6s limit). Partial results shown.</span>';
				}
			}

			var countText = (data.total || 0) + ' ' + ((data.total === 1) ? 'item' : 'items') + ' found';

			var html = '<div id="fm-search-banner" class="fm-search-banner fm-fade-in">' +
				'<div class="fm-search-banner-left">' +
					'<span class="dashicons dashicons-search fm-search-banner-icon"></span>' +
					'<span class="fm-search-banner-title">Results for "<strong>' + self.escapeHtml(query) + '</strong>"</span>' +
					'<span class="fm-search-scope-badge"><span class="dashicons dashicons-category"></span> ' + self.escapeHtml(scopeLabel) + (startPath ? ' (recursive)' : '') + '</span>' +
					typeBadgeHtml +
					'<span class="fm-search-count-pill">' + countText + '</span>' +
					truncHtml +
				'</div>' +
				'<div class="fm-search-banner-right">' +
					'<button type="button" id="btn-fm-clear-search" class="fm-banner-btn" title="Exit Search & Return to Folder">' +
						'<span class="dashicons dashicons-no-alt"></span> Clear Search / Return' +
					'</button>' +
				'</div>' +
			'</div>';

			$('#pixgoo-fm-table').before(html);
		},

		/**
		 * Exit search mode and restore current folder view
		 */
		clearSearch: function () {
			var self = this;
			self.isSearching = false;
			self.searchQuery = '';
			self.searchResults = [];
			$('#fm-search-banner').remove();
			$('#fm-search-pill').hide();
			$('#pixgoo-fm-search-input').val('');
			self.loadDirectory(self.currentPath || '');
		},

		/**
		 * Navigate to the containing folder of a file result and highlight it
		 */
		navigateToContainingFolder: function (filePath) {
			var self = this;
			var parentFolder = filePath.indexOf('/') !== -1 ? filePath.substring(0, filePath.lastIndexOf('/')) : '';
			self.pendingHighlightPath = filePath;
			self.isSearching = false;
			$('#fm-search-banner').remove();
			$('#fm-search-pill').hide();
			$('#pixgoo-fm-search-input').val('');
			self.selectTreeNode(parentFolder);
		},

		/**
		 * Render clickable breadcrumb items
		 */
		renderBreadcrumbs: function (path) {
			var $container = $('#pixgoo-fm-breadcrumb');
			$container.empty();

			var isRoot = !path;
			var rootClass = isRoot ? 'breadcrumb-item root is-current' : 'breadcrumb-item root';
			$container.append('<span class="' + rootClass + '" data-path="">' + (window.pixgooFmData.root_label || 'public_html') + '</span>');

			if (!path) {
				return;
			}

			var parts = path.split('/').filter(Boolean);
			var current = '';

			parts.forEach(function (part, idx) {
				current = current ? current + '/' + part : part;
				var isLast = (idx === parts.length - 1);
				var itemClass = isLast ? 'breadcrumb-item is-current' : 'breadcrumb-item';
				$container.append('<span class="breadcrumb-separator"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span>');
				$container.append('<span class="' + itemClass + '" data-path="' + current + '">' + PixGooFM.escapeHtml(part) + '</span>');
			});
		},

		/**
		 * Update checked selections & state of toolbar buttons
		 */
		updateSelections: function () {
			var self = this;
			this.selectedPaths = [];

			$('#pixgoo-fm-table .fm-select-checkbox:checked').each(function () {
				self.selectedPaths.push({
					path: $(this).data('path'),
					type: $(this).data('type')
				});
			});

			this.updateToolbarButtons();
		},

		/**
		 * Enable/disable action buttons in top toolbar based on selection count & history state
		 */
		updateToolbarButtons: function () {
			var count = this.selectedPaths.length;
			var isRoot = !this.currentPath;

			// Navigation Group
			$('#btn-fm-back, #btn-pixgoo-fm-back').prop('disabled', this.historyIndex <= 0);
			$('#btn-fm-forward, #btn-pixgoo-fm-forward').prop('disabled', this.historyIndex >= this.historyStack.length - 1);
			$('#btn-fm-up, #btn-pixgoo-fm-up').prop('disabled', isRoot);

			// Selection actions
			$('#btn-fm-download, #btn-pixgoo-fm-download').prop('disabled', count === 0);
			$('#btn-fm-copy, #btn-pixgoo-fm-copy').prop('disabled', count === 0);
			$('#btn-fm-cut').prop('disabled', count === 0);
			$('#btn-fm-delete, #btn-pixgoo-fm-delete').prop('disabled', count === 0);
			$('#btn-fm-duplicate').prop('disabled', count === 0);
			$('#btn-fm-rename, #btn-pixgoo-fm-rename').prop('disabled', count !== 1);
			$('#btn-fm-preview').prop('disabled', count !== 1);

			// Resize & Rotate is enabled only when exactly 1 raster image file is selected
			var isSingleImage = false;
			if (count === 1 && this.selectedPaths[0]) {
				var singleItem = this.selectedPaths[0];
				var ext = (singleItem.path || '').split('.').pop().toLowerCase();
				var rasterExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
				if (singleItem.type !== 'folder' && rasterExts.indexOf(ext) !== -1) {
					isSingleImage = true;
				}
			}
			$('#btn-fm-resize-rotate').prop('disabled', !isSingleImage);

			// Clipboard Paste
			var hasClipboard = this.clipboard && this.clipboard.paths && this.clipboard.paths.length > 0;
			$('#btn-fm-paste').prop('disabled', !hasClipboard);

			// Placeholders for Undo / Redo / Columns view
			$('#btn-fm-undo, #btn-fm-redo, #btn-fm-view-columns').prop('disabled', true);

			// Permission-aware UI guidance for non-admin users
			if (this.currentFolderPerm && !this.currentFolderPerm.is_admin) {
				var eff = this.currentFolderPerm.effective_level;
				if (eff === 'view' || eff === 'none') {
					var viewTip = 'You have view-only access to this folder';
					$('#btn-fm-upload, #btn-fm-new-folder, #btn-fm-new-file, #btn-fm-copy, #btn-pixgoo-fm-copy, #btn-fm-cut, #btn-fm-paste, #btn-fm-delete, #btn-pixgoo-fm-delete, #btn-fm-duplicate, #btn-fm-rename, #btn-pixgoo-fm-rename, #btn-fm-resize-rotate')
						.prop('disabled', true)
						.attr('title', viewTip)
						.addClass('fm-perm-disabled');
				} else if (eff === 'edit') {
					$('#btn-fm-upload, #btn-fm-new-folder, #btn-fm-new-file')
						.prop('disabled', false)
						.removeClass('fm-perm-disabled');
					$('#btn-fm-delete, #btn-pixgoo-fm-delete')
						.prop('disabled', true)
						.attr('title', 'You do not have permission to delete items in this folder')
						.addClass('fm-perm-disabled');
				} else {
					$('#btn-fm-upload, #btn-fm-new-folder, #btn-fm-new-file')
						.prop('disabled', false)
						.removeClass('fm-perm-disabled');
				}
			} else if (this.currentFolderPerm && this.currentFolderPerm.is_admin) {
				$('#btn-fm-upload, #btn-fm-new-folder, #btn-fm-new-file')
					.prop('disabled', false)
					.removeClass('fm-perm-disabled');
			}

			// Operation Restrictions pass (always wins)
			this.applyRestrictionsToToolbar();
		},

		/**
		 * Apply user operation restrictions to toolbar buttons (highest precedence)
		 */
		
		cleanupToolbarDividers: function (toolbarEl) {
			if (!toolbarEl) return;
			var children = toolbarEl.children;
			var visible = [];
			for (var i = 0; i < children.length; i++) {
				if (children[i].style.display !== 'none' && !children[i].classList.contains('fm-cm-divider')) {
					visible.push(children[i]);
				}
			}
			// Remove all old dividers
			var i = children.length - 1;
			while (i >= 0) {
				if (children[i].classList.contains('fm-cm-divider')) {
					toolbarEl.removeChild(children[i]);
				}
				i--;
			}
			// Add new ones
			for (var j = 0; j < visible.length - 1; j++) {
				var divider = document.createElement('div');
				divider.className = 'fm-cm-divider';
				toolbarEl.insertBefore(divider, visible[j].nextSibling);
			}
		},
applyRestrictionsToToolbar: function () {
			if (!this.myRestrictions || this.myRestrictions.is_admin) {
				return;
			}
			var forbidden = this.myRestrictions.forbidden || [];
			if (forbidden.length > 0) {
				var forbiddenMap = {
					'upload': '#btn-fm-upload, #btn-pixgoo-fm-upload',
					'mkfile': '#btn-fm-new-file',
					'mkdir': '#btn-fm-new-folder, #btn-pixgoo-fm-new-folder',
					'duplicate': '#btn-fm-duplicate',
					'rename': '#btn-fm-rename, #btn-pixgoo-fm-rename',
					'cut': '#btn-fm-cut',
					'copy': '#btn-fm-copy, #btn-pixgoo-fm-copy',
					'paste': '#btn-fm-paste',
					'resize': '#btn-fm-resize-rotate',
					'delete': '#btn-fm-delete, #btn-pixgoo-fm-delete',
					'trash': '#btn-fm-trash-bin',
					'download': '#btn-fm-download, #btn-pixgoo-fm-download'
				};
				var forbMsg = 'This action is not available for your account';

				for (var fKey in forbiddenMap) {
					if (forbiddenMap.hasOwnProperty(fKey) && this.isOpForbidden(fKey)) {
						$(forbiddenMap[fKey])
							.prop('disabled', true)
							.attr('title', forbMsg)
							.addClass('fm-perm-disabled');
					}
				}

				if (this.isOpForbidden('search')) {
					$('#pixgoo-fm-search-input')
						.prop('disabled', true)
						.attr('title', forbMsg)
						.attr('placeholder', 'Search is disabled for your account')
						.val('')
						.addClass('fm-perm-disabled')
						.css({ 'cursor': 'not-allowed', 'opacity': '0.5' });
					$('#btn-fm-search-toggle')
						.prop('disabled', true)
						.attr('title', forbMsg)
						.addClass('fm-perm-disabled');
					$('#btn-fm-search-wrapper')
						.addClass('fm-perm-disabled')
						.css({ 'pointer-events': 'none', 'opacity': '0.6' });
				}
			}

			// UI Flag: toolbar_disabled
			this.cleanupToolbarDividers(document.querySelector('.fm-toolbar'));
			if (this.isUiFlagOn('toolbar_disabled')) {
				var hideSelector = '#btn-fm-new-folder, #btn-pixgoo-fm-new-folder, #btn-fm-new-file, #btn-pixgoo-fm-new-file, #btn-fm-upload, #btn-pixgoo-fm-upload, #btn-fm-download, #btn-pixgoo-fm-download, #btn-fm-undo, #btn-fm-redo, #btn-fm-copy, #btn-pixgoo-fm-copy, #btn-fm-cut, #btn-fm-paste, #btn-fm-delete, #btn-pixgoo-fm-delete, #btn-fm-rename, #btn-pixgoo-fm-rename, #btn-fm-duplicate, #btn-fm-resize-rotate, #btn-fm-info, #btn-fm-trash-bin, #btn-fm-settings, #btn-fm-search-wrapper, .fm-size-toggle-wrap, #fm-calc-size-toggle';

				$(hideSelector).attr('data-fm-ui-hidden', '1').hide();

				var $tb = $('#pixgoo-fm-toolbar');

				// Hide groups if all buttons inside are marked hidden and group contains no other controls
				$tb.find('.fm-toolbar-group').each(function () {
					var $group = $(this);
					var $buttons = $group.find('button');
					var hasOtherControls = $group.find('.fm-dropdown-wrapper, input, select').length > 0;
					if (!hasOtherControls) {
						if ($buttons.length > 0) {
							var $hiddenButtons = $group.find('button[data-fm-ui-hidden="1"]');
							if ($buttons.length === $hiddenButtons.length) {
								$group.attr('data-fm-ui-hidden', '1').hide();
							}
						} else {
							$group.attr('data-fm-ui-hidden', '1').hide();
						}
					}
				});

				// Hide dividers if preceding or following sibling control/group is marked hidden or missing
				$tb.find('.fm-toolbar-divider').each(function () {
					var $div = $(this);
					var $prev = $div.prevAll('.fm-toolbar-group, .fm-search-wrapper, .fm-dropdown-wrapper').first();
					var $next = $div.nextAll('.fm-toolbar-group, .fm-search-wrapper, .fm-dropdown-wrapper').first();

					var prevHidden = !$prev.length || $prev.attr('data-fm-ui-hidden') === '1';
					var nextHidden = !$next.length || $next.attr('data-fm-ui-hidden') === '1';

					if (prevHidden || nextHidden) {
						$div.attr('data-fm-ui-hidden', '1').hide();
					}
				});
			}
		},

		/**
		 * Handle Copy or Cut to clipboard
		 */
		handleCopyCut: function (action) {
			var checkOp = (action === 'cut') ? 'cut' : 'copy';
			if (this.isOpForbidden(checkOp)) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var now = Date.now();
			if (this._lastCopyCutTime && (now - this._lastCopyCutTime < 350)) {
				return;
			}
			this._lastCopyCutTime = now;

			if (!this.selectedPaths.length) return;
			this.clipboard = {
				action: action,
				paths: $.extend(true, [], this.selectedPaths)
			};
			var count = this.selectedPaths.length;
			this.showToast((action === 'copy' ? 'Copied ' : 'Cut ') + count + ' item(s) to clipboard.', 'info');
			this.updateToolbarButtons();
		},

		/**
		 * Handle Paste from clipboard into current path with conflict detection & multi-item resolution
		 */
		handlePaste: function () {
			if (this.isOpForbidden('paste')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			if (!this.clipboard || !this.clipboard.paths || !this.clipboard.paths.length) {
				this.showToast('Clipboard is empty.', 'error');
				return;
			}

			var action = this.clipboard.action;
			var clipboardPaths = this.clipboard.paths;
			var targetDir = this.currentPath;

			var items = clipboardPaths.map(function (s) {
				var p = (typeof s === 'object' && s && s.path) ? s.path : s;
				var name = p.split('/').pop();
				return { path: p, name: name };
			});

			// Filter out same-path cut/paste (no-op move)
			if (action === 'cut') {
				var validItems = [];
				var skippedSamePath = 0;
				items.forEach(function (item) {
					var itemParent = item.path.indexOf('/') !== -1 ? item.path.substring(0, item.path.lastIndexOf('/')) : '';
					if (itemParent === targetDir) {
						skippedSamePath++;
					} else {
						validItems.push(item);
					}
				});

				if (validItems.length === 0 && skippedSamePath > 0) {
					self.showToast('Source and destination are identical. Nothing moved.', 'info');
					return;
				}
				items = validItems;
			}

			if (!items.length) return;

			// Fetch existing items in target directory to check for collisions
			var existingMap = {};
			(this.tableItems || []).forEach(function (it) {
				if (it && it.name) {
					existingMap[it.name] = it;
				}
			});

			var conflicts = [];
			var nonConflicts = [];

			items.forEach(function (it) {
				if (existingMap[it.name]) {
					conflicts.push({
						sourceItem: it,
						targetItem: existingMap[it.name],
						name: it.name,
						isDir: !!(existingMap[it.name].type === 'folder' || existingMap[it.name].is_dir)
					});
				} else {
					nonConflicts.push(it);
				}
			});

			// If no conflicts exist, execute paste directly
			if (conflicts.length === 0) {
				self.executePasteBatch(items.map(function (i) { return i.path; }), {}, action, targetDir);
				return;
			}

			// Open conflict resolution sequence
			self.resolvePasteConflicts(conflicts, nonConflicts, action, targetDir);
		},

		/**
		 * Sequentially resolve paste conflicts with Apply-to-all and Skip support
		 */
		resolvePasteConflicts: function (conflicts, nonConflicts, action, targetDir) {
			var self = this;
			var totalConflicts = conflicts.length;
			var resolvedDecisions = []; // [{ path: string, resolution: 'rename'|'replace'|'skip' }]
			var applyAllResolution = null;

			var processIndex = function (index) {
				if (index >= conflicts.length) {
					// All conflicts resolved -> Compile items to process
					var pathsToProcess = [];
					var resolutionMap = {};

					// Add non-conflicting items
					nonConflicts.forEach(function (it) {
						pathsToProcess.push(it.path);
					});

					// Add resolved items (unless skipped)
					resolvedDecisions.forEach(function (decision) {
						if (decision.resolution !== 'skip') {
							pathsToProcess.push(decision.path);
							resolutionMap[decision.path] = decision.resolution;
						}
					});

					if (pathsToProcess.length === 0) {
						self.showToast('Paste operation cancelled / all conflicting items skipped.', 'info');
						return;
					}

					self.executePasteBatch(pathsToProcess, resolutionMap, action, targetDir);
					return;
				}

				var currentConflict = conflicts[index];

				// If user previously selected "Apply to all remaining conflicts"
				if (applyAllResolution) {
					resolvedDecisions.push({
						path: currentConflict.sourceItem.path,
						resolution: applyAllResolution
					});
					processIndex(index + 1);
					return;
				}

				// Show conflict dialog for this item
				self.showTargetConflictDialog({
					fileName: currentConflict.name,
					isDir: currentConflict.isDir,
					sourceItem: currentConflict.sourceItem,
					targetItem: currentConflict.targetItem,
					conflictIndex: index + 1,
					totalConflicts: totalConflicts,
					onChoice: function (choice, applyAll) {
						if (applyAll && totalConflicts > 1) {
							applyAllResolution = choice;
						}
						resolvedDecisions.push({
							path: currentConflict.sourceItem.path,
							resolution: choice
						});
						processIndex(index + 1);
					},
					onCancel: function () {
						self.showToast('Paste cancelled.', 'info');
					}
				});
			};

			processIndex(0);
		},

		/**
		 * Show Dark-Themed Target Conflict Dialog matching Screenshot_119.png specification
		 */
		showTargetConflictDialog: function (options) {
			var self = this;
			var fileName = options.fileName || 'Item';
			var isDir = !!options.isDir;
			var conflictIndex = options.conflictIndex || 1;
			var totalConflicts = options.totalConflicts || 1;
			var isMultiple = totalConflicts > 1;

			var replaceLabel = isDir ? 'Merge and replace' : 'Replace';

			$('#fm-target-conflict-backdrop').remove();

			// Hover & Active styles via element events
			var primaryBtnHover = "this.style.background='#8F1B5A'; this.style.borderColor='#8F1B5A';";
			var primaryBtnOut = "this.style.background='#A61E69'; this.style.borderColor='#A61E69';";
			var secondaryBtnHover = "this.style.background='rgba(255,255,255,0.06)'; this.style.color='#ffffff';";
			var secondaryBtnOut = "this.style.background='transparent'; this.style.color='#d4d7df';";

			var counterBadge = isMultiple
				? '<span style="font-size: 11px; background: rgba(56, 189, 248, 0.1); color: #38bdf8; padding: 2px 8px; border-radius: 12px; font-weight: 600; border: 1px solid rgba(56, 189, 248, 0.2); margin-left: 8px;">Conflict ' + conflictIndex + ' of ' + totalConflicts + '</span>'
				: '';

			var applyAllSection = isMultiple
				? '<div style="margin-top: 18px; padding-top: 14px; border-top: 1px solid rgba(255, 255, 255, 0.05); display: flex; align-items: center; gap: 8px;">' +
					'<input type="checkbox" id="fm-conflict-apply-all" style="cursor: pointer; width: 16px; height: 16px; accent-color: #A61E69; border-radius: 4px; border: 1px solid rgba(255,255,255,0.15); background: transparent;" />' +
					'<label for="fm-conflict-apply-all" style="font-size: 13px; color: #8f97a9; cursor: pointer; user-select: none;">Apply to all remaining conflicts (' + (totalConflicts - conflictIndex + 1) + ')</label>' +
				  '</div>'
				: '';

			var skipButton = isMultiple
				? '<button type="button" id="fm-conflict-btn-skip" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: transparent; color: #d4d7df; border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; margin-right: auto; transition: all 0.15s ease;" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">' +
					'<span class="dashicons dashicons-controls-forward" style="font-size: 15px; width: 15px; height: 15px; line-height: 15px; color: #8f97a9;"></span> Skip this file' +
				  '</button>'
				: '';

			// Prepare dates and sizes for source and target items
			var sourceSize = 'Unknown size';
			var sourceMtime = 'Unknown date';
			var targetSize = 'Unknown size';
			var targetMtime = 'Unknown date';

			if (isDir) {
				sourceSize = 'Folder';
				targetSize = 'Folder';
			}

			if (options.sourceItem) {
				if (!isDir) {
					sourceSize = options.sourceItem.size_formatted || self.formatBytes(options.sourceItem.size || 0);
				}
				sourceMtime = 'modified on ' + self.formatDate(options.sourceItem.modified);
			}
			if (options.targetItem) {
				if (!isDir) {
					targetSize = options.targetItem.size_formatted || self.formatBytes(options.targetItem.size || 0);
				}
				targetMtime = 'modified on ' + self.formatDate(options.targetItem.modified);
			}

			var iconInfo = self.getFileTypeIcon(fileName);

			var dialogBodyText = '<p style="margin: 0 0 6px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">The following ' + (isDir ? 'folder' : 'file') + ' already exists:</p>' +
				'<div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; padding: 10px 14px; margin-bottom: 16px; font-family: monospace; font-size: 12.5px; color: #f1f5f9; word-break: break-all;">' +
				self.escapeHtml(fileName) +
				'</div>' +
				'<p style="margin: 0 0 10px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">Would you like to replace the existing ' + (isDir ? 'folder' : 'file') + ':</p>' +
				
				// Target/Destination File Box
				'<div style="background: rgba(255, 255, 255, 0.02); border: 1px solid rgba(255, 255, 255, 0.05); border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 14px; margin-bottom: 14px;">' +
				'<div style="padding: 10px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; shrink-0: 0;">' +
				'<span class="dashicons ' + iconInfo.icon + ' ' + iconInfo.colorClass + '" style="font-size: 24px; width: 24px; height: 24px; line-height: 24px;"></span>' +
				'</div>' +
				'<div style="display: flex; flex-direction: column; gap: 2px;">' +
				'<span style="font-size: 13.5px; font-weight: 600; color: #ffffff;">' + targetSize + '</span>' +
				'<span style="font-size: 12px; color: #8f97a9;">' + targetMtime + '</span>' +
				'</div>' +
				'</div>' +

				'<p style="margin: 0 0 10px 0; font-size: 12.5px; color: #8f97a9; font-weight: 500;">with this one?</p>' +

				// Source/Incoming File Box
				'<div style="background: rgba(255, 255, 255, 0.02); border: 1px solid rgba(255, 255, 255, 0.05); border-radius: 12px; padding: 12px 14px; display: flex; align-items: center; gap: 14px; margin-bottom: 4px;">' +
				'<div style="padding: 10px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.05); border-radius: 8px; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; shrink-0: 0;">' +
				'<span class="dashicons ' + iconInfo.icon + ' ' + iconInfo.colorClass + '" style="font-size: 24px; width: 24px; height: 24px; line-height: 24px;"></span>' +
				'</div>' +
				'<div style="display: flex; flex-direction: column; gap: 2px;">' +
				'<span style="font-size: 13.5px; font-weight: 600; color: #ffffff;">' + sourceSize + '</span>' +
				'<span style="font-size: 12px; color: #8f97a9;">' + sourceMtime + '</span>' +
				'</div>' +
				'</div>';

			var $dialog = $(
				'<div id="fm-target-conflict-backdrop" class="pixgoo-fm-modal-backdrop pixgoo-fm-wrapper" style="position: fixed; inset: 0; background: rgba(17,24,39,0.65); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 100000200 !important; font-family: Red Hat Display, Inter, -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif;">' +
				'<div class="pixgoo-fm-modal-dialog" style="background: #0f1118; color: #ffffff; width: 500px; max-width: 95vw; border-radius: 16px; box-shadow: 0 30px 70px rgba(0,0,0,0.45); border: 1px solid rgba(255,255,255,0.05); overflow: hidden; display: flex; flex-direction: column;">' +
				// Header
				'<div style="display: flex; align-items: center; justify-content: space-between; padding: 18px 24px; border-bottom: 1px solid rgba(255, 255, 255, 0.05); background: #111421;">' +
				'<div style="display: flex; align-items: center; gap: 12px;">' +
				'<div style="padding: 8px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.2); color: #f59e0b; border-radius: 12px; display: flex; align-items: center; justify-content: center;">' +
				'<span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px; line-height: 20px; color: #f59e0b;"></span>' +
				'</div>' +
				'<div>' +
				'<div style="display: flex; align-items: center;">' +
				'<h3 style="margin: 0; font-size: 16px; font-weight: 700; color: #ffffff; line-height: 1.2;">Target conflict</h3>' +
				counterBadge +
				'</div>' +
				'<p style="margin: 2px 0 0 0; font-size: 11.5px; color: #8f97a9;">Conflict detected during paste operation</p>' +
				'</div>' +
				'</div>' +
				'<button type="button" id="fm-conflict-close-btn" title="Cancel" style="background: none; border: none; font-size: 22px; line-height: 1; color: #8f97a9; cursor: pointer; padding: 4px; margin: 0; transition: color 0.15s;" onmouseover="this.style.color=\'#ffffff\'" onmouseout="this.style.color=\'#8f97a9\'">&times;</button>' +
				'</div>' +
				// Body
				'<div style="padding: 24px 24px 20px 24px; font-size: 13.5px; color: #f3f4f6; line-height: 1.5; background: #0f1118;">' +
				dialogBodyText +
				applyAllSection +
				'</div>' +
				// Footer Actions
				'<div style="display: flex; justify-content: flex-end; align-items: center; gap: 8px; padding: 18px 24px; border-top: 1px solid rgba(255, 255, 255, 0.05); background: rgba(17, 20, 33, 0.9);">' +
				skipButton +
				'<button type="button" id="fm-conflict-btn-rename" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: transparent; color: #d4d7df; border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.15s ease;" onmouseover="' + secondaryBtnHover + '" onmouseout="' + secondaryBtnOut + '">' +
				'<span class="dashicons dashicons-admin-page" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px;"></span> Paste with new name' +
				'</button>' +
				'<button type="button" id="fm-conflict-btn-replace" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: #A61E69; color: #ffffff; border: 1px solid #A61E69; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; transition: all 0.15s ease;" onmouseover="' + primaryBtnHover + '" onmouseout="' + primaryBtnOut + '">' +
				'<span class="dashicons dashicons-dismiss" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px;"></span> ' + replaceLabel +
				'</button>' +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($dialog);

			var closeDialog = function () {
				$dialog.fadeOut(150, function () { $(this).remove(); });
			};

			$dialog.find('#fm-conflict-close-btn').on('click', function () {
				closeDialog();
				if (typeof options.onCancel === 'function') options.onCancel();
			});

			$dialog.find('#fm-conflict-btn-rename').on('click', function () {
				var applyAll = $('#fm-conflict-apply-all').is(':checked');
				closeDialog();
				if (typeof options.onChoice === 'function') options.onChoice('rename', applyAll);
			});

			$dialog.find('#fm-conflict-btn-replace').on('click', function () {
				var applyAll = $('#fm-conflict-apply-all').is(':checked');
				closeDialog();
				if (typeof options.onChoice === 'function') options.onChoice('replace', applyAll);
			});

			$dialog.find('#fm-conflict-btn-skip').on('click', function () {
				var applyAll = $('#fm-conflict-apply-all').is(':checked');
				closeDialog();
				if (typeof options.onChoice === 'function') options.onChoice('skip', applyAll);
			});
		},

		/**
		 * Execute backend paste batch with resolutions
		 */
		executePasteBatch: function (paths, resolutions, action, targetDir) {
			var checkOp = (action === 'cut') ? 'cut' : 'copy';
			if (this.isOpForbidden(checkOp)) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var actionType = action === 'cut' ? 'move' : 'copy';
			var actionTitle = action === 'cut' ? 'Move' : 'Copy';
			var ajaxAction = action === 'cut' ? 'pixgoo_fm_move' : 'pixgoo_fm_copy';

			this.showToast((action === 'cut' ? 'Moving' : 'Copying') + ' ' + paths.length + ' item(s)...', 'info');

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: ajaxAction,
					paths: JSON.stringify(paths),
					resolutions: JSON.stringify(resolutions || {}),
					destination: targetDir,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					if (res && res.success) {
						if (res.data && res.data.background) {
							self.startJobProgress(res.data.job_id, actionType, null, function () {
								if (action === 'cut') {
									self.clipboard = null;
									self.updateToolbarButtons();
								}
							});
						} else {
							var succArray = actionType === 'move' ? (res.data && res.data.moved) : (res.data && res.data.copied);
							var succCount = Array.isArray(succArray) ? succArray.length : paths.length;
							var failedItems = (res.data && Array.isArray(res.data.failed)) ? res.data.failed : [];
							var failedCount = failedItems.length;

							if (failedCount > 0 && succCount > 0) {
								var hasTimeout = failedItems.some(function (f) {
									return (f.reason || f.error || '').indexOf('time limit') !== -1;
								});
								var suffix = hasTimeout ? ' (time budget reached)' : '';
								self.showToast(succCount + ' item(s) ' + actionTitle.toLowerCase() + 'd, ' + failedCount + ' item(s) remaining' + suffix + ' — please retry.', 'warning');
							} else if (failedCount > 0 && succCount === 0) {
								var firstReason = (failedItems[0] && (failedItems[0].reason || failedItems[0].error)) ? ': ' + (failedItems[0].reason || failedItems[0].error) : '';
								self.showToast('Failed to ' + actionTitle.toLowerCase() + ' items' + firstReason, 'error');
							} else {
								self.showToast(actionTitle + 'd ' + succCount + ' item(s) successfully.', 'success');
							}

							if (action === 'cut') {
								self.clipboard = null;
								self.updateToolbarButtons();
							}

							self.invalidateDirCache(targetDir);
							self.loadDirectory(targetDir);
							self.loadRootTree();
						}
					} else {
						var errMsg = (res && res.data && res.data.message) ? res.data.message : ('Failed to ' + actionTitle.toLowerCase() + ' items.');
						self.showToast(errMsg, 'error');
					}
				},
				error: function () {
					self.showToast('Server error while pasting items.', 'error');
				}
			});
		},

		/**
		 * Handle Duplicate selected items
		 */
		handleDuplicate: function () {
			if (this.isOpForbidden('duplicate')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var now = Date.now();
			if (this._lastDuplicateTime && (now - this._lastDuplicateTime < 350)) {
				return;
			}
			this._lastDuplicateTime = now;

			if (!this.selectedPaths.length) return;

			var total = this.selectedPaths.length;
			var completed = 0;

			this.selectedPaths.forEach(function (item) {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_duplicate',
						path: item.path,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						completed++;
						if (completed === total) {
							self.showToast('Duplicated ' + total + ' item(s).', 'success');
							self.invalidateDirCache(self.currentPath);
							self.loadDirectory(self.currentPath);
						}
					},
					error: function () {
						completed++;
						if (completed === total) {
							self.loadDirectory(self.currentPath);
						}
					}
				});
			});
		},

		/**
		 * Switch view mode between 'list' and 'icons'
		 */
		setViewMode: function (mode) {
			this.viewMode = mode;
			$('#btn-fm-view-list').toggleClass('active', mode === 'list');
			$('#btn-fm-view-icons').toggleClass('active', mode === 'icons');
			if (mode === 'icons') {
				this.renderIconGrid(this.tableItems);
			} else {
				this.renderTable(this.tableItems);
			}
		},

		/**
		 * Render items in responsive grid icon view
		 */
		renderIconGrid: function (items) {
			var self = this;
			var $container = $('#pixgoo-fm-table');

			if (!items || items.length === 0) {
				$container.html('<div class="fm-empty-state"><span class="dashicons dashicons-format-image"></span> This folder is empty.</div>');
				this.renderPaginationBar(0);
				return;
			}

			var sorted = this.sortItems(items);
			this.displayedItems = sorted;
			this.renderedStartIndex = 0;
			this.renderedEndIndex = sorted.length - 1;

			var html = '<div class="pixgoo-fm-icon-grid fm-fade-in">';

			sorted.forEach(function (item, idx) {
				html += self.renderGridItemHtml(item, idx);
			});

			html += '</div>';
			$container.html(html);

			// Grid item selection
			$container.find('.fm-grid-item').on('click', function (e) {
				var idx = parseInt($(this).data('idx'), 10);
				self.handleRowClick(idx, e);
				$container.find('.fm-grid-item').removeClass('selected');
				self.selectedPaths.forEach(function (s) {
					$container.find('.fm-grid-item[data-path="' + self.escapeHtml(s.path) + '"]').addClass('selected');
				});
			});

			// Double click to open folder/file or navigate from search
			$container.find('.fm-grid-item').on('dblclick', function () {
				var path = $(this).data('path');
				var type = $(this).data('type');
				if (self.isSearching) {
					if (type === 'folder') {
						self.clearSearch();
						self.selectTreeNode(path);
					} else {
						self.navigateToContainingFolder(path);
					}
					return;
				}
				if (type === 'folder') {
					self.selectTreeNode(path);
				} else {
					self.triggerFileAction(path, 'open');
				}
			});

			if (this.pendingHighlightPath) {
				var targetHighlight = this.pendingHighlightPath;
				this.pendingHighlightPath = null;
				setTimeout(function () {
					var $item = $container.find('.fm-grid-item[data-path="' + self.escapeHtml(targetHighlight) + '"]');
					if ($item.length) {
						self.selectedPaths = [{ path: targetHighlight, type: 'file' }];
						$container.find('.fm-grid-item').removeClass('selected');
						$item.addClass('selected');
						self.updateToolbarButtons();
						if ($item[0].scrollIntoView) {
							$item[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
						}
						$item.addClass('fm-row-highlight');
						setTimeout(function () {
							$item.removeClass('fm-row-highlight');
						}, 2500);
					}
				}, 120);
			}

			// Right click context menu
			$container.find('.fm-grid-item').on('contextmenu', function (e) {
				e.preventDefault();
				e.stopPropagation();
				var path = $(this).data('path');
				var idx = parseInt($(this).data('idx'), 10);
				self.handleContextMenu(e, path, idx);
			});

			this.renderPaginationBar(sorted.length);
		},

		/**
		 * Build full HTTP URL for a file relative path
		 */
		buildFileUrl: function (relativePath) {
			if (!relativePath) return '';
			var cleanPath = (relativePath || '').replace(/^\/+/, '');

			// Protected directories (.htaccess blocked: trash, backups, temp) route through authenticated admin streaming
			if (cleanPath.indexOf('pixgoo/trash') !== -1 || cleanPath.indexOf('pixgoo/backups') !== -1 || cleanPath.indexOf('pixgoo/temp') !== -1) {
				if (window.pixgooFmData && window.pixgooFmData.ajax_url && window.pixgooFmData.nonce) {
					return window.pixgooFmData.ajax_url + '?action=pixgoo_fm_stream_file&path=' + encodeURIComponent(cleanPath) + '&_ajax_nonce=' + window.pixgooFmData.nonce;
				}
			}

			var basePrefix = (window.pixgooFmData && window.pixgooFmData.root_url_prefix)
				? window.pixgooFmData.root_url_prefix.replace(/\/+$/, '')
				: ((window.pixgooFmData && window.pixgooFmData.site_url) ? window.pixgooFmData.site_url.replace(/\/+$/, '') : '');
			return basePrefix + '/' + cleanPath;
		},

		/**
		 * Modern Lightbox Image Viewer with Zoom/Pan, Next/Previous navigation (Popup Dialog style)
		 */
		openImageLightbox: function (targetPath) {
			var self = this;
			$('.pixgoo-fm-lightbox-backdrop').remove();

			// Build directory-scoped image list from current this.tableItems (or this.items) in active folder
			var imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp'];
			var currentItems = (this.tableItems && Array.isArray(this.tableItems)) ? this.tableItems : ((this.items && Array.isArray(this.items)) ? this.items : []);
			var imageList = currentItems.filter(function (item) {
				if (item.type !== 'file') return false;
				var name = item.name || item.path.split('/').pop();
				if (name.charAt(0) === '.') return false; // Skip dot/hidden files
				var ext = (item.extension || name.split('.').pop() || '').toLowerCase();
				return item.is_image || imageExts.indexOf(ext) !== -1;
			});

			if (!imageList.length) {
				imageList = [{ path: targetPath, name: targetPath.split('/').pop(), size: 0 }];
			}

			var currentIndex = 0;
			for (var i = 0; i < imageList.length; i++) {
				if (imageList[i].path === targetPath) {
					currentIndex = i;
					break;
				}
			}

			var zoomInIcon = '<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="11" y1="8" x2="11" y2="14"></line><line x1="8" y1="11" x2="14" y2="11"></line></svg>';
			var zoomOutIcon = '<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="8" y1="11" x2="14" y2="11"></line></svg>';

			// Two-state Zoom (100% vs 120%)
			var isZoomed = false;

			var $backdrop = $(
				'<div class="pixgoo-fm-lightbox-backdrop" role="dialog" aria-modal="true" aria-label="Image Preview">' +
				'<div class="pixgoo-fm-lightbox-dialog">' +
				'<div class="pixgoo-fm-lightbox-header">' +
				'<div class="pixgoo-fm-lightbox-header-top">' +
				'<div class="pixgoo-fm-lightbox-title-group">' +
				'<span class="dashicons dashicons-format-image pixgoo-fm-lightbox-icon"></span>' +
				'<span class="pixgoo-fm-lightbox-main-title">Image Preview</span>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-header-actions">' +
				'<button type="button" class="pixgoo-fm-lightbox-btn pixgoo-fm-lightbox-zoom-toggle" title="Zoom In (120%)" aria-label="Zoom In">' +
				zoomInIcon +
				'</button>' +
				'<button type="button" class="pixgoo-fm-lightbox-btn pixgoo-fm-lightbox-download-btn" title="Download File" aria-label="Download File">' +
				'<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>' +
				'</button>' +
				'<button type="button" class="pixgoo-fm-lightbox-btn pixgoo-fm-lightbox-close" title="Close (Esc)" aria-label="Close (Esc)">' +
				'<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
				'</button>' +
				'</div>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-subhead">' +
				'<span class="dashicons dashicons-media-default pixgoo-fm-lightbox-subicon"></span>' +
				'<span class="pixgoo-fm-lightbox-filename"></span>' +
				'<span class="pixgoo-fm-lightbox-divider">|</span>' +
				'<span class="pixgoo-fm-lightbox-size"></span>' +
				'<span class="pixgoo-fm-lightbox-bullet">•</span>' +
				'<span class="pixgoo-fm-lightbox-res">Calculating...</span>' +
				'</div>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-body">' +
				'<button type="button" class="pixgoo-fm-lightbox-nav pixgoo-fm-lightbox-prev" title="Previous Image (Left Arrow)" aria-label="Previous Image">&#10094;</button>' +
				'<div class="pixgoo-fm-lightbox-img-wrapper">' +
				'<img class="pixgoo-fm-lightbox-img" src="" alt="Image Preview" draggable="false" />' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-lightbox-nav pixgoo-fm-lightbox-next" title="Next Image (Right Arrow)" aria-label="Next Image">&#10095;</button>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-footer">' +
				'<button type="button" class="pixgoo-fm-lightbox-foot-btn pixgoo-fm-lightbox-prev-foot" title="Previous Image" aria-label="Previous">&#10094;</button>' +
				'<span class="pixgoo-fm-lightbox-counter"></span>' +
				'<button type="button" class="pixgoo-fm-lightbox-foot-btn pixgoo-fm-lightbox-next-foot" title="Next Image" aria-label="Next">&#10095;</button>' +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($backdrop);

			var $stageWrapper = $backdrop.find('.pixgoo-fm-lightbox-img-wrapper');
			var $img = $backdrop.find('.pixgoo-fm-lightbox-img');

			// Apply Two-state Zoom (100% default vs 120% zoom with icon swap and no scrollbars)
			var setZoomState = function (zoomed) {
				isZoomed = !!zoomed;
				var $zoomBtn = $backdrop.find('.pixgoo-fm-lightbox-zoom-toggle');

				if (isZoomed) {
					$zoomBtn.addClass('active')
						.attr('title', 'Zoom Out (100%)')
						.attr('aria-label', 'Zoom Out')
						.html(zoomOutIcon);
					$stageWrapper.addClass('is-zoomed');
					$img.css({
						transform: 'scale(1.2)',
						transformOrigin: 'center center'
					});
				} else {
					$zoomBtn.removeClass('active')
						.attr('title', 'Zoom In (120%)')
						.attr('aria-label', 'Zoom In')
						.html(zoomInIcon);
					$stageWrapper.removeClass('is-zoomed');
					$img.css({
						transform: 'none',
						maxWidth: '100%',
						maxHeight: '100%',
						width: 'auto',
						height: 'auto'
					});
				}
			};

			var toggleZoom = function () {
				setZoomState(!isZoomed);
			};

			var resetZoom = function () {
				setZoomState(false);
			};

			var updateImage = function (index) {
				if (index < 0 || index >= imageList.length) return;
				currentIndex = index;

				// Reset zoom to 100% on navigation
				resetZoom();

				var item = imageList[currentIndex];
				var imgUrl = self.buildFileUrl(item.path);
				var fileName = item.name || item.path.split('/').pop();
				var formattedSize = item.size_formatted || (item.size ? self.formatFileSize(item.size) : '');

				$backdrop.find('.pixgoo-fm-lightbox-filename').text(fileName).attr('title', fileName);
				$backdrop.find('.pixgoo-fm-lightbox-size').text(formattedSize || '--');
				$backdrop.find('.pixgoo-fm-lightbox-res').text('Calculating...');
				$backdrop.find('.pixgoo-fm-lightbox-counter').text((currentIndex + 1) + ' / ' + imageList.length);

				// Dynamic disabled visual states on navigation buttons
				var isFirst = (currentIndex === 0);
				var isLast = (currentIndex === imageList.length - 1);

				$backdrop.find('.pixgoo-fm-lightbox-prev, .pixgoo-fm-lightbox-prev-foot')
					.prop('disabled', isFirst)
					.toggleClass('disabled', isFirst);

				$backdrop.find('.pixgoo-fm-lightbox-next, .pixgoo-fm-lightbox-next-foot')
					.prop('disabled', isLast)
					.toggleClass('disabled', isLast);

				// Bind download button
				$backdrop.find('.pixgoo-fm-lightbox-download-btn').off('click').on('click', function (e) {
					e.stopPropagation();
					self.downloadFile(item.path);
				});

				$img.css('opacity', '0.3').attr('src', imgUrl).attr('alt', fileName);
				$img.off('load error').on('load', function () {
					$(this).css('opacity', '1');
					if (this.naturalWidth && this.naturalHeight) {
						$backdrop.find('.pixgoo-fm-lightbox-res').text(this.naturalWidth + ' × ' + this.naturalHeight);
					} else {
						$backdrop.find('.pixgoo-fm-lightbox-res').text('');
					}
				}).on('error', function () {
					$(this).css('opacity', '1');
					$backdrop.find('.pixgoo-fm-lightbox-res').text('Load error');
					self.showToast('Failed to load image preview at ' + item.path, 'error');
				});
			};

			// Zoom Toggle Click Listener
			$backdrop.find('.pixgoo-fm-lightbox-zoom-toggle').on('click', function (e) {
				e.stopPropagation();
				toggleZoom();
			});

			// Close Lightbox Handler
			var closeLightbox = function () {
				$(document).off('keydown.fmlightbox');
				$backdrop.fadeOut(150, function () { $(this).remove(); });
			};

			$backdrop.find('.pixgoo-fm-lightbox-close').on('click', closeLightbox);
			$backdrop.on('click', function (e) {
				if ($(e.target).hasClass('pixgoo-fm-lightbox-backdrop')) {
					closeLightbox();
				}
			});

			$backdrop.find('.pixgoo-fm-lightbox-dialog').on('click', function (e) {
				e.stopPropagation();
			});

			// Prev / Next Navigation Click Handlers
			$backdrop.find('.pixgoo-fm-lightbox-prev, .pixgoo-fm-lightbox-prev-foot').on('click', function (e) {
				e.stopPropagation();
				if (currentIndex > 0) {
					updateImage(currentIndex - 1);
				}
			});

			$backdrop.find('.pixgoo-fm-lightbox-next, .pixgoo-fm-lightbox-next-foot').on('click', function (e) {
				e.stopPropagation();
				if (currentIndex < imageList.length - 1) {
					updateImage(currentIndex + 1);
				}
			});

			// Keyboard shortcuts inside keydown.fmlightbox (Escape, ArrowLeft, ArrowRight, + / - toggle, 0 reset)
			$(document).off('keydown.fmlightbox').on('keydown.fmlightbox', function (e) {
				if (e.key === 'Escape' || e.which === 27) {
					closeLightbox();
				} else if ((e.key === 'ArrowLeft' || e.which === 37) && currentIndex > 0) {
					updateImage(currentIndex - 1);
				} else if ((e.key === 'ArrowRight' || e.which === 39) && currentIndex < imageList.length - 1) {
					updateImage(currentIndex + 1);
				} else if (e.key === '+' || e.key === '=' || e.key === '-' || e.key === '_' || e.which === 187 || e.which === 61 || e.which === 189 || e.which === 173) {
					e.preventDefault();
					toggleZoom();
				} else if (e.key === '0' || e.which === 48 || e.which === 96) {
					e.preventDefault();
					resetZoom();
				}
			});

			// Initial Render
			updateImage(currentIndex);

			// Async full folder image list fetching for seamless lightbox navigation in large folders (1000+ files)
			var applyFullImageList = function (fullList) {
				if (!fullList || !Array.isArray(fullList) || !fullList.length) return;
				var activePath = imageList[currentIndex] ? imageList[currentIndex].path : targetPath;
				imageList = fullList;

				var newIdx = 0;
				for (var k = 0; k < imageList.length; k++) {
					if (imageList[k].path === activePath) {
						newIdx = k;
						break;
					}
				}
				currentIndex = newIdx;

				$backdrop.find('.pixgoo-fm-lightbox-counter').text((currentIndex + 1) + ' / ' + imageList.length);

				var isFirst = (currentIndex === 0);
				var isLast = (currentIndex === imageList.length - 1);

				$backdrop.find('.pixgoo-fm-lightbox-prev, .pixgoo-fm-lightbox-prev-foot')
					.prop('disabled', isFirst)
					.toggleClass('disabled', isFirst);

				$backdrop.find('.pixgoo-fm-lightbox-next, .pixgoo-fm-lightbox-next-foot')
					.prop('disabled', isLast)
					.toggleClass('disabled', isLast);
			};

			if (!self.lightboxFullImageListCache) {
				self.lightboxFullImageListCache = {};
			}

			var folderKey = self.currentPath || '';
			if (self.totalItems > currentItems.length || self.totalPages > 1) {
				if (self.lightboxFullImageListCache[folderKey]) {
					applyFullImageList(self.lightboxFullImageListCache[folderKey]);
				} else {
					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_get_all_images_in_folder',
							path: folderKey,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							if (res && res.success && res.data && Array.isArray(res.data.items) && res.data.items.length) {
								self.lightboxFullImageListCache[folderKey] = res.data.items;
								if ($('.pixgoo-fm-lightbox-backdrop').length) {
									applyFullImageList(res.data.items);
								}
							}
						}
					});
				}
			}
		},

		/**
		 * Helper: Categorize file extension into functional media types
		 */
		getFileCategory: function (extOrPath) {
			if (!extOrPath) return 'other';
			var ext = (extOrPath.indexOf('.') !== -1 ? extOrPath.split('.').pop() : extOrPath).toLowerCase();
			if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif', 'tiff', 'tif'].indexOf(ext) !== -1) {
				return 'image';
			}
			if (ext === 'pdf') {
				return 'pdf';
			}
			if (['mp4', 'mov', 'avi', 'webm', 'mkv', 'flv', 'wmv', 'm4v', '3gp', 'ogv'].indexOf(ext) !== -1) {
				return 'video';
			}
			if (['mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac', 'wma', 'aiff', 'opus'].indexOf(ext) !== -1) {
				return 'audio';
			}
			if (['txt', 'php', 'js', 'json', 'css', 'html', 'md', 'xml', 'htaccess', 'log', 'sh', 'csv', 'sql', 'ini', 'conf', 'yml', 'yaml', 'env', 'svg'].indexOf(ext) !== -1) {
				return 'text';
			}
			return 'other';
		},

		/**
		 * Non-Image Media Lightbox Viewer (PDF, Video, Audio)
		 */
		openMediaLightbox: function (targetPath, mediaType) {
			var self = this;
			$('.pixgoo-fm-lightbox-backdrop').remove();

			mediaType = mediaType || this.getFileCategory(targetPath);

			var currentItems = (this.tableItems && Array.isArray(this.tableItems)) ? this.tableItems : ((this.items && Array.isArray(this.items)) ? this.items : []);
			var mediaList = currentItems.filter(function (item) {
				if (item.type !== 'file') return false;
				var name = item.name || item.path.split('/').pop();
				if (name.charAt(0) === '.') return false;
				var cat = self.getFileCategory(item.path);
				return cat === mediaType;
			});

			if (!mediaList.length) {
				mediaList = [{ path: targetPath, name: targetPath.split('/').pop(), size: 0 }];
			}

			var currentIndex = 0;
			for (var i = 0; i < mediaList.length; i++) {
				if (mediaList[i].path === targetPath) {
					currentIndex = i;
					break;
				}
			}

			var titleLabel = 'Media Preview';
			var titleIcon = 'dashicons-format-media';
			if (mediaType === 'pdf') {
				titleLabel = 'PDF Preview';
				titleIcon = 'dashicons-pdf';
			} else if (mediaType === 'video') {
				titleLabel = 'Video Preview';
				titleIcon = 'dashicons-format-video';
			} else if (mediaType === 'audio') {
				titleLabel = 'Audio Preview';
				titleIcon = 'dashicons-format-audio';
			}

			var $backdrop = $(
				'<div class="pixgoo-fm-lightbox-backdrop" role="dialog" aria-modal="true" aria-label="' + self.escapeHtml(titleLabel) + '">' +
				'<div class="pixgoo-fm-lightbox-dialog">' +
				'<div class="pixgoo-fm-lightbox-header">' +
				'<div class="pixgoo-fm-lightbox-header-top">' +
				'<div class="pixgoo-fm-lightbox-title-group">' +
				'<span class="dashicons ' + titleIcon + ' pixgoo-fm-lightbox-icon"></span>' +
				'<span class="pixgoo-fm-lightbox-main-title">' + self.escapeHtml(titleLabel) + '</span>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-header-actions">' +
				'<button type="button" class="pixgoo-fm-lightbox-btn pixgoo-fm-lightbox-download-btn" title="Download File" aria-label="Download File">' +
				'<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>' +
				'</button>' +
				'<button type="button" class="pixgoo-fm-lightbox-btn pixgoo-fm-lightbox-close" title="Close (Esc)" aria-label="Close (Esc)">' +
				'<svg class="pixgoo-fm-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
				'</button>' +
				'</div>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-subhead">' +
				'<span class="dashicons dashicons-media-default pixgoo-fm-lightbox-subicon"></span>' +
				'<span class="pixgoo-fm-lightbox-filename"></span>' +
				'<span class="pixgoo-fm-lightbox-divider">|</span>' +
				'<span class="pixgoo-fm-lightbox-size"></span>' +
				'</div>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-body">' +
				'<button type="button" class="pixgoo-fm-lightbox-nav pixgoo-fm-lightbox-prev" title="Previous File (Left Arrow)" aria-label="Previous File">&#10094;</button>' +
				'<div class="pixgoo-fm-lightbox-doc-wrapper">' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-lightbox-nav pixgoo-fm-lightbox-next" title="Next File (Right Arrow)" aria-label="Next File">&#10095;</button>' +
				'</div>' +
				'<div class="pixgoo-fm-lightbox-footer">' +
				'<button type="button" class="pixgoo-fm-lightbox-foot-btn pixgoo-fm-lightbox-prev-foot" title="Previous File" aria-label="Previous">&#10094;</button>' +
				'<span class="pixgoo-fm-lightbox-counter"></span>' +
				'<button type="button" class="pixgoo-fm-lightbox-foot-btn pixgoo-fm-lightbox-next-foot" title="Next File" aria-label="Next">&#10095;</button>' +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($backdrop);

			var $docWrapper = $backdrop.find('.pixgoo-fm-lightbox-doc-wrapper');

			var teardownMedia = function () {
				$docWrapper.find('video, audio').each(function () {
					try {
						this.pause();
						this.src = '';
						this.load();
					} catch (e) {}
				});
				$docWrapper.find('iframe').each(function () {
					try {
						this.src = 'about:blank';
					} catch (e) {}
				});
			};

			var updateMedia = function (index) {
				if (index < 0 || index >= mediaList.length) return;

				teardownMedia();

				currentIndex = index;
				var item = mediaList[currentIndex];
				var fileUrl = self.buildFileUrl(item.path);
				var fileName = item.name || item.path.split('/').pop();
				var formattedSize = item.size_formatted || (item.size ? self.formatFileSize(item.size) : '');

				$backdrop.find('.pixgoo-fm-lightbox-filename').text(fileName).attr('title', fileName);
				$backdrop.find('.pixgoo-fm-lightbox-size').text(formattedSize || '--');
				$backdrop.find('.pixgoo-fm-lightbox-counter').text((currentIndex + 1) + ' / ' + mediaList.length);

				var isFirst = (currentIndex === 0);
				var isLast = (currentIndex === mediaList.length - 1);

				$backdrop.find('.pixgoo-fm-lightbox-prev, .pixgoo-fm-lightbox-prev-foot')
					.prop('disabled', isFirst)
					.toggleClass('disabled', isFirst);

				$backdrop.find('.pixgoo-fm-lightbox-next, .pixgoo-fm-lightbox-next-foot')
					.prop('disabled', isLast)
					.toggleClass('disabled', isLast);

				$backdrop.find('.pixgoo-fm-lightbox-download-btn').off('click').on('click', function (e) {
					e.stopPropagation();
					self.downloadFile(item.path);
				});

				$docWrapper.empty();

				if (mediaType === 'pdf') {
					$docWrapper.html(
						'<iframe class="pixgoo-fm-pdf-frame" src="' + self.escapeHtml(fileUrl) + '" sandbox="allow-same-origin allow-scripts allow-popups"></iframe>'
					);
				} else if (mediaType === 'video') {
					$docWrapper.html(
						'<video class="pixgoo-fm-video-player" controls preload="metadata" src="' + self.escapeHtml(fileUrl) + '"></video>'
					);
				} else if (mediaType === 'audio') {
					$docWrapper.html(
						'<div class="pixgoo-fm-lightbox-audio-card">' +
						'<div class="pixgoo-fm-audio-icon-wrapper"><span class="dashicons dashicons-format-audio"></span></div>' +
						'<div class="pixgoo-fm-audio-title">' + self.escapeHtml(fileName) + '</div>' +
						'<audio class="pixgoo-fm-audio-player" controls preload="metadata" src="' + self.escapeHtml(fileUrl) + '"></audio>' +
						'</div>'
					);
				}
			};

			var closeLightbox = function () {
				if (document.fullscreenElement) {
					return;
				}
				teardownMedia();
				$(document).off('keydown.fmlightbox');
				$backdrop.fadeOut(150, function () { $(this).remove(); });
			};

			$backdrop.find('.pixgoo-fm-lightbox-close').on('click', closeLightbox);
			$backdrop.on('click', function (e) {
				if ($(e.target).hasClass('pixgoo-fm-lightbox-backdrop')) {
					closeLightbox();
				}
			});

			$backdrop.find('.pixgoo-fm-lightbox-dialog').on('click', function (e) {
				e.stopPropagation();
			});

			$backdrop.find('.pixgoo-fm-lightbox-prev, .pixgoo-fm-lightbox-prev-foot').on('click', function (e) {
				e.stopPropagation();
				if (currentIndex > 0) {
					updateMedia(currentIndex - 1);
				}
			});

			$backdrop.find('.pixgoo-fm-lightbox-next, .pixgoo-fm-lightbox-next-foot').on('click', function (e) {
				e.stopPropagation();
				if (currentIndex < mediaList.length - 1) {
					updateMedia(currentIndex + 1);
				}
			});

			$(document).off('keydown.fmlightbox').on('keydown.fmlightbox', function (e) {
				if (e.key === 'Escape' || e.which === 27) {
					if (document.fullscreenElement) {
						return;
					}
					closeLightbox();
					return;
				}

				var activeElem = document.activeElement;
				var isMediaFocused = false;
				if (activeElem) {
					var tag = activeElem.tagName ? activeElem.tagName.toLowerCase() : '';
					if (tag === 'video' || tag === 'audio' || tag === 'input' || tag === 'textarea') {
						isMediaFocused = true;
					} else if ($(activeElem).closest('video, audio, .pixgoo-fm-lightbox-doc-wrapper').length) {
						isMediaFocused = true;
					}
				}

				if ((e.key === 'ArrowLeft' || e.which === 37) && currentIndex > 0) {
					if (isMediaFocused && (mediaType === 'video' || mediaType === 'audio')) {
						return;
					}
					updateMedia(currentIndex - 1);
				} else if ((e.key === 'ArrowRight' || e.which === 39) && currentIndex < mediaList.length - 1) {
					if (isMediaFocused && (mediaType === 'video' || mediaType === 'audio')) {
						return;
					}
					updateMedia(currentIndex + 1);
				}
			});

			updateMedia(currentIndex);
		},

		/**
		 * Quick Look Preview Dialog
		 */
		handleQuickLookPreview: function () {
			var self = this;
			if (this.selectedPaths.length !== 1) {
				this.showToast('Select a single file to preview.', 'info');
				return;
			}

			var item = this.selectedPaths[0];
			var path = item.path;
			var ext = path.split('.').pop().toLowerCase();
			var fileName = path.split('/').pop();

			var category = this.getFileCategory(path);

			if (category === 'image') {
				this.openImageLightbox(path);
				return;
			}

			if (category === 'pdf' || category === 'video' || category === 'audio') {
				this.openMediaLightbox(path, category);
				return;
			}

			var $modal = this.openModal({
				title: '<span class="dashicons dashicons-visibility"></span> Quick Look: ' + self.escapeHtml(fileName),
				bodyHtml: '<div style="text-align:center; padding: 20px; color: #94a3b8;"><span class="dashicons dashicons-update spin"></span> Loading preview...</div>',
				confirmText: 'Close',
				cancelText: ''
			});

			if (category === 'text') {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_read_file',
						path: path,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (res && res.success) {
							var content = (res.data && typeof res.data.contents !== 'undefined') ? res.data.contents : ((res.data && typeof res.data.content !== 'undefined') ? res.data.content : '');
							var lines = content.split('\n').slice(0, 50).join('\n');
							var bannerHtml = '';
							if (res.data && res.data.is_truncated) {
								bannerHtml = '<div style="background: #7f1d1d; color: #fca5a5; padding: 8px 12px; border-radius: 6px; margin-bottom: 8px; font-size: 12px; border: 1px solid #991b1b; text-align: left;"><span class="dashicons dashicons-warning" style="font-size: 14px; vertical-align: middle; margin-right: 4px;"></span> <strong>File size (' + self.escapeHtml(res.data.size_formatted || '') + ') exceeds 2 MB editing limit.</strong> Displaying partial preview (read-only).</div>';
							}
							$modal.find('.pixgoo-fm-modal-body').html(
								bannerHtml +
								'<div style="font-size: 11px; color: #64748b; margin-bottom: 6px;">Previewing top lines of <strong>' + self.escapeHtml(fileName) + '</strong>:</div>' +
								'<pre style="background: #0f172a; color: #38bdf8; padding: 12px; border-radius: 6px; max-height: 320px; overflow: auto; font-size: 12px; font-family: monospace; border: 1px solid #334155; text-align: left; margin: 0;">' + self.escapeHtml(lines) + '</pre>'
							);
						} else {
							var errorMsg = (res && res.data && res.data.message) ? res.data.message : 'Unable to read file content.';
							$modal.find('.pixgoo-fm-modal-body').html('<div style="color:#ef4444; padding:12px;">' + self.escapeHtml(errorMsg) + '</div>');
							self.showToast(errorMsg, 'error');
						}
					},
					error: function (xhr) {
						var errorMsg = 'Server error reading file.';
						if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						}
						$modal.find('.pixgoo-fm-modal-body').html('<div style="color:#ef4444; padding:12px;">' + self.escapeHtml(errorMsg) + '</div>');
						self.showToast(errorMsg, 'error');
					}
				});
			} else {
				$modal.find('.pixgoo-fm-modal-body').html(
					'<div style="padding: 20px; text-align: center; color: #94a3b8;">' +
					'<span class="dashicons dashicons-media-default" style="font-size: 48px; width: 48px; height: 48px;"></span>' +
					'<p style="margin-top: 12px; color: #f1f5f9;"><strong>' + self.escapeHtml(fileName) + '</strong></p>' +
					'<p style="font-size: 12px;">No inline preview available for <code>.' + self.escapeHtml(ext) + '</code> files.</p>' +
					'</div>'
				);
			}
		},

		/**
		 * Get Info Dialog - Redesigned to match reference design
		 */
		handleGetInfo: function () {
			var self = this;
			var targetPath = this.currentPath || '';
			var targetItem = null;

			if (this.selectedPaths.length === 1) {
				targetPath = this.selectedPaths[0].path;
				targetItem = this.displayedItems.find(function (i) { return i.path === targetPath; });
			}

			var isFolder = targetItem ? (targetItem.type === 'folder') : true;

			// Root Label and Full Path construction
			var rootLabel = (window.pixgooFmData && window.pixgooFmData.root_label) ? window.pixgooFmData.root_label : 'wp-content';
			var displayPath = targetPath ? (rootLabel.replace(/\/+$/, '') + '/' + targetPath.replace(/^\/+/, '')) : rootLabel;

			// Dynamic Titles & Field Labels based on item type
			var modalTitle = isFolder ? 'Folder Information' : 'File Information';
			var modalSubtitle = isFolder ? 'View detailed information about this folder' : 'View detailed information about this file';
			var nameRowLabel = isFolder ? 'Folder Name' : 'Name';

			var name = targetItem ? targetItem.name : (targetPath ? targetPath.split('/').pop() : rootLabel);
			var ext = targetPath.split('.').pop().toLowerCase();
			var isImage = !isFolder && (targetItem ? targetItem.is_image : ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif', 'ico'].indexOf(ext) !== -1);
			var kindStr = isFolder ? 'Folder' : (ext.toUpperCase() + ' File');
			var thumbUrl = targetItem ? (targetItem.thumbnail_url || targetItem.url) : null;
			var isLocked = targetItem ? !!targetItem.is_protected : false;

			// Dimensions logic (Images only)
			var dimensionsStr = (isImage && targetItem && targetItem.dimensions) ? targetItem.dimensions : '';
			var dimensionsRowHtml = '';
			if (dimensionsStr) {
				dimensionsRowHtml =
					'<div class="fm-info-row">' +
					'<div class="fm-info-row-left"><span class="dashicons dashicons-editor-expand"></span><span class="fm-info-label">Dimensions</span></div>' +
					'<div class="fm-info-row-val">' + self.escapeHtml(dimensionsStr) + '</div>' +
					'</div>';
			}

			// Modified Date logic
			var modifiedStr = '-';
			var shouldFetchDirMtime = false;
			if (targetItem && targetItem.modified) {
				modifiedStr = this.formatDate(targetItem.modified);
			} else if (isFolder && this.currentDirInfo && this.currentDirInfo.path === targetPath && this.currentDirInfo.mtime) {
				modifiedStr = this.formatDate(this.currentDirInfo.mtime);
			} else if (isFolder) {
				modifiedStr = '<span class="fm-current-dir-mtime"><span style="color: #94a3b8; font-style: italic;">Loading...</span></span>';
				shouldFetchDirMtime = true;
			}

			// Permissions logic
			var perms = targetItem ? (targetItem.permissions || '0644') : (this.currentDirInfo && this.currentDirInfo.permissions ? this.currentDirInfo.permissions : '0755');

			// Folder Size on-demand calculation logic
			if (!this.folderSizeCache) {
				this.folderSizeCache = {};
			}
			var sizeValHtml = '';
			var shouldCalcFolderSize = false;
			if (!isFolder) {
				var sizeStr = targetItem ? (targetItem.size_formatted || '-') : '-';
				sizeValHtml = self.escapeHtml(sizeStr);
			} else {
				if (this.folderSizeCache[targetPath]) {
					sizeValHtml = self.escapeHtml(this.folderSizeCache[targetPath].size_formatted);
				} else if (targetItem && targetItem.size_formatted && targetItem.size_formatted !== '-') {
					sizeValHtml = self.escapeHtml(targetItem.size_formatted);
				} else {
					sizeValHtml = '<span class="fm-folder-size-val"><span style="color: #94a3b8; font-style: italic;">Calculating...</span></span>';
					shouldCalcFolderSize = true;
				}
			}

			// Hero Thumbnail
			var heroThumbHtml = '';
			if (isImage && thumbUrl) {
				heroThumbHtml = '<img src="' + self.escapeHtml(thumbUrl) + '" alt="' + self.escapeHtml(name) + '" class="fm-get-info-hero-img" />';
			} else if (isFolder) {
				heroThumbHtml = '<div class="fm-get-info-hero-fallback"><span class="dashicons dashicons-portfolio" style="color:#38bdf8;"></span></div>';
			} else {
				var iconInfo = self.getFileTypeIcon(name);
				heroThumbHtml = '<div class="fm-get-info-hero-fallback"><span class="dashicons ' + iconInfo.icon + ' ' + iconInfo.colorClass + '"></span></div>';
			}

			// Custom Header HTML
			var customHeaderHtml =
				'<div class="fm-get-info-header-wrap">' +
				'<div class="fm-get-info-header-icon"><span class="dashicons dashicons-info"></span></div>' +
				'<div class="fm-get-info-header-titles">' +
				'<h3 class="fm-get-info-title">' + self.escapeHtml(modalTitle) + '</h3>' +
				'<div class="fm-get-info-subtitle">' + self.escapeHtml(modalSubtitle) + '</div>' +
				'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close">&times;</button>';

			// Hero Section HTML
			var heroHtml =
				'<div class="fm-get-info-hero-card">' +
				'<div class="fm-get-info-hero-thumb">' + heroThumbHtml + '</div>' +
				'<div class="fm-get-info-hero-meta">' +
				'<div class="fm-get-info-hero-title-row">' +
				'<span class="dashicons ' + (isImage ? 'dashicons-format-image' : (isFolder ? 'dashicons-portfolio' : 'dashicons-insert')) + '"></span>' +
				'<span class="fm-get-info-hero-name" title="' + self.escapeHtml(name) + '">' + self.escapeHtml(name) + '</span>' +
				'</div>' +
				'<div><span class="fm-get-info-pill-badge">' + self.escapeHtml(kindStr) + '</span></div>' +
				'<div class="fm-get-info-hero-date-row">' +
				'<span class="dashicons dashicons-calendar-alt"></span>' +
				'<span class="fm-date-label">Modified</span>' +
				'<span class="fm-date-val">' + modifiedStr + '</span>' +
				'</div>' +
				'</div>' +
				'<div class="fm-get-info-hero-action">' +
				'<button type="button" class="fm-btn-get-info-preview" data-path="' + self.escapeHtml(targetPath) + '"><span class="dashicons dashicons-visibility"></span> Preview</button>' +
				'</div>' +
				'</div>';

			// MD5 Row HTML (Files only)
			var md5RowHtml = '';
			if (!isFolder) {
				md5RowHtml =
					'<div class="fm-info-row">' +
					'<div class="fm-info-row-left"><span class="dashicons dashicons-privacy"></span><span class="fm-info-label">MD5</span></div>' +
					'<div class="fm-info-row-val code-font fm-md5-val"><span style="color: #94a3b8; font-style: italic;">Calculating...</span></div>' +
					'<div class="fm-info-row-action"><button type="button" class="fm-btn-copy-text fm-btn-copy-md5" data-copy="" disabled><span class="dashicons dashicons-admin-page"></span> Copy</button></div>' +
					'</div>';
			}

			// Attributes Card HTML
			var attrsHtml =
				'<div class="fm-get-info-attrs-card">' +
				// Name Row
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-insert"></span><span class="fm-info-label">' + self.escapeHtml(nameRowLabel) + '</span></div>' +
				'<div class="fm-info-row-val">' + self.escapeHtml(name) + '</div>' +
				'</div>' +
				// Kind Row
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-format-image"></span><span class="fm-info-label">Kind</span></div>' +
				'<div class="fm-info-row-val">' + self.escapeHtml(kindStr) + '</div>' +
				'</div>' +
				dimensionsRowHtml +
				// Path Row
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-admin-links"></span><span class="fm-info-label">Path</span></div>' +
				'<div class="fm-info-row-val code-font">' + self.escapeHtml(displayPath) + '</div>' +
				'<div class="fm-info-row-action"><button type="button" class="fm-btn-copy-text" data-copy="' + self.escapeHtml(displayPath) + '"><span class="dashicons dashicons-admin-page"></span> Copy</button></div>' +
				'</div>' +
				// Locked Row (Design-only status display)
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-lock"></span><span class="fm-info-label">Locked</span></div>' +
				'<div class="fm-info-row-val">' + (isLocked ? 'Yes' : 'No') + ' ' + (isLocked ? '<span class="fm-status-badge locked"><span class="dashicons dashicons-lock"></span> Locked</span>' : '<span class="fm-status-badge unlocked"><span class="dashicons dashicons-unlock"></span> Unlocked</span>') + '</div>' +
				'</div>' +
				// Size Row
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-database"></span><span class="fm-info-label">Size</span></div>' +
				'<div class="fm-info-row-val font-semibold">' + sizeValHtml + '</div>' +
				'</div>' +
				// Permissions Row
				'<div class="fm-info-row">' +
				'<div class="fm-info-row-left"><span class="dashicons dashicons-shield"></span><span class="fm-info-label">Permissions</span></div>' +
				'<div class="fm-info-row-val code-font fm-dir-perms-val">' + self.escapeHtml(perms) + '</div>' +
				'</div>' +
				md5RowHtml +
				'</div>';

			var bodyHtml = '<div class="fm-get-info-container">' + heroHtml + attrsHtml + '</div>';

			this.openModal({
				customHeaderHtml: customHeaderHtml,
				dialogClass: 'fm-dialog-get-info',
				bodyHtml: bodyHtml,
				confirmText: '',
				cancelText: ''
			});

			// On-demand Folder Size Calculation
			if (isFolder && shouldCalcFolderSize && !this.isOpForbidden('info')) {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_folder_size',
						path: targetPath,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (res && res.success && res.data) {
							self.folderSizeCache[targetPath] = res.data;
							$('.fm-dialog-get-info .fm-folder-size-val').text(res.data.size_formatted);
						} else {
							$('.fm-dialog-get-info .fm-folder-size-val').text('-');
						}
					},
					error: function () {
						$('.fm-dialog-get-info .fm-folder-size-val').text('-');
					}
				});
			}

			// Current Directory Metadata Fetch
			if (isFolder && shouldFetchDirMtime) {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_list_dir',
						path: targetPath,
						page: 1,
						per_page: 1,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (res && res.success && res.data && res.data.mtime) {
							self.currentDirInfo = { path: targetPath, mtime: res.data.mtime, permissions: res.data.permissions };
							$('.fm-dialog-get-info .fm-current-dir-mtime').text(self.formatDate(res.data.mtime));
							if (res.data.permissions) {
								$('.fm-dialog-get-info .fm-dir-perms-val').text(res.data.permissions);
							}
						} else {
							$('.fm-dialog-get-info .fm-current-dir-mtime').text('-');
						}
					},
					error: function () {
						$('.fm-dialog-get-info .fm-current-dir-mtime').text('-');
					}
				});
			}

			// Fetch MD5 hash asynchronously for files
			if (!isFolder && !this.isOpForbidden('info')) {
				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: {
						action: 'pixgoo_fm_get_file_hash',
						_ajax_nonce: window.pixgooFmData.nonce,
						path: targetPath
					},
					success: function (res) {
						if (res && res.success && res.data && res.data.md5) {
							var md5Val = res.data.md5;
							$('.fm-dialog-get-info .fm-md5-val').text(md5Val);
							$('.fm-dialog-get-info .fm-btn-copy-md5').attr('data-copy', md5Val).prop('disabled', false);
						} else {
							$('.fm-dialog-get-info .fm-md5-val').html('<span style="color:#ef4444;">Unable to calculate hash</span>');
						}
					},
					error: function () {
						$('.fm-dialog-get-info .fm-md5-val').html('<span style="color:#ef4444;">Unable to calculate hash</span>');
					}
				});
			}

			// Attach copy button handlers
			$('.fm-dialog-get-info .fm-btn-copy-text').on('click', function () {
				var textToCopy = $(this).data('copy');
				var $btn = $(this);
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(textToCopy);
				} else {
					var $temp = $('<input>');
					$('body').append($temp);
					$temp.val(textToCopy).select();
					document.execCommand('copy');
					$temp.remove();
				}
				var origHtml = $btn.html();
				$btn.html('<span class="dashicons dashicons-yes"></span> Copied!');
				setTimeout(function () { $btn.html(origHtml); }, 1500);
			});

			// Attach Preview button handler
			$('.fm-dialog-get-info .fm-btn-get-info-preview').on('click', function () {
				var path = $(this).data('path');
				$('.fm-dialog-get-info .pixgoo-fm-modal-close').trigger('click');
				if (isFolder) {
					self.navigateToPath(path);
				} else if (isImage) {
					self.openImageLightbox(path);
				} else {
					self.handlePreviewFile(path);
				}
			});
		},

		/**
		 * Toggle Directory Tree Sidebar
		 */
		handleToggleSidebar: function () {
			this.sidebarCollapsed = !this.sidebarCollapsed;
			$('.pixgoo-fm-tree-panel').toggleClass('collapsed', this.sidebarCollapsed);
			$('#pixgoo-fm-tree').toggle(!this.sidebarCollapsed);
			$('#btn-fm-toggle-sidebar').toggleClass('active', !this.sidebarCollapsed);
		},

		/**
		 * Escape HTML string helper
		 */
		escapeHtml: function (str) {
			if (!str) return '';
			return String(str)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#039;');
		},

		/**
		 * Format UNIX timestamp to localized date string: "Aug 19, 2026 05:49 AM"
		 * Pattern: {short month name} {day}, {year} {hour}:{minute} {AM/PM}
		 * 12-hour format, zero-padded minutes, zero-padded hour with no leading zero suppression.
		 */
		formatDate: function (timestamp) {
			if (!timestamp) return '-';
			var date;
			if (timestamp instanceof Date) {
				date = timestamp;
			} else if (typeof timestamp === 'number' || (!isNaN(Number(timestamp)) && String(timestamp).trim() !== '')) {
				var tsNum = Number(timestamp);
				if (tsNum <= 0) return '-';
				if (tsNum < 10000000000) {
					tsNum = tsNum * 1000;
				}
				date = new Date(tsNum);
			} else {
				var str = String(timestamp).replace(' ', 'T');
				date = new Date(str);
			}

			if (isNaN(date.getTime())) return String(timestamp);

			var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
			var month = months[date.getMonth()];
			var day = date.getDate();
			var year = date.getFullYear();

			var hours24 = date.getHours();
			var minutes = date.getMinutes();
			var ampm = hours24 >= 12 ? 'PM' : 'AM';
			var hours12 = hours24 % 12;
			if (hours12 === 0) hours12 = 12;

			var paddedHour = hours12 < 10 ? '0' + hours12 : String(hours12);
			var paddedMinute = minutes < 10 ? '0' + minutes : String(minutes);

			return month + ' ' + day + ', ' + year + ' ' + paddedHour + ':' + paddedMinute + ' ' + ampm;
		},

		/**
		 * Initialize Drag-and-Drop upload overlay on workspace
		 */
		initDragAndDrop: function () {
			var self = this;
			var $workspace = $('#pixgoo-fm-workspace');
			var $tableContainer = $('#pixgoo-fm-table');

			if (!$workspace.length) return;

			if (!$('#pixgoo-fm-dropzone').length) {
				$tableContainer.css('position', 'relative');
				$tableContainer.append(
					'<div id="pixgoo-fm-dropzone" class="pixgoo-fm-dropzone" style="display:none;">' +
					'<span class="dashicons dashicons-upload"></span>' +
					'<div class="pixgoo-fm-dropzone-text">Drop files here to upload to current directory</div>' +
					'</div>'
				);
			}

			var $dropzone = $('#pixgoo-fm-dropzone');
			var dragCounter = 0;

			$workspace.on('dragenter', function (e) {
				e.preventDefault();
				e.stopPropagation();
				dragCounter++;
				$dropzone.show();
			});

			$workspace.on('dragover', function (e) {
				e.preventDefault();
				e.stopPropagation();
			});

			$workspace.on('dragleave', function (e) {
				e.preventDefault();
				e.stopPropagation();
				dragCounter--;
				if (dragCounter <= 0) {
					dragCounter = 0;
					$dropzone.hide();
				}
			});

			$workspace.on('drop', function (e) {
				e.preventDefault();
				e.stopPropagation();
				dragCounter = 0;
				$dropzone.hide();

				if (self.isOpForbidden('upload')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}

				var dt = e.originalEvent.dataTransfer;
				if (dt) {
					self.readDroppedItems(dt, function (files) {
						if (files && files.length) {
							self.handleFilesSelected(files);
						}
					});
				}
			});
		},

		/**
		 * Read entries from DataTransferItems (supporting dropped folders)
		 */
		readDroppedItems: function (dataTransfer, callback) {
			var self = this;
			var items = dataTransfer.items;
			var fileEntries = [];
			var pending = 0;

			function checkDone() {
				if (pending === 0 && callback) {
					callback(fileEntries);
				}
			}

			function traverseEntry(entry, path) {
				path = path || '';
				if (!entry) return;

				if (entry.isFile) {
					pending++;
					entry.file(function (file) {
						file.relativePath = path + file.name;
						fileEntries.push(file);
						pending--;
						checkDone();
					}, function () {
						pending--;
						checkDone();
					});
				} else if (entry.isDirectory) {
					pending++;
					var dirReader = entry.createReader();
					var readBatch = function () {
						dirReader.readEntries(function (entries) {
							if (!entries || !entries.length) {
								pending--;
								checkDone();
							} else {
								for (var i = 0; i < entries.length; i++) {
									traverseEntry(entries[i], path + entry.name + '/');
								}
								readBatch();
							}
						}, function () {
							pending--;
							checkDone();
						});
					};
					readBatch();
				}
			}

			if (items && items.length && items[0].webkitGetAsEntry) {
				for (var i = 0; i < items.length; i++) {
					var item = items[i];
					if (item.kind === 'file') {
						var entry = item.webkitGetAsEntry();
						if (entry) {
							traverseEntry(entry, '');
						}
					}
				}
				checkDone();
			} else if (dataTransfer.files && dataTransfer.files.length) {
				var files = Array.prototype.slice.call(dataTransfer.files);
				callback(files);
			} else {
				callback([]);
			}
		},

		/**
		 * Open Upload Modal Dialog with Drag-and-Drop + Folder Upload Support
		 */
		openUploadModal: function () {
			if (this.isOpForbidden('upload')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;

			var bodyHtml =
				'<div class="fm-upload-dropzone" id="fm-modal-dropzone">' +
				'<span class="dashicons dashicons-cloud-upload fm-dropzone-icon"></span>' +
				'<p class="fm-dropzone-title">Drag and drop files or folders here</p>' +
				'<p class="fm-dropzone-subtitle">or click to browse</p>' +
				'<div class="fm-dropzone-actions">' +
				'<button type="button" class="fm-dropzone-btn fm-dropzone-btn-primary" id="fm-btn-browse-files">' +
				'<span class="dashicons dashicons-media-default"></span> Browse Files' +
				'</button>' +
				'<button type="button" class="fm-dropzone-btn" id="fm-btn-browse-folder">' +
				'<span class="dashicons dashicons-category"></span> Browse Folder' +
				'</button>' +
				'</div>' +
				'<input type="file" id="fm-modal-file-input" multiple style="display:none !important;" />' +
				'<input type="file" id="fm-modal-folder-input" webkitdirectory multiple style="display:none !important;" />' +
				'</div>';

			var $modal = this.openModal({
				title: '<span class="dashicons dashicons-cloud-upload"></span> Upload to current directory',
				bodyHtml: bodyHtml,
				confirmText: 'Cancel',
				cancelText: 'Close',
				confirmClass: 'button-secondary'
			});

			$modal.find('.fm-modal-confirm').remove();

			var $dropzone = $modal.find('#fm-modal-dropzone');
			var $fileInput = $modal.find('#fm-modal-file-input');
			var $folderInput = $modal.find('#fm-modal-folder-input');

			// Delegated click handlers using native element.click() to ensure browser native file picker triggers
			$modal.on('click', '#fm-modal-dropzone', function (e) {
				if ($(e.target).closest('.fm-dropzone-btn').length) return;
				var fileInput = $modal.find('#fm-modal-file-input').get(0);
				if (fileInput) {
					fileInput.click();
				}
			});

			$modal.on('click', '#fm-btn-browse-files', function (e) {
				e.preventDefault();
				e.stopPropagation();
				var fileInput = $modal.find('#fm-modal-file-input').get(0);
				if (fileInput) {
					fileInput.click();
				}
			});

			$modal.on('click', '#fm-btn-browse-folder', function (e) {
				e.preventDefault();
				e.stopPropagation();
				var folderInput = $modal.find('#fm-modal-folder-input').get(0);
				if (folderInput) {
					folderInput.click();
				}
			});

			$modal.on('change', '#fm-modal-file-input', function () {
				if (self.isOpForbidden('upload')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}
				if (this.files && this.files.length) {
					var fileList = this.files;
					$modal.find('.pixgoo-fm-modal-close').trigger('click');
					self.handleFilesSelected(fileList);
				}
			});

			$modal.on('change', '#fm-modal-folder-input', function () {
				if (self.isOpForbidden('upload')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}
				if (this.files && this.files.length) {
					var fileList = this.files;
					$modal.find('.pixgoo-fm-modal-close').trigger('click');
					self.handleFilesSelected(fileList);
				}
			});

			$dropzone.on('dragenter dragover', function (e) {
				e.preventDefault();
				e.stopPropagation();
				$dropzone.addClass('is-dragover');
			});

			$dropzone.on('dragleave drop', function (e) {
				e.preventDefault();
				e.stopPropagation();
				$dropzone.removeClass('is-dragover');
			});

			$dropzone.on('drop', function (e) {
				e.preventDefault();
				e.stopPropagation();
				if (self.isOpForbidden('upload')) {
					self.showToast('This action is not available for your account', 'error');
					return;
				}
				var dt = e.originalEvent.dataTransfer;
				if (dt) {
					self.readDroppedItems(dt, function (files) {
						if (files && files.length) {
							$modal.find('.pixgoo-fm-modal-close').trigger('click');
							self.handleFilesSelected(files);
						}
					});
				}
			});
		},

		/**
		 * Update single live notification bar for uploads
		 */
		updateUploadNotification: function (msg, type, autoDismissMs) {
			type = type || 'info';
			var icon = 'info';
			if (type === 'success') {
				icon = 'yes-alt';
			} else if (type === 'error') {
				icon = 'dismiss';
			} else if (type === 'warning') {
				icon = 'warning';
			} else if (type === 'uploading') {
				icon = 'update fm-spin';
				type = 'info';
			}

			var $container = $('#pixgoo-fm-toast-container');
			if (!$container.length) {
				$container = $('<div id="pixgoo-fm-toast-container" class="pixgoo-fm-toast-container"></div>');
				$('body').append($container);
			}

			var $toast = $('#pixgoo-fm-upload-toast');
			if (!$toast.length) {
				$toast = $(
					'<div id="pixgoo-fm-upload-toast" class="pixgoo-fm-toast ' + type + '">' +
					'<span class="dashicons dashicons-' + icon + '"></span>' +
					'<span class="pixgoo-fm-toast-msg">' + this.escapeHtml(msg) + '</span>' +
					'<button type="button" class="pixgoo-fm-toast-close">&times;</button>' +
					'</div>'
				);
				$container.append($toast);
			} else {
				$toast.attr('class', 'pixgoo-fm-toast ' + type);
				$toast.find('.dashicons').attr('class', 'dashicons dashicons-' + icon);
				$toast.find('.pixgoo-fm-toast-msg').text(msg);
			}

			if (this.uploadToastDismissTimer) {
				clearTimeout(this.uploadToastDismissTimer);
				this.uploadToastDismissTimer = null;
			}

			var self = this;
			var removeToast = function () {
				if (self.uploadToastDismissTimer) {
					clearTimeout(self.uploadToastDismissTimer);
					self.uploadToastDismissTimer = null;
				}
				$toast.stop(true, true).fadeOut(200, function () { $(this).remove(); });
			};

			$toast.find('.pixgoo-fm-toast-close').off('click').on('click', removeToast);

			if (autoDismissMs && autoDismissMs > 0) {
				this.uploadToastDismissTimer = setTimeout(removeToast, autoDismissMs);
			}
		},

		/**
		 * Update overall bytes-based batch upload progress
		 */
		updateUploadBatchProgress: function () {
			if (!this.uploadQueue || !this.uploadQueue.length) return;

			var totalQueueCount = this.uploadQueue.length;
			var totalBytes = 0;
			var totalLoaded = 0;

			this.uploadQueue.forEach(function (item) {
				totalBytes += (item.size || 0);
				if (item.status === 'complete' || item.status === 'error' || item.status === 'cancelled') {
					totalLoaded += (item.size || 0);
				} else {
					totalLoaded += Math.min(item.size || 0, item.loadedBytes || 0);
				}
			});

			var percent = totalBytes > 0 ? Math.min(99, Math.round((totalLoaded / totalBytes) * 100)) : 0;

			if (totalQueueCount === 1) {
				var fileName = this.uploadQueue[0].name;
				this.updateUploadNotification('Uploading "' + fileName + '"... (' + percent + '%)', 'uploading', 0);
			} else {
				this.updateUploadNotification('Uploading files... ' + percent + '%', 'uploading', 0);
			}
		},

		/**
		 * Calculate dynamic upload threshold based on server upload limit (80% safety margin)
		 * @return {number} Threshold in bytes
		 */
		getUploadThreshold: function () {
			var serverLimit = (window.pixgooFmData && window.pixgooFmData.server_upload_limit)
				? parseInt(window.pixgooFmData.server_upload_limit, 10)
				: ((window.pixgooFmData && window.pixgooFmData.max_upload_size)
					? parseInt(window.pixgooFmData.max_upload_size, 10)
					: (2 * 1024 * 1024));

			if (!serverLimit || isNaN(serverLimit) || serverLimit <= 0) {
				serverLimit = 2 * 1024 * 1024;
			}

			return Math.floor(serverLimit * 0.8);
		},

		/**
		 * Calculate dynamic chunk size guaranteed to stay safely below smallest host upload limit
		 * @return {number} Chunk size in bytes (max 2MB, never exceeding 80% threshold)
		 */
		getChunkSize: function () {
			var threshold = this.getUploadThreshold();
			var minFloor = Math.min(65536, threshold);
			return Math.max(minFloor, Math.min(2 * 1024 * 1024, threshold));
		},

		/**
		 * Format actionable diagnostic error message when server returns HTTP 413 (Payload Too Large)
		 * @return {string} Clear error explanation with detected limits
		 */
		format413ErrorMessage: function () {
			var data = window.pixgooFmData || {};
			var serverLimit = parseInt(data.server_upload_limit, 10) || parseInt(data.max_upload_size, 10) || (2 * 1024 * 1024);
			var uploadMax = parseInt(data.upload_max_filesize, 10) || serverLimit;
			var postMax = parseInt(data.post_max_size, 10) || serverLimit;

			return 'Your hosting server rejected the upload (HTTP 413 Payload Too Large). Detected limit: ' +
				this.formatBytes(serverLimit) + ' (upload_max_filesize: ' + this.formatBytes(uploadMax) +
				', post_max_size: ' + this.formatBytes(postMax) +
				'). Large files are split into chunks, but the server rejected this request size. Please ask your hosting provider to increase upload_max_filesize and post_max_size.';
		},

		/**
		 * Handle selected/dropped files
		 */
		handleFilesSelected: function (fileList) {
			var self = this;
			var files = Array.prototype.slice.call(fileList);
			if (!files.length) return;

			var chunkThreshold = this.getUploadThreshold();

			files.forEach(function (file) {
				var relPath = file.relativePath || file.webkitRelativePath || '';
				var item = {
					id: 'up_' + Date.now() + '_' + Math.floor(Math.random() * 100000),
					file: file,
					name: file.name,
					size: file.size,
					relativePath: relPath,
					loadedBytes: 0,
					targetPath: self.currentPath,
					status: 'pending',
					progress: 0,
					statusText: 'Queued',
					xhr: null,
					isChunked: file.size > chunkThreshold,
					uploadId: 'upload_' + Date.now() + '_' + Math.random().toString(36).substr(2, 8)
				};
				self.uploadQueue.push(item);
			});

			this.updateUploadBatchProgress();
			this.processUploadQueue();
		},

		/**
		 * Flush pending completed file uploads into workspace view without full reload / flicker
		 */
		flushPendingUploadInserts: function () {
			if (!this.pendingCompletedUploads || !this.pendingCompletedUploads.length) return;

			var self = this;
			var itemsToProcess = this.pendingCompletedUploads.splice(0, this.pendingCompletedUploads.length);
			var newItems = [];

			itemsToProcess.forEach(function (newItem) {
				if (!self.tableItems.some(function (existing) { return existing.path === newItem.path; })) {
					newItems.push(newItem);
				}
			});

			if (!newItems.length) return;

			// 1. Append new item objects into tableItems and re-sort
			newItems.forEach(function (newItem) {
				self.tableItems.push(newItem);
			});

			var sorted = this.sortItems(this.tableItems);
			this.tableItems = sorted;
			this.displayedItems = sorted;
			this.totalItems = sorted.length;
			this.totalPages = Math.ceil(this.totalItems / this.perPage) || 1;

			var $container = $('#pixgoo-fm-table');
			var isGridMode = this.viewMode === 'icons';

			// If view is currently showing empty state or missing structure, re-render view shell directly
			if ($container.find('.fm-empty-state').length > 0 || ($container.find('tbody').length === 0 && $container.find('.pixgoo-fm-icon-grid').length === 0)) {
				if (isGridMode) {
					this.renderIconGrid(this.tableItems);
				} else {
					this.renderTable(this.tableItems);
				}
			} else {
				// Targeted DOM Insertion using DocumentFragment
				if (isGridMode) {
					var $grid = $container.find('.pixgoo-fm-icon-grid');
					if ($grid.length) {
						newItems.forEach(function (newItem) {
							var sortedIdx = -1;
							for (var k = 0; k < sorted.length; k++) {
								if (sorted[k].path === newItem.path) {
									sortedIdx = k;
									break;
								}
							}
							var gridHtml = self.renderGridItemHtml(newItem, sortedIdx);
							var $gridItem = $(gridHtml);

							var $nextItem = null;
							if (sortedIdx >= 0) {
								for (var j = sortedIdx + 1; j < sorted.length; j++) {
									var candidate = $grid.find('.fm-grid-item[data-path="' + self.escapeHtml(sorted[j].path) + '"]');
									if (candidate.length) {
										$nextItem = candidate;
										break;
									}
								}
							}

							if ($nextItem && $nextItem.length) {
								$nextItem.before($gridItem);
							} else {
								$grid.append($gridItem);
							}

							// Bind grid item interaction events
							$gridItem.on('click', function (e) {
								var idx = parseInt($(this).data('idx'), 10);
								self.handleRowClick(idx, e);
								$grid.find('.fm-grid-item').removeClass('selected');
								self.selectedPaths.forEach(function (s) {
									$grid.find('.fm-grid-item[data-path="' + self.escapeHtml(s.path) + '"]').addClass('selected');
								});
							});

							$gridItem.on('dblclick', function () {
								var path = $(this).data('path');
								var type = $(this).data('type');
								if (type === 'folder') {
									self.selectTreeNode(path);
									self.loadDirectory(path);
								} else {
									self.openFileEditor(path);
								}
							});
						});

						// Re-index data-idx attributes on grid items
						$grid.find('.fm-grid-item').each(function (idx) {
							$(this).attr('data-idx', idx);
						});
					}
				} else {
					var $tbody = $container.find('tbody');
					if ($tbody.length) {
						newItems.forEach(function (newItem) {
							var sortedIdx = -1;
							for (var k = 0; k < sorted.length; k++) {
								if (sorted[k].path === newItem.path) {
									sortedIdx = k;
									break;
								}
							}
							var rowHtml = self.renderTableRowHtml(newItem, sortedIdx);
							var $row = $(rowHtml);

							var $nextRow = null;
							if (sortedIdx >= 0) {
								for (var i = sortedIdx + 1; i < sorted.length; i++) {
									var candidateRow = $tbody.find('tr[data-path="' + self.escapeHtml(sorted[i].path) + '"]');
									if (candidateRow.length) {
										$nextRow = candidateRow;
										break;
									}
								}
							}

							if ($nextRow && $nextRow.length) {
								$nextRow.before($row);
							} else {
								$tbody.append($row);
							}
						});

						// Re-index data-idx attributes on table rows and checkboxes
						$tbody.find('tr').each(function (idx) {
							$(this).attr('data-idx', idx);
							$(this).find('.fm-select-checkbox').attr('data-idx', idx);
						});
					}
				}
			}

			// 2. Incrementally update treeCache for current path (if cached)
			if (this.treeCache && this.treeCache[this.currentPath]) {
				var cachedFolders = this.treeCache[this.currentPath];
				newItems.forEach(function (item) {
					if (item.type === 'folder' && !cachedFolders.some(function (f) { return f.path === item.path; })) {
						cachedFolders.push(item);
					}
				});
			}

			// 3. Update pagination bar count
			this.renderPaginationBar(this.tableItems.length);
		},

		/**
		 * Handle batch completion, single folder refresh & final notification state
		 */
		handleBatchCompletion: function () {
			if (!this.uploadQueue || !this.uploadQueue.length) return;

			this.invalidateDirCache(this.currentPath);

			if (this.uploadFlushInterval) {
				clearInterval(this.uploadFlushInterval);
				this.uploadFlushInterval = null;
			}

			// Final flush to ensure all completed items in current view are rendered
			this.flushPendingUploadInserts();

			var self = this;
			var total = this.uploadQueue.length;
			var completed = this.uploadQueue.filter(function (i) { return i.status === 'complete'; }).length;
			var failedItems = this.uploadQueue.filter(function (i) { return i.status === 'error'; });
			var failedCount = failedItems.length;

			// Fallback to loadDirectory ONLY if uploads targeted non-current paths or had errors
			var hasNonCurrentPathUploads = this.uploadQueue.some(function (i) {
				return i.targetPath !== self.currentPath || (i.relativePath && i.relativePath.indexOf('/') !== -1);
			});

			if (hasNonCurrentPathUploads || failedCount > 0) {
				var shouldRefreshFolder = this.uploadQueue.some(function (i) {
					return i.targetPath === self.currentPath;
				});
				if (shouldRefreshFolder) {
					this.loadDirectory(this.currentPath);
				}
			}

			if (total === 1) {
				var singleName = this.uploadQueue[0].name;
				if (failedCount === 0) {
					this.updateUploadNotification('✓ Uploaded "' + singleName + '" successfully', 'success', 3000);
				} else {
					var err = failedItems[0].statusText || 'Upload failed';
					this.updateUploadNotification('✗ Upload failed for "' + singleName + '": ' + err, 'error', 6000);
				}
			} else {
				if (failedCount === 0) {
					this.updateUploadNotification('✓ ' + total + ' files uploaded successfully', 'success', 3000);
				} else {
					var failedNames = failedItems.map(function (i) { return i.name; }).join(', ');
					this.updateUploadNotification('⚠ ' + completed + ' of ' + total + ' uploaded — ' + failedCount + ' failed (' + failedNames + ')', 'warning', 8000);
				}
			}

			// Clear upload queue after completion
			this.uploadQueue = [];
		},

		/**
		 * Process pending uploads using a limited-concurrency worker pool (MAX_CONCURRENT_UPLOADS = 3)
		 */
		processUploadQueue: function () {
			var self = this;
			if (this.isUploading) return;

			var hasPending = this.uploadQueue.some(function (i) { return i.status === 'pending'; });
			if (!hasPending) {
				this.isUploading = false;
				this.handleBatchCompletion();
				return;
			}

			this.isUploading = true;
			if (!this.uploadFlushInterval) {
				this.uploadFlushInterval = setInterval(function () {
					self.flushPendingUploadInserts();
				}, 500);
			}

			var MAX_CONCURRENT_UPLOADS = 3;

			var worker = async function () {
				while (true) {
					// Pull next pending item from shared uploadQueue
					var item = self.uploadQueue.find(function (i) { return i.status === 'pending'; });
					if (!item) {
						break;
					}

					// Immediately claim item to prevent race condition between workers
					item.status = 'uploading';
					await self.uploadFileAsync(item);
				}
			};

			var workers = [];
			for (var w = 0; w < MAX_CONCURRENT_UPLOADS; w++) {
				workers.push(worker());
			}

			Promise.all(workers).then(function () {
				// Re-check in case new items were dropped into the queue while workers ran
				var stillPending = self.uploadQueue.some(function (i) { return i.status === 'pending'; });
				if (stillPending) {
					self.isUploading = false;
					self.processUploadQueue();
					return;
				}

				self.isUploading = false;
				self.handleBatchCompletion();
			}).catch(function () {
				self.isUploading = false;
				self.handleBatchCompletion();
			});
		},

		/**
		 * Async worker wrapper for executing single or chunked upload
		 * @param {Object} item Upload item
		 * @return {Promise}
		 */
		uploadFileAsync: async function (item) {
			if (!item || item.status === 'cancelled') {
				return;
			}

			item.status = 'uploading';
			item.statusText = 'Starting...';
			this.updateUploadBatchProgress();

			try {
				if (item.isChunked) {
					await this.uploadChunkedFile(item);
				} else {
					await this.uploadSingleFile(item);
				}
			} catch (err) {
				if (item.status !== 'cancelled') {
					item.status = 'error';
					item.statusText = (err && err.message) ? err.message : 'Upload failed';
				}
			} finally {
				this.updateUploadBatchProgress();
			}
		},

		/**
		 * Upload single file (<= dynamic threshold)
		 * @param {Object} item Upload item
		 * @return {Promise}
		 */
		uploadSingleFile: function (item) {
			var self = this;
			return new Promise(function (resolve) {
				if (item.status === 'cancelled') {
					resolve(item);
					return;
				}

				var formData = new FormData();
				formData.append('action', 'pixgoo_fm_upload');
				formData.append('path', item.targetPath);
				formData.append('destination', item.targetPath);
				if (item.relativePath) {
					formData.append('relative_path', item.relativePath);
				}
				formData.append('file', item.file);
				formData.append('_ajax_nonce', window.pixgooFmData.nonce);

				item.xhr = $.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					data: formData,
					processData: false,
					contentType: false,
					xhr: function () {
						var myXhr = $.ajaxSettings.xhr();
						if (myXhr.upload) {
							myXhr.upload.addEventListener('progress', function (e) {
								if (e.lengthComputable && item.status === 'uploading') {
									item.loadedBytes = e.loaded;
									item.progress = Math.round((e.loaded / e.total) * 100);
									self.updateUploadBatchProgress();
								}
							}, false);
						}
						return myXhr;
					},
					success: function (res) {
						if (item.status === 'cancelled') {
							resolve(item);
							return;
						}
						if (res && res.success) {
							item.status = 'complete';
							item.loadedBytes = item.size;
							item.progress = 100;
							item.statusText = 'Completed';

							if (item.targetPath === self.currentPath) {
								var fileMeta = res.data || {};
								var ext = item.name.indexOf('.') !== -1 ? item.name.split('.').pop().toLowerCase() : '';
								var itemPath = fileMeta.path || (self.currentPath ? self.currentPath.replace(/\/+$/, '') + '/' + item.name : item.name);
								self.pendingCompletedUploads.push({
									name: fileMeta.name || item.name,
									path: itemPath,
									type: 'file',
									size: fileMeta.size || item.size || 0,
									size_formatted: fileMeta.size_formatted || self.formatBytes(fileMeta.size || item.size || 0),
									modified: fileMeta.modified || Math.floor(Date.now() / 1000),
									permissions: fileMeta.permissions || '0644',
									extension: fileMeta.extension || ext,
									url: fileMeta.url || '',
									thumbnail_url: fileMeta.thumbnail_url || '',
									is_image: fileMeta.is_image !== undefined ? fileMeta.is_image : ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'].indexOf(ext) !== -1,
									is_pdf: fileMeta.is_pdf !== undefined ? fileMeta.is_pdf : (ext === 'pdf'),
									is_protected: fileMeta.is_protected || false,
									is_editable: fileMeta.is_editable !== undefined ? fileMeta.is_editable : ['txt', 'html', 'css', 'js', 'json', 'php', 'md', 'xml', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log', 'yml', 'yaml', 'env', 'svg'].indexOf(ext) !== -1
								});
							}
						} else {
							item.status = 'error';
							item.loadedBytes = item.size;
							item.statusText = (res && res.data && res.data.message) ? res.data.message : 'Upload failed';
						}
					},
					error: function (xhr) {
						if (item.status === 'cancelled') {
							resolve(item);
							return;
						}
						item.status = 'error';
						item.loadedBytes = item.size;
						var errorMsg = 'Server error';
						if (xhr && xhr.status === 413) {
							errorMsg = self.format413ErrorMessage();
						} else if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							errorMsg = xhr.responseJSON.data.message;
						} else if (xhr && xhr.statusText) {
							errorMsg = xhr.statusText;
						}
						item.statusText = errorMsg;
					},
					complete: function () {
						item.xhr = null;
						resolve(item);
					}
				});
			});
		},

		/**
		 * Upload file in chunks (> dynamic threshold)
		 * @param {Object} item Upload item
		 * @return {Promise}
		 */
		uploadChunkedFile: function (item) {
			var self = this;
			return new Promise(function (resolve) {
				if (item.status === 'cancelled') {
					resolve(item);
					return;
				}

				var CHUNK_SIZE = self.getChunkSize();
				var totalChunks = Math.ceil(item.size / CHUNK_SIZE);
				var lastChunkResData = null;

				// Advisory notice for restrictive hosts requiring many chunks
				if (totalChunks >= 20 && !item._advisoryShown) {
					item._advisoryShown = true;
					var data = window.pixgooFmData || {};
					var serverLimit = parseInt(data.server_upload_limit, 10) || (2 * 1024 * 1024);
					self.updateUploadNotification(
						'Notice: Server limit (' + self.formatBytes(serverLimit) + ') requires splitting "' + item.name + '" into ' + totalChunks + ' chunks. Upload may take longer — ask your host to increase upload_max_filesize for faster uploads.',
						'warning',
						8000
					);
				}

				function uploadNextChunk(chunkIndex) {
					if (item.status === 'cancelled') {
						item.xhr = null;
						resolve(item);
						return;
					}

					if (chunkIndex >= totalChunks) {
						item.status = 'complete';
						item.loadedBytes = item.size;
						item.progress = 100;
						item.statusText = 'Completed';
						item.xhr = null;

						if (item.targetPath === self.currentPath) {
							var fileMeta = lastChunkResData || {};
							var ext = item.name.indexOf('.') !== -1 ? item.name.split('.').pop().toLowerCase() : '';
							var itemPath = fileMeta.path || (self.currentPath ? self.currentPath.replace(/\/+$/, '') + '/' + item.name : item.name);
							self.pendingCompletedUploads.push({
								name: fileMeta.name || item.name,
								path: itemPath,
								type: 'file',
								size: fileMeta.size || item.size || 0,
								size_formatted: fileMeta.size_formatted || self.formatBytes(fileMeta.size || item.size || 0),
								modified: fileMeta.modified || Math.floor(Date.now() / 1000),
								permissions: fileMeta.permissions || '0644',
								extension: fileMeta.extension || ext,
								url: fileMeta.url || '',
								thumbnail_url: fileMeta.thumbnail_url || '',
								is_image: fileMeta.is_image !== undefined ? fileMeta.is_image : ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'].indexOf(ext) !== -1,
								is_pdf: fileMeta.is_pdf !== undefined ? fileMeta.is_pdf : (ext === 'pdf'),
								is_protected: fileMeta.is_protected || false,
								is_editable: fileMeta.is_editable !== undefined ? fileMeta.is_editable : ['txt', 'html', 'css', 'js', 'json', 'php', 'md', 'xml', 'ini', 'conf', 'htaccess', 'sql', 'sh', 'csv', 'log', 'yml', 'yaml', 'env', 'svg'].indexOf(ext) !== -1
							});
						}

						resolve(item);
						return;
					}

					var start = chunkIndex * CHUNK_SIZE;
					var end = Math.min(start + CHUNK_SIZE, item.size);
					var chunkBlob = item.file.slice(start, end);

					var formData = new FormData();
					formData.append('action', 'pixgoo_fm_upload');
					formData.append('path', item.targetPath);
					formData.append('destination', item.targetPath);
					if (item.relativePath) {
						formData.append('relative_path', item.relativePath);
					}
					formData.append('file_chunk', chunkBlob);
					formData.append('filename', item.name);
					formData.append('upload_id', item.uploadId);
					formData.append('chunk_index', chunkIndex);
					formData.append('total_chunks', totalChunks);
					formData.append('chunk_size', CHUNK_SIZE);
					formData.append('_ajax_nonce', window.pixgooFmData.nonce);

					item.xhr = $.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: formData,
						processData: false,
						contentType: false,
						xhr: function () {
							var myXhr = $.ajaxSettings.xhr();
							if (myXhr.upload) {
								myXhr.upload.addEventListener('progress', function (e) {
									if (e.lengthComputable && item.status === 'uploading') {
										var uploaded = start + e.loaded;
										item.loadedBytes = Math.min(item.size, uploaded);
										item.progress = Math.min(99, Math.round((uploaded / item.size) * 100));
										self.updateUploadBatchProgress();
									}
								}, false);
							}
							return myXhr;
						},
						success: function (res) {
							if (item.status === 'cancelled') {
								item.xhr = null;
								resolve(item);
								return;
							}
							if (res && res.success) {
								if (res.data && res.data.complete) {
									lastChunkResData = res.data;
								}
								uploadNextChunk(chunkIndex + 1);
							} else {
								item.status = 'error';
								item.loadedBytes = item.size;
								item.statusText = (res && res.data && res.data.message) ? res.data.message : 'Chunk failed';
								item.xhr = null;
								resolve(item);
							}
						},
						error: function (xhr) {
							if (item.status === 'cancelled') {
								item.xhr = null;
								resolve(item);
								return;
							}
							item.status = 'error';
							item.loadedBytes = item.size;
							var errorMsg = 'Chunk ' + (chunkIndex + 1) + ' failed';
							if (xhr && xhr.status === 413) {
								errorMsg = self.format413ErrorMessage();
							} else if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
								errorMsg = xhr.responseJSON.data.message;
							} else if (xhr && xhr.statusText) {
								errorMsg = xhr.statusText;
							}
							item.statusText = errorMsg;
							item.xhr = null;
							resolve(item);
						}
					});
				}

				uploadNextChunk(0);
			});
		},

		/**
		 * Cancel queued or active upload item
		 */
		cancelUploadItem: function (itemId) {
			var item = this.uploadQueue.find(function (i) { return i.id === itemId; });
			if (!item) return;

			item.status = 'cancelled';
			item.loadedBytes = item.size;
			item.statusText = 'Cancelled';
			if (item.xhr && typeof item.xhr.abort === 'function') {
				item.xhr.abort();
			}
		},

		/**
		 * Format bytes to readable string (e.g. 1.2 MB)
		 */
		formatBytes: function (bytes, decimals) {
			if (!bytes || bytes === 0) return '0 Bytes';
			var k = 1024;
			var dm = (decimals === undefined || decimals < 0) ? 2 : decimals;
			var sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
			var i = Math.floor(Math.log(bytes) / Math.log(k));
			return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
		},

		/**
		 * Code editor preferences from Settings > File Manager > Code Editor.
		 * Font size, tab size, code folding and the fullscreen button all come from here.
		 */
		getEditorPrefs: function () {
			var st = (window.pixgooFmData && window.pixgooFmData.settings) || {};
			var fontSize = parseInt(st.codeEditorFontSize, 10);
			if (isNaN(fontSize) || fontSize < 10 || fontSize > 24) {
				fontSize = 14;
			}
			var tab = String(st.codeEditorTabSize || '4');
			return {
				fontSize: fontSize,
				indentWithTabs: tab === 'tab',
				tabSize: tab === '2' ? 2 : 4,
				folding: st.codeEditorFolding !== false,
				fullscreen: st.codeEditorFullscreen === true
			};
		},

		/**
		 * Cache of loaded CodeMirror theme stylesheets
		 */
		loadedCodeMirrorThemes: {},

		/**
		 * Map theme setting key to CodeMirror theme identifier and optional CDN CSS filename
		 * Supported keys: 'light', 'dark', 'monokai', 'dracula', 'solarized'
		 */
		getCodeEditorTheme: function (themeKey) {
			var rawTheme = themeKey || (window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.codeEditorTheme) || (window.pixgooFmData && window.pixgooFmData.codeEditorTheme) || 'dark';
			rawTheme = (rawTheme + '').toLowerCase().trim();

			switch (rawTheme) {
				case 'light':
					return { key: 'light', cmTheme: 'default', cssFile: null };
				case 'monokai':
					return { key: 'monokai', cmTheme: 'monokai', cssFile: 'monokai.css' };
				case 'dracula':
					return { key: 'dracula', cmTheme: 'dracula', cssFile: 'dracula.css' };
				case 'solarized':
				case 'solarized dark':
				case 'solarized-dark':
					return { key: 'solarized', cmTheme: 'solarized dark', cssFile: 'solarized.css' };
				case 'dark':
				case 'pixgoo':
				default:
					return { key: 'dark', cmTheme: 'pixgoo', cssFile: null };
			}
		},

		/**
		 * Dynamically load CodeMirror theme CSS on demand from local vendor if not already loaded
		 */
		loadCodeMirrorTheme: function (themeKey, callback) {
			var themeInfo = this.getCodeEditorTheme(themeKey);

			// Themes without external stylesheets (default built-in or custom pixgoo theme)
			if (!themeInfo.cssFile) {
				if (typeof callback === 'function') {
					callback(themeInfo.cmTheme);
				}
				return;
			}

			var pluginUrl = (window.pixgooFmData && window.pixgooFmData.plugin_url) ? window.pixgooFmData.plugin_url : '';
			if (!pluginUrl) {
				if (typeof callback === 'function') {
					callback(themeInfo.cmTheme);
				}
				return;
			}

			var cssUrl = pluginUrl.replace(/\/+$/, '') + '/assets/vendor/codemirror/theme/' + themeInfo.cssFile + '?ver=5.65.13';

			// If already loaded / injected
			if (this.loadedCodeMirrorThemes[themeInfo.key] || $('link[href="' + cssUrl + '"]').length) {
				this.loadedCodeMirrorThemes[themeInfo.key] = true;
				if (typeof callback === 'function') {
					callback(themeInfo.cmTheme);
				}
				return;
			}

			var self = this;
			var link = document.createElement('link');
			link.rel = 'stylesheet';
			link.type = 'text/css';
			link.href = cssUrl;

			link.onload = function () {
				self.loadedCodeMirrorThemes[themeInfo.key] = true;
				if (typeof callback === 'function') {
					callback(themeInfo.cmTheme);
				}
			};

			link.onerror = function () {
				console.warn('Failed to load CodeMirror theme stylesheet: ' + cssUrl);
				self.loadedCodeMirrorThemes[themeInfo.key] = true; // Mark to prevent infinite re-fetching
				if (typeof callback === 'function') {
					callback(themeInfo.cmTheme);
				}
			};

			document.head.appendChild(link);
		},

		/**
		 * Dynamically update CodeMirror editor theme live without requiring a page reload
		 */
		setEditorTheme: function (themeKey) {
			var self = this;
			if (window.pixgooFmData) {
				if (!window.pixgooFmData.settings) {
					window.pixgooFmData.settings = {};
				}
				window.pixgooFmData.settings.codeEditorTheme = themeKey;
			}

			self.loadCodeMirrorTheme(themeKey, function (cmTheme) {
				$('#pixgoo-fm-editor-overlay')
					.removeClass('fm-ed-theme-dark fm-ed-theme-light fm-ed-theme-monokai fm-ed-theme-dracula fm-ed-theme-solarized')
					.addClass('fm-ed-theme-' + self.getCodeEditorTheme(themeKey).key);
				if (self.activeEditorInstance && typeof self.activeEditorInstance.setOption === 'function') {
					self.activeEditorInstance.setOption('theme', cmTheme);
					if (typeof self.activeEditorInstance.refresh === 'function') {
						self.activeEditorInstance.refresh();
					}
				}
			});
		},

		/**
		 * Ensure CodeMirror is dynamically loaded client-side on-demand
		 */
		ensureCodeMirrorLoaded: function (callback) {
			if (window.CodeMirror) {
				callback(true);
				return;
			}

			var self = this;
			var isCompleted = false;
			var timeoutTimer = setTimeout(function () {
				if (!isCompleted) {
					isCompleted = true;
					self.showToast('Code editor files could not be loaded.', 'error');
					callback(false);
				}
			}, 8000);

			var pluginUrl = (window.pixgooFmData && window.pixgooFmData.plugin_url) ? window.pixgooFmData.plugin_url : '';
			if (!pluginUrl) {
				if (!isCompleted) {
					isCompleted = true;
					clearTimeout(timeoutTimer);
					self.showToast('Code editor files could not be loaded.', 'error');
					callback(false);
				}
				return;
			}

			var vendorBase = pluginUrl.replace(/\/+$/, '') + '/assets/vendor/codemirror/';

			// Inject stylesheets if they don't already exist
			var codemirrorStyles = [
				vendorBase + 'lib/codemirror.css?ver=5.65.13',
				vendorBase + 'addon/dialog/dialog.css?ver=5.65.13',
				vendorBase + 'addon/fold/foldgutter.css?ver=5.65.13'
			];
			codemirrorStyles.forEach(function (url) {
				if (!$('link[href="' + url + '"]').length) {
					$('head').append('<link rel="stylesheet" type="text/css" href="' + url + '">');
				}
			});

			// Inject scripts sequentially to respect internal dependencies
			var codemirrorScripts = [
				vendorBase + 'lib/codemirror.js?ver=5.65.13',
				vendorBase + 'mode/xml/xml.js?ver=5.65.13',
				vendorBase + 'mode/javascript/javascript.js?ver=5.65.13',
				vendorBase + 'mode/css/css.js?ver=5.65.13',
				vendorBase + 'mode/htmlmixed/htmlmixed.js?ver=5.65.13',
				vendorBase + 'mode/clike/clike.js?ver=5.65.13',
				vendorBase + 'mode/php/php.js?ver=5.65.13',
				vendorBase + 'mode/sql/sql.js?ver=5.65.13',
				vendorBase + 'addon/selection/active-line.js?ver=5.65.13',
				vendorBase + 'addon/edit/matchbrackets.js?ver=5.65.13',
				vendorBase + 'addon/search/searchcursor.js?ver=5.65.13',
				vendorBase + 'addon/search/search.js?ver=5.65.13',
				vendorBase + 'addon/dialog/dialog.js?ver=5.65.13',
				vendorBase + 'addon/scroll/annotatescrollbar.js?ver=5.65.13',
				vendorBase + 'addon/fold/foldcode.js?ver=5.65.13',
				vendorBase + 'addon/fold/foldgutter.js?ver=5.65.13',
				vendorBase + 'addon/fold/brace-fold.js?ver=5.65.13',
				vendorBase + 'addon/fold/xml-fold.js?ver=5.65.13',
				vendorBase + 'addon/fold/indent-fold.js?ver=5.65.13',
				vendorBase + 'addon/fold/comment-fold.js?ver=5.65.13'
			];

			var loadScript = function (index) {
				if (isCompleted) return;
				if (index >= codemirrorScripts.length) {
					if (!isCompleted) {
						isCompleted = true;
						clearTimeout(timeoutTimer);
						callback(true);
					}
					return;
				}

				var url = codemirrorScripts[index];
				if ($('script[src="' + url + '"]').length) {
					loadScript(index + 1);
					return;
				}

				var script = document.createElement('script');
				script.type = 'text/javascript';
				script.src = url;
				script.async = false;
				script.onload = function () {
					loadScript(index + 1);
				};
				script.onerror = function () {
					console.error('Failed to load CodeMirror script: ' + url);
					loadScript(index + 1);
				};
				document.head.appendChild(script);
			};

			loadScript(0);
		},

		/**
		 * Open the Resize & Rotate Image Editor Modal for the selected or target image
		 */
		handleResizeRotate: function (targetPath) {
			if (this.isOpForbidden('resize')) {
				this.showToast('This action is not available for your account', 'error');
				return;
			}
			var self = this;
			var path = targetPath;

			if (!path && this.selectedPaths && this.selectedPaths.length === 1) {
				path = this.selectedPaths[0].path;
			}

			if (!path) {
				this.showToast('Please select a single image file to edit.', 'warning');
				return;
			}

			// Validate raster image extension
			var ext = path.split('.').pop().toLowerCase();
			var rasterExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];
			if (rasterExts.indexOf(ext) === -1) {
				this.showToast('Resize & Rotate is only supported for raster images (JPEG, PNG, GIF, WebP, BMP, AVIF).', 'warning');
				return;
			}

			// Find item meta from displayed or table items
			var itemMeta = null;
			if (this.displayedItems) {
				itemMeta = this.displayedItems.find(function (it) { return it.path === path; });
			}
			if (!itemMeta && this.tableItems) {
				itemMeta = this.tableItems.find(function (it) { return it.path === path; });
			}

			var fileUrl = self.buildFileUrl(path);
			var filename = path.split('/').pop().split('\\').pop();
			var fileSize = (itemMeta && itemMeta.size) ? itemMeta.size : 0;
			var fileSizeFormatted = (itemMeta && itemMeta.size_formatted) ? itemMeta.size_formatted : '';

			var imgData = {
				path: path,
				name: filename,
				url: fileUrl,
				size: fileSize,
				size_formatted: fileSizeFormatted,
				extension: ext
			};

			self.renderResizeRotateModal(imgData);
		},

		/**
		 * Render Resize & Rotate Interactive Editor Modal
		 */
		renderResizeRotateModal: function (imgData) {
			var self = this;

			// Clean up any existing modal instance
			$('#pixgoo-fm-resize-rotate-overlay').remove();

			// State variables
			var state = {
				origWidth: 0,
				origHeight: 0,
				origSize: imgData.size || 0,
				activeTab: 'resize',
				aspectRatioLocked: true,
				currentWidth: 0,
				currentHeight: 0,
				crop: { x: 0, y: 0, w: 0, h: 0 },
				cropAspectRatio: 0, // 0 = free
				angle: 0,
				flipH: false,
				flipV: false,
				quality: 90,
				bgColor: '',
				isDirty: false,
				history: []
			};

			var loadedImg = new Image();
			loadedImg.crossOrigin = 'anonymous';

			// Modal HTML structure
			var modalHtml = '' +
				'<div id="pixgoo-fm-resize-rotate-overlay" class="pixgoo-fm-resize-rotate-overlay">' +
					'<div class="fm-resize-rotate-modal">' +
						'<!-- Header -->' +
						'<div class="fm-rr-header">' +
							'<div class="fm-rr-header-left">' +
								'<span class="dashicons dashicons-image-crop fm-rr-header-icon"></span>' +
								'<h3 class="fm-rr-header-title">Resize & Rotate: ' + self.escapeHtml(imgData.name) + '</h3>' +
								'<span class="fm-rr-header-badge" id="fm-rr-orig-badge">Loading...</span>' +
							'</div>' +
							'<div class="fm-rr-header-actions">' +
								'<button type="button" class="fm-rr-close-btn" id="btn-fm-rr-close" title="Close (Esc)">&times;</button>' +
							'</div>' +
						'</div>' +

						'<!-- Main Body -->' +
						'<div class="fm-rr-body">' +
							'<!-- Left: Stage Preview -->' +
							'<div class="fm-rr-stage-wrapper">' +
								'<div class="fm-rr-stage" id="fm-rr-stage">' +
									'<div class="fm-rr-canvas-container" id="fm-rr-canvas-container">' +
										'<canvas id="fm-rr-canvas" class="fm-rr-preview-canvas"></canvas>' +
										'<div class="fm-rr-crop-box" id="fm-rr-crop-box">' +
											'<div class="fm-rr-crop-handle nw" data-handle="nw"></div>' +
											'<div class="fm-rr-crop-handle n" data-handle="n"></div>' +
											'<div class="fm-rr-crop-handle ne" data-handle="ne"></div>' +
											'<div class="fm-rr-crop-handle e" data-handle="e"></div>' +
											'<div class="fm-rr-crop-handle se" data-handle="se"></div>' +
											'<div class="fm-rr-crop-handle s" data-handle="s"></div>' +
											'<div class="fm-rr-crop-handle sw" data-handle="sw"></div>' +
											'<div class="fm-rr-crop-handle w" data-handle="w"></div>' +
										'</div>' +
									'</div>' +
								'</div>' +
								'<div class="fm-rr-stage-info-pill" id="fm-rr-stage-pill">' +
									'<span>Original: <strong id="fm-rr-pill-orig">--</strong></span>' +
									'<span>&bull;</span>' +
									'<span>Current: <strong id="fm-rr-pill-curr">--</strong></span>' +
									'<span>&bull;</span>' +
									'<span>Est. Size: <strong id="fm-rr-pill-size">--</strong></span>' +
								'</div>' +
							'</div>' +

							'<!-- Right: Sidebar Controls -->' +
							'<div class="fm-rr-sidebar">' +
								'<!-- Tabs Navigation -->' +
								'<div class="fm-rr-tabs">' +
									'<button type="button" class="fm-rr-tab-btn active" data-tab="resize">' +
										'<span class="dashicons dashicons-editor-expand"></span> Resize' +
									'</button>' +
									'<button type="button" class="fm-rr-tab-btn" data-tab="crop">' +
										'<span class="dashicons dashicons-image-crop"></span> Crop' +
									'</button>' +
									'<button type="button" class="fm-rr-tab-btn" data-tab="rotate">' +
										'<span class="dashicons dashicons-image-rotate"></span> Rotate & Flip' +
									'</button>' +
								'</div>' +

								'<!-- Tab Panels Container -->' +
								'<div class="fm-rr-tab-contents">' +

									'<!-- 1. Resize Panel -->' +
									'<div class="fm-rr-panel active" id="fm-rr-panel-resize">' +
										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Dimensions (px) <span class="fm-rr-label-hint">Width &times; Height</span></label>' +
											'<div class="fm-rr-dim-row">' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-resize-w" class="fm-rr-input" min="1" max="10000" placeholder="Width" />' +
													'<span class="unit">px</span>' +
												'</div>' +
												'<button type="button" id="fm-rr-lock-btn" class="fm-rr-lock-btn active" title="Lock Aspect Ratio">' +
													'<span class="dashicons dashicons-admin-links"></span>' +
												'</button>' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-resize-h" class="fm-rr-input" min="1" max="10000" placeholder="Height" />' +
													'<span class="unit">px</span>' +
												'</div>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Quick Presets</label>' +
											'<div class="fm-rr-presets">' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="0.25">25%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="0.5">50%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="0.75">75%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="1.0">100%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="1.5">150%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-scale="2.0">200%</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="320x240">320&times;240</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="400x400">400&times;400</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="640x480">640&times;480</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="800x600">800&times;600</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="1024x768">1024&times;768</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="1280x720">1280&times;720</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-res="1920x1080">1920&times;1080</button>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Output Quality <span class="fm-rr-label-hint" id="fm-rr-quality-hint">90%</span></label>' +
											'<div class="fm-rr-slider-row">' +
												'<input type="range" id="fm-rr-quality-slider" class="fm-rr-slider" min="10" max="100" value="90" />' +
												'<input type="number" id="fm-rr-quality-val" class="fm-rr-slider-val" min="10" max="100" value="90" />' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-est-badge">' +
											'<span>Estimated File Size:</span>' +
											'<strong id="fm-rr-est-size-text">Calculating...</strong>' +
										'</div>' +
									'</div>' +

									'<!-- 2. Crop Panel -->' +
									'<div class="fm-rr-panel" id="fm-rr-panel-crop">' +
										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Crop Aspect Ratio</label>' +
											'<div class="fm-rr-presets">' +
												'<button type="button" class="fm-rr-preset-chip active" data-crop-ratio="0">Free</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-crop-ratio="1">1:1 Square</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-crop-ratio="1.333333">4:3 Standard</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-crop-ratio="1.777777">16:9 Widescreen</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-crop-ratio="1.5">3:2 Classic</button>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Selection Size (px)</label>' +
											'<div class="fm-rr-dim-row">' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-crop-w" class="fm-rr-input" min="1" placeholder="Width" />' +
													'<span class="unit">px</span>' +
												'</div>' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-crop-h" class="fm-rr-input" min="1" placeholder="Height" />' +
													'<span class="unit">px</span>' +
												'</div>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Selection Offset (px)</label>' +
											'<div class="fm-rr-dim-row">' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-crop-x" class="fm-rr-input" min="0" placeholder="X Offset" />' +
													'<span class="unit">X</span>' +
												'</div>' +
												'<div class="fm-rr-dim-input-wrap">' +
													'<input type="number" id="fm-rr-crop-y" class="fm-rr-input" min="0" placeholder="Y Offset" />' +
													'<span class="unit">Y</span>' +
												'</div>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-presets">' +
											'<button type="button" id="btn-fm-rr-crop-full" class="fm-rr-preset-chip">' +
												'<span class="dashicons dashicons-image-rotate"></span> Select Full Image' +
											'</button>' +
											'<button type="button" id="btn-fm-rr-crop-center" class="fm-rr-preset-chip">' +
												'<span class="dashicons dashicons-align-center"></span> Center Box' +
											'</button>' +
										'</div>' +
									'</div>' +

									'<!-- 3. Rotate & Flip Panel -->' +
									'<div class="fm-rr-panel" id="fm-rr-panel-rotate">' +
										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Rotate 90&deg;</label>' +
											'<div class="fm-rr-btn-group">' +
												'<button type="button" id="btn-fm-rr-rot-left" class="fm-rr-action-btn">' +
													'<span class="dashicons dashicons-undo"></span> 90&deg; Left' +
												'</button>' +
												'<button type="button" id="btn-fm-rr-rot-right" class="fm-rr-action-btn">' +
													'<span class="dashicons dashicons-redo"></span> 90&deg; Right' +
												'</button>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Flip Axes</label>' +
											'<div class="fm-rr-btn-group">' +
												'<button type="button" id="btn-fm-rr-flip-h" class="fm-rr-action-btn">' +
													'<span class="dashicons dashicons-leftright"></span> Flip Horizontal' +
												'</button>' +
												'<button type="button" id="btn-fm-rr-flip-v" class="fm-rr-action-btn">' +
													'<span class="dashicons dashicons-sort"></span> Flip Vertical' +
												'</button>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Free Rotation <span class="fm-rr-label-hint" id="fm-rr-angle-hint">0&deg;</span></label>' +
											'<div class="fm-rr-slider-row">' +
												'<input type="range" id="fm-rr-angle-slider" class="fm-rr-slider" min="-180" max="180" value="0" />' +
												'<input type="number" id="fm-rr-angle-val" class="fm-rr-slider-val" min="-180" max="180" value="0" />' +
											'</div>' +
											'<div class="fm-rr-presets" style="margin-top: 4px;">' +
												'<button type="button" class="fm-rr-preset-chip" data-set-angle="0">0&deg; (Reset)</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-set-angle="45">45&deg;</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-set-angle="90">90&deg;</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-set-angle="180">180&deg;</button>' +
												'<button type="button" class="fm-rr-preset-chip" data-set-angle="-90">-90&deg;</button>' +
											'</div>' +
										'</div>' +

										'<div class="fm-rr-form-group">' +
											'<label class="fm-rr-label">Background Fill (Rotation Corners)</label>' +
											'<div class="fm-rr-color-row">' +
												'<div class="fm-rr-color-swatch transparent active" data-color="" title="Transparent"></div>' +
												'<div class="fm-rr-color-swatch" style="background:#ffffff;" data-color="#ffffff" title="White"></div>' +
												'<div class="fm-rr-color-swatch" style="background:#000000;" data-color="#000000" title="Black"></div>' +
												'<div class="fm-rr-color-swatch" style="background:#1e293b;" data-color="#1e293b" title="Dark Slate"></div>' +
												'<div class="fm-rr-color-swatch" style="background:#A61E69;" data-color="#A61E69" title="Primary Accent"></div>' +
											'</div>' +
										'</div>' +
									'</div>' +

								'</div>' +
							'</div>' +
						'</div>' +

						'<!-- Footer Action Bar -->' +
						'<div class="fm-rr-footer">' +
							'<div class="fm-rr-footer-left">' +
								'<button type="button" id="btn-fm-rr-undo" class="fm-rr-btn fm-rr-btn-secondary" disabled title="Undo last change">' +
									'<span class="dashicons dashicons-undo"></span> Undo' +
								'</button>' +
								'<button type="button" id="btn-fm-rr-reset" class="fm-rr-btn fm-rr-btn-secondary" title="Reset all changes to original">' +
									'<span class="dashicons dashicons-image-rotate"></span> Reset' +
								'</button>' +
							'</div>' +
							'<div class="fm-rr-footer-right">' +
								'<div id="fm-rr-save-as-box" class="fm-rr-save-as-inline" style="display:none;">' +
									'<input type="text" id="fm-rr-save-as-name" class="fm-rr-input" placeholder="new-filename.jpg" />' +
									'<button type="button" id="btn-fm-rr-save-as-confirm" class="fm-rr-btn fm-rr-btn-primary">Save Copy</button>' +
									'<button type="button" id="btn-fm-rr-save-as-cancel" class="fm-rr-btn fm-rr-btn-secondary">Cancel</button>' +
								'</div>' +
								'<button type="button" id="btn-fm-rr-save-as" class="fm-rr-btn fm-rr-btn-secondary" title="Save as a new image copy">' +
									'<span class="dashicons dashicons-admin-page"></span> Save As...' +
								'</button>' +
								'<button type="button" id="btn-fm-rr-cancel" class="fm-rr-btn fm-rr-btn-secondary">Cancel</button>' +
								'<button type="button" id="btn-fm-rr-save" class="fm-rr-btn fm-rr-btn-primary">' +
									'<span class="dashicons dashicons-yes"></span> Apply & Save' +
								'</button>' +
							'</div>' +
						'</div>' +
					'</div>' +
				'</div>';

			var $overlay = $(modalHtml);
			$('body').append($overlay);

			var canvas = document.getElementById('fm-rr-canvas');
			var ctx = canvas ? canvas.getContext('2d') : null;
			var $cropBox = $('#fm-rr-crop-box');
			var $stage = $('#fm-rr-stage');

			// Push snapshot to history
			function pushHistory() {
				state.history.push({
					currentWidth: state.currentWidth,
					currentHeight: state.currentHeight,
					crop: $.extend({}, state.crop),
					angle: state.angle,
					flipH: state.flipH,
					flipV: state.flipV,
					quality: state.quality,
					bgColor: state.bgColor
				});
				if (state.history.length > 25) {
					state.history.shift();
				}
				$('#btn-fm-rr-undo').prop('disabled', state.history.length === 0);
				state.isDirty = true;
			}

			// Format bytes helper
			function formatSize(bytes) {
				if (!bytes || bytes <= 0) return '0 B';
				var k = 1024;
				var sizes = ['B', 'KB', 'MB', 'GB'];
				var i = Math.floor(Math.log(bytes) / Math.log(k));
				return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
			}

			// Update estimate & badge readouts
			function updateReadouts() {
				var origW = state.origWidth || 1;
				var origH = state.origHeight || 1;
				var curW = state.activeTab === 'crop' ? (state.crop.w || origW) : (state.currentWidth || origW);
				var curH = state.activeTab === 'crop' ? (state.crop.h || origH) : (state.currentHeight || origH);

				$('#fm-rr-pill-orig').text(state.origWidth + ' \u00d7 ' + state.origHeight);
				$('#fm-rr-pill-curr').text(curW + ' \u00d7 ' + curH);

				// Estimated size calculation
				var areaRatio = (curW * curH) / (origW * origH);
				var qRatio = state.quality / 90;
				var estimatedBytes = Math.max(512, Math.round(state.origSize * areaRatio * qRatio));
				var formattedEst = formatSize(estimatedBytes);

				$('#fm-rr-pill-size').text('~' + formattedEst);
				$('#fm-rr-est-size-text').text('~' + formattedEst);
				$('#fm-rr-quality-hint').text(state.quality + '%');
				$('#fm-rr-angle-hint').text(state.angle + '\u00b0');
			}

			// Render Stage & Canvas Preview
			function renderPreview() {
				if (!ctx || !loadedImg.complete || !loadedImg.naturalWidth) return;

				var origW = loadedImg.naturalWidth;
				var origH = loadedImg.naturalHeight;

				// Determine Stage container dimensions
				var stageW = $stage.width() - 48;
				var stageH = $stage.height() - 48;
				if (stageW < 100) stageW = 400;
				if (stageH < 100) stageH = 300;

				// Calculate visual bounding box with rotation
				var rad = (state.angle * Math.PI) / 180;
				var sin = Math.abs(Math.sin(rad));
				var cos = Math.abs(Math.cos(rad));
				var boundingW = (origW * cos) + (origH * sin);
				var boundingH = (origW * sin) + (origH * cos);

				// Canvas physical size matching bounding dimensions
				canvas.width = Math.round(boundingW);
				canvas.height = Math.round(boundingH);

				ctx.save();
				ctx.clearRect(0, 0, canvas.width, canvas.height);

				if (state.bgColor) {
					ctx.fillStyle = state.bgColor;
					ctx.fillRect(0, 0, canvas.width, canvas.height);
				}

				// Move origin to center for rotation & flip
				ctx.translate(canvas.width / 2, canvas.height / 2);
				ctx.rotate(rad);
				ctx.scale(state.flipH ? -1 : 1, state.flipV ? -1 : 1);
				ctx.drawImage(loadedImg, -origW / 2, -origH / 2, origW, origH);
				ctx.restore();

				// Scale container to fit stage
				var scale = Math.min(stageW / canvas.width, stageH / canvas.height, 1.0);
				var displayW = Math.round(canvas.width * scale);
				var displayH = Math.round(canvas.height * scale);

				$('#fm-rr-canvas-container').css({
					width: displayW + 'px',
					height: displayH + 'px'
				});

				$(canvas).css({
					width: displayW + 'px',
					height: displayH + 'px'
				});

				// Update Crop Box position if Crop tab active
				if (state.activeTab === 'crop' && state.angle === 0 && !state.flipH && !state.flipV) {
					$cropBox.show();
					var scaleX = displayW / origW;
					var scaleY = displayH / origH;
					$cropBox.css({
						left: Math.round(state.crop.x * scaleX) + 'px',
						top: Math.round(state.crop.y * scaleY) + 'px',
						width: Math.round(state.crop.w * scaleX) + 'px',
						height: Math.round(state.crop.h * scaleY) + 'px'
					});
				} else {
					$cropBox.hide();
				}

				updateReadouts();
			}

			// Interactive Crop Box Drag & Resize Handlers
			var cropDrag = {
				isDragging: false,
				isResizing: false,
				handle: null,
				startX: 0,
				startY: 0,
				startCrop: null
			};

			$cropBox.on('mousedown', function (e) {
				if ($(e.target).hasClass('fm-rr-crop-handle')) return;
				e.preventDefault();
				cropDrag.isDragging = true;
				cropDrag.isResizing = false;
				cropDrag.startX = e.pageX;
				cropDrag.startY = e.pageY;
				cropDrag.startCrop = $.extend({}, state.crop);
			});

			$cropBox.on('mousedown', '.fm-rr-crop-handle', function (e) {
				e.preventDefault();
				e.stopPropagation();
				cropDrag.isDragging = false;
				cropDrag.isResizing = true;
				cropDrag.handle = $(this).data('handle');
				cropDrag.startX = e.pageX;
				cropDrag.startY = e.pageY;
				cropDrag.startCrop = $.extend({}, state.crop);
			});

			$(document).on('mousemove.fm_rr_crop', function (e) {
				if (!cropDrag.isDragging && !cropDrag.isResizing) return;

				var displayW = $('#fm-rr-canvas-container').width();
				var displayH = $('#fm-rr-canvas-container').height();
				var scaleX = state.origWidth / displayW;
				var scaleY = state.origHeight / displayH;

				var dx = (e.pageX - cropDrag.startX) * scaleX;
				var dy = (e.pageY - cropDrag.startY) * scaleY;

				var origW = state.origWidth;
				var origH = state.origHeight;

				if (cropDrag.isDragging) {
					var newX = Math.round(cropDrag.startCrop.x + dx);
					var newY = Math.round(cropDrag.startCrop.y + dy);

					newX = Math.max(0, Math.min(origW - cropDrag.startCrop.w, newX));
					newY = Math.max(0, Math.min(origH - cropDrag.startCrop.h, newY));

					state.crop.x = newX;
					state.crop.y = newY;
				} else if (cropDrag.isResizing) {
					var handle = cropDrag.handle;
					var c = cropDrag.startCrop;
					var nx = c.x, ny = c.y, nw = c.w, nh = c.h;

					if (handle.indexOf('e') !== -1) nw = Math.max(20, Math.min(origW - nx, c.w + dx));
					if (handle.indexOf('s') !== -1) nh = Math.max(20, Math.min(origH - ny, c.h + dy));
					if (handle.indexOf('w') !== -1) {
						var right = c.x + c.w;
						nx = Math.max(0, Math.min(right - 20, c.x + dx));
						nw = right - nx;
					}
					if (handle.indexOf('n') !== -1) {
						var bottom = c.y + c.h;
						ny = Math.max(0, Math.min(bottom - 20, c.y + dy));
						nh = bottom - ny;
					}

					// Constrain aspect ratio if active
					if (state.cropAspectRatio > 0) {
						if (handle === 'e' || handle === 'w' || handle === 'se' || handle === 'sw') {
							nh = Math.round(nw / state.cropAspectRatio);
							if (ny + nh > origH) {
								nh = origH - ny;
								nw = Math.round(nh * state.cropAspectRatio);
							}
						} else {
							nw = Math.round(nh * state.cropAspectRatio);
							if (nx + nw > origW) {
								nw = origW - nx;
								nh = Math.round(nw / state.cropAspectRatio);
							}
						}
					}

					state.crop.x = Math.round(nx);
					state.crop.y = Math.round(ny);
					state.crop.w = Math.round(nw);
					state.crop.h = Math.round(nh);
				}

				// Sync Crop Inputs
				$('#fm-rr-crop-x').val(state.crop.x);
				$('#fm-rr-crop-y').val(state.crop.y);
				$('#fm-rr-crop-w').val(state.crop.w);
				$('#fm-rr-crop-h').val(state.crop.h);

				renderPreview();
			});

			$(document).on('mouseup.fm_rr_crop', function () {
				if (cropDrag.isDragging || cropDrag.isResizing) {
					cropDrag.isDragging = false;
					cropDrag.isResizing = false;
					pushHistory();
				}
			});

			// On Image Loaded
			loadedImg.onload = function () {
				state.origWidth = loadedImg.naturalWidth;
				state.origHeight = loadedImg.naturalHeight;
				state.currentWidth = state.origWidth;
				state.currentHeight = state.origHeight;
				state.crop = { x: 0, y: 0, w: state.origWidth, h: state.origHeight };

				$('#fm-rr-orig-badge').text(state.origWidth + ' \u00d7 ' + state.origHeight + ' (' + (imgData.size_formatted || formatSize(state.origSize)) + ')');

				// Populate Resize Inputs
				$('#fm-rr-resize-w').val(state.origWidth);
				$('#fm-rr-resize-h').val(state.origHeight);

				// Populate Crop Inputs
				$('#fm-rr-crop-x').val(0);
				$('#fm-rr-crop-y').val(0);
				$('#fm-rr-crop-w').val(state.origWidth);
				$('#fm-rr-crop-h').val(state.origHeight);

				// Disable presets that exceed original image dimensions
				$('#fm-rr-panel-resize .fm-rr-preset-chip').each(function () {
					var $chip = $(this);
					var scale = $chip.data('scale');
					var res = $chip.data('res');
					var exceeds = false;

					if (scale) {
						var s = parseFloat(scale);
						if (s > 1.0) {
							exceeds = true;
						}
					} else if (res) {
						var parts = ('' + res).split('x');
						var targetW = parseInt(parts[0], 10) || 0;
						var targetH = parseInt(parts[1], 10) || 0;
						if (targetW > state.origWidth || targetH > state.origHeight) {
							exceeds = true;
						}
					}

					if (exceeds) {
						$chip.addClass('disabled')
							.prop('disabled', true)
							.attr('title', 'Exceeds original image size (' + state.origWidth + ' \u00d7 ' + state.origHeight + ')');
					} else {
						$chip.removeClass('disabled')
							.prop('disabled', false)
							.removeAttr('title');
					}
				});

				renderPreview();
			};

			loadedImg.onerror = function () {
				$('#fm-rr-orig-badge').text('Failed to load image');
				self.showToast('Could not load image file into editor.', 'error');
			};

			loadedImg.src = imgData.url;

			// Tabs Switching
			$overlay.on('click', '.fm-rr-tab-btn', function () {
				var tab = $(this).data('tab');
				state.activeTab = tab;
				$('.fm-rr-tab-btn').removeClass('active');
				$(this).addClass('active');

				$('.fm-rr-panel').removeClass('active');
				$('#fm-rr-panel-' + tab).addClass('active');

				if (tab === 'crop' && (state.angle !== 0 || state.flipH || state.flipV)) {
					self.showToast('Crop operates on unrotated image axes. Straighten image for best crop results.', 'info');
				}

				renderPreview();
			});

			// Resize: Aspect Ratio Lock Toggle
			$overlay.on('click', '#fm-rr-lock-btn', function () {
				state.aspectRatioLocked = !state.aspectRatioLocked;
				$(this).toggleClass('active', state.aspectRatioLocked);
			});

			// Resize: Width input
			$overlay.on('input', '#fm-rr-resize-w', function () {
				var w = parseInt($(this).val(), 10);
				if (!w || w <= 0) return;
				state.currentWidth = w;
				if (state.aspectRatioLocked && state.origWidth > 0) {
					var h = Math.round(w * (state.origHeight / state.origWidth));
					state.currentHeight = h;
					$('#fm-rr-resize-h').val(h);
				}
				renderPreview();
			});

			$overlay.on('change', '#fm-rr-resize-w', function () {
				pushHistory();
			});

			// Resize: Height input
			$overlay.on('input', '#fm-rr-resize-h', function () {
				var h = parseInt($(this).val(), 10);
				if (!h || h <= 0) return;
				state.currentHeight = h;
				if (state.aspectRatioLocked && state.origHeight > 0) {
					var w = Math.round(h * (state.origWidth / state.origHeight));
					state.currentWidth = w;
					$('#fm-rr-resize-w').val(w);
				}
				renderPreview();
			});

			$overlay.on('change', '#fm-rr-resize-h', function () {
				pushHistory();
			});

			// Resize: Presets
			$overlay.on('click', '#fm-rr-panel-resize .fm-rr-preset-chip', function () {
				if ($(this).hasClass('disabled') || $(this).prop('disabled')) {
					return;
				}
				var scale = $(this).data('scale');
				var res = $(this).data('res');

				if (scale && state.origWidth > 0) {
					state.currentWidth = Math.round(state.origWidth * parseFloat(scale));
					state.currentHeight = Math.round(state.origHeight * parseFloat(scale));
				} else if (res) {
					var parts = res.split('x');
					state.currentWidth = parseInt(parts[0], 10);
					state.currentHeight = parseInt(parts[1], 10);
				}

				$('#fm-rr-resize-w').val(state.currentWidth);
				$('#fm-rr-resize-h').val(state.currentHeight);
				pushHistory();
				renderPreview();
			});

			// Quality Slider & Input
			$overlay.on('input', '#fm-rr-quality-slider', function () {
				var q = parseInt($(this).val(), 10);
				state.quality = q;
				$('#fm-rr-quality-val').val(q);
				updateReadouts();
			});

			$overlay.on('input', '#fm-rr-quality-val', function () {
				var q = parseInt($(this).val(), 10);
				if (q >= 10 && q <= 100) {
					state.quality = q;
					$('#fm-rr-quality-slider').val(q);
					updateReadouts();
				}
			});

			// Crop: Aspect Ratio Preset Selection
			$overlay.on('click', '#fm-rr-panel-crop .fm-rr-preset-chip[data-crop-ratio]', function () {
				$('#fm-rr-panel-crop .fm-rr-preset-chip[data-crop-ratio]').removeClass('active');
				$(this).addClass('active');
				var ratio = parseFloat($(this).data('crop-ratio'));
				state.cropAspectRatio = ratio;

				if (ratio > 0 && state.origWidth > 0) {
					var w = state.crop.w;
					var h = Math.round(w / ratio);
					if (h > state.origHeight) {
						h = state.origHeight;
						w = Math.round(h * ratio);
					}
					state.crop.w = w;
					state.crop.h = h;
					state.crop.x = Math.max(0, Math.round((state.origWidth - w) / 2));
					state.crop.y = Math.max(0, Math.round((state.origHeight - h) / 2));

					$('#fm-rr-crop-x').val(state.crop.x);
					$('#fm-rr-crop-y').val(state.crop.y);
					$('#fm-rr-crop-w').val(state.crop.w);
					$('#fm-rr-crop-h').val(state.crop.h);
				}
				pushHistory();
				renderPreview();
			});

			// Crop: Reset to Full Image
			$overlay.on('click', '#btn-fm-rr-crop-full', function () {
				state.crop = { x: 0, y: 0, w: state.origWidth, h: state.origHeight };
				$('#fm-rr-crop-x').val(0);
				$('#fm-rr-crop-y').val(0);
				$('#fm-rr-crop-w').val(state.origWidth);
				$('#fm-rr-crop-h').val(state.origHeight);
				pushHistory();
				renderPreview();
			});

			// Crop: Center Box
			$overlay.on('click', '#btn-fm-rr-crop-center', function () {
				state.crop.x = Math.max(0, Math.round((state.origWidth - state.crop.w) / 2));
				state.crop.y = Math.max(0, Math.round((state.origHeight - state.crop.h) / 2));
				$('#fm-rr-crop-x').val(state.crop.x);
				$('#fm-rr-crop-y').val(state.crop.y);
				pushHistory();
				renderPreview();
			});

			// Crop: Coordinate Inputs
			$overlay.on('input change', '#fm-rr-crop-x, #fm-rr-crop-y, #fm-rr-crop-w, #fm-rr-crop-h', function (e) {
				state.crop.x = Math.max(0, parseInt($('#fm-rr-crop-x').val(), 10) || 0);
				state.crop.y = Math.max(0, parseInt($('#fm-rr-crop-y').val(), 10) || 0);
				state.crop.w = Math.max(10, Math.min(state.origWidth - state.crop.x, parseInt($('#fm-rr-crop-w').val(), 10) || state.origWidth));
				state.crop.h = Math.max(10, Math.min(state.origHeight - state.crop.y, parseInt($('#fm-rr-crop-h').val(), 10) || state.origHeight));

				if (e.type === 'change') pushHistory();
				renderPreview();
			});

			// Rotate: 90 Left / Right
			$overlay.on('click', '#btn-fm-rr-rot-left', function () {
				state.angle = (state.angle - 90) % 360;
				if (state.angle < -180) state.angle += 360;
				$('#fm-rr-angle-slider').val(state.angle);
				$('#fm-rr-angle-val').val(state.angle);
				pushHistory();
				renderPreview();
			});

			$overlay.on('click', '#btn-fm-rr-rot-right', function () {
				state.angle = (state.angle + 90) % 360;
				if (state.angle > 180) state.angle -= 360;
				$('#fm-rr-angle-slider').val(state.angle);
				$('#fm-rr-angle-val').val(state.angle);
				pushHistory();
				renderPreview();
			});

			// Rotate: Flip Horizontal / Vertical
			$overlay.on('click', '#btn-fm-rr-flip-h', function () {
				state.flipH = !state.flipH;
				$(this).toggleClass('active', state.flipH);
				pushHistory();
				renderPreview();
			});

			$overlay.on('click', '#btn-fm-rr-flip-v', function () {
				state.flipV = !state.flipV;
				$(this).toggleClass('active', state.flipV);
				pushHistory();
				renderPreview();
			});

			// Rotate: Free Angle Slider & Input
			$overlay.on('input', '#fm-rr-angle-slider', function () {
				var a = parseFloat($(this).val());
				state.angle = a;
				$('#fm-rr-angle-val').val(a);
				renderPreview();
			});

			$overlay.on('change', '#fm-rr-angle-slider', function () {
				pushHistory();
			});

			$overlay.on('input', '#fm-rr-angle-val', function () {
				var a = parseFloat($(this).val()) || 0;
				if (a >= -180 && a <= 180) {
					state.angle = a;
					$('#fm-rr-angle-slider').val(a);
					renderPreview();
				}
			});

			$overlay.on('change', '#fm-rr-angle-val', function () {
				pushHistory();
			});

			// Rotate: Preset Angles
			$overlay.on('click', '#fm-rr-panel-rotate .fm-rr-preset-chip[data-set-angle]', function () {
				var a = parseFloat($(this).data('set-angle'));
				state.angle = a;
				$('#fm-rr-angle-slider').val(a);
				$('#fm-rr-angle-val').val(a);
				pushHistory();
				renderPreview();
			});

			// Rotate: Background Color Swatches
			$overlay.on('click', '.fm-rr-color-swatch', function () {
				$('.fm-rr-color-swatch').removeClass('active');
				$(this).addClass('active');
				state.bgColor = $(this).data('color') || '';
				pushHistory();
				renderPreview();
			});

			// Undo
			$overlay.on('click', '#btn-fm-rr-undo', function () {
				if (state.history.length === 0) return;
				state.history.pop(); // discard current
				var prev = state.history.pop(); // previous
				if (prev) {
					state.currentWidth = prev.currentWidth;
					state.currentHeight = prev.currentHeight;
					state.crop = $.extend({}, prev.crop);
					state.angle = prev.angle;
					state.flipH = prev.flipH;
					state.flipV = prev.flipV;
					state.quality = prev.quality;
					state.bgColor = prev.bgColor;

					// Sync UI elements
					$('#fm-rr-resize-w').val(state.currentWidth);
					$('#fm-rr-resize-h').val(state.currentHeight);
					$('#fm-rr-crop-x').val(state.crop.x);
					$('#fm-rr-crop-y').val(state.crop.y);
					$('#fm-rr-crop-w').val(state.crop.w);
					$('#fm-rr-crop-h').val(state.crop.h);
					$('#fm-rr-angle-slider').val(state.angle);
					$('#fm-rr-angle-val').val(state.angle);
					$('#fm-rr-quality-slider').val(state.quality);
					$('#fm-rr-quality-val').val(state.quality);
					$('#btn-fm-rr-flip-h').toggleClass('active', state.flipH);
					$('#btn-fm-rr-flip-v').toggleClass('active', state.flipV);

					$('.fm-rr-color-swatch').removeClass('active');
					var $matchSwatch = $('.fm-rr-color-swatch[data-color="' + state.bgColor + '"]');
					if ($matchSwatch.length) $matchSwatch.addClass('active');

					$('#btn-fm-rr-undo').prop('disabled', state.history.length === 0);
					renderPreview();
				}
			});

			// Reset all
			$overlay.on('click', '#btn-fm-rr-reset', function () {
				state.currentWidth = state.origWidth;
				state.currentHeight = state.origHeight;
				state.crop = { x: 0, y: 0, w: state.origWidth, h: state.origHeight };
				state.angle = 0;
				state.flipH = false;
				state.flipV = false;
				state.quality = 90;
				state.bgColor = '';
				state.history = [];

				$('#fm-rr-resize-w').val(state.origWidth);
				$('#fm-rr-resize-h').val(state.origHeight);
				$('#fm-rr-crop-x').val(0);
				$('#fm-rr-crop-y').val(0);
				$('#fm-rr-crop-w').val(state.origWidth);
				$('#fm-rr-crop-h').val(state.origHeight);
				$('#fm-rr-angle-slider').val(0);
				$('#fm-rr-angle-val').val(0);
				$('#fm-rr-quality-slider').val(90);
				$('#fm-rr-quality-val').val(90);
				$('#btn-fm-rr-flip-h').removeClass('active');
				$('#btn-fm-rr-flip-v').removeClass('active');
				$('#btn-fm-rr-undo').prop('disabled', true);

				$('.fm-rr-color-swatch').removeClass('active');
				$('.fm-rr-color-swatch.transparent').addClass('active');

				self.showToast('Reset all transformations.', 'info');
				renderPreview();
			});

			// Close / Cancel
			function closeModal() {
				$(document).off('mousemove.fm_rr_crop mouseup.fm_rr_crop keydown.fm_rr');
				$overlay.fadeOut(150, function () {
					$overlay.remove();
				});
			}

			$overlay.on('click', '#btn-fm-rr-close, #btn-fm-rr-cancel', function () {
				closeModal();
			});

			// Save As inline reveal
			$overlay.on('click', '#btn-fm-rr-save-as', function () {
				var ext = imgData.extension || 'jpg';
				var origBase = imgData.name.replace(/\.[^/.]+$/, '');
				$('#fm-rr-save-as-name').val(origBase + '-edited.' + ext);
				$('#fm-rr-save-as-box').show();
				$('#btn-fm-rr-save-as, #btn-fm-rr-save').hide();
				$('#fm-rr-save-as-name').focus();
			});

			$overlay.on('click', '#btn-fm-rr-save-as-cancel', function () {
				$('#fm-rr-save-as-box').hide();
				$('#btn-fm-rr-save-as, #btn-fm-rr-save').show();
			});

			// Apply & Save routine
			function executeSave(saveMode, customName) {
				var $saveBtn = saveMode === 'save_as' ? $('#btn-fm-rr-save-as-confirm') : $('#btn-fm-rr-save');
				$saveBtn.prop('disabled', true).text('Applying...');

				var postData = {
					action: 'pixgoo_fm_resize_rotate',
					path: imgData.path,
					save_mode: saveMode,
					new_name: customName || '',
					width: (state.activeTab === 'resize' || state.currentWidth !== state.origWidth) ? state.currentWidth : 0,
					height: (state.activeTab === 'resize' || state.currentHeight !== state.origHeight) ? state.currentHeight : 0,
					crop_x: (state.activeTab === 'crop' && (state.crop.w !== state.origWidth || state.crop.h !== state.origHeight || state.crop.x !== 0 || state.crop.y !== 0)) ? state.crop.x : 0,
					crop_y: (state.activeTab === 'crop' && (state.crop.w !== state.origWidth || state.crop.h !== state.origHeight || state.crop.x !== 0 || state.crop.y !== 0)) ? state.crop.y : 0,
					crop_w: (state.activeTab === 'crop' && (state.crop.w !== state.origWidth || state.crop.h !== state.origHeight || state.crop.x !== 0 || state.crop.y !== 0)) ? state.crop.w : 0,
					crop_h: (state.activeTab === 'crop' && (state.crop.w !== state.origWidth || state.crop.h !== state.origHeight || state.crop.x !== 0 || state.crop.y !== 0)) ? state.crop.h : 0,
					angle: state.angle,
					flip_h: state.flipH ? 1 : 0,
					flip_v: state.flipV ? 1 : 0,
					quality: state.quality,
					bg_color: state.bgColor,
					_ajax_nonce: window.pixgooFmData.nonce
				};

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					dataType: 'json',
					data: postData,
					success: function (res) {
						if (res && res.success && res.data) {
							closeModal();
							self.showToast(res.data.message || 'Image saved successfully.', 'success');

							// Invalidate local client-side caches
							self.dirTableCache = {};
							self.folderSizeCache = {};

							// Reload current directory and select the modified/created file
							self.loadDirectory(self.currentPath, self.currentPage, res.data.path);
						} else {
							var msg = (res && res.data && res.data.message) ? res.data.message : 'Failed to apply image edits.';
							self.showToast(msg, 'error');
							$saveBtn.prop('disabled', false).text(saveMode === 'save_as' ? 'Save Copy' : 'Apply & Save');
						}
					},
					error: function (xhr) {
						var msg = 'Failed to process image operation.';
						if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							msg = xhr.responseJSON.data.message;
						}
						self.showToast(msg, 'error');
						$saveBtn.prop('disabled', false).text(saveMode === 'save_as' ? 'Save Copy' : 'Apply & Save');
					}
				});
			}

			// In-use warning confirmation dialog before overwriting
			function showInUseConfirmDialog(usageCount, onOverwrite, onSaveAs) {
				$('#fm-rr-in-use-warning-backdrop').remove();

				var dialogHtml = '' +
					'<div id="fm-rr-in-use-warning-backdrop" class="pixgoo-fm-modal-backdrop" style="position: fixed; inset: 0; background: rgba(0,0,0,0.75); display: flex; align-items: center; justify-content: center; z-index: 100000300 !important; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Oxygen-Sans, Ubuntu, Cantarell, \'Helvetica Neue\', sans-serif;">' +
						'<div class="pixgoo-fm-modal-dialog" style="background: #111827; color: #f9fafb; width: 500px; max-width: 95vw; border-radius: 4px; box-shadow: 0 20px 40px rgba(0,0,0,0.7); border: 1px solid #374151; overflow: hidden;">' +
							'<!-- Header -->' +
							'<div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid #1f2937; background: #111827;">' +
								'<div style="display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 700; color: #f59e0b;">' +
									'<span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px; line-height: 20px; color: #f59e0b;"></span>' +
									'<span>Warning: Image is in Use</span>' +
								'</div>' +
								'<button type="button" id="fm-rr-in-use-close-btn" style="background: none; border: none; font-size: 20px; line-height: 1; color: #9ca3af; cursor: pointer; padding: 0; margin: 0;">&times;</button>' +
							'</div>' +
							'<!-- Body -->' +
							'<div style="padding: 20px; font-size: 14px; color: #e5e7eb; line-height: 1.6; background: #111827;">' +
								'<p style="margin: 0 0 12px 0;">This image is currently used in <strong style="color: #f59e0b;">' + usageCount + ' location' + (usageCount === 1 ? '' : 's') + '</strong> on your site.</p>' +
								'<p style="margin: 0; color: #9ca3af; font-size: 13px;">Overwriting this file will change how it appears everywhere it is currently displayed. Would you like to overwrite it anyway, or save your edits as a new file?</p>' +
							'</div>' +
							'<!-- Footer Actions -->' +
							'<div style="display: flex; justify-content: flex-end; align-items: center; gap: 8px; padding: 12px 18px; border-top: 1px solid #1f2937; background: #0b0f19;">' +
								'<button type="button" id="fm-rr-in-use-btn-cancel" style="padding: 8px 14px; background: #1f2937; color: #d1d5db; border: 1px solid #374151; border-radius: 3px; font-size: 13px; font-weight: 600; cursor: pointer;">Cancel</button>' +
								'<button type="button" id="fm-rr-in-use-btn-save-as" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; background: #0284c7; color: #ffffff; border: 1px solid #0369a1; border-radius: 3px; font-size: 13px; font-weight: 600; cursor: pointer;"><span class="dashicons dashicons-admin-page" style="font-size: 15px; width: 15px; height: 15px; line-height: 15px;"></span> Save As New File</button>' +
								'<button type="button" id="fm-rr-in-use-btn-overwrite" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; background: #dc2626; color: #ffffff; border: 1px solid #b91c1c; border-radius: 3px; font-size: 13px; font-weight: 600; cursor: pointer;"><span class="dashicons dashicons-warning" style="font-size: 15px; width: 15px; height: 15px; line-height: 15px;"></span> Overwrite Anyway</button>' +
							'</div>' +
						'</div>' +
					'</div>';

				var $dialog = $(dialogHtml);
				$('body').append($dialog);

				var closeDialog = function () {
					$dialog.fadeOut(120, function () { $(this).remove(); });
				};

				$dialog.find('#fm-rr-in-use-close-btn, #fm-rr-in-use-btn-cancel').on('click', function () {
					closeDialog();
				});

				$dialog.find('#fm-rr-in-use-btn-save-as').on('click', function () {
					closeDialog();
					if (typeof onSaveAs === 'function') onSaveAs();
				});

				$dialog.find('#fm-rr-in-use-btn-overwrite').on('click', function () {
					closeDialog();
					if (typeof onOverwrite === 'function') onOverwrite();
				});
			}

			// Save Overwrite
			$overlay.on('click', '#btn-fm-rr-save', function () {
				var $saveBtn = $('#btn-fm-rr-save');
				$saveBtn.prop('disabled', true).text('Checking...');

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'POST',
					dataType: 'json',
					data: {
						action: 'pixgoo_fm_resize_rotate',
						path: imgData.path,
						check_usage: 1,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						$saveBtn.prop('disabled', false).html('<span class="dashicons dashicons-yes"></span> Apply & Save');
						if (res && res.success && res.data && res.data.in_use && res.data.usage_count > 0) {
							showInUseConfirmDialog(
								res.data.usage_count,
								function () {
									executeSave('overwrite', '');
								},
								function () {
									$('#btn-fm-rr-save-as').trigger('click');
								}
							);
						} else {
							executeSave('overwrite', '');
						}
					},
					error: function () {
						$saveBtn.prop('disabled', false).html('<span class="dashicons dashicons-yes"></span> Apply & Save');
						executeSave('overwrite', '');
					}
				});
			});

			// Save Copy
			$overlay.on('click', '#btn-fm-rr-save-as-confirm', function () {
				var name = ($('#fm-rr-save-as-name').val() || '').trim();
				if (!name) {
					self.showToast('Please provide a filename for the copy.', 'warning');
					return;
				}
				executeSave('save_as', name);
			});

			// Keyboard shortcuts (Esc & Enter)
			$(document).on('keydown.fm_rr', function (e) {
				if (e.which === 27) { // Esc
					closeModal();
				} else if (e.which === 13) { // Enter
					if ($(e.target).is('#fm-rr-save-as-name')) {
						$('#btn-fm-rr-save-as-confirm').trigger('click');
					}
				}
			});

			// Stage auto-resize on window resize
			$(window).on('resize.fm_rr', function () {
				renderPreview();
			});
		},

		/**
		 * Open Code Editor for text/PHP files
		 */
		openFileEditor: function (path, isReadOnly) {
			var self = this;
			if (!path) return;
			if (!isReadOnly && this.isOpForbidden('edit')) {
				isReadOnly = true;
			}

			var activeThemeKey = (window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.codeEditorTheme) || (window.pixgooFmData && window.pixgooFmData.codeEditorTheme) || 'dark';

			self.ensureCodeMirrorLoaded(function (success) {
				if (success === false) {
					return;
				}

				// Preload active theme CSS in parallel with file content fetch
				self.loadCodeMirrorTheme(activeThemeKey);

				$.ajax({
					url: window.pixgooFmData.ajax_url,
					type: 'GET',
					data: {
						action: 'pixgoo_fm_read_file',
						path: path,
						_ajax_nonce: window.pixgooFmData.nonce
					},
					success: function (res) {
						if (res && res.success && res.data) {
							self.renderCodeEditorModal(res.data, isReadOnly);
						} else {
							var msg = (res && res.data && res.data.message) ? res.data.message : 'Could not read file';
							if (res && res.data && (res.data.status === 413 || res.data.code === 'pixgoo_file_too_large')) {
								msg = 'File too large to open in-browser, please download instead.';
							}
							self.showToast(msg, 'error');
						}
					},
					error: function (xhr) {
						var msg = 'Failed to read file.';
						if (xhr.status === 413 || (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.status === 413)) {
							msg = 'File too large to open in-browser, please download instead.';
						} else if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
							msg = xhr.responseJSON.data.message;
						}
						self.showToast(msg, 'error');
					}
				});
			});
		},

		/**
		 * Render CodeMirror Modal Overlay Window
		 */
		renderCodeEditorModal: function (fileData, isReadOnly) {
			var self = this;

			$('#pixgoo-fm-editor-overlay').remove();

			var prefs = this.getEditorPrefs();

			if (fileData.is_truncated || fileData.read_only) {
				isReadOnly = true;
			}

			var isProtected = !!fileData.is_protected;
			var ext = (fileData.extension || '').toLowerCase();
			var mode = this.getCodeMirrorMode(ext);

			var warningBannerHtml = '';
			if (fileData.is_truncated) {
				warningBannerHtml =
					'<div class="fm-editor-warning-banner" style="background: #7f1d1d; color: #fca5a5; border-color: #991b1b;">' +
					'<span class="dashicons dashicons-warning"></span>' +
					'<span><strong>File size (' + self.escapeHtml(fileData.size_formatted || '') + ') exceeds 2 MB editing limit.</strong> Displaying partial preview (read-only).</span>' +
					'</div>';
			}

			var saveBtnHtml = '';
			if (!isReadOnly) {
				saveBtnHtml =
					'<div class="fm-save-group">' +
					'<button type="button" id="fm-editor-save-btn" class="fm-save-action-btn" data-save-action="save">Save</button>' +
					'<button type="button" class="fm-save-action-btn" data-save-action="save-close">Save &amp; Close</button>' +
					'<button type="button" class="fm-save-action-btn" data-save-action="save-as">Save As…</button>' +
					'</div>';
			}

			var editorToolbarHtml =
				'<button type="button" id="fm-editor-undo-btn" class="fm-tb-btn" title="Undo (Ctrl+Z)" disabled>' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/></svg>' +
				'</button>' +
				'<button type="button" id="fm-editor-redo-btn" class="fm-tb-btn" title="Redo (Ctrl+Y)" disabled>' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3L21 13"/></svg>' +
				'</button>' +
				'<button type="button" id="fm-editor-search-btn" class="fm-tb-btn" title="Search (Ctrl+F)">' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>' +
				'</button>' +
				'<button type="button" id="fm-editor-wrap-btn" class="fm-tb-btn active" title="Toggle Word Wrap">' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="15" y2="12"/><path d="M19 12h2a2 2 0 0 1 2 2v0a2 2 0 0 1-2 2H13"/><polyline points="16 19 13 16 16 13"/><line x1="3" y1="18" x2="9" y2="18"/></svg>' +
				'</button>';

			if (prefs.fullscreen) {
				editorToolbarHtml +=
					'<button type="button" id="fm-editor-fullscreen-btn" class="fm-tb-btn" title="Fullscreen">' +
					'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/></svg>' +
					'</button>';
			}

			var overlayThemeKey = this.getCodeEditorTheme(
				(window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.codeEditorTheme) ||
				(window.pixgooFmData && window.pixgooFmData.codeEditorTheme) || 'dark'
			).key;

			var $overlay = $(
				'<div id="pixgoo-fm-editor-overlay" class="pixgoo-fm-editor-overlay fm-ed-theme-' + overlayThemeKey + '" style="--fm-editor-font-size:' + prefs.fontSize + 'px;">' +
				'<div class="fm-editor-window">' +
				'<div class="fm-editor-header">' +
				'<div class="fm-editor-title-wrap">' +
				'<span class="dashicons dashicons-' + (isReadOnly ? 'visibility' : 'edit') + ' fm-editor-icon"></span>' +
				'<span class="fm-editor-filename">' + self.escapeHtml(fileData.name) + (fileData.is_truncated ? ' (Read-Only Truncated)' : (isReadOnly ? ' (Read-Only)' : '')) + '</span>' +
				'<span class="fm-editor-path">(' + self.escapeHtml(fileData.path) + ')</span>' +
				'<span id="fm-editor-unsaved-dot" class="fm-editor-unsaved-dot" style="display:none;" title="Unsaved changes">&bull;</span>' +
				'</div>' +
				'<div class="fm-editor-actions">' +
				editorToolbarHtml +
				saveBtnHtml +
				'<button type="button" id="fm-editor-close-btn" class="fm-editor-close-btn" title="Close Editor">&times;</button>' +
				'</div>' +
				'</div>' +
				warningBannerHtml +
				'<div class="fm-editor-body">' +
				'<textarea id="pixgoo-fm-editor-textarea"></textarea>' +
				'</div>' +
				'<div class="fm-editor-footer">' +
				'<span class="fm-editor-meta-item">Mode: <strong>' + self.escapeHtml(mode) + '</strong></span>' +
				'<span class="fm-editor-meta-item">Size: <strong>' + self.escapeHtml(fileData.size_formatted || self.formatBytes(fileData.size)) + '</strong></span>' +
				'<span class="fm-editor-meta-item" id="fm-editor-cursor-pos">Line 1, Col 1</span>' +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($overlay);

			var textarea = document.getElementById('pixgoo-fm-editor-textarea');
			textarea.value = fileData.contents || '';

			self.editorIsDirty = false;
			self.editorOriginalContent = fileData.contents || '';
			self.activeEditorInstance = null;

			var currentThemeKey = (window.pixgooFmData && window.pixgooFmData.settings && window.pixgooFmData.settings.codeEditorTheme) || (window.pixgooFmData && window.pixgooFmData.codeEditorTheme) || 'dark';
			var themeInfo = self.getCodeEditorTheme(currentThemeKey);
			var cmInstance = null;

			if (typeof CodeMirror !== 'undefined') {
				// Code folding needs the fold add-ons; without them the editor simply works without folding.
				var useFolding = !!(prefs.folding && CodeMirror.optionHandlers && CodeMirror.optionHandlers.foldGutter);
				cmInstance = CodeMirror.fromTextArea(textarea, {
					lineNumbers: true,
					mode: mode,
					theme: themeInfo.cmTheme,
					styleActiveLine: true,
					matchBrackets: true,
					readOnly: isReadOnly ? true : false,
					tabSize: prefs.tabSize,
					indentUnit: prefs.tabSize,
					indentWithTabs: prefs.indentWithTabs,
					foldGutter: useFolding,
					gutters: useFolding ? ['CodeMirror-linenumbers', 'CodeMirror-foldgutter'] : ['CodeMirror-linenumbers'],
					lineWrapping: true,
					viewportMargin: Infinity,
					extraKeys: {
						"Ctrl-S": function () { if (!isReadOnly) self.saveActiveEditor(fileData); },
						"Cmd-S": function () { if (!isReadOnly) self.saveActiveEditor(fileData); }
					}
				});

				if (useFolding) {
					cmInstance.addKeyMap({
						'Ctrl-Q': function (cm) { cm.foldCode(cm.getCursor()); }
					});
				}

				// Load active theme stylesheet if not yet cached and refresh instance
				self.loadCodeMirrorTheme(currentThemeKey, function (appliedTheme) {
					if (cmInstance) {
						cmInstance.setOption('theme', appliedTheme);
						cmInstance.refresh();
					}
				});

				var updateUndoRedoState = function () {
					if (cmInstance) {
						var hist = cmInstance.historySize();
						$overlay.find('#fm-editor-undo-btn').prop('disabled', !hist || hist.undo === 0);
						$overlay.find('#fm-editor-redo-btn').prop('disabled', !hist || hist.redo === 0);
					}
				};

				cmInstance.on('change', function () {
					var currentVal = cmInstance.getValue();
					var isDirty = (currentVal !== self.editorOriginalContent);
					self.editorIsDirty = isDirty;
					if (isDirty) {
						$('#fm-editor-unsaved-dot').show();
					} else {
						$('#fm-editor-unsaved-dot').hide();
					}
					updateUndoRedoState();
				});

				updateUndoRedoState();

				cmInstance.on('cursorActivity', function () {
					var pos = cmInstance.getCursor();
					$('#fm-editor-cursor-pos').text('Line ' + (pos.line + 1) + ', Col ' + (pos.ch + 1));
				});

				self.activeEditorInstance = cmInstance;

				setTimeout(function () {
					cmInstance.refresh();
					cmInstance.focus();
				}, 100);
			} else {
				var $ta = $(textarea);
				$ta.addClass('fm-fallback-textarea');
				if (isReadOnly) {
					$ta.prop('readonly', true);
				}

				$ta.on('input change', function () {
					var isDirty = ($ta.val() !== self.editorOriginalContent);
					self.editorIsDirty = isDirty;
					if (isDirty) {
						$('#fm-editor-unsaved-dot').show();
					} else {
						$('#fm-editor-unsaved-dot').hide();
					}
				});

				$ta.on('keydown', function (e) {
					if ((e.ctrlKey || e.metaKey) && (e.which === 83 || e.key === 's' || e.key === 'S')) {
						e.preventDefault();
						self.saveActiveEditor(fileData);
					}
				});
			}

			$overlay.find('#fm-editor-undo-btn').on('click', function () {
				if (!cmInstance) return;
				cmInstance.undo();
				if (typeof updateUndoRedoState === 'function') updateUndoRedoState();
				cmInstance.focus();
			});

			$overlay.find('#fm-editor-redo-btn').on('click', function () {
				if (!cmInstance) return;
				cmInstance.redo();
				if (typeof updateUndoRedoState === 'function') updateUndoRedoState();
				cmInstance.focus();
			});

			$overlay.find('#fm-editor-search-btn').on('click', function () {
				if (!cmInstance) return;
				cmInstance.execCommand('find');
			});

			$overlay.find('#fm-editor-fullscreen-btn').on('click', function () {
				var goFull = !$overlay.find('.fm-editor-window').hasClass('fm-editor-fullscreen');
				$overlay.find('.fm-editor-window').toggleClass('fm-editor-fullscreen', goFull);
				$overlay.toggleClass('fm-editor-overlay-fullscreen', goFull);
				$(this).toggleClass('active', goFull).attr('title', goFull ? 'Exit Fullscreen' : 'Fullscreen');
				if (cmInstance) {
					setTimeout(function () { cmInstance.refresh(); }, 60);
				}
			});

			$overlay.find('#fm-editor-wrap-btn').on('click', function () {
				if (!cmInstance) return;
				var isWrapped = !cmInstance.getOption('lineWrapping');
				cmInstance.setOption('lineWrapping', isWrapped);
				$(this).toggleClass('active', isWrapped);
				cmInstance.focus();
			});

			$overlay.find('.fm-save-action-btn').on('click', function () {
				var action = $(this).data('save-action');
				if (action === 'save') {
					self.saveActiveEditor(fileData);
				} else if (action === 'save-close') {
					self.saveActiveEditor(fileData, function (success) {
						if (success) {
							self.forceCloseEditor();
						}
					});
				} else if (action === 'save-as') {
					self.handleSaveAs(fileData, $overlay);
				}
			});

			$overlay.find('#fm-editor-close-btn').on('click', function () {
				self.attemptCloseEditor(fileData);
			});

			$(document).off('keydown.fmeditor').on('keydown.fmeditor', function (e) {
				if (!$('#pixgoo-fm-editor-overlay').length) return;

				// If unsaved confirmation dialog is open, let its own handler take precedence
				if ($('#fm-unsaved-changes-backdrop').length) return;

				if ((e.ctrlKey || e.metaKey) && (e.which === 83 || e.key === 's' || e.key === 'S')) {
					e.preventDefault();
					e.stopPropagation();
					self.saveActiveEditor(fileData);
				} else if (e.which === 27) {
					if ($('.CodeMirror-dialog').length) return;
					e.preventDefault();
					self.attemptCloseEditor(fileData);
				}
			});
		},

		/**
		 * Save active editor file contents to disk
		 */
		saveActiveEditor: function (fileData, onComplete, forceOverwrite) {
			if (this.isOpForbidden('edit')) {
				this.showToast('This action is not available for your account', 'error');
				if (typeof onComplete === 'function') onComplete(false);
				return;
			}
			var self = this;
			if (fileData && (fileData.is_truncated || fileData.read_only)) {
				self.showToast('Saving is disabled for read-only truncated files.', 'info');
				if (typeof onComplete === 'function') onComplete(false);
				return;
			}
			var $saveBtn = $('#fm-editor-save-btn');
			if ($saveBtn.prop('disabled')) {
				if (typeof onComplete === 'function') onComplete(false);
				return;
			}

			var newContent = '';
			if (this.activeEditorInstance) {
				newContent = this.activeEditorInstance.getValue();
			} else {
				newContent = $('#pixgoo-fm-editor-textarea').val() || '';
			}

			$saveBtn.prop('disabled', true);

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: 'pixgoo_fm_write_file',
					path: fileData.path,
					content: newContent,
					expected_modified: fileData.modified || 0,
					force: forceOverwrite ? 1 : 0,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					$saveBtn.prop('disabled', false);
					if (res && res.success) {
						if (res.data && res.data.modified) {
							fileData.modified = res.data.modified;
						}
						self.editorOriginalContent = newContent;
						self.editorIsDirty = false;
						$('#fm-editor-unsaved-dot').hide();
						self.showToast('File "' + fileData.name + '" saved successfully.', 'success');

						if (res.data && res.data.size_formatted) {
							$('.fm-editor-meta-item:contains("Size:") strong').text(res.data.size_formatted);
						}

						self.loadDirectory(self.currentPath);
						if (typeof onComplete === 'function') onComplete(true);
					} else {
						var msg = (res && res.data && res.data.message) ? res.data.message : 'Failed to save file';
						self.showToast(msg, 'error');
						if (typeof onComplete === 'function') onComplete(false);
					}
				},
				error: function (xhr) {
					$saveBtn.prop('disabled', false);
					var msg = 'Server error while saving file.';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						msg = xhr.responseJSON.data.message;
					}
					// Someone else saved a newer version of this file: let the user decide.
					if (xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.code === 'pixgoo_edit_conflict') {
						if (window.confirm(msg + '\n\nReplace the newer version with yours?')) {
							self.saveActiveEditor(fileData, onComplete, true);
						} else if (typeof onComplete === 'function') {
							onComplete(false);
						}
						return;
					}
					self.showToast(msg, 'error');
					if (typeof onComplete === 'function') onComplete(false);
				}
			});
		},

		/**
		 * Handle Save As file action from editor
		 */
		handleSaveAs: function (fileData, $overlay) {
			var self = this;
			if (!fileData) return;

			var parentDir = '';
			var lastSlashIdx = (fileData.path || '').lastIndexOf('/');
			if (lastSlashIdx !== -1) {
				parentDir = fileData.path.substring(0, lastSlashIdx + 1);
			}
			var parentDirDisplay = parentDir ? '/' + self.escapeHtml(parentDir.replace(/\/+$/, '')) : '/';

			var customHeaderHtml =
				'<div class="flex items-center gap-3" style="display: flex; align-items: center; gap: 12px;">' +
					'<div class="p-2.5 bg-[#A61E69]/15 border border-[#A61E69]/30 text-[#e0559f] rounded-xl flex items-center justify-center shrink-0" style="width:40px; height:40px; background-color: rgba(166,30,105,0.15); border: 1px solid rgba(166,30,105,0.3); color: #e0559f; border-radius: 12px; padding: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-sizing: border-box;">' +
						'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
							'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"></path>' +
						'</svg>' +
					'</div>' +
					'<div>' +
						'<h3 class="font-bold text-base text-white font-sans m-0" style="color: #ffffff; font-weight: 700; font-size: 16px; margin: 0; line-height: 1.2;">Save As</h3>' +
						'<p class="text-xs text-[#8f97a9] font-sans m-0 mt-0.5" style="color: #8f97a9; font-size: 12px; margin: 2px 0 0 0;">Save a copy with a new name</p>' +
					'</div>' +
				'</div>' +
				'<button type="button" class="pixgoo-fm-modal-close p-1.5 text-[#8f97a9] hover:text-white rounded-lg cursor-pointer transition-colors border-0 bg-transparent flex items-center justify-center" aria-label="Close dialog" style="color: #8f97a9; background: transparent; border: none; cursor: pointer; padding: 6px; display: flex; align-items: center; justify-content: center;">' +
					'<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:20px; height:20px;">' +
						'<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>' +
					'</svg>' +
				'</button>';

			var bodyHtml =
				'<div>' +
					'<label for="fm-modal-input" class="fm-form-label">NEW FILE NAME</label>' +
					'<input type="text" id="fm-modal-input" class="fm-input" placeholder="e.g. filename-copy.php" value="' + self.escapeHtml(fileData.name) + '" />' +
					'<div id="fm-modal-error" class="fm-form-error"><svg style="width:14px; height:14px; flex-shrink:0;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg><span class="fm-error-msg"></span></div>' +
					'<p class="fm-form-hint">The original file stays unchanged.</p>' +
					'<div class="fm-form-location"><svg class="w-3.5 h-3.5 text-[#8f97a9] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" style="width:14px; height:14px; color:#8f97a9; flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 002 2z"></path></svg><span>Save to:</span> <code class="fm-path-val">' + parentDirDisplay + '</code></div>' +
				'</div>';

			var customFooterHtml =
				'<div class="flex items-center justify-end gap-3 w-full" style="display: flex; align-items: center; justify-content: flex-end; gap: 10px; width: 100%;">' +
					'<button type="button" class="button button-secondary fm-modal-cancel fm-btn-cancel">Cancel</button>' +
					'<button type="button" class="button button-primary fm-modal-confirm fm-btn-primary">' +
						'<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"></path></svg>' +
						'<span>Save</span>' +
					'</button>' +
				'</div>';

			var $modal = this.openModal({
				customHeaderHtml: customHeaderHtml,
				bodyHtml: bodyHtml,
				customFooterHtml: customFooterHtml,
				dialogClass: 'fm-dialog-form',
				backdropCss: {
					'position': 'fixed',
					'inset': '0',
					'background': 'rgba(17, 24, 39, 0.65)',
					'backdrop-filter': 'blur(5px)',
					'-webkit-backdrop-filter': 'blur(5px)',
					'display': 'flex',
					'align-items': 'center',
					'justify-content': 'center',
					'z-index': '100000250'
				},
				onConfirm: function ($modal, closeModal) {
					var rawName = $modal.find('#fm-modal-input').val();
					var $errorDiv = $modal.find('#fm-modal-error');
					var $input = $modal.find('#fm-modal-input');

					function showError(msg) {
						$errorDiv.find('.fm-error-msg').text(msg);
						$errorDiv.addClass('is-visible');
						$input.addClass('fm-input-error').focus();
					}

					var err = self.validateFileName(rawName);
					if (err) {
						showError(err);
						return;
					}

					var newName = rawName.trim();
					if (newName === fileData.name) {
						showError("That's the current file. Use Save to overwrite it, or enter a new name.");
						return;
					}

					var newPath = parentDir + newName;

					var newContent = '';
					if (self.activeEditorInstance) {
						newContent = self.activeEditorInstance.getValue();
					} else {
						newContent = $('#pixgoo-fm-editor-textarea').val() || '';
					}

					var $confirmBtn = $modal.find('.fm-modal-confirm');
					$confirmBtn.prop('disabled', true).html('Saving...');

					$.ajax({
						url: window.pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_create_file',
							path: parentDir.replace(/\/+$/, ''),
							name: newName,
							content: newContent,
							_ajax_nonce: window.pixgooFmData.nonce
						},
						success: function (res) {
							if (res && res.success) {
								closeModal();
								self.editorOriginalContent = newContent;
								self.editorIsDirty = false;
								$('#fm-editor-unsaved-dot').hide();
								self.showToast('File saved as "' + newName + '" successfully.', 'success');

								// Update current fileData object
								fileData.name = newName;
								fileData.path = newPath;
								fileData.is_protected = false;
								fileData.is_system_critical = false;

								// Update editor header title and path
								if ($overlay && $overlay.length) {
									$overlay.find('.fm-editor-filename').text(newName);
									$overlay.find('.fm-editor-path').text('(' + newPath + ')');
								} else {
									$('.fm-editor-filename').text(newName);
									$('.fm-editor-path').text('(' + newPath + ')');
								}

								if (res.data && res.data.size_formatted) {
									$('.fm-editor-meta-item:contains("Size:") strong').text(res.data.size_formatted);
								}

								// Refresh file manager table in background
								self.loadDirectory(self.currentPath);
							} else {
								var data = res ? res.data : null;
								if (data && data.code === 'pixgoo_file_exists') {
									showError('A file with this name already exists. Enter a different name.');
								} else {
									showError((data && data.message) ? data.message : 'Failed to save file');
								}
								$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"></path></svg><span>Save</span>');
							}
						},
						error: function (xhr) {
							var data = (xhr && xhr.responseJSON) ? xhr.responseJSON.data : null;
							if (data && data.code === 'pixgoo_file_exists') {
								showError('A file with this name already exists. Enter a different name.');
							} else {
								showError((data && data.message) ? data.message : 'Server error while saving file.');
							}
							$confirmBtn.prop('disabled', false).html('<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width:16px; height:16px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"></path></svg><span>Save</span>');
						}
					});
				}
			});

			$modal.find('#fm-modal-input').on('input', function () {
				$modal.find('#fm-modal-error').removeClass('is-visible');
				$(this).removeClass('fm-input-error');
			});
		},

		/**
		 * Attempt to close editor with dirty check confirmation
		 */
		attemptCloseEditor: function (fileData) {
			if (this.editorIsDirty) {
				this.showUnsavedChangesDialog(fileData);
				return;
			}

			this.forceCloseEditor();
		},

		/**
		 * Show confirmation dialog for unsaved changes
		 */
		showUnsavedChangesDialog: function (fileData) {
			var self = this;
			$('#fm-unsaved-changes-backdrop').remove();

			var fileName = fileData ? (fileData.name || 'Current File') : 'Current File';
			var filePath = fileData ? (fileData.path || '') : '';
			var parentPath = filePath;
			if (filePath.lastIndexOf('/') !== -1) {
				parentPath = filePath.substring(0, filePath.lastIndexOf('/'));
			}

			var $dialog = $(
				'<div id="fm-unsaved-changes-backdrop" class="pixgoo-fm-modal-backdrop" style="position: fixed; inset: 0; background: rgba(0,0,0,0.7); display: flex; align-items: center; justify-content: center; z-index: 100000200 !important; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Oxygen-Sans, Ubuntu, Cantarell, \'Helvetica Neue\', sans-serif;">' +
				'<div class="pixgoo-fm-modal-dialog" style="background: #111827; color: #f9fafb; width: 560px; max-width: 95vw; border-radius: 6px; box-shadow: 0 15px 35px rgba(0,0,0,0.6); border: 1px solid #374151; overflow: hidden;">' +
				// Header
				'<div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid #1f2937; background: #111827;">' +
				'<div style="display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 700; color: #ffffff;">' +
				'<span class="dashicons dashicons-editor-help" style="font-size: 18px; width: 18px; height: 18px; line-height: 18px; color: #38bdf8;"></span>' +
				'<span>' + self.escapeHtml(fileName) + (parentPath ? ' <span style="font-weight: 400; color: #9ca3af;">(' + self.escapeHtml(parentPath) + ')</span>' : '') + '</span>' +
				'</div>' +
				'<button type="button" id="fm-unsaved-close-btn" title="Cancel / Continue editing" style="background: none; border: none; font-size: 22px; line-height: 1; color: #9ca3af; cursor: pointer; padding: 0; margin: 0; transition: color 0.15s;">&times;</button>' +
				'</div>' +
				// Body
				'<div style="padding: 24px 20px 28px 20px; font-size: 14px; color: #f3f4f6; line-height: 1.6; background: #111827;">' +
				'<p style="margin: 0 0 12px 0; font-size: 14px; color: #f9fafb;">File has been edited but hasn\'t been saved.</p>' +
				'<p style="margin: 0; font-size: 14px; color: #e5e7eb;">What do you want to do?</p>' +
				'</div>' +
				// Footer with spacing & padding between the 3 buttons
				'<div style="display: flex; justify-content: flex-end; align-items: center; gap: 10px; padding: 14px 18px; border-top: 1px solid #1f2937; background: #0b0f19;">' +
				'<button type="button" id="fm-unsaved-btn-save-close" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: #0284c7; color: #ffffff; border: 1px solid #0369a1; border-radius: 4px; font-size: 13px; font-weight: 600; cursor: pointer; transition: background 0.15s;">' +
				'<span class="dashicons dashicons-saved" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px;"></span> Save and close' +
				'</button>' +
				'<button type="button" id="fm-unsaved-btn-discard" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: #dc2626; color: #ffffff; border: 1px solid #b91c1c; border-radius: 4px; font-size: 13px; font-weight: 600; cursor: pointer; transition: background 0.15s;">' +
				'<span class="dashicons dashicons-dismiss" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px;"></span> Close without saving' +
				'</button>' +
				'<button type="button" id="fm-unsaved-btn-continue" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; background: #1f2937; color: #f9fafb; border: 1px solid #374151; border-radius: 4px; font-size: 13px; font-weight: 600; cursor: pointer; transition: background 0.15s;">' +
				'<span class="dashicons dashicons-undo" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px; color: #9ca3af;"></span> Continue editing' +
				'</button>' +
				'</div>' +
				'</div>' +
				'</div>'
			);

			$('body').append($dialog);

			var closeDialog = function () {
				$(document).off('keydown.fmunsaved');
				$dialog.fadeOut(150, function () { $(this).remove(); });
			};

			// 1. Continue editing (dismiss dialog)
			$dialog.find('#fm-unsaved-close-btn, #fm-unsaved-btn-continue').on('click', function () {
				closeDialog();
				if (self.activeEditorInstance && typeof self.activeEditorInstance.focus === 'function') {
					self.activeEditorInstance.focus();
				}
			});

			// 2. Close without saving (discard changes and close editor)
			$dialog.find('#fm-unsaved-btn-discard').on('click', function () {
				closeDialog();
				self.forceCloseEditor();
			});

			// 3. Save and close
			$dialog.find('#fm-unsaved-btn-save-close').on('click', function () {
				var $btn = $(this);
				$btn.prop('disabled', true).text('Saving...');
				self.saveActiveEditor(fileData, function (success) {
					if (success) {
						closeDialog();
						self.forceCloseEditor();
					} else {
						$btn.prop('disabled', false).html('<span class="dashicons dashicons-saved"></span> Save and close');
					}
				});
			});

			// Dialog Escape listener -> Continue editing
			$(document).off('keydown.fmunsaved').on('keydown.fmunsaved', function (e) {
				if (e.which === 27) {
					e.preventDefault();
					e.stopPropagation();
					closeDialog();
					if (self.activeEditorInstance && typeof self.activeEditorInstance.focus === 'function') {
						self.activeEditorInstance.focus();
					}
				}
			});
		},

		/**
		 * Force close editor without any checks
		 */
		forceCloseEditor: function () {
			$(document).off('keydown.fmeditor');
			$(document).off('keydown.fmunsaved');
			$('#fm-unsaved-changes-backdrop').remove();

			if (this.activeEditorInstance && typeof this.activeEditorInstance.toTextArea === 'function') {
				try { this.activeEditorInstance.toTextArea(); } catch (e) {}
			}
			this.activeEditorInstance = null;
			this.editorIsDirty = false;
			this.editorOriginalContent = '';
			$('#pixgoo-fm-editor-overlay').fadeOut(150, function () {
				$(this).remove();
			});
		},

		/**
		 * Handle Root Scope & UI Theme Settings Dialog
		 */
		handleSettings: function () {
			var self = this;
			var currentScope = pixgooFmData.root_scope || 'wp-content';
			var isFull = (currentScope === 'full' || currentScope === 'public_html');

			var bodyHtml =
				'<div style="margin-bottom: 15px;">' +
				'<p style="margin-top:0;"><strong>Select File Manager Access Boundary:</strong></p>' +
				'<label style="display:block; margin-bottom: 10px; cursor:pointer;">' +
				'<input type="radio" name="fm_root_scope_choice" value="wp-content"' + (!isFull ? ' checked' : '') + ' /> ' +
				'<strong>Restrict root to wp-content only</strong> <span style="color:#2271b1;">(Safer Default)</span>' +
				'<p class="description" style="margin-left:22px; margin-top:2px; font-size:12px; color:var(--fm-text-muted);">Limits file browsing and modifications strictly to the wp-content directory tree.</p>' +
				'</label>' +
				'<label style="display:block; margin-bottom: 15px; cursor:pointer;">' +
				'<input type="radio" name="fm_root_scope_choice" value="public_html"' + (isFull ? ' checked' : '') + ' /> ' +
				'<strong>Full public_html access</strong> <span style="color:var(--fm-danger);">(Advanced System Access)</span>' +
				'<p class="description" style="margin-left:22px; margin-top:2px; font-size:12px; color:var(--fm-text-muted);">Grants administrative access to the entire site root directory.</p>' +
				'</label>' +
				'<div id="fm-risk-confirm-container" style="' + (isFull ? '' : 'display:none;') + ' padding:12px; background:var(--fm-protected-bg); border-left:4px solid var(--fm-folder); border-radius:3px; margin-top:10px;">' +
				'<label style="display:block; font-weight:600; margin-bottom:6px; color:var(--fm-protected-text); font-size:13px;">To enable full public_html root access, type "I UNDERSTAND THE RISK":</label>' +
				'<input type="text" id="fm-risk-confirm-input" class="widefat" placeholder="I UNDERSTAND THE RISK" value="' + (isFull ? 'I UNDERSTAND THE RISK' : '') + '" style="font-family:monospace;" />' +
				'</div>' +
				'</div>';

			self.openModal({
				title: 'File Manager Settings',
				bodyHtml: bodyHtml,
				confirmText: 'Save Settings',
				onConfirm: function ($modal) {
					var scopeChoice = $modal.find('input[name="fm_root_scope_choice"]:checked').val() || 'wp-content';
					var confirmText = $modal.find('#fm-risk-confirm-input').val().trim();

					if (scopeChoice === 'public_html' && confirmText !== 'I UNDERSTAND THE RISK') {
						alert('To enable Full public_html access, you must type "I UNDERSTAND THE RISK" to confirm.');
						return false;
					}

					$.ajax({
						url: pixgooFmData.ajax_url,
						type: 'POST',
						data: {
							action: 'pixgoo_fm_save_settings',
							nonce: pixgooFmData.nonce,
							root_scope: scopeChoice,
							confirmation: confirmText
						},
						success: function (res) {
							if (res.success && res.data) {
								pixgooFmData.root_scope = res.data.root_scope;
								pixgooFmData.root_path = res.data.root_path;
								pixgooFmData.root_label = (res.data.root_scope === 'public_html' || res.data.root_scope === 'full') ? 'public_html' : 'wp-content';

								$('.breadcrumb-item.root').text(pixgooFmData.root_label);
								self.treeCache = {};
								self.loadRootTree();
								self.loadDirectory('', 1);
								self.showToast(res.data.message || 'Settings saved.', 'success');
								$modal.fadeOut(150, function () { $modal.remove(); });
							} else {
								var msg = (res.data && res.data.message) ? res.data.message : 'Failed to save settings.';
								self.showToast(msg, 'error');
							}
						},
						error: function (xhr) {
							var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) ? xhr.responseJSON.data.message : 'Server error saving settings.';
							self.showToast(msg, 'error');
						}
					});

					return false;
				}
			});

			// Toggle confirmation field dynamically on radio change inside modal
			$(document).off('change.fm_scope').on('change.fm_scope', 'input[name="fm_root_scope_choice"]', function () {
				if ($(this).val() === 'public_html') {
					$('#fm-risk-confirm-container').slideDown(150);
				} else {
					$('#fm-risk-confirm-container').slideUp(150);
				}
			});
		},

		/**
		 * Map file extension to CodeMirror mode
		 */
		getCodeMirrorMode: function (ext) {
			ext = (ext || '').toLowerCase();
			switch (ext) {
				case 'php':
				case 'phtml':
				case 'php5':
				case 'php7':
				case 'php8':
				case 'inc':
					return 'application/x-httpd-php';
				case 'js':
				case 'jsx':
				case 'ts':
				case 'tsx':
				case 'babelrc':
					return 'javascript';
				case 'json':
					return 'application/json';
				case 'css':
				case 'scss':
				case 'less':
					return 'css';
				case 'html':
				case 'htm':
				case 'xhtml':
				case 'svg':
				case 'twig':
					return 'htmlmixed';
				case 'xml':
					return 'xml';
				case 'sql':
					return 'text/x-sql';
				case 'md':
				case 'markdown':
					return 'markdown';
				default:
					return 'text/plain';
			}
		},

		/* -------------------------------------------------------------
		 * Activity Log Viewer Module (Isolated View)
		 * ------------------------------------------------------------- */
		activityLogActive: false,
		activityLogPage: 1,
		activityLogPerPage: 20,
		activityLogAction: 'all',
		activityLogUser: 'all',
		activityLogDateStart: '',
		activityLogDateEnd: '',
		activityLogSearch: '',

		toggleActivityLogView: function () {
			if (this.activityLogActive) {
				this.closeActivityLogView();
			} else {
				this.openActivityLogView();
			}
		},

		openActivityLogView: function () {
			var self = this;
			this.activityLogActive = true;
			$('#btn-fm-activity-log').addClass('active');

			// Prepare Activity Log Modal container (keeps underlying table mounted/untouched)
			var $drawer = $('#pixgoo-fm-activity-log-drawer');
			if (!$drawer.length) {
				$drawer = $('<div id="pixgoo-fm-activity-log-drawer" class="fm-activity-log-drawer">' +
					'<div class="fm-activity-log-backdrop"></div>' +
					'<div id="pixgoo-fm-activity-log-view" class="fm-activity-log-view fm-activity-log-panel"></div>' +
				'</div>');
				$('.pixgoo-fm-wrapper').append($drawer);
			}

			// Global Escape key listener to close modal
			$(document).off('keydown.fmactivitylog').on('keydown.fmactivitylog', function (e) {
				if (e.key === 'Escape' || e.which === 27) {
					self.closeActivityLogView();
				}
			});

			$drawer.addClass('open');
			this.renderActivityLogSkeleton();
			this.fetchActivityLogs();
		},

		closeActivityLogView: function () {
			this.activityLogActive = false;
			$('#btn-fm-activity-log').removeClass('active');
			$('#pixgoo-fm-activity-log-drawer').removeClass('open');
			$(document).off('keydown.fmactivitylog');
		},

		renderActivityLogSkeleton: function () {
			var $logView = $('#pixgoo-fm-activity-log-view');
			var filterHtml = this.getActivityLogFilterHtml();
			var rowsHtml = '';
			for (var i = 0; i < 6; i++) {
				rowsHtml += '<tr>' +
					'<td><div class="fm-tree-skeleton-bar" style="width:120px;height:14px;"></div></td>' +
					'<td><div class="fm-tree-skeleton-bar" style="width:80px;height:14px;"></div></td>' +
					'<td><div class="fm-tree-skeleton-bar" style="width:90px;height:18px;border-radius:12px;"></div></td>' +
					'<td><div class="fm-tree-skeleton-bar" style="width:240px;height:14px;"></div></td>' +
					'<td><div class="fm-tree-skeleton-bar" style="width:70px;height:14px;"></div></td>' +
				'</tr>';
			}

			$logView.html(
				filterHtml +
				'<div class="fm-log-table-container">' +
					'<table class="fm-log-table">' +
						'<thead>' +
							'<tr>' +
								'<th style="width:160px;">Timestamp</th>' +
								'<th style="width:130px;">User</th>' +
								'<th style="width:140px;">Action</th>' +
								'<th>Affected Target / Path</th>' +
								'<th style="width:110px;">Status</th>' +
							'</tr>' +
						'</thead>' +
						'<tbody>' + rowsHtml + '</tbody>' +
					'</table>' +
				'</div>'
			);
		},

		getActivityLogFilterHtml: function () {
			var actions = [
				{ val: 'all', label: 'All Actions' },
				{ val: 'create_folder', label: 'Create Folder' },
				{ val: 'create_file', label: 'Create File' },
				{ val: 'upload', label: 'Upload' },
				{ val: 'download', label: 'Download' },
				{ val: 'delete', label: 'Delete / Trash' },
				{ val: 'rename', label: 'Rename' },
				{ val: 'move', label: 'Move' },
				{ val: 'copy', label: 'Copy' },
				{ val: 'duplicate', label: 'Duplicate' },
				{ val: 'write_file', label: 'Edit File' },
				{ val: 'zip', label: 'Archive (Zip)' },
				{ val: 'unzip', label: 'Extract (Unzip)' },
				{ val: 'unzip_replace', label: 'Extract (Replaced)' },
				{ val: 'unzip_partial', label: 'Extract (Partial)' }
			];

			var actionOpts = actions.map(function (a) {
				return '<option value="' + a.val + '"' + (this.activityLogAction === a.val ? ' selected' : '') + '>' + a.label + '</option>';
			}.bind(this)).join('');

			return '<div class="fm-log-header">' +
				'<div class="fm-log-header-title">' +
					'<span class="dashicons dashicons-list-view"></span> ' +
					'<h3>File Manager Activity Log</h3>' +
				'</div>' +
				'<div class="fm-log-header-actions">' +
					'<button type="button" id="fm-log-btn-refresh" class="fm-toolbar-btn" title="Refresh Logs"><span class="dashicons dashicons-update"></span> Refresh</button>' +
					'<button type="button" id="fm-log-btn-close" class="fm-toolbar-btn" title="Close Log View"><span class="dashicons dashicons-no-alt"></span> Close</button>' +
				'</div>' +
			'</div>' +
			'<div class="fm-log-filters">' +
				'<div class="fm-log-filter-group">' +
					'<label for="fm-log-filter-action">Action:</label>' +
					'<select id="fm-log-filter-action" class="fm-select">' + actionOpts + '</select>' +
				'</div>' +
				'<div class="fm-log-filter-group">' +
					'<label for="fm-log-filter-date-start">From:</label>' +
					'<input type="date" id="fm-log-filter-date-start" class="fm-input fm-input-date" value="' + (this.activityLogDateStart || '') + '" />' +
				'</div>' +
				'<div class="fm-log-filter-group">' +
					'<label for="fm-log-filter-date-end">To:</label>' +
					'<input type="date" id="fm-log-filter-date-end" class="fm-input fm-input-date" value="' + (this.activityLogDateEnd || '') + '" />' +
				'</div>' +
				'<div class="fm-log-filter-group fm-log-search-group">' +
					'<input type="text" id="fm-log-filter-search" class="fm-input" placeholder="Search path, user, IP..." value="' + (this.activityLogSearch || '') + '" />' +
				'</div>' +
			'</div>';
		},

		fetchActivityLogs: function () {
			var self = this;
			var $logView = $('#pixgoo-fm-activity-log-view');
			var $refreshBtn = $('#fm-log-btn-refresh');

			if (this._isFetchingLogs) {
				return;
			}
			this._isFetchingLogs = true;

			if ($refreshBtn.length) {
				$refreshBtn.prop('disabled', true);
				$refreshBtn.find('.dashicons').addClass('dashicons-update spin');
			}

			$.ajax({
				url: window.pixgooFmData.ajax_url,
				type: 'POST',
				data: {
					action: 'pixgoo_fm_get_logs',
					page: self.activityLogPage,
					per_page: self.activityLogPerPage,
					filter_action: self.activityLogAction,
					user: self.activityLogUser,
					date_start: self.activityLogDateStart,
					date_end: self.activityLogDateEnd,
					search: self.activityLogSearch,
					_ajax_nonce: window.pixgooFmData.nonce
				},
				success: function (res) {
					self._isFetchingLogs = false;
					if (res && res.success && res.data) {
						self.renderActivityLogView(res.data);
					} else {
						var msg = (res && res.data && res.data.message) ? res.data.message : 'Failed to load activity logs.';
						$logView.find('tbody').html('<tr><td colspan="5" style="text-align:center;padding:24px;color:#ef4444;">' + msg + '</td></tr>');
					}
				},
				error: function () {
					self._isFetchingLogs = false;
					$logView.find('tbody').html('<tr><td colspan="5" style="text-align:center;padding:24px;color:#ef4444;">Server error while loading activity logs.</td></tr>');
				}
			});
		},

		renderActivityLogView: function (data) {
			var self = this;
			var items = data.items || [];
			var total = data.total || 0;
			var page = data.page || 1;
			var perPage = data.per_page || 20;
			var totalPages = data.total_pages || 1;

			var $logView = $('#pixgoo-fm-activity-log-view');
			var filterHtml = this.getActivityLogFilterHtml();

			var rowsHtml = '';
			if (!items.length) {
				rowsHtml = '<tr><td colspan="5" style="text-align:center;padding:36px;color:#94a3b8;"><span class="dashicons dashicons-info" style="font-size:24px;width:24px;height:24px;display:block;margin:0 auto 8px;"></span>No matching File Manager activity logs found.</td></tr>';
			} else {
				rowsHtml = items.map(function (item) {
					var actionBadge = self.getActionBadgeHtml(item.fm_action || 'file_op');
					var userDisplay = item.user_login || (item.user_id ? 'User #' + item.user_id : 'system');
					var displayPath = item.path || item.message || '—';
					var level = (item.level || 'Info').toLowerCase();
					var fmAction = (item.fm_action || '').toLowerCase();
					var statusClass = level === 'error' ? 'fm-badge-error' : (fmAction === 'unzip_partial' ? 'fm-badge-rename' : 'fm-badge-success');
					var statusLabel = level === 'error' ? 'Failed' : (fmAction === 'unzip_partial' ? 'Partial' : 'Success');

					return '<tr>' +
						'<td class="fm-log-col-time">' + (item.timestamp || '—') + '</td>' +
						'<td class="fm-log-col-user"><span class="fm-user-pill"><span class="dashicons dashicons-admin-users"></span> ' + self.escapeHtml(userDisplay) + '</span></td>' +
						'<td class="fm-log-col-action">' + actionBadge + '</td>' +
						'<td class="fm-log-col-path" title="' + self.escapeHtml(displayPath) + '"><code>' + self.escapeHtml(displayPath) + '</code></td>' +
						'<td class="fm-log-col-status"><span class="fm-badge ' + statusClass + '">' + statusLabel + '</span></td>' +
					'</tr>';
				}).join('');
			}

			var paginationHtml = this.getActivityLogPaginationHtml(total, page, perPage, totalPages);

			$logView.html(
				filterHtml +
				'<div class="fm-log-table-container">' +
					'<table class="fm-log-table">' +
						'<thead>' +
							'<tr>' +
								'<th style="width:160px;">Timestamp</th>' +
								'<th style="width:130px;">User</th>' +
								'<th style="width:140px;">Action</th>' +
								'<th>Affected Target / Path</th>' +
								'<th style="width:110px;">Status</th>' +
							'</tr>' +
						'</thead>' +
						'<tbody>' + rowsHtml + '</tbody>' +
					'</table>' +
				'</div>' +
				paginationHtml
			);
		},

		getActionBadgeHtml: function (action) {
			var act = (action || '').toLowerCase();
			var badgeClasses = {
				'create_folder': 'fm-badge-folder',
				'create_file': 'fm-badge-file',
				'upload': 'fm-badge-upload',
				'download': 'fm-badge-download',
				'delete': 'fm-badge-delete',
				'rename': 'fm-badge-rename',
				'move': 'fm-badge-move',
				'copy': 'fm-badge-copy',
				'duplicate': 'fm-badge-copy',
				'write_file': 'fm-badge-edit',
				'zip': 'fm-badge-zip',
				'unzip': 'fm-badge-zip',
				'unzip_replace': 'fm-badge-edit',
				'unzip_partial': 'fm-badge-rename'
			};
			var cls = badgeClasses[act] || 'fm-badge-default';
			var label = act.replace('_', ' ').toUpperCase();
			return '<span class="fm-badge ' + cls + '">' + this.escapeHtml(label) + '</span>';
		},

		getActivityLogPaginationHtml: function (total, page, perPage, totalPages) {
			if (total <= 0) return '';
			var startItem = (page - 1) * perPage + 1;
			var endItem = Math.min(page * perPage, total);

			var prevDisabled = page <= 1 ? ' disabled' : '';
			var nextDisabled = page >= totalPages ? ' disabled' : '';

			return '<div class="fm-log-pagination">' +
				'<div class="fm-log-pagination-info">Showing ' + startItem + '–' + endItem + ' of ' + total + ' log entries</div>' +
				'<div class="fm-log-pagination-buttons">' +
					'<button type="button" class="fm-toolbar-btn fm-log-page-btn" data-page="' + (page - 1) + '"' + prevDisabled + '><span class="dashicons dashicons-arrow-left-alt2"></span> Prev</button>' +
					'<span class="fm-log-page-current">Page ' + page + ' of ' + totalPages + '</span>' +
					'<button type="button" class="fm-toolbar-btn fm-log-page-btn" data-page="' + (page + 1) + '"' + nextDisabled + '>Next <span class="dashicons dashicons-arrow-right-alt2"></span></button>' +
				'</div>' +
			'</div>';
		}
	};

	window.PixGooFM = PixGooFM; // Expose globally for sub-modules

})(jQuery);

