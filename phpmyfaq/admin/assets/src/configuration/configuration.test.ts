import { describe, it, expect, vi, beforeEach, Mock } from 'vitest';
import {
  handleConfiguration,
  handleConfigurationTabFiltering,
  handleSaveConfiguration,
  handleSMTPPasswordToggle,
  handleTranslation,
  handleTemplates,
  handleForceLayoutMode,
  handleLayoutMode,
  handleFaqsSortingKeys,
  handleFaqsSortingOrder,
  handleFaqsSortingPopular,
  handlePermLevel,
  handleReleaseEnvironment,
  handleSearchRelevance,
  handleSeoMetaTags,
  handleMailProvider,
  handleSendTestMail,
  handleTestRedisConnection,
  setupRedisTestButtonState,
} from './configuration';
import {
  fetchConfiguration,
  fetchFaqsSortingKeys,
  fetchFaqsSortingOrder,
  fetchFaqsSortingPopular,
  fetchPermLevel,
  fetchReleaseEnvironment,
  fetchSearchRelevance,
  fetchSeoMetaTags,
  fetchMailProvider,
  fetchForceLayoutMode,
  fetchLayoutMode,
  fetchTemplates,
  fetchTranslations,
  saveConfiguration,
  sendTestMail,
  testRedisConnection,
} from '../api';
import { pushNotification, pushWarningNotification } from '../../../../assets/src/utils';

vi.mock('../api');
vi.mock('../../../../assets/src/utils', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../../../../assets/src/utils')>()),
  pushNotification: vi.fn(),
  pushErrorNotification: vi.fn(),
  pushWarningNotification: vi.fn(),
}));

