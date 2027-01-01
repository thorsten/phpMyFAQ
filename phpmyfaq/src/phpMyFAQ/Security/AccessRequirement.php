<?php

/**
 * Access requirement of a routed controller method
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

namespace phpMyFAQ\Security;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Security\Attribute\AccessAttribute;
use phpMyFAQ\Security\Attribute\CredentialAttribute;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;

/**
 * What a routed controller method demands from a request: optionally an API credential, and
 * always a statement about the acting user.
 */
final readonly class AccessRequirement
{
    /**
     * @param list<PermissionType|PluginPermission> $rights
     */
    private function __construct(
        public AccessMode $mode,
        public array $rights,
        public ?CredentialAttribute $credential,
    ) {
    }

    /**
     * Reads the declaration of a controller method. An attribute on the method replaces one of
     * the same family on the class. Attributes of a parent class do not apply.
     *
     * @param class-string $controllerClass
     * @throws InvalidAccessDeclaration if no access attribute is declared, a family is declared twice, or an attribute has invalid arguments
     */
    public static function ofControllerMethod(string $controllerClass, string $method): self
    {
        $controllerMethod = $controllerClass . '::' . $method;

        try {
            $levels = [new ReflectionMethod($controllerClass, $method), new ReflectionClass($controllerClass)];
        } catch (ReflectionException) {
            throw InvalidAccessDeclaration::missing($controllerMethod);
        }

        $access = self::declared($levels, AccessAttribute::class, $controllerMethod);
        if (!$access instanceof AccessAttribute) {
            throw InvalidAccessDeclaration::missing($controllerMethod);
        }

        return new self(
            $access->mode(),
            $access->rights(),
            self::declared($levels, CredentialAttribute::class, $controllerMethod),
        );
    }

    /**
     * @template T of object
     * @param list<ReflectionMethod|ReflectionClass<object>> $levels most specific first
     * @param class-string<T> $family
     * @return T|null
     * @throws InvalidAccessDeclaration
     */
    private static function declared(array $levels, string $family, string $controllerMethod): ?object
    {
        foreach ($levels as $level) {
            $attributes = $level->getAttributes($family, ReflectionAttribute::IS_INSTANCEOF);
            if (count($attributes) > 1) {
                throw InvalidAccessDeclaration::ambiguous($controllerMethod, array_map(
                    static fn(ReflectionAttribute $attribute): string => $attribute->getName(),
                    $attributes,
                ));
            }

            if ($attributes !== []) {
                try {
                    return $attributes[0]->newInstance();
                } catch (Throwable $throwable) {
                    throw InvalidAccessDeclaration::invalid($controllerMethod, $throwable);
                }
            }
        }

        return null;
    }
}
