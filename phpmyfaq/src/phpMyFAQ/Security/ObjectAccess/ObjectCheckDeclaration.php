<?php

/**
 * Declaration of the object actions a controller method asks for.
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
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use ReflectionMethod;
use UnitEnum;

/**
 * What a routed controller method says about the object actions it asks for, and whether a
 * request kept that promise.
 */
final readonly class ObjectCheckDeclaration
{
    /**
     * @param list<ObjectAction> $required asked on every successful request
     * @param list<ObjectAction> $optional asked on some requests
     */
    private function __construct(
        public string $controllerMethod,
        public array $required,
        public array $optional,
    ) {
    }

    /**
     * @param class-string $controllerClass
     */
    public static function ofControllerMethod(string $controllerClass, string $method): self
    {
        $reflection = new ReflectionMethod($controllerClass, $method);

        $required = [];
        foreach ($reflection->getAttributes(ChecksObject::class) as $attribute) {
            $required = [...$required, ...$attribute->newInstance()->actions];
        }

        $optional = [];
        foreach ($reflection->getAttributes(MayCheckObject::class) as $attribute) {
            $optional = [...$optional, ...$attribute->newInstance()->actions];
        }

        return new self($controllerClass . '::' . $method, $required, $optional);
    }

    public function isDeclared(): bool
    {
        return $this->required !== [] || $this->optional !== [];
    }

    /**
     * Null when the request asked for everything the method requires and for nothing it does
     * not declare; otherwise what is wrong and how to fix it.
     */
    public function violationOf(ObjectAccessLog $log): ?string
    {
        foreach ($this->required as $action) {
            if (!$log->hasAsked($action)) {
                return sprintf(
                    '%s declares #[ChecksObject(%s)] but answered without asking for it. '
                    . 'Call denyUnlessGranted() or isGranted() with this action.',
                    $this->controllerMethod,
                    self::nameOf($action),
                );
            }
        }

        foreach ($log->asked() as $action) {
            if (!in_array($action, [...$this->required, ...$this->optional], strict: true)) {
                return sprintf(
                    '%s asked for %s without declaring it. Add #[ChecksObject] or #[MayCheckObject] with this action.',
                    $this->controllerMethod,
                    self::nameOf($action),
                );
            }
        }

        return null;
    }

    private static function nameOf(ObjectAction $action): string
    {
        $class = new \ReflectionClass($action)->getShortName();

        return $class . '::' . ($action instanceof UnitEnum ? $action->name : '?');
    }
}
