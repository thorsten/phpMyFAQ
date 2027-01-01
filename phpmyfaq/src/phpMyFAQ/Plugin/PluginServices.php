<?php

/**
 * The services of the active plugins, built on demand.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use phpMyFAQ\Configuration;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The services plugins registered. A factory is plugin code: it runs only when its service is asked
 * for, at most once per successful build, with its output discarded. A factory that throws, returns
 * no object or depends on itself ends in a PluginException naming plugin and service, and nothing
 * half built is kept. An id that no plugin registered is looked up in the core container, so a
 * factory reaches core services through the same object; it cannot reach the services of another
 * plugin. This rule guards against mistakes; it is not a security boundary, because a factory is plugin
 * code and can reach the core container. The registrations are read when first needed, never while the
 * plugins are still loading.
 */
final class PluginServices implements ContainerInterface
{
    private const string ID_PREFIX = 'plugin.';

    /** @var array<string, Closure> */
    private array $factories = [];

    /** @var array<string, PluginManifest> service id => manifest of the plugin that registered it */
    private array $owners = [];

    /** @var array<string, string> lower case class name => service id */
    private array $idsByClass = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $building = [];

    private bool $indexed = false;

    private readonly LoggerInterface $logger;

    /**
     * @param array<string, PluginRegistrations>|Closure(): (array<string, PluginRegistrations>|null) $registrations
     *        a closure is called once the services are first needed; null means "not available yet"
     */
    public function __construct(
        private readonly array|Closure $registrations,
        private readonly ContainerInterface $core,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = new NonThrowingLogger($logger ?? new NullLogger());
    }

    /**
     * Safe at any point of a request: the active plugins are read only when a plugin service is
     * first asked for, and not while they are being loaded.
     */
    public static function fromConfiguration(Configuration $configuration, ContainerInterface $core): self
    {
        $registrations = static function () use ($configuration): ?array {
            try {
                if ($configuration->getPluginManager()->isLoading()) {
                    return null;
                }
            } catch (Throwable) {
                return [];
            }

            return PluginRoutes::registrationsOf($configuration);
        };

        try {
            $logger = $configuration->getLogger();
        } catch (Throwable) {
            $logger = null;
        }

        return new self($registrations, $core, $logger);
    }

    public function has(string $id): bool
    {
        if (!str_starts_with($id, self::ID_PREFIX)) {
            return $this->core->has($id);
        }

        $this->index();

        if (array_key_exists($id, $this->factories)) {
            return !$this->isForeign($id);
        }

        return $this->core->has($id);
    }

    /**
     * @throws PluginException when the factory of a plugin service cannot produce it
     */
    public function get(string $id): mixed
    {
        if (str_starts_with($id, self::ID_PREFIX)) {
            $this->index();
        }

        if (!array_key_exists($id, $this->factories)) {
            return $this->core->get($id);
        }

        $this->refuseForeignAccess($id);

        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (array_key_exists($id, $this->building)) {
            throw new PluginServiceFailed(sprintf(
                'The plugin service "%s" of plugin "%s" depends on itself (%s). Remove the circular dependency.',
                $id,
                $this->owners[$id]->name,
                implode(' > ', [...array_keys($this->building), $id]),
            ));
        }

        return $this->instances[$id] = $this->build($id);
    }

    /**
     * The service a plugin registered under the name of a class of its own namespace, for example
     * a controller with constructor arguments; null for every other class.
     *
     * @throws PluginException when the factory fails or builds an object of another class
     */
    public function forClass(string $class): ?object
    {
        $this->index();

        $id = $this->idsByClass[strtolower(ltrim($class, characters: '\\'))] ?? null;
        if ($id === null) {
            return null;
        }

        if (!$this->get($id) instanceof $class) {
            throw new PluginServiceFailed(sprintf(
                'The factory of the plugin service "%s" of plugin "%s" must return an instance of %s.',
                $id,
                $this->owners[$id]->name,
                $class,
            ));
        }

        return $this->instances[$id];
    }

    private function build(string $id): object
    {
        $plugin = $this->owners[$id]->name;
        $this->building[$id] = true;

        try {
            /** @var mixed $service */
            $service = PluginOutput::discard($plugin, $this->logger, fn(): mixed => $this->factories[$id]($this));
        } catch (PluginException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('Plugin "%s": the service "%s" could not be built: %s', $plugin, $id, $throwable->getMessage()),
                ['plugin' => $plugin, 'service' => $id, 'exception' => $throwable],
            );

            throw new PluginServiceFailed(
                sprintf(
                    'Plugin "%s": the factory of the service "%s" failed: %s',
                    $plugin,
                    $id,
                    $throwable->getMessage(),
                ),
                0,
                $throwable,
            );
        } finally {
            unset($this->building[$id]);
        }

        if (!is_object($service)) {
            throw new PluginServiceFailed(sprintf(
                'Plugin "%s": the factory of the service "%s" returned %s; it must return an object.',
                $plugin,
                $id,
                get_debug_type($service),
            ));
        }

        return $service;
    }

    /**
     * A factory runs for one plugin; the services of another plugin are not its to use.
     */
    private function refuseForeignAccess(string $id): void
    {
        if (!$this->isForeign($id)) {
            return;
        }

        $builder = (string) array_key_last($this->building);

        throw new PluginServiceFailed(sprintf(
            'Plugin "%s": the service "%s" belongs to plugin "%s" and cannot be used by the service "%s".',
            $this->owners[$builder]->name,
            $id,
            $this->owners[$id]->name,
            $builder,
        ));
    }

    /**
     * True while a factory runs and the service belongs to a plugin other than the factory's.
     */
    private function isForeign(string $id): bool
    {
        $builder = array_key_last($this->building);

        return $builder !== null && $this->owners[$builder]->name !== $this->owners[$id]->name;
    }

    private function index(): void
    {
        if ($this->indexed) {
            return;
        }

        $registrations = $this->registrations instanceof Closure ? ($this->registrations)() : $this->registrations;
        if ($registrations === null) {
            return;
        }

        $this->indexed = true;
        foreach ($registrations as $registration) {
            $manifest = $registration->manifest;
            $prefix = self::ID_PREFIX . $manifest->slug() . '.';

            foreach ($registration->services as $id => $factory) {
                if (!str_starts_with($id, $prefix)) {
                    continue;
                }

                $this->factories[$id] = $factory;
                $this->owners[$id] = $manifest;

                $class = ltrim(substr($id, strlen($prefix)), characters: '\\');
                if (str_starts_with(strtolower($class), strtolower($manifest->namespacePrefix()))) {
                    $this->idsByClass[strtolower($class)] = $id;
                }
            }
        }
    }
}
