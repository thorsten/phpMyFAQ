<?php

/**
 * The userdata class provides methods to manage user information.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Lars Tiedemann <php@larstiedemann.de>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-09-18
 */

declare(strict_types=1);

namespace phpMyFAQ\User;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use Symfony\Component\HttpFoundation\Request;

/**
 * UserData.
 *
 * @package   phpMyFAQ
 * @author    Lars Tiedemann <php@larstiedemann.de>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-09-18
 */
class UserData
{
    /**
     * Columns that link an account to an external identity provider. They only exist
     * on upgraded schemas, so reads of them degrade to an empty string instead of false.
     */
    private const array IDENTITY_LINK_FIELDS = ['keycloak_sub', 'entra_oid', 'oidc_sub', 'oidc_iss'];

    /**
     * associative array containing user data.
     *
     * @var array<array-key, mixed>
     */
    private array $data = [];

    /**
     * User-ID.
     */
    private int $userId = 0;

    /**
     * Constructor.
     */
    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    /**
     * Returns the field $field of the user data. If $field is an
     * array, an associative array will be returned.
     *
     * @param mixed $field Field(s)
     */
    public function get(mixed $field): mixed
    {
        $singleReturn = !is_array($field);
        $fields = is_array($field)
            ? implode(', ', array_map(static fn(mixed $column): string => (string) $column, $field))
            : (string) $field;

        $select = sprintf(
            'SELECT %s FROM %sfaquserdata WHERE user_id = %d',
            $fields,
            Database::getTablePrefix(),
            $this->userId,
        );

        try {
            $res = $this->configuration->getDb()->query($select);
        } catch (\Throwable) {
            $res = false;
        }

        if ($res === false) {
            if ($singleReturn && in_array($field, self::IDENTITY_LINK_FIELDS, strict: true)) {
                return '';
            }

            return false;
        }

        if ($this->configuration->getDb()->numRows($res) !== 1) {
            return false;
        }

        $array = $this->configuration->getDb()->fetchArray($res);
        if (!is_array($array)) {
            return false;
        }

        // Decode HTML entities in display_name for backward compatibility
        if (array_key_exists('display_name', $array) && is_string($array['display_name'])) {
            $array['display_name'] = html_entity_decode(
                $array['display_name'],
                ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE,
                encoding: 'UTF-8',
            );
        }

        if ($singleReturn && $field !== '*') {
            return match ($field) {
                'display_name', 'email', 'keycloak_sub', 'entra_oid', 'oidc_sub', 'oidc_iss', 'secret' => (string) (
                    $array[$field] ?? ''
                ),
                default => $array[$field] ?? null,
            };
        }

        return $array;
    }

    /**
     * Returns the first result of the given key.
     */
    public function fetch(string $key, string $value): ?string
    {
        $select = sprintf(
            "SELECT %s FROM %sfaquserdata WHERE %s = '%s'",
            $key,
            Database::getTablePrefix(),
            $key,
            $this->configuration->getDb()->escape($value),
        );

        $res = $this->configuration->getDb()->query($select);

        if (0 === $this->configuration->getDb()->numRows($res)) {
            return null;
        }

        $row = $this->configuration->getDb()->fetchObject($res);

        /* @mago-expect analysis:mixed-return-statement - user data fields are heterogeneous by design */
        return $row instanceof \stdClass ? get_object_vars($row)[$key] ?? null : null;
    }

    /**
     * Returns the data of the given key.
     *
     * @return array<array-key, mixed>
     */
    public function fetchAll(string $key, string $value): array
    {
        return $this->fetchWhere([$key => $value]);
    }

    /**
     * Returns the data of the account linked to the given OpenID Connect identity.
     * A subject is only unique per issuer, so both columns take part in the lookup.
     *
     * @return array<array-key, mixed>
     */
    public function fetchByOidcIdentity(string $issuer, string $subject): array
    {
        return $this->fetchWhere(['oidc_iss' => $issuer, 'oidc_sub' => $subject]);
    }

