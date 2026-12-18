import { describe, it, expect, beforeEach, vi } from 'vitest';
import { handleStreamingProgress, handleCheckForUpdates } from './upgrade';

vi.mock('../../../../assets/src/utils', () => ({
  addElement: vi.fn((tag: string, props: Record<string, string>) => {
    const el = document.createElement(tag);
    if (props.id) el.id = props.id;
    if (props.innerText) el.innerText = props.innerText;
    return el;
  }),
  versionCompare: vi.fn(),
}));

vi.mock('../api', () => ({
  fetchHealthCheck: vi.fn(),
  activateMaintenanceMode: vi.fn(),
  checkForUpdates: vi.fn(),
  downloadPackage: vi.fn(),
  extractPackage: vi.fn(),
  startTemporaryBackup: vi.fn(),
  startInstallation: vi.fn(),
  startDatabaseUpdate: vi.fn(),
}));

import {
  fetchHealthCheck,
  activateMaintenanceMode,
  checkForUpdates as checkForUpdatesApi,
  downloadPackage,
  extractPackage,
  startDatabaseUpdate,
  startInstallation,
  startTemporaryBackup,
} from '../api';
import { versionCompare } from '../../../../assets/src/utils';

interface StubStreamMessage {
  progress?: string;
  success?: string;
  error?: string;
  message?: string;
  status?: string;
}

/**
 * Helper to create a mock readable stream with newline-delimited JSON lines,
 * matching the server protocol: progress lines followed by a terminal line.
 */
function createStubStream(progressValues: string[], terminal: StubStreamMessage | null): ReadableStream<Uint8Array> {
  const encoder = new TextEncoder();
  const lines: string[] = progressValues.map((progress: string): string => JSON.stringify({ progress }) + '\n');
  if (terminal !== null) {
    lines.push(JSON.stringify(terminal));
  }
  let index = 0;

  return new ReadableStream({
    async pull(controller) {
      if (index < lines.length) {
        controller.enqueue(encoder.encode(lines[index]));
        index++;
      } else {
        controller.close();
      }
    },
  });
}

/**
 * Helper to create a mock Response with a readable stream
 */
function createStubResponse(
  progressValues: string[],
  terminal: StubStreamMessage | null = { success: 'Step finished' }
): Response {
  const stream = createStubStream(progressValues, terminal);
  return new Response(stream);
}

