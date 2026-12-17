# 20. Embeddable widget

The widget brings the search and the FAQs of your phpMyFAQ installation into another website or
web application: a shop, a product, a contact form. Visitors get answers where the question
comes up, without leaving the page.

## 20.1 Enabling the widget

1. Open **Configuration → Widget** in the administration.
2. Enter the origins that may embed the widget into **Allowed origins**, one per line. An origin
   is the scheme, the host and, if it is not the default, the port: `https://shop.example.com`,
   `http://localhost:8080`. A path or a wildcard is not accepted.
3. Switch on **Enable the embeddable widget** and save.
4. Copy the **Embed snippet**.

The widget is not available when the installation runs in login-only mode
(`security.enableLoginOnly`): the widget shows only what an anonymous visitor may read, and in
that mode an anonymous visitor may read nothing. The widget endpoints then answer 404, exactly as
they do for a disabled widget.

## 20.2 Embedding

    <script async src="https://faq.example.com/assets/public/widget.js" data-language="en"></script>

The script loads without blocking the page and takes the address of the installation from its
own URL. It shows a help button in a corner of the page; the button opens a panel with the most
important FAQs, a search and the answers.

Use one widget per page. A second script tag on the same page reuses the first widget, and its
`data-*` attributes are ignored.

### Options

Every option is a `data-*` attribute of the script tag. There is no other way to configure the
widget. An attribute with an invalid value is ignored and reported once in the browser console;
the widget starts with the default.

| Attribute            | Values                                    | Default                                                              | Example                          |
| -------------------- | ----------------------------------------- | -------------------------------------------------------------------- | -------------------------------- |
| `data-language`      | language code                             | language of the host page (`<html lang>`), then the installation's default | `data-language="de"`       |
| `data-categories`    | comma-separated category ids              | none                                                                 | `data-categories="3,7"`          |
| `data-tags`          | comma-separated tag names                 | none                                                                 | `data-tags="shipping,returns"`   |
| `data-search`        | search term for the start list            | none                                                                 | `data-search="delivery"`         |
| `data-position`      | `bottom-right`, `bottom-left`             | `bottom-right`                                                       | `data-position="bottom-left"`    |
| `data-container`     | CSS selector; switches to inline mode     | none (floating button)                                               | `data-container="#help"`         |
| `data-theme`         | `auto`, `light`, `dark`                   | `auto` (follows the colour scheme of the visitor)                    | `data-theme="dark"`              |
| `data-primary-color` | CSS colour                                | the colour of the widget's own theme                                 | `data-primary-color="#0d6efd"`   |
| `data-deflect`       | CSS selector of a text field              | none                                                                 | `data-deflect="#message"`        |

A region code in `data-language` is shortened to the language: `de-DE` selects `de`. If the
installation does not offer the language, it answers in its default language.

### Inline mode

    <div id="help"></div>
    <script async src="https://faq.example.com/assets/public/widget.js" data-container="#help"></script>

With `data-container` the widget does not show a button. The panel is part of the page, inside the
element you named, and is always open. If the selector matches no element, the widget logs a
warning and uses the floating button.

### Showing matching FAQs first

Use `data-categories`, `data-tags` and `data-search` to put the FAQs that fit the page at the top
of the start list:

    <script async src="https://faq.example.com/assets/public/widget.js"
            data-categories="3" data-tags="shipping" data-search="delivery"></script>

The start list shows up to ten FAQs. It is filled in this order, without duplicates:

1. FAQs that match the search term,
2. FAQs with one of the tags,
3. FAQs of the categories,
4. sticky FAQs,
5. the most visited FAQs.

`data-categories` also limits the search in the panel to these categories.

### Suggesting answers in a contact form

    <textarea id="message" name="message"></textarea>
    <script async src="https://faq.example.com/assets/public/widget.js" data-deflect="#message"></script>

While the visitor writes in the field, up to three matching FAQs appear below it after a short
pause, once the field holds three characters. Choosing one opens it in the panel. The selector has
to match a text field (`input` or `textarea`); otherwise the widget logs a warning and shows no
suggestions.

### JavaScript interface

