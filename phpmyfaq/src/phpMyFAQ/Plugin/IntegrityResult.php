<?php

/**
 * The result of comparing a plugin's files with its manifest.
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

/**
 * Every violation refuses an install, an activation or an update. Only the loader of a request
 * tells the kinds apart: a file that is merely unavailable counts as a load failure, a tampered
 * one switches the plugin off at once.
 */
final readonly class IntegrityResult
{
    /**
     * @param list<IntegrityViolation> $violations
     */
    private function __construct(
        private array $violations,
    ) {
    }

    public static function intact(): self
    {
        return new self([]);
    }

    /**
     * Violations without a kind count as tampering.
     */
    public static function violated(string ...$violations): self
    {
        return new self(array_values(array_map(IntegrityViolation::tampered(...), $violations)));
    }

    public static function of(IntegrityViolation ...$violations): self
    {
        return new self(array_values($violations));
    }

    public function passed(): bool
    {
        return $this->violations === [];
    }

    /**
     * @return list<string>
     */
    public function violations(): array
    {
        return array_map(
            static fn(IntegrityViolation $violation): string => $violation->description,
            $this->violations,
        );
    }

    /**
     * @return list<string> the descriptions of the violations of one kind
     */
    public function violationsOf(IntegrityViolationKind $kind): array
    {
        return array_values(array_map(
            static fn(IntegrityViolation $violation): string => $violation->description,
            array_filter(
                $this->violations,
                static fn(IntegrityViolation $violation): bool => $violation->kind === $kind,
            ),
        ));
    }

    /**
     * The violations joined by semicolons, without their full stops, for the end of a sentence.
     */
    public function describe(): string
    {
        return implode('; ', array_map(static fn(string $violation): string => rtrim(
            $violation,
            characters: '.',
        ), $this->violations()));
    }

    /**
     * True when the check failed only because files are missing or cannot be read.
     */
    public function onlyFilesUnavailable(): bool
    {
        return (
            $this->violations !== []
            && array_all(
                $this->violations,
                static fn(IntegrityViolation $violation): bool => (
                    $violation->kind === IntegrityViolationKind::Unavailable
                ),
            )
        );
    }
}