describe('handleStreamingProgress', () => {
  let progressBar: HTMLDivElement;
  const progressBarId = 'test-progress-bar';

  beforeEach(() => {
    // Clear the document body before each test
    document.body.innerHTML = '';

    // Create a fresh progress bar element
    progressBar = document.createElement('div');
    progressBar.id = progressBarId;
    progressBar.className = 'progress-bar progress-bar-animated bg-primary';
    progressBar.style.width = '0%';
    progressBar.innerText = '0%';
    document.body.appendChild(progressBar);

    // Clear all mocks
    vi.clearAllMocks();
  });

  it('should update progress bar with streaming values', async () => {
    const response = createStubResponse(['10%', '25%', '50%', '75%', '90%']);

    await handleStreamingProgress(response, progressBarId);

    // Check final state
    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.innerText).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
    expect(progressBar.classList.contains('bg-primary')).toBe(false);
    expect(progressBar.classList.contains('progress-bar-animated')).toBe(false);
  });

  it('should treat a message terminal line as success', async () => {
    const response = createStubResponse(['50%'], { message: 'Package successfully extracted.' });

    await handleStreamingProgress(response, progressBarId);

    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });

  it('should reject when the stream carries a terminal error', async () => {
    const response = createStubResponse(['25%'], { error: 'Install package failed: could not copy 3 path(s)' });

    await expect(handleStreamingProgress(response, progressBarId)).rejects.toThrow(
      'Install package failed: could not copy 3 path(s)'
    );

    expect(progressBar.classList.contains('bg-danger')).toBe(true);
    expect(progressBar.classList.contains('bg-success')).toBe(false);
  });

  it('should reject when the stream ends without a terminal message', async () => {
    // Simulates the server process dying mid-step (e.g. a timeout while copying files)
    const response = createStubResponse(['10%', '20%'], null);

    await expect(handleStreamingProgress(response, progressBarId)).rejects.toThrow(
      'The server stopped responding before this step was finished. Please check the server logs.'
    );

    expect(progressBar.classList.contains('bg-danger')).toBe(true);
    expect(progressBar.classList.contains('bg-success')).toBe(false);
  });

  it('should reject on an empty stream', async () => {
    const response = createStubResponse([], null);

    await expect(handleStreamingProgress(response, progressBarId)).rejects.toThrow(
      'The server stopped responding before this step was finished. Please check the server logs.'
    );

    expect(progressBar.classList.contains('bg-danger')).toBe(true);
  });

  it('should handle a terminal line split across chunks', async () => {
    const encoder = new TextEncoder();
    const stream = new ReadableStream({
      async pull(controller) {
        controller.enqueue(encoder.encode('{"progress":"50%"}\n{"succ'));
        controller.enqueue(encoder.encode('ess":"Package successfully installed."}'));
        controller.close();
      },
    });

    const response = new Response(stream);

    await handleStreamingProgress(response, progressBarId);

    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });

  it('should handle invalid JSON in stream gracefully', async () => {
    const encoder = new TextEncoder();
    const stream = new ReadableStream({
      async pull(controller) {
        // Send invalid JSON followed by a valid terminal line
        controller.enqueue(encoder.encode('invalid json {\n'));
        controller.enqueue(encoder.encode(JSON.stringify({ success: 'Step finished' })));
        controller.close();
      },
    });

    const response = new Response(stream);
    const consoleDebugSpy = vi.spyOn(console, 'debug').mockImplementation(() => {});

    await handleStreamingProgress(response, progressBarId);

    // Should log the parse error but continue
    expect(consoleDebugSpy).toHaveBeenCalled();
    expect(progressBar.style.width).toBe('100%'); // Final state should still be 100%

    consoleDebugSpy.mockRestore();
  });

  it('should handle missing progress bar element', async () => {
    const response = createStubResponse(['50%']);
    const consoleErrorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});

    await handleStreamingProgress(response, 'non-existent-id');

    expect(consoleErrorSpy).toHaveBeenCalledWith('Progress bar element with id "non-existent-id" not found');

    consoleErrorSpy.mockRestore();
  });

  it('should handle null response body', async () => {
    const response = new Response(null);
    const consoleErrorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});

    await handleStreamingProgress(response, progressBarId);

    expect(consoleErrorSpy).toHaveBeenCalledWith('Response body is null, cannot stream progress');

    consoleErrorSpy.mockRestore();
  });

  it('should update progress bar incrementally', async () => {
    const progressValues = ['25%', '50%', '75%'];
    const response = createStubResponse(progressValues);

    // We need to intercept the updates as they happen
    const updates: string[] = [];

    // Track each width update
    Object.defineProperty(progressBar.style, 'width', {
      get() {
        return this._width || '0%';
      },
      set(value) {
        this._width = value;
        if (value !== '100%') {
          updates.push(value);
        }
      },
      configurable: true,
    });

    await handleStreamingProgress(response, progressBarId);

    // Should have updated with each progress value
    expect(updates).toContain('25%');
    expect(updates).toContain('50%');
    expect(updates).toContain('75%');

    // Final state should be 100%
    expect(progressBar.style.width).toBe('100%');
  });

  it('should handle lines without progress property', async () => {
    const encoder = new TextEncoder();
    const stream = new ReadableStream({
      async pull(controller) {
        // Send JSON without progress property
        controller.enqueue(encoder.encode(JSON.stringify({ status: 'processing' }) + '\n'));
        controller.enqueue(encoder.encode(JSON.stringify({ progress: '50%' }) + '\n'));
        controller.enqueue(encoder.encode(JSON.stringify({ success: 'Step finished' })));
        controller.close();
      },
    });

    const response = new Response(stream);

    await handleStreamingProgress(response, progressBarId);

    // Should complete successfully
    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });

  it('should remove animation classes when complete', async () => {
    const response = createStubResponse(['50%']);

    // Verify initial state has animation classes
    expect(progressBar.classList.contains('progress-bar-animated')).toBe(true);
    expect(progressBar.classList.contains('bg-primary')).toBe(true);

    await handleStreamingProgress(response, progressBarId);

    // Should remove animation classes
    expect(progressBar.classList.contains('progress-bar-animated')).toBe(false);
    expect(progressBar.classList.contains('bg-primary')).toBe(false);
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });

  it('should handle rapid progress updates', async () => {
    // Create many rapid updates
    const progressValues = Array.from({ length: 20 }, (_, i) => `${(i + 1) * 5}%`);
    const response = createStubResponse(progressValues);

    await handleStreamingProgress(response, progressBarId);

    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });
});

