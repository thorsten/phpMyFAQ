/**
 * Response of the plugin management API
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

export type PluginTransition = 'install' | 'activate' | 'deactivate' | 'update' | 'uninstall';

export interface PluginResponse {
  success?: string;
  error?: string;
  detail?: string;
  /** What a refused transition left behind, when it changed the stored state anyway. */
  state?: string;
}
