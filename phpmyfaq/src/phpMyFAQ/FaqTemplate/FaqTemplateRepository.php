<?php

/**
 * Stores the FAQ templates.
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\FaqTemplate;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;

final readonly class FaqTemplateRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * @return list<FaqTemplate> sorted by name
     */
    public function fetchAll(): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT id, name, content FROM %s ORDER BY name ASC', $this->table()));
        if ($result === false) {
            return [];
        }

        $templates = [];
        foreach ($db->fetchAll($result) ?? [] as $row) {
            $templates[] = new FaqTemplate((int) $row->id, (string) $row->name, (string) $row->content);
        }

        return $templates;
    }

    /**
     * @return FaqTemplate|null null only when no template has this id
     * @throws Exception when the template cannot be looked up: that says nothing about whether it exists
     */
    public function fetch(int $id): ?FaqTemplate
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT id, name, content FROM %s WHERE id = %d', $this->table(), $id));
        if ($result === false) {
            throw new Exception(sprintf('The FAQ template %d could not be read: %s', $id, $db->error()));
        }

        $row = $db->fetchObject($result);
        if (!is_object($row)) {
            return null;
        }

        return new FaqTemplate((int) $row->id, (string) $row->name, (string) $row->content);
    }

    /**
     * @return FaqTemplate|null the stored template with its id, null when it could not be stored
     */
    public function add(FaqTemplate $template): ?FaqTemplate
    {
        $db = $this->configuration->getDb();
        $id = $db->nextId($this->table(), column: 'id');
        $stored = $db->query(sprintf(
            "INSERT INTO %s (id, name, content) VALUES (%d, '%s', '%s')",
            $this->table(),
            $id,
            $db->escape($template->name),
            $db->escape($template->content),
        ));

        return $stored === false ? null : new FaqTemplate($id, $template->name, $template->content);
    }

    public function update(FaqTemplate $template): bool
    {
        $db = $this->configuration->getDb();

        return (bool) $db->query(sprintf(
            "UPDATE %s SET name = '%s', content = '%s' WHERE id = %d",
            $this->table(),
            $db->escape($template->name),
            $db->escape($template->content),
            $template->id,
        ));
    }

    public function delete(int $id): bool
    {
        return (bool) $this->configuration
            ->getDb()
            ->query(sprintf('DELETE FROM %s WHERE id = %d', $this->table(), $id));
    }

    private function table(): string
    {
        return Database::getTablePrefix() . 'faqtemplates';
    }
}
