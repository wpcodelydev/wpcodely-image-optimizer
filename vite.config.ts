import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import fs from 'fs';
import path from 'path';
import {defineConfig, type Plugin} from 'vite';
import {createRequire} from 'node:module';

// Reads the export names of the installed React packages, so the shims below stay correct after a React update.
const nodeRequire = createRequire(import.meta.url);
const exportNames = (pkg: string): string[] => Object.keys(nodeRequire(pkg));

// The URL is an unused jsPDF fallback for opening PDFs in a new window; the plugin only downloads PDFs; WordPress.org forbids loading code from CDNs.
function pixgooStripUnusedCdnUrl(): Plugin {
  return {
    name: 'pixgoo-strip-unused-cdn-url',
    renderChunk(code: string, chunk: { fileName: string }) {
      const cdnUrlRegex = /https:\/\/cdnjs\.cloudflare\.com\/ajax\/libs\/pdfobject\/[^\s"']+/g;
      const transformed = code.replace(cdnUrlRegex, '');
      if (/cdnjs\.cloudflare\.com/.test(transformed)) {
        throw new Error(`Forbidden CDN URL found in chunk ${chunk.fileName}`);
      }
      return { code: transformed, map: null };
    },
  };
}

// WordPress.org asks plugins not to bundle their own copy of React. In the production build the React packages are
// replaced by small shims that read the copy WordPress already loads (the "react", "react-dom" and "react-jsx-runtime"
// script handles, which set window.React, window.ReactDOM and window.ReactJSXRuntime). The dev server and the
// standalone preview keep using the normal npm packages.
function pixgooWordPressReact(): Plugin {
  const shim = (globalName: string, names: string[]) => {
    const valid = names.filter((n) => /^[A-Za-z_$][\w$]*$/.test(n) && !n.startsWith('__') && n !== 'default');
    const lines = [
      `const g = window.${globalName};`,
      `if (!g) { throw new Error('WPCodely: window.${globalName} is missing. WordPress must load the matching script handle first.'); }`,
      'export default g;',
      ...valid.map((n) => `export const ${n} = g.${n};`),
    ];
    return lines.join('\n');
  };
  const sources: Record<string, string> = {
    react: shim('React', exportNames('react')),
    'react-dom': shim('ReactDOM', exportNames('react-dom')),
    'react-dom/client': shim('ReactDOM', exportNames('react-dom/client')),
    'react/jsx-runtime': shim('ReactJSXRuntime', exportNames('react/jsx-runtime')),
    // Recharts only calls isFragment() from react-is. The react-is 19 copy does not recognise elements made by the
    // React 18 that WordPress loads, so this small version accepts both kinds. If Recharts ever imports anything else
    // from react-is, the build stops with a clear "missing export" error instead of failing silently in the browser.
    'react-is': [
      "const legacyElement = Symbol.for('react.element');",
      "const element = Symbol.for('react.transitional.element');",
      "const fragment = Symbol.for('react.fragment');",
      'export const isFragment = (value) => Boolean(value) && typeof value === "object" && (value.$$typeof === legacyElement || value.$$typeof === element) && value.type === fragment;',
    ].join('\n'),
  };
  const prefix = '\0pixgoo-wp-react:';
  return {
    name: 'pixgoo-wordpress-react',
    apply: 'build',
    enforce: 'pre',
    resolveId(id: string) {
      return Object.prototype.hasOwnProperty.call(sources, id) ? prefix + id : null;
    },
    load(id: string) {
      return id.startsWith(prefix) ? sources[id.slice(prefix.length)] : null;
    },
  };
}

function copyToDist(): Plugin {
  return {
    name: 'copy-to-dist',
    closeBundle() {
      const srcDir = path.resolve(__dirname, 'wpcodely-image-optimizer/build');
      const destDir = path.resolve(__dirname, 'dist');
      if (fs.existsSync(srcDir)) {
        fs.mkdirSync(destDir, { recursive: true });
        fs.cpSync(srcDir, destDir, { recursive: true });
      }
    },
  };
}

export default defineConfig(() => {
  return {
    base: '',
    build: {
      outDir: 'wpcodely-image-optimizer/build',
      emptyOutDir: true,
      rollupOptions: {
        output: {
          entryFileNames: 'assets/plugin.js',
          chunkFileNames: 'assets/[name].js',
          assetFileNames: 'assets/plugin.[ext]',
        },
      },
    },
    plugins: [pixgooWordPressReact(), pixgooStripUnusedCdnUrl(), copyToDist(), react(), tailwindcss()],
    resolve: {
      dedupe: ['react', 'react-dom'],
      alias: {
        '@': path.resolve(__dirname, '.'),
      },
    },
  };
});