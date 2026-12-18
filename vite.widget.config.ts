import { defineConfig, type Plugin } from 'vite';
import path from 'path';

// The widget is loaded by foreign pages with one script tag: one self-contained file, no shared
// chunks, and small enough not to matter to the host page.
const MAX_BYTES = 60_000;

const sizeBudget = (): Plugin => ({
  name: 'pmf-widget-size-budget',
  generateBundle(_options, bundle) {
    Object.values(bundle).forEach((file) => {
      if (file.type === 'chunk' && Buffer.byteLength(file.code) > MAX_BYTES) {
        this.error(
          `${file.fileName} is ${Buffer.byteLength(file.code)} bytes, the budget is ${MAX_BYTES}. ` +
            'Remove code from phpmyfaq/assets/src/widget/ or raise the budget in the specification first.'
        );
      }
    });
  },
});

export default defineConfig({
  build: {
    lib: {
      entry: path.resolve(import.meta.dirname, 'phpmyfaq/assets/src/widget/widget.ts'),
      name: 'phpMyFAQWidgetBundle',
      formats: ['iife'],
      fileName: () => 'widget.js',
    },
    outDir: path.resolve(import.meta.dirname, 'phpmyfaq/assets/public'),
    // The main build empties the directory and then builds this config; it must not be emptied again.
    emptyOutDir: false,
    sourcemap: true,
    minify: true,
  },
  plugins: [sizeBudget()],
});
