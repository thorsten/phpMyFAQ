/// <reference types="vitest" />
import { defineConfig } from 'vitest/config';
import { build, type Plugin } from 'vite';
import fs from 'fs';
import path from 'path';
import { createHtmlPlugin } from 'vite-plugin-html';
import viteCompression from 'vite-plugin-compression';
import { viteStaticCopy } from 'vite-plugin-static-copy';
import { ViteMinifyPlugin } from 'vite-plugin-minify';

const widgetDirectory = path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/widget');

// The main build empties phpmyfaq/assets/public, widget.js included, on every build and every watch
// rebuild. Building the widget when the main bundle is closed puts it back. vite.widget.config.ts does
// not load this plugin, so the nested build cannot start another one.
const widgetBuild = (): Plugin => ({
  name: 'pmf-widget-build',
  // Vitest runs the Vite plugins too; only a real build may write widget.js.
  apply: 'build',
  buildStart() {
    // In watch mode a change of the widget sources has to start a rebuild as well.
    fs.readdirSync(widgetDirectory)
      .filter((file) => file.endsWith('.ts') && !file.endsWith('.test.ts'))
      .forEach((file) => this.addWatchFile(path.join(widgetDirectory, file)));
  },
  async closeBundle() {
    await build({ configFile: path.resolve(import.meta.dirname, 'vite.widget.config.ts') });
  },
});

export default defineConfig({
  // Relative base so asset URLs in emitted CSS/JS resolve next to the built
  // files — phpMyFAQ may be installed in a subdirectory.
  base: './',
  build: {
    rolldownOptions: {
      input: {
        backend: path.resolve(import.meta.dirname, 'phpmyfaq/admin/assets/src/index.ts'),
        frontend: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/frontend.ts'),
        notifications: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/notifications-export.ts'),
        cookieConsent: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/cookie-consent.ts'),
        setup: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/setup.ts'),
        update: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/update.ts'),
        styles: path.resolve(import.meta.dirname, 'phpmyfaq/assets/scss/style.scss'),
        admin: path.resolve(import.meta.dirname, 'phpmyfaq/admin/assets/scss/style.scss'),
        debugMode: path.resolve(import.meta.dirname, 'phpmyfaq/assets/scss/debug-mode.scss'),
      },
      output: {
        dir: path.resolve(import.meta.dirname, 'phpmyfaq/assets/public'),
        format: 'es',
        entryFileNames: '[name].js',
        assetFileNames: (assetInfo: { names?: string[] }) =>
          /\.(?:woff2?|ttf|eot)$/.test(assetInfo.names?.[0] ?? '') ? 'fonts/[name].[ext]' : '[name].[ext]',
        preserveModules: false,
        exports: 'named',
        manualChunks: (id: string) => {
          if (id.includes('node_modules/bootstrap/')) return 'bootstrap';
          if (id.includes('node_modules/chart.js/')) return 'chart';
          if (id.includes('node_modules/jodit/')) return 'jodit';
        },
      },
      preserveEntrySignatures: 'exports-only',
      // The plugin-timing warning always fires here: sass compilation of the
      // Bootstrap-based stylesheets dominates the build and is not avoidable.
      checks: { pluginTimings: false },
    },
    sourcemap: true,
    // Jodit is a monolithic WYSIWYG editor (~640 kB minified) that cannot be
    // code-split further; it already lives in its own manual chunk.
    chunkSizeWarningLimit: 700,
  },
  plugins: [
    widgetBuild(),
    createHtmlPlugin(),
    viteCompression(),
    viteStaticCopy({
      targets: [
        {
          src: path.resolve(import.meta.dirname, 'phpmyfaq/assets/fonts/*'),
          dest: '../phpmyfaq/assets/public/fonts',
          rename: { stripBase: true },
        },
        {
          src: path.resolve(import.meta.dirname, 'node_modules/bootstrap-icons/font/bootstrap-icons.css'),
          dest: '../phpmyfaq/assets/public',
          rename: { stripBase: true },
        },
        {
          src: path.resolve(import.meta.dirname, 'node_modules/bootstrap-icons/font/fonts/*'),
          dest: '../phpmyfaq/assets/public/fonts',
          rename: { stripBase: true },
        },
      ],
    }),
    ViteMinifyPlugin(),
  ],
  css: {
    preprocessorOptions: {
      scss: {
        silenceDeprecations: ['color-functions', 'global-builtin', 'import', 'if-function'],
      },
    },
  },
  test: {
    environment: 'jsdom',
    environmentOptions: {
      jsdom: {
        url: 'http://localhost/',
      },
    },
    setupFiles: ['./tests/vitest.setup.ts'],
    coverage: {
      provider: 'istanbul',
      reporter: ['text', 'html'],
      exclude: [
        '**/node_modules/**',
        '**/html-coverage/**',
        '**/libs/**',
        '**/site/**',
        '**/bootstrap*.min.js',
        '**/popper*.min.js',
        '**/commitlint.config.cjs',
        '**/phpmyfaq/content/**',
      ],
      include: ['**/phpmyfaq/assets/**/*.ts', '**/phpmyfaq/admin/assets/**/*.ts'],
    },
    globals: true,
    include: ['**/phpmyfaq/assets/**/*.test.ts', '**/phpmyfaq/admin/assets/**/*.test.ts'],
    // phpmyfaq/content holds runtime data, e.g. the unpacked package of an online update
    exclude: ['**/node_modules/**', '.claude/**', 'site/**', 'phpmyfaq/content/**'],
  },
});
