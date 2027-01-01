<?php

/**
 * Renames an API scope in the stored API keys and OAuth2 scopes.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Operations;

use JsonException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Database;
use stdClass;
use Throwable;

/**
 * Renames a scope in faqapi_keys (a JSON list of scope names) and in faqoauth_scopes.
 *
 * The access tokens and authorization codes of OAuth2 (faqoauth_access_tokens, faqoauth_auth_codes) are
 * short-lived and are left alone. A table that does not exist is nothing to do. Running the operation
 * again changes nothing: a key without the old scope and a missing old scope row are skipped.
 */
final readonly class ScopeRenameOperation implements OperationInterface
{
    public function __construct(
        private Configuration $configuration,
        private string $oldScope,
        private string $newScope,
    ) {
    }

    public function getType(): string
    {
        return 'scope_rename';
    }

    public function getDescription(): string
    {
        return sprintf('Rename API scope: %s -> %s', $this->oldScope, $this->newScope);
    }

    public function execute(): bool
    {
        $apiKeys = $this->renameInApiKeys();
        $oauthScopes = $this->renameInOAuthScopes();

        return $apiKeys && $oauthScopes;
    }

    public function toArray(): array
    {
        return [
            'type' => $this->getType(),
            'description' => $this->getDescription(),
            'oldScope' => $this->oldScope,
            'newScope' => $this->newScope,
        ];
    }

    private function renameInApiKeys(): bool
    {
        $db = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        try {
            $rows = $db->fetchAll($db->query(sprintf('SELECT id, scopes FROM %sfaqapi_keys', $prefix))) ?? [];
        } catch (Throwable) {
            return true;
        }

        foreach ($rows as $row) {
            $scopes = $this->decode($row);
            if ($scopes === null || !in_array($this->oldScope, $scopes, strict: true)) {
                continue;
            }

            $renamed = array_values(array_unique(array_map(fn(string $scope): string => $scope === $this->oldScope
                ? $this->newScope
                : $scope, $scopes)));

            $updated = $db->query(sprintf(
                "UPDATE %sfaqapi_keys SET scopes = '%s' WHERE id = %d",
                $prefix,
                $db->escape((string) json_encode($renamed)),
                (int) $row->id,
            ));
            if ($updated === false) {
                $this->configuration->getLogger()->error(sprintf('API key %d could not be updated.', (int) $row->id));

                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>|null the scopes of a key, null when the column holds no list
     */
    private function decode(stdClass $row): ?array
    {
        if (!is_string($row->scopes ?? null)) {
            return null;
        }

        try {
            $scopes = Json::decodeAssoc($row->scopes);
        } catch (JsonException) {
            return null;
        }

        if ($scopes === null) {
            return null;
        }

        return array_values(array_filter($scopes, is_string(...)));
    }

    private function renameInOAuthScopes(): bool
    {
        $db = $this->configuration->getDb();
        $table = Database::getTablePrefix() . 'faqoauth_scopes';

        try {
            $oldRow = $db->fetchObject($db->query(sprintf(
                "SELECT scope_id FROM %s WHERE scope_id = '%s'",
                $table,
                $db->escape($this->oldScope),
            )));
            if (!$oldRow instanceof stdClass) {
                return true;
            }

            $newRow = $db->fetchObject($db->query(sprintf(
                "SELECT scope_id FROM %s WHERE scope_id = '%s'",
                $table,
                $db->escape($this->newScope),
            )));

            $query = $newRow instanceof stdClass
                ? sprintf("DELETE FROM %s WHERE scope_id = '%s'", $table, $db->escape($this->oldScope))
                : sprintf(
                    "UPDATE %s SET scope_id = '%s' WHERE scope_id = '%s'",
                    $table,
                    $db->escape($this->newScope),
                    $db->escape($this->oldScope),
                );

            return $db->query($query) !== false;
        } catch (Throwable) {
            return true;
        }
    }
}