describe('Streaming progress error scenarios', () => {
  let progressBar: HTMLDivElement;
  const progressBarId = 'error-test-progress-bar';

  beforeEach(() => {
    document.body.innerHTML = '';
    progressBar = document.createElement('div');
    progressBar.id = progressBarId;
    progressBar.className = 'progress-bar progress-bar-animated bg-primary';
    progressBar.style.width = '0%';
    progressBar.innerText = '0%';
    document.body.appendChild(progressBar);
  });

  it('should handle stream read errors', async () => {
    const stream = new ReadableStream({
      async pull(controller) {
        controller.error(new Error('Stream read error'));
      },
    });

    const response = new Response(stream);

    await expect(handleStreamingProgress(response, progressBarId)).rejects.toThrow('Stream read error');
  });

  it('should reject on undecodable bytes without a terminal message', async () => {
    const stream = new ReadableStream({
      async pull(controller) {
        // Send invalid UTF-8 bytes
        controller.enqueue(new Uint8Array([0xff, 0xfe, 0xfd]));
        controller.close();
      },
    });

    const response = new Response(stream);
    const consoleDebugSpy = vi.spyOn(console, 'debug').mockImplementation(() => {});

    // Replacement characters cannot form a terminal message, so this counts as a dead stream
    await expect(handleStreamingProgress(response, progressBarId)).rejects.toThrow(
      'The server stopped responding before this step was finished. Please check the server logs.'
    );

    consoleDebugSpy.mockRestore();
  });
});

describe('Progress bar integration scenarios', () => {
  it('should work with real DOM progress bar structure', async () => {
    document.body.innerHTML = `
      <div class="progress" role="progressbar">
        <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
             id="integration-test-bar" style="width: 0">
          0%
        </div>
      </div>
    `;

    const response = createStubResponse(['33%', '66%', '99%']);
    await handleStreamingProgress(response, 'integration-test-bar');

    const progressBar = document.getElementById('integration-test-bar') as HTMLElement;
    expect(progressBar.style.width).toBe('100%');
    expect(progressBar.innerText).toBe('100%');
    expect(progressBar.classList.contains('bg-success')).toBe(true);
  });
});