    /**
     * @param array<string, string> $criteria column => value, all of them must match
     * @return array<array-key, mixed>
     */
    private function fetchWhere(array $criteria): array
    {
        // The keys are column names chosen by internal callers, never user input; only
        // the values are bound as parameters.
        $where = implode(' AND ', array_map(
            static fn(string $column): string => $column . ' = ?',
            array_keys($criteria),
        ));
        $values = array_values($criteria);

        $select = sprintf('SELECT
                user_id, last_modified, display_name, email, keycloak_sub, entra_oid, oidc_sub, oidc_iss, is_visible,
                twofactor_enabled, secret
            FROM %sfaquserdata WHERE %s', Database::getTablePrefix(), $where);

        try {
            $res = $this->configuration->getDb()->queryPrepared($select, $values);
        } catch (\Throwable) {
            $res = false;
        }

        if ($res === false) {
            // A legacy schema without the identity link columns cannot hold a link, so a
            // lookup by one of them has nothing to find; other keys fall back to the old columns.
            if (array_intersect(array_keys($criteria), self::IDENTITY_LINK_FIELDS) !== []) {
                return ['user_id' => -1];
            }

            $select = sprintf('SELECT
                    user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret
                FROM %sfaquserdata WHERE %s', Database::getTablePrefix(), $where);
            $res = $this->configuration->getDb()->queryPrepared($select, $values);
        }

        if ($this->configuration->getDb()->numRows($res) !== 1) {
            return ['user_id' => -1];
        }

        $row = $this->configuration->getDb()->fetchArray($res);
        $this->data = is_array($row) ? $row : [];
        $this->data['keycloak_sub'] ??= '';
        $this->data['entra_oid'] ??= '';
        $this->data['oidc_sub'] ??= '';
        $this->data['oidc_iss'] ??= '';

        return $this->data;
    }

    /**
     * Sets the user data given by $field and $value. If $field
     * and $value are arrays, all fields with the corresponding
     * values are updated. Changes are being stored in the database.
     *
     * @param mixed $field Field(s)
     * @param mixed $value Value(s)
     */
    public function set(mixed $field, mixed $value = null): bool
    {
        // check input
        if (!is_array($field)) {
            $field = [$field];
        }

        if (!is_array($value)) {
            $value = [$value];
        }

        if (count($field) !== count($value)) {
            return false;
        }

        // update data
        $num = count($field);
        for ($i = 0; $i < $num; ++$i) {
            $this->data[(string) $field[$i]] = $value[$i];
        }

        return $this->save();
    }

    /**
     * Loads the user-data from the database and returns an
     * associative array with the fields and values.
     *
     * @param int $userId User ID
     */
    public function load(int $userId): bool
    {
        if ($userId <= 0 && $userId !== -1) {
            return false;
        }

        $this->userId = $userId;
        $select = sprintf('
            SELECT
                last_modified, 
                display_name, 
                email,
                keycloak_sub,
                entra_oid,
                oidc_sub,
                oidc_iss,
                is_visible,
                twofactor_enabled, 
                secret
            FROM
                %sfaquserdata
            WHERE
                user_id = %d', Database::getTablePrefix(), $this->userId);

        try {
            $res = $this->configuration->getDb()->query($select);
        } catch (\Throwable) {
            $res = false;
        }

        if ($res === false) {
            $select = sprintf('
            SELECT
                last_modified, 
                display_name, 
                email,
                is_visible,
                twofactor_enabled, 
                secret
            FROM
                %sfaquserdata
            WHERE
                user_id = %d', Database::getTablePrefix(), $this->userId);
            $res = $this->configuration->getDb()->query($select);
        }

        if ($this->configuration->getDb()->numRows($res) !== 1) {
            return false;
        }

        $row = $this->configuration->getDb()->fetchArray($res);
        $this->data = is_array($row) ? $row : [];
        $this->data['keycloak_sub'] ??= '';
        $this->data['entra_oid'] ??= '';
        $this->data['oidc_sub'] ??= '';
        $this->data['oidc_iss'] ??= '';

        return true;
    }

    /**
     * Saves the current user-data into the database.
     * Returns true on success, otherwise false.
     */
    public function save(): bool
    {
        $keycloakSubValue = $this->identityLinkValue('keycloak_sub');
        $entraOidValue = $this->identityLinkValue('entra_oid');
        $oidcSubValue = $this->identityLinkValue('oidc_sub');
        $oidcIssValue = $this->identityLinkValue('oidc_iss');

        $update = sprintf(
            "
            UPDATE
                %sfaquserdata
            SET
                last_modified = '%s',
                display_name = '%s',
                email = '%s',
                keycloak_sub = %s,
                entra_oid = %s,
                oidc_sub = %s,
                oidc_iss = %s,
                is_visible = %d,
                twofactor_enabled = %d,
                secret = '%s'
            WHERE
                user_id = %d",
            Database::getTablePrefix(),
            date(format: 'YmdHis', timestamp: (int) Request::createFromGlobals()->server->get('REQUEST_TIME')),
            $this->configuration->getDb()->escape((string) ($this->data['display_name'] ?? '')),
            $this->configuration->getDb()->escape((string) ($this->data['email'] ?? '')),
            $keycloakSubValue,
            $entraOidValue,
            $oidcSubValue,
            $oidcIssValue,
            (int) ($this->data['is_visible'] ?? 0),
            (int) ($this->data['twofactor_enabled'] ?? 0),
            $this->configuration->getDb()->escape((string) ($this->data['secret'] ?? '')),
            $this->userId,
        );

        try {
            $res = $this->configuration->getDb()->query($update);
        } catch (\Throwable) {
            $res = false;
        }

        if ($res === false) {
            // Only bail out if the user actually has an identity provider link to
            // persist. An empty placeholder must not block the fallback UPDATE
            // for schemas that lack the keycloak_sub, entra_oid, oidc_sub or oidc_iss column.
            if (
                $keycloakSubValue !== 'NULL'
                || $entraOidValue !== 'NULL'
                || $oidcSubValue !== 'NULL'
                || $oidcIssValue !== 'NULL'
            ) {
                return false;
            }

            $update = sprintf(
                "
            UPDATE
                %sfaquserdata
            SET
                last_modified = '%s',
                display_name = '%s',
                email = '%s',
                is_visible = %d,
                twofactor_enabled = %d,
                secret = '%s'
            WHERE
                user_id = %d",
                Database::getTablePrefix(),
                date(format: 'YmdHis', timestamp: (int) Request::createFromGlobals()->server->get('REQUEST_TIME')),
                $this->configuration->getDb()->escape((string) ($this->data['display_name'] ?? '')),
                $this->configuration->getDb()->escape((string) ($this->data['email'] ?? '')),
                (int) ($this->data['is_visible'] ?? 0),
                (int) ($this->data['twofactor_enabled'] ?? 0),
                $this->configuration->getDb()->escape((string) ($this->data['secret'] ?? '')),
                $this->userId,
            );

            $res = $this->configuration->getDb()->query($update);
        }

        $saved = (bool) $res;
        new UserEvents($this->configuration)->updated($saved, $this->userId);

        return $saved;
    }

    /**
     * Returns the SQL literal for an identity provider link column: the escaped,
     * quoted identifier, or NULL when the account is not linked.
     */
    private function identityLinkValue(string $field): string
    {
        $raw = $this->data[$field] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return 'NULL';
        }

        return "'" . $this->configuration->getDb()->escape($raw) . "'";
    }

    /**
     * Adds a new user entry for user-data in the database.
     * Returns true on success, otherwise false.
     *
     * @param int $userId User ID
     */
    public function add(int $userId): bool
    {
        if ($userId <= 0 && $userId !== -1) {
            return false;
        }

        $this->userId = $userId;
        $insert = sprintf(
            "
            INSERT INTO
                %sfaquserdata
            (user_id, last_modified, is_visible, twofactor_enabled, secret)
                VALUES
            (%d, '%s', 1, 0, '')",
            Database::getTablePrefix(),
            $this->userId,
            date(format: 'YmdHis', timestamp: (int) Request::createFromGlobals()->server->get('REQUEST_TIME')),
        );

        $res = $this->configuration->getDb()->query($insert);
        return (bool) $res;
    }

    /**
     * Deletes the user-data entry for the given user-ID $userId.
     * Returns true on success, otherwise false.
     *
     * @param int $userId User ID
     */
    public function delete(int $userId): bool
    {
        if ($userId <= 0 && $userId !== -1) {
            return false;
        }

        $this->userId = $userId;
        $delete = sprintf('DELETE FROM %sfaquserdata WHERE user_id = %d', Database::getTablePrefix(), $this->userId);

        $res = $this->configuration->getDb()->query($delete);
        if (!$res) {
            return false;
        }

        $this->data = [];

        return true;
    }

    /**
     * Checks if an email address already exists in the user data table.
     * Returns true if the email exists, false otherwise.
     *
     * @param string $email Email address to check
     */
    public function emailExists(string $email): bool
    {
        if ($email === '' || $email === '0') {
            return false;
        }

        $select = sprintf(
            "SELECT user_id FROM %sfaquserdata WHERE email = '%s'",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($email),
        );

        $res = $this->configuration->getDb()->query($select);
        return $this->configuration->getDb()->numRows($res) > 0;
    }
}