describe('Configuration Functions', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  describe('handleSaveConfiguration', () => {
    it('should save configuration and show notification', async () => {
      document.body.innerHTML = `
        <form id="configuration-list"></form>
        <button id="save-configuration"></button>
      `;

      (saveConfiguration as Mock).mockResolvedValue({ success: 'Configuration saved' });

      await handleSaveConfiguration();

      const event = new Event('click');
      document.getElementById('save-configuration')?.dispatchEvent(event);

      expect(saveConfiguration).toHaveBeenCalled();
    });

    it('should show a warning toast when the response carries a warning', async () => {
      document.body.innerHTML = `
        <form id="configuration-list"></form>
        <button id="save-configuration"></button>
      `;

      (saveConfiguration as Mock).mockResolvedValue({ success: 'Configuration saved', warning: 'No runner' });

      await handleSaveConfiguration();
      document.getElementById('save-configuration')?.dispatchEvent(new Event('click'));
      await vi.waitFor(() => expect(pushWarningNotification).toHaveBeenCalledWith('No runner'));

      expect(pushNotification).toHaveBeenCalledWith('Configuration saved');
    });

    it('should not show a warning toast when the warning is null', async () => {
      document.body.innerHTML = `
        <form id="configuration-list"></form>
        <button id="save-configuration"></button>
      `;

      (saveConfiguration as Mock).mockResolvedValue({ success: 'Configuration saved', warning: null });

      await handleSaveConfiguration();
      document.getElementById('save-configuration')?.dispatchEvent(new Event('click'));
      await vi.waitFor(() => expect(pushNotification).toHaveBeenCalledWith('Configuration saved'));

      expect(pushWarningNotification).not.toHaveBeenCalled();
    });
  });

  describe('handleSMTPPasswordToggle', () => {
    it('should toggle SMTP password visibility', async () => {
      document.body.innerHTML = `
        <input name="edit[mail.remoteSMTPPassword]" type="password" />
      `;

      await handleSMTPPasswordToggle();

      const toggle = document.getElementById('SMTPtogglePassword');
      toggle?.click();

      const passwordField = document.querySelector('input[name="edit[mail.remoteSMTPPassword]"]');
      expect(passwordField?.getAttribute('type')).toBe('text');
    });
    it('should keep the stored SMTP password when adding the toggle', async () => {
      document.body.innerHTML = `
        <div class="col-6">
          <input class="form-control" type="password" autocomplete="off" name="edit[mail.remoteSMTPPassword]"
                 value="stored-secret" data-pmf-toggle="instances_password_toggle">
        </div>
      `;

      await handleSMTPPasswordToggle();

      const passwordFields = document.querySelectorAll<HTMLInputElement>('input[name="edit[mail.remoteSMTPPassword]"]');
      expect(passwordFields).toHaveLength(1);
      expect(passwordFields[0].value).toBe('stored-secret');
      expect(passwordFields[0].parentElement?.classList.contains('input-group')).toBe(true);
      expect(passwordFields[0].nextElementSibling?.id).toBe('SMTPtogglePassword');

      document.getElementById('SMTPtogglePassword')?.click();

      expect(passwordFields[0].getAttribute('type')).toBe('text');
      expect(passwordFields[0].value).toBe('stored-secret');
    });
  });

  describe('handleTranslation', () => {
    it('should fetch and insert translations', async () => {
      document.body.innerHTML = `
        <select name="edit[main.language]"></select>
      `;

      (fetchTranslations as Mock).mockResolvedValue('<option value="en">English</option>');

      await handleTranslation();

      const selectBox = document.querySelector('select[name="edit[main.language]"]');
      expect(selectBox?.innerHTML).toContain('<option value="en">English</option>');
    });
  });

  describe('handleTemplates', () => {
    it('should fetch and insert templates', async () => {
      document.body.innerHTML = `
        <select name="edit[layout.templateSet]"></select>
      `;

      (fetchTemplates as Mock).mockResolvedValue('<option value="default">Default</option>');

      await handleTemplates();

      const selectBox = document.querySelector('select[name="edit[layout.templateSet]"]');
      expect(selectBox?.innerHTML).toContain('<option value="default">Default</option>');
    });
  });

  describe('handleLayoutMode', () => {
    it('should fetch and insert layout mode options', async () => {
      document.body.innerHTML = `
        <select name="edit[layout.defaultLayoutMode]" data-pmf-configuration-current-value="dark"></select>
      `;

      (fetchLayoutMode as Mock).mockResolvedValue('<option value="dark" selected>Dark</option>');

      await handleLayoutMode();

      expect(fetchLayoutMode).toHaveBeenCalledWith('dark');
      const selectBox = document.querySelector('select[name="edit[layout.defaultLayoutMode]"]');
      expect(selectBox?.innerHTML).toContain('<option value="dark" selected="">Dark</option>');
    });

    it('should default to "auto" when no current value is set', async () => {
      document.body.innerHTML = `
        <select name="edit[layout.defaultLayoutMode]"></select>
      `;

      (fetchLayoutMode as Mock).mockResolvedValue('<option value="auto" selected>Automatic</option>');

      await handleLayoutMode();

      expect(fetchLayoutMode).toHaveBeenCalledWith('auto');
    });
  });

  describe('handleForceLayoutMode', () => {
    it('should fetch and insert force layout mode options', async () => {
      document.body.innerHTML = `
        <select name="edit[layout.forceLayoutMode]" data-pmf-configuration-current-value="light"></select>
      `;

      (fetchForceLayoutMode as Mock).mockResolvedValue('<option value="light" selected>Light</option>');

      await handleForceLayoutMode();

      expect(fetchForceLayoutMode).toHaveBeenCalledWith('light');
      const selectBox = document.querySelector('select[name="edit[layout.forceLayoutMode]"]');
      expect(selectBox?.innerHTML).toContain('<option value="light" selected="">Light</option>');
    });

    it('should default to "auto" when no current value is set', async () => {
      document.body.innerHTML = `
        <select name="edit[layout.forceLayoutMode]"></select>
      `;

      (fetchForceLayoutMode as Mock).mockResolvedValue('<option value="auto" selected>Do not force</option>');

      await handleForceLayoutMode();

      expect(fetchForceLayoutMode).toHaveBeenCalledWith('auto');
    });
  });

  describe('handleFaqsSortingKeys', () => {
    it('should fetch and insert FAQs sorting keys', async () => {
      document.body.innerHTML = `
        <select name="edit[records.orderby]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchFaqsSortingKeys as Mock).mockResolvedValue('<option value="key">Key</option>');

      await handleFaqsSortingKeys();

      const selectBox = document.querySelector('select[name="edit[records.orderby]"]');
      expect(selectBox?.innerHTML).toContain('<option value="key">Key</option>');
    });
  });

  describe('handleFaqsSortingOrder', () => {
    it('should fetch and insert FAQs sorting order', async () => {
      document.body.innerHTML = `
        <select name="edit[records.sortby]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchFaqsSortingOrder as Mock).mockResolvedValue('<option value="order">Order</option>');

      await handleFaqsSortingOrder();

      const selectBox = document.querySelector('select[name="edit[records.sortby]"]');
      expect(selectBox?.innerHTML).toContain('<option value="order">Order</option>');
    });
  });

  describe('handleFaqsSortingPopular', () => {
    it('should fetch and insert FAQs sorting popular', async () => {
      document.body.innerHTML = `
        <select name="edit[records.orderingPopularFaqs]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchFaqsSortingPopular as Mock).mockResolvedValue('<option value="popular">Popular</option>');

      await handleFaqsSortingPopular();

      const selectBox = document.querySelector('select[name="edit[records.orderingPopularFaqs]"]');
      expect(selectBox?.innerHTML).toContain('<option value="popular">Popular</option>');
    });
  });

  describe('handlePermLevel', () => {
    it('should fetch and insert permission levels', async () => {
      document.body.innerHTML = `
        <select name="edit[security.permLevel]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchPermLevel as Mock).mockResolvedValue('<option value="level">Level</option>');

      await handlePermLevel();

      const selectBox = document.querySelector('select[name="edit[security.permLevel]"]');
      expect(selectBox?.innerHTML).toContain('<option value="level">Level</option>');
    });
  });

  describe('handleReleaseEnvironment', () => {
    it('should fetch and insert release environments', async () => {
      document.body.innerHTML = `
        <select name="edit[upgrade.releaseEnvironment]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchReleaseEnvironment as Mock).mockResolvedValue('<option value="env">Environment</option>');

      await handleReleaseEnvironment();

      const selectBox = document.querySelector('select[name="edit[upgrade.releaseEnvironment]"]');
      expect(selectBox?.innerHTML).toContain('<option value="env">Environment</option>');
    });
  });

  describe('handleSearchRelevance', () => {
    it('should fetch and insert search relevance options', async () => {
      document.body.innerHTML = `
        <select name="edit[search.relevance]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchSearchRelevance as Mock).mockResolvedValue('<option value="relevance">Relevance</option>');

      await handleSearchRelevance();

      const selectBox = document.querySelector('select[name="edit[search.relevance]"]');
      expect(selectBox?.innerHTML).toContain('<option value="relevance">Relevance</option>');
    });
  });

  describe('handleSeoMetaTags', () => {
    it('should fetch and insert SEO meta tags', async () => {
      document.body.innerHTML = `
        <select name="edit[seo.metaTags]" data-pmf-configuration-current-value="someValue"></select>
      `;

      (fetchSeoMetaTags as Mock).mockResolvedValue('<option value="meta">Meta</option>');

      await handleSeoMetaTags();

      const selectBox = document.querySelector('select[name="edit[seo.metaTags]"]');
      expect(selectBox?.innerHTML).toContain('<option value="meta">Meta</option>');
    });
  });

  describe('handleMailProvider', () => {
    it('should fetch and insert mail provider options', async () => {
      document.body.innerHTML = `
        <select name="edit[mail.provider]" data-pmf-configuration-current-value="smtp"></select>
      `;

      (fetchMailProvider as Mock).mockResolvedValue('<option value="smtp">SMTP</option>');

      await handleMailProvider();

      const selectBox = document.querySelector('select[name="edit[mail.provider]"]');
      expect(selectBox?.innerHTML).toContain('<option value="smtp">SMTP</option>');
    });
  });

  describe('handleSendTestMail', () => {
    it('should call send test mail API with csrf token', async () => {
      document.body.innerHTML = `
        <input id="pmf-csrf-token" value="csrf-token" />
      `;

      (sendTestMail as Mock).mockResolvedValue({ success: true, message: 'ok' });

      await handleSendTestMail();

      expect(sendTestMail).toHaveBeenCalledWith('csrf-token');
    });
  });

  describe('handleTestRedisConnection', () => {
    it('should call redis test API with form values', async () => {
      document.body.innerHTML = `
        <input id="pmf-csrf-token" value="csrf-token" />
        <input id="edit[storage.redisDsn]" value="tcp://redis:6379?database=1" />
        <input id="edit[storage.redisConnectTimeout]" value="1.5" />
        <button id="btn-phpmyfaq-storage-testRedisConnection">Test Redis connection</button>
      `;

      (testRedisConnection as Mock).mockResolvedValue({ success: true, message: 'ok' });

      await handleTestRedisConnection();

      expect(testRedisConnection).toHaveBeenCalledWith('csrf-token', 'tcp://redis:6379?database=1', 1.5);
      const button = document.getElementById('btn-phpmyfaq-storage-testRedisConnection') as HTMLButtonElement;
      expect(button.disabled).toBe(false);
      expect(button.innerHTML).toContain('Test Redis connection');
    });
  });

  describe('setupRedisTestButtonState', () => {
    it('should disable button when DSN is empty and enable it when DSN is set', () => {
      document.body.innerHTML = `
        <input id="edit[storage.redisDsn]" value="" />
        <button id="btn-phpmyfaq-storage-testRedisConnection">Test Redis connection</button>
      `;

      setupRedisTestButtonState();

      const redisDsnInput = document.getElementById('edit[storage.redisDsn]') as HTMLInputElement;
      const button = document.getElementById('btn-phpmyfaq-storage-testRedisConnection') as HTMLButtonElement;
      expect(button.disabled).toBe(true);

      redisDsnInput.value = 'tcp://redis:6379?database=1';
      redisDsnInput.dispatchEvent(new Event('input'));

      expect(button.disabled).toBe(false);
    });
  });

  describe('handleConfiguration', () => {
    it('should handle configuration tabs and load data', async () => {
      document.body.innerHTML = `
        <form id="configuration-list">
          <ul class="pmf-configuration-tabs">
            <li class="nav-item" data-config-group="core" data-config-label="Main">
              <a href="#main" data-bs-toggle="tab"></a>
            </li>
          <li class="nav-item" data-config-group="appearance" data-config-label="Layout">
            <a href="#layout" data-bs-toggle="tab"></a>
          </li>
          <li class="nav-item" data-config-group="integrations" data-config-label="OAuth 2.0">
            <a href="#oauth2" data-bs-toggle="tab"></a>
          </li>
          <li class="nav-item" data-config-group="integrations" data-config-label="Keycloak">
            <a href="#keycloak" data-bs-toggle="tab"></a>
          </li>
          <li class="nav-item" data-config-group="integrations" data-config-label="OpenID Connect">
            <a href="#oidc" data-bs-toggle="tab"></a>
          </li>
        </ul>
        </form>
        <div id="pmf-configuration-result"></div>
        <input id="pmf-language" value="en">
        <div id="main"></div>
        <div id="oauth2"></div>
        <div id="keycloak"></div>
        <div id="oidc"></div>
      `;

      (fetchConfiguration as Mock).mockResolvedValue('Configuration content');

      await handleConfiguration();

      const event = new Event('shown.bs.tab');
      document.querySelector('#configuration-list a')?.dispatchEvent(event);

      expect(fetchConfiguration).toHaveBeenCalled();
    });
  });

  describe('handleConfigurationTabFiltering', () => {
    const buildFilterDOM = (): void => {
      document.body.innerHTML = `
        <input id="pmf-language" value="en" />
        <input id="pmf-configuration-tab-filter" value="" />
        <ul class="pmf-configuration-tabs">
          <li class="pmf-configuration-group" data-config-group="core"><span>Core</span></li>
          <li class="nav-item" data-config-group="core" data-config-label="Main">
            <a class="nav-link" href="#main"></a>
          </li>
          <li class="pmf-configuration-group" data-config-group="integrations"><span>Integrations</span></li>
          <li class="nav-item" data-config-group="integrations" data-config-label="OAuth 2.0">
            <a class="nav-link" href="#oauth2"></a>
          </li>
          <li class="nav-item" data-config-group="integrations" data-config-label="Keycloak">
            <a class="nav-link" href="#keycloak"></a>
          </li>
          <li class="nav-item" data-config-group="integrations" data-config-label="OpenID Connect">
            <a class="nav-link" href="#oidc"></a>
          </li>
          <li class="pmf-configuration-group" data-config-group="maintenance"><span>Maintenance</span></li>
          <li class="nav-item" data-config-group="maintenance" data-config-label="Upgrade">
            <a class="nav-link active" href="#upgrade"></a>
          </li>
        </ul>
        <div id="main">
          <div class="pmf-config-item" data-config-key="main.language">Default language</div>
          <div class="pmf-config-item" data-config-key="main.titleFAQ">FAQ title</div>
        </div>
        <div id="records"></div>
        <div id="search"></div>
        <div id="security"></div>
        <div id="spam"></div>
        <div id="seo"></div>
        <div id="layout"></div>
        <div id="mail">
          <div class="pmf-config-item" data-config-key="mail.remoteSMTP">SMTP server address</div>
          <div class="pmf-config-item" data-config-key="mail.remoteSMTPPassword">SMTP password</div>
        </div>
        <div id="api"></div>
        <div id="widget"></div>
        <div id="oauth2">
          <div class="pmf-config-item" data-config-key="oauth2.enable">Enable OAuth 2.0 authorization server</div>
          <div class="pmf-config-item" data-config-key="oauth2.privateKeyPath">Private key path</div>
        </div>
        <div id="keycloak">
          <div class="pmf-config-item" data-config-key="keycloak.enable">Enable Keycloak sign-in</div>
          <div class="pmf-config-item" data-config-key="keycloak.clientId">Client ID</div>
          <div class="pmf-config-item" data-config-key="keycloak.groupSyncOnLogin">Synchronize groups on login</div>
          <div class="pmf-config-item" data-config-key="keycloak.groupMapping">Role to group mapping</div>
        </div>
        <div id="oidc">
          <div class="pmf-config-item" data-config-key="oidc.enable">Enable OpenID Connect sign-in</div>
          <div class="pmf-config-item" data-config-key="oidc.discoveryUrl">Discovery URL</div>
        </div>
        <div id="upgrade">
          <div class="pmf-config-item" data-config-key="upgrade.releaseEnvironment">Release environment</div>
        </div>
        <div id="translation"></div>
        <div id="push"></div>
        <div id="ldap"></div>
      `;
    };

    const triggerFilterAndFlush = async (query: string): Promise<void> => {
      const filterInput = document.getElementById('pmf-configuration-tab-filter') as HTMLInputElement;
      filterInput.value = query;
      filterInput.dispatchEvent(new Event('input'));
      vi.advanceTimersByTime(300);
      await vi.runAllTimersAsync();
    };

    it('should filter tabs by tab label and hide non-matching groups', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('main');

      const mainItem = document.querySelector('li.nav-item[data-config-label="Main"]');
      const upgradeItem = document.querySelector('li.nav-item[data-config-label="Upgrade"]');
      const coreGroup = document.querySelector('li.pmf-configuration-group[data-config-group="core"]');
      const maintenanceGroup = document.querySelector('li.pmf-configuration-group[data-config-group="maintenance"]');

      expect(mainItem?.classList.contains('d-none')).toBe(false);
      expect(upgradeItem?.classList.contains('d-none')).toBe(true);
      expect(coreGroup?.classList.contains('d-none')).toBe(false);
      expect(maintenanceGroup?.classList.contains('d-none')).toBe(true);

      vi.useRealTimers();
    });

    it('should show matching config items and hide non-matching ones', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('smtp');

      const smtpItem = document.querySelector('.pmf-config-item[data-config-key="mail.remoteSMTP"]');
      const smtpPasswordItem = document.querySelector('.pmf-config-item[data-config-key="mail.remoteSMTPPassword"]');
      const languageItem = document.querySelector('.pmf-config-item[data-config-key="main.language"]');

      expect(smtpItem?.classList.contains('d-none')).toBe(false);
      expect(smtpPasswordItem?.classList.contains('d-none')).toBe(false);
      expect(languageItem?.classList.contains('d-none')).toBe(true);

      vi.useRealTimers();
    });

    it('should hide tabs with zero matching items', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('smtp');

      const mainItem = document.querySelector('li.nav-item[data-config-label="Main"]');
      const upgradeItem = document.querySelector('li.nav-item[data-config-label="Upgrade"]');

      expect(mainItem?.classList.contains('d-none')).toBe(true);
      expect(upgradeItem?.classList.contains('d-none')).toBe(true);

      vi.useRealTimers();
    });

    it('should show Keycloak tab and items when filtering by "keycloak"', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('keycloak');

      const keycloakTab = document.querySelector('li.nav-item[data-config-label="Keycloak"]');
      const oauth2Tab = document.querySelector('li.nav-item[data-config-label="OAuth 2.0"]');
      const mainTab = document.querySelector('li.nav-item[data-config-label="Main"]');
      const upgradeTab = document.querySelector('li.nav-item[data-config-label="Upgrade"]');

      expect(keycloakTab?.classList.contains('d-none')).toBe(false);
      expect(oauth2Tab?.classList.contains('d-none')).toBe(true);
      expect(mainTab?.classList.contains('d-none')).toBe(true);
      expect(upgradeTab?.classList.contains('d-none')).toBe(true);

      const keycloakEnable = document.querySelector('.pmf-config-item[data-config-key="keycloak.enable"]');
      const keycloakClientId = document.querySelector('.pmf-config-item[data-config-key="keycloak.clientId"]');
      const languageItem = document.querySelector('.pmf-config-item[data-config-key="main.language"]');

      expect(keycloakEnable?.classList.contains('d-none')).toBe(false);
      expect(keycloakClientId?.classList.contains('d-none')).toBe(false);
      expect(languageItem?.classList.contains('d-none')).toBe(true);

      vi.useRealTimers();
    });

    it('should show OpenID Connect tab and items when filtering by "discovery"', async () => {
      vi.useFakeTimers();
      buildFilterDOM();
      (document.querySelector('#oidc') as HTMLElement).innerHTML = '';

      // The tabs are loaded once per module instance, so use a fresh one to exercise TAB_TARGETS.
      vi.resetModules();
      const freshConfiguration = await import('./configuration');
      const freshApi = await import('../api');
      const freshFetch = freshApi.fetchConfiguration as Mock;
      freshFetch.mockImplementation(async (target: string) =>
        target === '#oidc' ? '<div class="pmf-config-item" data-config-key="oidc.discoveryUrl">Discovery URL</div>' : ''
      );

      freshConfiguration.handleConfigurationTabFiltering();

      await triggerFilterAndFlush('discovery');

      expect(freshFetch).toHaveBeenCalledWith('#oidc', 'en');

      const oidcTab = document.querySelector('li.nav-item[data-config-label="OpenID Connect"]');
      expect(oidcTab?.classList.contains('d-none')).toBe(false);

      const discoveryItem = document.querySelector('.pmf-config-item[data-config-key="oidc.discoveryUrl"]');
      const keycloakClientId = document.querySelector('.pmf-config-item[data-config-key="keycloak.clientId"]');
      expect(discoveryItem?.classList.contains('d-none')).toBe(false);
      expect(keycloakClientId?.classList.contains('d-none')).toBe(true);

      vi.useRealTimers();
    });

    it('should show Keycloak tab when filtering by "client id"', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('client id');

      const keycloakTab = document.querySelector('li.nav-item[data-config-label="Keycloak"]');
      const mainTab = document.querySelector('li.nav-item[data-config-label="Main"]');

      expect(keycloakTab?.classList.contains('d-none')).toBe(false);
      expect(mainTab?.classList.contains('d-none')).toBe(true);

      const clientIdItem = document.querySelector('.pmf-config-item[data-config-key="keycloak.clientId"]');
      expect(clientIdItem?.classList.contains('d-none')).toBe(false);

      vi.useRealTimers();
    });

    it('should restore all items and tabs when filter is cleared', async () => {
      vi.useFakeTimers();
      buildFilterDOM();

      (fetchConfiguration as Mock).mockResolvedValue('');

      handleConfigurationTabFiltering();

      await triggerFilterAndFlush('smtp');

      await triggerFilterAndFlush('');

      const allItems = document.querySelectorAll('.pmf-config-item');
      allItems.forEach((item) => {
        expect(item.classList.contains('d-none')).toBe(false);
      });

      const allNavItems = document.querySelectorAll('li.nav-item[data-config-group]');
      allNavItems.forEach((item) => {
        expect(item.classList.contains('d-none')).toBe(false);
      });

      const allGroupHeaders = document.querySelectorAll('li.pmf-configuration-group');
      allGroupHeaders.forEach((header) => {
        expect(header.classList.contains('d-none')).toBe(false);
      });

      vi.useRealTimers();
    });
  });
});