When the page changes without reloading, for example in a single page application, use
`window.phpMyFAQWidget`. It is available once the script has loaded and the installation has
answered.

| Method                                          | What it does                                                           |
| ----------------------------------------------- | ---------------------------------------------------------------------- |
| `window.phpMyFAQWidget.open()`                  | Opens the panel                                                        |
| `window.phpMyFAQWidget.close()`                 | Closes the panel and returns the focus to the button                   |
| `window.phpMyFAQWidget.setContext({ categories, tags, search })` | Sets a new context and reloads the start list. Pass only the values you want to change: `{ categories: [3], tags: ['shipping'], search: 'delivery' }` |
| `window.phpMyFAQWidget.watchField(selector)`    | Attaches the contact form helper to another text field                 |

## 20.3 What the widget shows

Only what a visitor of the FAQ site sees without logging in: published FAQs inside their
publication period, in categories that are open to everyone. A login on the FAQ site makes no
difference; the widget never uses it. A FAQ that is restricted to a user or a group never appears
in the list, in the search or as an answer, and asking for it directly gets the same 404 as for a
FAQ that does not exist.

## 20.4 Security and privacy

- **Allowed origins.** Browsers tell the installation which page a request comes from, and the
  installation refuses every page that is not on the list. Programs other than browsers can claim
  any origin: the list decides who can embed the widget, it does not make public FAQs secret.
- **Content Security Policy of the host page.** A page with a CSP has to allow the installation
  in `script-src` and `connect-src`, and in `img-src` when answers contain images.
- **Subresource Integrity.** The snippet has no `integrity` attribute, because `widget.js` changes
  with every update of phpMyFAQ and a fixed hash would switch the widget off after the update. If
  you host a pinned copy of `widget.js` yourself, you can add an `integrity` attribute for that
  copy. Renew it, and the copy, after every update of the installation.
- **Cookies.** The widget sends no cookies, uses no login and stores nothing in the browser.
- **Statistics.** An opened FAQ counts as a visit of that FAQ in the existing statistics. A search
  counts in the search statistics when the visitor presses Enter or opens a result, not for every
  keystroke. Storing searches is limited by the API rate limit of the installation
  (`api.rateLimit.requests`); a search over the limit is not counted, the visitor does not notice.

### Web server configuration

The widget endpoints are under `/api/widget/`. PHP sets the header `Access-Control-Allow-Origin`
there, to the single origin of the request, and only for allowed origins. A wildcard header
(`Access-Control-Allow-Origin: *`) from the web server on these paths would overwrite it and let
every site read the answers.

- **Apache with the shipped `.htaccess`.** The rule that adds `Access-Control-Allow-Origin: *` to
  the public REST API skips `/api/widget/`. You have nothing to do.
- **nginx, or your own Apache virtual host.** Make sure that no `add_header` or `Header set` rule
  adds `Access-Control-Allow-Origin` to `/api/widget/`. If you add CORS headers for `/api/` as a
  whole, exclude `/api/widget/`.

**Caching of `widget.js`.** The snippet loads `widget.js` from the same URL after every update of
phpMyFAQ, so browsers have to revalidate it instead of keeping it for a year like the other
scripts. The shipped `.htaccess` and `nginx.conf` send `Cache-Control: no-cache` for
`/assets/public/widget.js`. On another web server, or with your own cache rules for `*.js`, send
that header for `widget.js` too; otherwise visitors keep the old widget until their cache expires.

## 20.5 Troubleshooting

When the widget cannot start, it shows nothing and logs one warning in the browser console.

| What you see in the browser console | Cause |
| --- | --- |
| `... not on the list of allowed origins ... (403)` | The origin of the page is missing in **Allowed origins**, or it is written differently (scheme, port) |
| `... not enabled ... (404)` | The widget is switched off, or the installation is in login-only mode |
| `... could not be reached (0)` | Wrong address, network problem, or the CSP of the page blocks the request |
| `the value of data-... is not valid and is ignored` | Typo in an option; the default is used |
| `data-container ... matches no element` | The selector is wrong or the element does not exist yet; the floating button is used |
| `... matches no text field` | The selector of `data-deflect` or `watchField()` does not name an `input` or `textarea` |
