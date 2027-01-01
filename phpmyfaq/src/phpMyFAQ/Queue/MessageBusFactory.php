<?php

/**
 * Queue message bus factory.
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
 * @since     2026-02-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use RuntimeException;

final readonly class MessageBusFactory
{
    public function __construct(
        private Configuration $configuration,
        private DatabaseTransport $databaseTransport,
    ) {
    }

    public function create(): DatabaseMessageBus
    {
        $transport = strtolower((string) ($this->configuration->get('queue.transport') ?? 'database'));

        return match ($transport) {
            'database' => new DatabaseMessageBus($this->databaseTransport),
            'redis', 'amqp' => throw new RuntimeException(sprintf(
                'Queue transport "%s" is not implemented yet.',
                $transport,
            )),
            default => throw new RuntimeException('Unsupported queue transport: ' . $transport),
        };
    }
}
