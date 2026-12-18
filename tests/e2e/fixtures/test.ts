import { test as base } from '@playwright/test';

/**
 * The `test` every spec imports instead of the one from '@playwright/test'.
 *
 * The admin dashboard asks two endpoints that call phpmyfaq.de on the server:
 * `dashboard/versions` (api.phpmyfaq.de, 30 s timeout) and `dashboard/news`
 * (www.phpmyfaq.de, 10 s timeout). `php -S` serves one request at a time, so a
 * slow or unreachable phpmyfaq.de blocks every following request for up to 40
 * seconds after each login and the specs run into their timeout. Both calls are
 * answered here, in the browser, so the suite never depends on a remote service.
 */
const REMOTE_BACKED_ENDPOINTS: Record<string, object> = {
  '**/admin/api/dashboard/versions': {},
  '**/admin/api/dashboard/news': { news: [] },
};

export const test = base.extend<{ remoteServicesStubbed: void }>({
  remoteServicesStubbed: [
    async ({ context }, use): Promise<void> => {
      for (const [url, json] of Object.entries(REMOTE_BACKED_ENDPOINTS)) {
        await context.route(url, (route) => route.fulfill({ json }));
      }

      await use();
    },
    { auto: true },
  ],
});

export { expect, type Page } from '@playwright/test';