describe('handleCheckForUpdates - Health Check', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <button id="pmf-button-check-health">Check</button>
      <p id="result-check-health">Pending</p>
      <div id="pmf-update-step-health-check"></div>
      <button id="pmf-button-activate-maintenance-mode" class="d-none" data-pmf-csrf="csrf123"></button>
      <button id="pmf-button-check-updates">Check Updates</button>
      <button id="pmf-button-download-now">Download</button>
      <button id="pmf-button-extract-package">Extract</button>
      <button id="pmf-button-install-package">Install</button>
    `;
  });

  it('should show success on healthy check', async () => {
    vi.mocked(fetchHealthCheck).mockResolvedValue({ success: 'System is healthy' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-health') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(fetchHealthCheck).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-health-check') as HTMLElement;
    expect(card.classList.contains('text-bg-success')).toBe(true);
  });

  it('should show warning and activate button on warning response', async () => {
    vi.mocked(fetchHealthCheck).mockResolvedValue({ warning: 'Maintenance mode not active' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-health') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(fetchHealthCheck).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-health-check') as HTMLElement;
    expect(card.classList.contains('text-bg-warning')).toBe(true);

    const activateBtn = document.getElementById('pmf-button-activate-maintenance-mode') as HTMLElement;
    expect(activateBtn.classList.contains('d-none')).toBe(false);
  });

  it('should show error on error response', async () => {
    vi.mocked(fetchHealthCheck).mockResolvedValue({ error: 'Critical issue found' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-health') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(fetchHealthCheck).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-health-check') as HTMLElement;
    expect(card.classList.contains('text-bg-danger')).toBe(true);
  });

  it('should handle fetch error gracefully', async () => {
    const consoleSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.mocked(fetchHealthCheck).mockRejectedValue(new Error('Network error'));

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-health') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(consoleSpy).toHaveBeenCalled();
    });

    consoleSpy.mockRestore();
  });
});

describe('handleCheckForUpdates - Activate Maintenance Mode', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <button id="pmf-button-check-health">Check</button>
      <p id="result-check-health">Pending</p>
      <div id="pmf-update-step-health-check" class="text-bg-warning"></div>
      <button id="pmf-button-activate-maintenance-mode" data-pmf-csrf="csrf-token-123"></button>
      <button id="pmf-button-check-updates">Check Updates</button>
      <button id="pmf-button-download-now">Download</button>
      <button id="pmf-button-extract-package">Extract</button>
      <button id="pmf-button-install-package">Install</button>
    `;
  });

  it('should activate maintenance mode and update UI', async () => {
    vi.mocked(activateMaintenanceMode).mockResolvedValue({ success: 'Maintenance mode activated' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-activate-maintenance-mode') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(activateMaintenanceMode).toHaveBeenCalledWith('csrf-token-123');
    });

    const card = document.getElementById('pmf-update-step-health-check') as HTMLElement;
    expect(card.classList.contains('text-bg-success')).toBe(true);
    expect(card.classList.contains('text-bg-warning')).toBe(false);

    expect(button.classList.contains('d-none')).toBe(true);
  });
});

