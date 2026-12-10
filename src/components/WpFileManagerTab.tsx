import React, { useState, useEffect, useRef } from 'react';
import { TrashBinModal } from './TrashBinModal';
import { getProFeatures, openUpgrade } from './ProLock';

interface WpFileManagerTabProps {
  isDarkMode?: boolean;
}

export const WpFileManagerTab: React.FC<WpFileManagerTabProps> = ({ isDarkMode = false }) => {
  const containerRef = useRef<HTMLDivElement>(null);
  const [isTrashModalOpen, setIsTrashModalOpen] = useState<boolean>(false);

  // File Manager is a Pro feature. Free sites (and licensed-less premium installs) see a locked page.
  const proInfo = getProFeatures();
  const fmLocked = !proInfo.features.file_manager;

  useEffect(() => {
    const handleOpenTrash = () => {
      setIsTrashModalOpen(true);
    };
    window.addEventListener('pixgoo_fm_open_trash', handleOpenTrash);
    return () => {
      window.removeEventListener('pixgoo_fm_open_trash', handleOpenTrash);
    };
  }, []);

  const isAccessAllowed = (() => {
    const win = typeof window !== 'undefined' ? (window as any) : {};
    if (win.pixgoo_data && typeof win.pixgoo_data.can_manage_files === 'boolean') {
      return win.pixgoo_data.can_manage_files;
    }
    return true; // Default permitted for Admin / Simulator
  })();

  useEffect(() => {
    if (!isAccessAllowed || fmLocked) return;

    // Immediately ensure UI theme is applied to documentElement from server settings
    try {
      const win = typeof window !== 'undefined' ? (window as any) : {};
      const serverTheme = win.pixgoo_data?.settings?.fileManagerTheme || win.pixgooFmData?.settings?.fileManagerTheme || win.pixgooData?.settings?.fileManagerTheme || 'light';
      let effectiveTheme = ['light', 'dark', 'auto'].includes(serverTheme) ? serverTheme : 'light';
      if (effectiveTheme === 'auto') {
        const isOsDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
        effectiveTheme = isOsDark ? 'dark' : 'light';
      }
      document.documentElement.setAttribute('data-fm-theme', effectiveTheme);
    } catch (e) {}

    // Check if WordPress PixGooFM script is available on window
    const win = typeof window !== 'undefined' ? (window as any) : {};
    if (!win.PixGooFM) {
      console.warn('PixGooFM is undefined. WP File Manager script may not be loaded or enqueued yet.');
    } else if (typeof win.PixGooFM.init === 'function') {
      try {
        win.PixGooFM.init();
      } catch (err) {
        console.warn('PixGooFM initialization error:', err);
      }
    }

    const handleDocClick = (e: MouseEvent) => {
      const dropdown = document.getElementById('fm-sort-dropdown');
      const sortBtn = document.getElementById('btn-fm-sort');
      if (dropdown && dropdown.classList.contains('show')) {
        const target = e.target as Node | null;
        if (target && !dropdown.contains(target) && !sortBtn?.contains(target)) {
          dropdown.classList.remove('show');
        }
      }
    };
    document.addEventListener('click', handleDocClick);

    return () => {
      document.removeEventListener('click', handleDocClick);
      // Clean up any background job polling timers and playing lightbox media on tab unmount
      if (win.PixGooFM && typeof win.PixGooFM.destroy === 'function') {
        try {
          win.PixGooFM.destroy();
        } catch (e) {
          console.warn('Error destroying PixGooFM instance:', e);
        }
      }
      if (win.jQuery) {
        const $ = win.jQuery;
        $('.pixgoo-fm-lightbox-backdrop video, .pixgoo-fm-lightbox-backdrop audio').each(function (this: HTMLMediaElement) {
          try {
            this.pause();
            this.src = '';
            this.load();
          } catch (e) {}
        });
        $('.pixgoo-fm-lightbox-backdrop').remove();
        $(document).off('keydown.fmlightbox');
      }
    };
  }, [isAccessAllowed, fmLocked]);

  if (fmLocked) {
    return (
      <div className={`p-8 rounded-xl bg-white dark:bg-slate-800 border border-indigo-200 dark:border-indigo-900/50 shadow-sm text-center my-6 ${isDarkMode ? 'dark' : ''}`}>
        <div className="w-12 h-12 mx-auto rounded-full bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 flex items-center justify-center mb-3">
          <span className="dashicons dashicons-lock" style={{ fontSize: '24px', width: '24px', height: '24px' }}></span>
        </div>
        <h3 className="text-base font-bold text-slate-800 dark:text-slate-100!">File Manager is a Pro feature</h3>
        <p className="text-sm text-slate-500 dark:text-slate-400 mt-1! max-w-md mx-auto!">
          Upgrade to WPCodely Pro to browse, upload, edit, zip and manage your site files from here.
        </p>
        {proInfo.upgradeUrl && (
          <button
            type="button"
            onClick={() => openUpgrade('file_manager_lock', 'file_manager')}
            className="inline-block mt-4 px-4 py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold cursor-pointer"
          >
            Upgrade to Pro
          </button>
        )}
      </div>
    );
  }

  if (!isAccessAllowed) {
    return (
      <div className={`p-8 rounded-xl bg-white dark:bg-slate-800 border border-red-200 dark:border-red-900/50 shadow-sm text-center my-6 ${isDarkMode ? 'dark' : ''}`}>
        <div className="w-12 h-12 mx-auto rounded-full bg-red-50 dark:bg-red-900/30 text-red-600 flex items-center justify-center mb-3">
          <span className="dashicons dashicons-lock" style={{ fontSize: '24px', width: '24px', height: '24px' }}></span>
        </div>
        <h3 className="text-base font-bold text-slate-800 dark:text-slate-100!">Administrator Access Required</h3>
        <p className="text-sm text-slate-500 dark:text-slate-400 mt-1! max-w-md mx-auto!">
          Access to WP File Manager requires the <code className="bg-slate-100 dark:bg-slate-900 px-1.5 py-0.5 rounded text-xs font-mono text-red-600">manage_options</code> administrative capability.
        </p>
      </div>
    );
  }

  return (
    <div className={`pixgoo-fm-wrapper w-full ${isDarkMode ? 'pixgoo-dark-mode dark' : ''}`}>
      {/* Real WordPress File Manager Container */}
      <div id="pixgoo-fm-container" className="pixgoo-fm-container">
        
        {/* Left Panel: Folder Directory Tree */}
        <div id="pixgoo-fm-tree" className="pixgoo-fm-tree-panel">
          <div className="pixgoo-fm-tree-header">
            <span className="dashicons dashicons-category"></span>
            <strong>Directory Tree</strong>
          </div>
          <div id="pixgoo-fm-tree-content" className="pixgoo-fm-tree-content">
            {/* Directory tree placeholder rendered while loading */}
            <div className="fm-tree-skeleton fm-skeleton-pulse">
              <div className="fm-tree-skeleton-row">
                <div className="fm-tree-skeleton-icon" style={{ background: '#059669' }}></div>
                <div className="fm-tree-skeleton-bar" style={{ width: '75px' }}></div>
              </div>
              <div className="fm-tree-skeleton-row" style={{ paddingLeft: '18px' }}>
                <div className="fm-tree-skeleton-icon"></div>
                <div className="fm-tree-skeleton-bar" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-tree-skeleton-row" style={{ paddingLeft: '18px' }}>
                <div className="fm-tree-skeleton-icon"></div>
                <div className="fm-tree-skeleton-bar" style={{ width: '65px' }}></div>
              </div>
              <div className="fm-tree-skeleton-row" style={{ paddingLeft: '36px' }}>
                <div className="fm-tree-skeleton-icon"></div>
                <div className="fm-tree-skeleton-bar" style={{ width: '80px' }}></div>
              </div>
              <div className="fm-tree-skeleton-row" style={{ paddingLeft: '18px' }}>
                <div className="fm-tree-skeleton-icon"></div>
                <div className="fm-tree-skeleton-bar" style={{ width: '105px' }}></div>
              </div>
            </div>
          </div>
        </div>

        {/* Right Panel: Main Workspace */}
        <div id="pixgoo-fm-workspace" className="pixgoo-fm-workspace-panel">
          
          {/* Top Action Toolbar (macOS Finder Style Icon Bar) */}
          <div id="pixgoo-fm-toolbar" className="pixgoo-fm-toolbar">
            <div className="fm-toolbar-left">
              {/* Group 1: Navigation */}
              <div className="fm-toolbar-group" data-group="nav">
                <button 
                  type="button" 
                  id="btn-fm-toggle-sidebar" 
                  className="fm-tb-btn active" 
                  title="Toggle Directory Tree Sidebar"
                  onClick={() => {
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.handleToggleSidebar === 'function') {
                      win.PixGooFM.handleToggleSidebar();
                    } else {
                      const tree = document.querySelector('.pixgoo-fm-tree-panel');
                      const btn = document.getElementById('btn-fm-toggle-sidebar');
                      if (tree) tree.classList.toggle('collapsed');
                      if (btn) btn.classList.toggle('active');
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-back" 
                  className="fm-tb-btn" 
                  title="Back" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-forward" 
                  className="fm-tb-btn" 
                  title="Forward" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m9 18 6-6-6-6"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-up" 
                  className="fm-tb-btn" 
                  title="Enclosing Folder (Up)" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m18 15-6-6-6 6"/></svg>
                </button>
              </div>

              <div className="fm-toolbar-divider"></div>

              {/* Group 2: Create / Transfer */}
              <div className="fm-toolbar-group" data-group="create">
                <button 
                  type="button" 
                  id="btn-fm-upload" 
                  className="fm-tb-btn fm-tb-btn-primary" 
                  title="Upload Files"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-new-folder" 
                  className="fm-tb-btn" 
                  title="New Folder"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.93a2 2 0 0 1-1.66-.9l-.82-1.2A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2Z"/><line x1="12" y1="10" x2="12" y2="16"/><line x1="9" y1="13" x2="15" y2="13"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-new-file" 
                  className="fm-tb-btn" 
                  title="New File"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><line x1="12" y1="12" x2="12" y2="18"/><line x1="9" y1="15" x2="15" y2="15"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-download" 
                  className="fm-tb-btn" 
                  title="Download Selected" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                </button>
              </div>

              <div className="fm-toolbar-divider"></div>

              {/* Group 3: Edit Actions */}
              <div className="fm-toolbar-group" data-group="edit">
                <button type="button" id="btn-fm-undo" className="fm-tb-btn" title="Undo (Not available)" disabled>
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/></svg>
                </button>
                <button type="button" id="btn-fm-redo" className="fm-tb-btn" title="Redo (Not available)" disabled>
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 7v6h-6"/><path d="M3 17a9 9 0 0 1 9-9 9 9 0 0 1 6 2.3L21 13"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-copy" 
                  className="fm-tb-btn" 
                  title="Copy" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-cut" 
                  className="fm-tb-btn" 
                  title="Cut" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><line x1="20" y1="4" x2="8.12" y2="15.88"/><line x1="14.47" y1="14.48" x2="20" y2="20"/><line x1="8.12" y1="8.12" x2="12" y2="12"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-duplicate" 
                  className="fm-tb-btn" 
                  title="Duplicate" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="13" height="13" x="9" y="9" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-paste" 
                  className="fm-tb-btn" 
                  title="Paste" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-select-all" 
                  className="fm-tb-btn" 
                  title="Select All"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="3" y="4" width="6" height="6" rx="1"/><path d="m4.5 7 1 1 2-2"/><path d="M3 16h6"/><path d="M13 6h8"/><path d="M13 12h8"/><path d="M13 18h8"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-invert-selection" 
                  className="fm-tb-btn" 
                  title="Invert Selection"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-delete" 
                  className="fm-tb-btn fm-tb-btn-danger" 
                  title="Delete" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-resize-rotate" 
                  className="fm-tb-btn" 
                  title="Resize & Rotate" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M21 8V3h-5"/><path d="M3 16v5h5"/><rect width="10" height="10" x="7" y="7" rx="1"/></svg>
                </button>
              </div>

              <div className="fm-toolbar-divider"></div>

              {/* Group 4: View Options */}
              <div className="fm-toolbar-group" data-group="view">
                <button 
                  type="button" 
                  id="btn-fm-view-list" 
                  className="fm-tb-btn active" 
                  title="List View"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-view-icons" 
                  className="fm-tb-btn" 
                  title="Icon View"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/></svg>
                </button>
                <button type="button" id="btn-fm-view-columns" className="fm-tb-btn" title="Column View (Not available)" disabled>
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect width="18" height="18" x="3" y="3" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/><line x1="15" y1="3" x2="15" y2="21"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-preview" 
                  className="fm-tb-btn" 
                  title="Quick Look Preview" 
                  disabled
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-info" 
                  className="fm-tb-btn" 
                  title="Get Info (File Details & Permissions)"
                  onClick={() => {
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.handleGetInfo === 'function') {
                      win.PixGooFM.handleGetInfo();
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                </button>
              </div>
            </div>

            <div className="fm-toolbar-right">
              {/* Inline Search Bar */}
              <div className="fm-search-wrapper" id="btn-fm-search-wrapper">
                <button 
                  type="button" 
                  id="btn-fm-search-toggle" 
                  className="fm-tb-btn" 
                  title="Search Everywhere (Enter)"
                  onClick={() => {
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.performGlobalSearch === 'function') {
                      win.PixGooFM.performGlobalSearch();
                    } else {
                      document.getElementById('pixgoo-fm-search-input')?.focus();
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                </button>
                <input 
                  type="search" 
                  id="pixgoo-fm-search-input" 
                  className="fm-search-input" 
                  placeholder="Search files... (Ctrl+F)" 
                  onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                      e.preventDefault();
                      const win = window as any;
                      if (win.PixGooFM && typeof win.PixGooFM.performGlobalSearch === 'function') {
                        win.PixGooFM.performGlobalSearch();
                      }
                    }
                  }}
                  onInput={(e) => {
                    const win = window as any;
                    const val = (e.currentTarget.value || '').trim();
                    if (win.PixGooFM && typeof win.PixGooFM.filterTable === 'function' && !win.PixGooFM.isSearching) {
                      win.PixGooFM.filterTable(val.toLowerCase());
                    }
                  }}
                />
              </div>

              <div className="fm-toolbar-divider"></div>

              {/* Group 5: Tools & Settings */}
              <div className="fm-toolbar-group" data-group="tools">
                {/* Sort Dropdown */}
                <div className="fm-dropdown-wrapper relative">
                  <button 
                    type="button" 
                    id="btn-fm-sort" 
                    className="fm-tb-btn" 
                    title="Sort Items"
                    onClick={(e) => {
                      e.stopPropagation();
                      const dropdown = document.getElementById('fm-sort-dropdown');
                      if (dropdown) {
                        dropdown.classList.toggle('show');
                      }
                    }}
                  >
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="m3 16 4 4 4-4"/><path d="M7 20V4"/><path d="m21 8-4-4-4 4"/><path d="M17 4v16"/></svg>
                  </button>
                  <div id="fm-sort-dropdown" className="fm-dropdown-menu">
                    <div className="fm-dropdown-header">Sort By</div>
                    <button type="button" className="fm-dropdown-item" data-sort="name">Name</button>
                    <button type="button" className="fm-dropdown-item" data-sort="modified">Modified</button>
                    <button type="button" className="fm-dropdown-item" data-sort="size">Size</button>
                    <button type="button" className="fm-dropdown-item" data-sort="type">Kind</button>
                    <div className="fm-dropdown-divider"></div>
                    <button type="button" className="fm-dropdown-item" data-order="asc">Ascending</button>
                    <button type="button" className="fm-dropdown-item" data-order="desc">Descending</button>
                  </div>
                </div>
                <button 
                  type="button" 
                  id="btn-fm-activity-log" 
                  className="fm-tb-btn" 
                  title="Activity Log & Operations Audit"
                  onClick={() => {
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.toggleActivityLogView === 'function') {
                      win.PixGooFM.toggleActivityLogView();
                    } else if (win.PixGooFM && typeof win.PixGooFM.openActivityLogView === 'function') {
                      win.PixGooFM.openActivityLogView();
                    } else {
                      document.getElementById('pixgoo-fm-activity-log-drawer')?.classList.toggle('open');
                      document.getElementById('btn-fm-activity-log')?.classList.toggle('active');
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-trash-bin" 
                  className="fm-tb-btn" 
                  title="File Manager Trash Bin"
                  onClick={(e) => {
                    e.stopPropagation();
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.openTrashModal === 'function') {
                      win.PixGooFM.openTrashModal();
                    } else {
                      setIsTrashModalOpen(true);
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                </button>
                <button 
                  type="button" 
                  id="btn-fm-settings" 
                  className="fm-tb-btn" 
                  title="Root Scope & Settings"
                  onClick={() => {
                    const win = window as any;
                    if (win.PixGooFM && typeof win.PixGooFM.handleSettings === 'function') {
                      win.PixGooFM.handleSettings();
                    }
                  }}
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                </button>
              </div>
            </div>
          </div>

          {/* Breadcrumb Header */}
          <div className="pixgoo-fm-toolbar-meta" style={{ padding: '6px 16px' }}>
            <div id="pixgoo-fm-breadcrumb" className="pixgoo-fm-breadcrumb">
              <span className="breadcrumb-item root" data-path="">wp-content</span>
            </div>
          </div>

          {/* File Listing Table Panel */}
          <div id="pixgoo-fm-table" className="pixgoo-fm-table-container">
            {/* File table placeholder rendered while loading / waiting for AJAX */}
            <div className="fm-table-skeleton fm-skeleton-pulse">
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '180px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '240px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '140px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '200px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '160px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
              <div className="fm-table-skeleton-row">
                <div className="fm-table-skeleton-check"></div>
                <div className="fm-table-skeleton-icon"></div>
                <div className="fm-table-skeleton-name" style={{ width: '220px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '60px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '50px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '70px' }}></div>
                <div className="fm-table-skeleton-col" style={{ width: '90px' }}></div>
              </div>
            </div>
          </div>

        </div>

        {/* Activity Log Slide-In Drawer Overlay */}
        <div id="pixgoo-fm-activity-log-drawer" className="fm-activity-log-drawer">
          <div 
            className="fm-activity-log-backdrop"
            onClick={() => {
              const win = window as any;
              if (win.PixGooFM && typeof win.PixGooFM.closeActivityLogView === 'function') {
                win.PixGooFM.closeActivityLogView();
              } else {
                document.getElementById('pixgoo-fm-activity-log-drawer')?.classList.remove('open');
                document.getElementById('btn-fm-activity-log')?.classList.remove('active');
              }
            }}
          ></div>
          <div id="pixgoo-fm-activity-log-view" className="fm-activity-log-view fm-activity-log-panel"></div>
        </div>

        {/* Trash Bin Modal */}
        <TrashBinModal 
          isOpen={isTrashModalOpen} 
          onClose={() => setIsTrashModalOpen(false)} 
          isDarkMode={isDarkMode} 
        />

      </div>
    </div>
  );
};
