<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

/**
 * Finds every domain event class of the core by its file: phpmyfaq/src/phpMyFAQ/Event/<Domain>/<Class>.php.
 */
final class EventCatalogue
{
    /**
     * @return list<class-string<DomainEvent>>
     */
    public static function classes(): array
    {
        $classes = [];
        $files = glob(PMF_SRC_DIR . '/phpMyFAQ/Event/*/*.php');

        foreach ($files === false ? [] : $files as $file) {
            $class = 'phpMyFAQ\\Event\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, DomainEvent::class)) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }
}