describe('handleCheckForUpdates - Check Updates', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <button id="pmf-button-check-health">Check</button>
      <button id="pmf-button-activate-maintenance-mode" class="d-none"></button>
      <p id="result-check-health"></p>
      <div id="pmf-update-step-health-check"></div>
      <button id="pmf-button-check-updates">Check Updates</button>
      <div id="spinner-check-versions" class="d-none"></div>
      <div id="dateLastChecked"></div>
      <div id="versionCurrent">4.1.0</div>
      <div id="versionLastChecked"></div>
      <p id="result-check-versions">Pending</p>
      <div id="pmf-update-step-check-versions"></div>
      <button id="pmf-button-download-now">Download</button>
      <button id="pmf-button-extract-package">Extract</button>
      <button id="pmf-button-install-package">Install</button>
    `;
  });

  it('should show newer version available with success styling', async () => {
    // Set innerText explicitly for jsdom compatibility
    (document.getElementById('versionCurrent') as HTMLElement).innerText = '4.1.0';

    vi.mocked(checkForUpdatesApi).mockResolvedValue({
      dateLastChecked: '2026-03-16T12:00:00Z',
      version: '4.2.0',
      message: 'New version available',
    });
    vi.mocked(versionCompare).mockReturnValue(true);

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-updates') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(checkForUpdatesApi).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-check-versions') as HTMLElement;
    expect(card.classList.contains('text-bg-success')).toBe(true);

    const spinner = document.getElementById('spinner-check-versions') as HTMLElement;
    expect(spinner.classList.contains('d-none')).toBe(true);

    expect(button.disabled).toBe(true);

    const versionLastChecked = document.getElementById('versionLastChecked') as HTMLElement;
    expect(versionLastChecked.innerText).toBe('4.2.0');
  });

  it('should show danger and disable download when version is older', async () => {
    (document.getElementById('versionCurrent') as HTMLElement).innerText = '4.1.0';

    vi.mocked(checkForUpdatesApi).mockResolvedValue({
      version: '4.0.0',
      message: 'You are up to date',
    });
    vi.mocked(versionCompare).mockReturnValue(false);

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-updates') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(checkForUpdatesApi).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-check-versions') as HTMLElement;
    expect(card.classList.contains('text-bg-danger')).toBe(true);

    const downloadButton = document.getElementById('pmf-button-download-now') as HTMLButtonElement;
    expect(downloadButton.disabled).toBe(true);
  });

  it('should show error when no version is returned', async () => {
    vi.mocked(checkForUpdatesApi).mockResolvedValue({
      message: 'Could not check for updates',
    });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-check-updates') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(checkForUpdatesApi).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-check-versions') as HTMLElement;
    expect(card.classList.contains('text-bg-danger')).toBe(true);
  });
});

describe('handleCheckForUpdates - Download Package', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <button id="pmf-button-check-health">Check</button>
      <button id="pmf-button-activate-maintenance-mode" class="d-none"></button>
      <p id="result-check-health"></p>
      <div id="pmf-update-step-health-check"></div>
      <button id="pmf-button-check-updates">Check Updates</button>
      <button id="pmf-button-download-now" data-pmf-csrf="csrf123">Download</button>
      <div id="versionLastChecked">4.2.0</div>
      <div id="releaseEnvironment">stable</div>
      <div id="spinner-download-new-version" class="d-none"></div>
      <p id="result-download-new-version">Pending</p>
      <div id="pmf-update-step-download"></div>
      <div id="pmf-update-step-extract-package" class="d-none"></div>
      <button id="pmf-button-extract-package">Extract</button>
      <button id="pmf-button-install-package">Install</button>
    `;
  });

  it('should download package and show extract step on success', async () => {
    (document.getElementById('versionLastChecked') as HTMLElement).innerText = '4.2.0';
    (document.getElementById('releaseEnvironment') as HTMLElement).innerText = 'stable';

    vi.mocked(downloadPackage).mockResolvedValue({ success: 'Package downloaded' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-download-now') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(downloadPackage).toHaveBeenCalledWith('4.2.0', 'csrf123');
    });

    const card = document.getElementById('pmf-update-step-download') as HTMLElement;
    expect(card.classList.contains('text-bg-success')).toBe(true);

    const extractStep = document.getElementById('pmf-update-step-extract-package') as HTMLElement;
    expect(extractStep.classList.contains('d-none')).toBe(false);

    expect(button.disabled).toBe(true);
  });

  it('should use nightly version when release environment is nightly', async () => {
    (document.getElementById('versionLastChecked') as HTMLElement).innerText = '4.2.0';
    const releaseEnv = document.getElementById('releaseEnvironment') as HTMLElement;
    releaseEnv.innerText = 'nightly';

    vi.mocked(downloadPackage).mockResolvedValue({ success: 'Downloaded' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-download-now') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(downloadPackage).toHaveBeenCalledWith('nightly', 'csrf123');
    });
  });

  it('should show error on download failure', async () => {
    (document.getElementById('versionLastChecked') as HTMLElement).innerText = '4.2.0';
    (document.getElementById('releaseEnvironment') as HTMLElement).innerText = 'stable';

    vi.mocked(downloadPackage).mockResolvedValue({ error: 'Download failed' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-download-now') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(downloadPackage).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-download') as HTMLElement;
    expect(card.classList.contains('text-bg-danger')).toBe(true);
  });
});

