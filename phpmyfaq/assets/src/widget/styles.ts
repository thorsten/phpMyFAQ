/**
 * The stylesheet of the widget, inserted into its Shadow DOM
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-17
 */

/**
 * Adds the stylesheet to a shadow root. A constructed stylesheet is not subject to the
 * style-src directive of the host page's Content Security Policy, a <style> element is: the
 * element is only the fallback for browsers without constructable stylesheets.
 */
export const applyStyles = (shadow: ShadowRoot, css: string): void => {
  if (
    'adoptedStyleSheets' in shadow &&
    typeof CSSStyleSheet === 'function' &&
    'replaceSync' in CSSStyleSheet.prototype
  ) {
    try {
      const sheet = new CSSStyleSheet();
      sheet.replaceSync(css);
      shadow.adoptedStyleSheets = [...shadow.adoptedStyleSheets, sheet];
      return;
    } catch {
      // Fall through to the <style> element.
    }
  }

  const style = document.createElement('style');
  style.textContent = css;
  shadow.prepend(style);
};

export const styles = `
:host {
  --pmf-primary: #0d6efd;
  --pmf-on-primary: #fff;
  --pmf-bg: #fff;
  --pmf-fg: #212529;
  --pmf-muted: #5c636a;
  --pmf-border: #868e96;
  --pmf-hover: #f1f3f5;
  --pmf-focus: #0a58ca;
  all: initial;
  display: block;
  color-scheme: light;
  font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
}
:host([data-theme="dark"]) {
  --pmf-bg: #212529;
  --pmf-fg: #f8f9fa;
  --pmf-muted: #adb5bd;
  --pmf-border: #6c757d;
  --pmf-hover: #343a40;
  --pmf-focus: #6ea8fe;
  color-scheme: dark;
}
@media (prefers-color-scheme: dark) {
  :host([data-theme="auto"]) {
    --pmf-bg: #212529;
    --pmf-fg: #f8f9fa;
    --pmf-muted: #adb5bd;
    --pmf-border: #6c757d;
    --pmf-hover: #343a40;
    --pmf-focus: #6ea8fe;
    color-scheme: dark;
  }
}
@media (prefers-contrast: more) {
  :host {
    --pmf-border: currentColor;
    --pmf-muted: var(--pmf-fg);
  }
}
* { box-sizing: border-box; }
[hidden] { display: none !important; }
.pmf-launcher {
  position: fixed;
  bottom: 1rem;
  z-index: 2147483000;
  min-height: 3rem;
  padding: 0 1.25rem;
  border: 2px solid transparent;
  border-radius: 1.5rem;
  background: var(--pmf-primary);
  color: var(--pmf-on-primary);
  font: inherit;
  font-weight: 600;
  cursor: pointer;
  box-shadow: 0 0.25rem 0.75rem rgb(0 0 0 / 25%);
}
:host([data-position="bottom-right"]) .pmf-launcher,
:host([data-position="bottom-right"]) .pmf-panel.pmf-floating { right: 1rem; }
:host([data-position="bottom-left"]) .pmf-launcher,
:host([data-position="bottom-left"]) .pmf-panel.pmf-floating { left: 1rem; }
/* Two classes, so that it wins over the position: relative of .pmf-panel below. */
.pmf-panel.pmf-floating {
  position: fixed;
  bottom: 5rem;
  z-index: 2147483000;
  width: min(24rem, calc(100vw - 2rem));
  max-height: min(36rem, calc(100vh - 6rem));
  box-shadow: 0 0.5rem 2rem rgb(0 0 0 / 30%);
  transition: opacity 0.15s ease, transform 0.15s ease;
}
.pmf-panel {
  display: flex;
  flex-direction: column;
  position: relative;
  overflow: hidden;
  border: 1px solid var(--pmf-border);
  border-radius: 0.5rem;
  background: var(--pmf-bg);
  color: var(--pmf-fg);
}
.pmf-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.75rem 1rem;
  background: var(--pmf-primary);
  color: var(--pmf-on-primary);
}
.pmf-header h1 { margin: 0; font-size: 1.125rem; }
.pmf-close, .pmf-back {
  border: 2px solid transparent;
  border-radius: 0.25rem;
  background: transparent;
  color: inherit;
  font: inherit;
  cursor: pointer;
}
.pmf-close { min-width: 2rem; min-height: 2rem; font-size: 1.25rem; line-height: 1; }
.pmf-back { padding: 0.25rem 0.5rem; color: var(--pmf-fg); text-decoration: underline; }
.pmf-search { padding: 0.75rem 1rem; border-bottom: 1px solid var(--pmf-border); }
.pmf-search label { display: block; margin-bottom: 0.25rem; font-size: 0.875rem; font-weight: 600; }
.pmf-search input {
  width: 100%;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--pmf-border);
  border-radius: 0.375rem;
  background: var(--pmf-bg);
  color: var(--pmf-fg);
  font: inherit;
}
.pmf-body { overflow-y: auto; padding: 0.75rem 1rem 1rem; }
.pmf-heading { margin: 0 0 0.5rem; font-size: 0.875rem; color: var(--pmf-muted); text-transform: uppercase; }
.pmf-list { margin: 0; padding: 0; list-style: none; }
.pmf-list button {
  width: 100%;
  padding: 0.5rem;
  border: 2px solid transparent;
  border-radius: 0.375rem;
  background: transparent;
  color: var(--pmf-fg);
  font: inherit;
  text-align: start;
  cursor: pointer;
}
.pmf-list button:hover { background: var(--pmf-hover); }
.pmf-detail h2 { margin: 0.5rem 0; font-size: 1.125rem; }
.pmf-answer { overflow-wrap: anywhere; }
.pmf-answer img, .pmf-answer table { max-width: 100%; height: auto; }
.pmf-answer pre { overflow-x: auto; }
.pmf-detail a, .pmf-message a { color: var(--pmf-focus); }
.pmf-open { display: inline-block; margin-top: 0.75rem; font-weight: 600; }
.pmf-message, .pmf-loading { margin: 0.5rem 0; }
.pmf-status {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.pmf-suggestions {
  margin-top: 0.5rem;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--pmf-border);
  border-radius: 0.375rem;
  background: var(--pmf-bg);
  color: var(--pmf-fg);
}
.pmf-suggestions p { margin: 0 0 0.25rem; font-weight: 600; }
:focus-visible { outline: 3px solid var(--pmf-focus); outline-offset: 2px; }
.pmf-header :focus-visible { outline-color: var(--pmf-on-primary); }
@media (forced-colors: active) {
  .pmf-launcher, .pmf-panel, .pmf-list button, .pmf-close, .pmf-back, .pmf-suggestions { border-color: ButtonText; }
  .pmf-header { border-bottom: 1px solid ButtonText; }
}
@media (prefers-reduced-motion: reduce) {
  * { transition: none !important; animation: none !important; scroll-behavior: auto !important; }
}
`;