describe('handleCheckForUpdates - Extract Package', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <button id="pmf-button-check-health">Check</button>
      <button id="pmf-button-activate-maintenance-mode" class="d-none"></button>
      <p id="result-check-health"></p>
      <div id="pmf-update-step-health-check"></div>
      <button id="pmf-button-check-updates">Check Updates</button>
      <button id="pmf-button-download-now">Download</button>
      <button id="pmf-button-extract-package">Extract</button>
      <div id="spinner-extract-package" class="d-none"></div>
      <p id="result-extract-package">Pending</p>
      <div id="pmf-update-step-extract-package"></div>
      <div id="pmf-update-step-install-package" class="d-none"></div>
      <button id="pmf-button-install-package">Install</button>
    `;
  });

  it('should extract package and show install step on success', async () => {
    vi.mocked(extractPackage).mockResolvedValue({ message: 'Package extracted' });

    handleCheckForUpdates();

    const button = document.getElementById('pmf-button-extract-package') as HTMLButtonElement;
    button.click();

    await vi.waitFor(() => {
      expect(extractPackage).toHaveBeenCalled();
    });

    const card = document.getElementById('pmf-update-step-extract-package') as HTMLElement;
    expect(card.classList.contains('text-bg-success')).toBe(true);

    const installStep = document.getElementById('pmf-update-step-install-package') as HTMLElement;
    expect(installStep.classList.contains('d-none')).toBe(false);

    expect(button.disabled).toBe(true);
  });
});

describe('handleCheckForUpdates - no buttons', () => {
  it('should not throw when no buttons exist', () => {
    document.body.innerHTML = '<div></div>';

    expect(() => handleCheckForUpdates()).not.toThrow();
  });
});

describe('handleCheckForUpdates - Install Package', () => {
  const streamOf = (terminal: Record<string, unknown>): Response => {
    return new Response(JSON.stringify(terminal) + '\n');
  };

  beforeEach(() => {
    vi.clearAllMocks();
    document.body.innerHTML = `
      <div id="pmf-update-step-install-package" class="card">
        <div class="card-body">
          <button id="pmf-button-install-package" data-pmf-csrf="csrf123">Install</button>
          <div id="spinner-install-package" class="d-none"></div>
          <div class="progress-bar progress-bar-animated bg-primary" id="result-backup-package"></div>
          <div class="progress-bar progress-bar-animated bg-primary" id="result-install-package"></div>
          <div class="progress-bar progress-bar-animated bg-primary" id="result-update-database"></div>
        </div>
      </div>
    `;
    vi.mocked(startTemporaryBackup).mockResolvedValue(streamOf({ success: 'Backup done' }));
    vi.mocked(startInstallation).mockResolvedValue(streamOf({ success: 'Package installed' }));
  });

  const install = async (): Promise<HTMLElement> => {
    handleCheckForUpdates();
    (document.getElementById('pmf-button-install-package') as HTMLButtonElement).click();

    const card = document.getElementById('pmf-update-step-install-package') as HTMLElement;
    await vi.waitFor(() => {
      expect(card.classList.contains('text-bg-success')).toBe(true);
    });

    return card;
  };

  it('should show no warning when the update deactivated no plugin', async () => {
    vi.mocked(startDatabaseUpdate).mockResolvedValue(streamOf({ success: 'Database successfully updated.' }));

    const card = await install();

    expect(startDatabaseUpdate).toHaveBeenCalledWith('csrf123');
    expect(card.querySelector('.alert-warning')).toBeNull();
  });

  it('should show the warning about deactivated plugins as text', async () => {
    const warning = 'These plugins were deactivated: <img src="x" onerror="alert(1)">Outdated';
    vi.mocked(startDatabaseUpdate).mockResolvedValue(
      streamOf({ success: 'Database successfully updated.', deactivatedPlugins: ['Outdated'], warning })
    );

    const card = await install();

    const alert = card.querySelector('.card-body > .alert.alert-warning') as HTMLElement | null;
    expect(alert).not.toBeNull();
    expect(alert?.getAttribute('role')).toBe('alert');
    expect(alert?.textContent).toBe(warning);
    expect(alert?.querySelector('img')).toBeNull();
  });
});
