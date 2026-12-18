<?php

declare(strict_types=1);

namespace phpMyFAQ\Translation;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Guards against removing a translation that a template or a class still asks for: the page then shows
 * an empty label instead of failing.
 */
#[CoversNothing]
final class UsedTranslationKeysTest extends TestCase
{
    private const string KEY = '([\'"])([A-Za-z0-9_.:-]+)\1';

    /**
     * Keys the PHP code asks for that English never had. They predate this test; do not add to this list.
     */
    private const array KNOWN_MISSING_IN_PHP = ['errSaveEntries', 'errSaveComment', 'err_NotAuth'];

    public function testEveryTranslationATemplateAsksForExistsInEnglish(): void
    {
        // A key with a default() fallback may be missing on purpose
        $missing = $this->missingKeys(
            PMF_ROOT_DIR . '/assets/templates',
            'twig',
            '/' . self::KEY . '\s*\|\s*translate\b(?!\s*\|\s*default\()/',
        );

        $this->assertSame([], $missing, 'Templates use translations that language_en.php does not define.');
    }

    public function testEveryTranslationAClassAsksForExistsInEnglish(): void
    {
        $missing = $this->missingKeys(
            PMF_ROOT_DIR . '/src/phpMyFAQ',
            'php',
            '/Translation::(?:get|getString)\(\s*(?:key:\s*)?' . self::KEY . '\s*[,)]/',
        );

        $this->assertSame(
            [],
            array_values(array_diff($missing, self::KNOWN_MISSING_IN_PHP)),
            'Classes use translations that language_en.php does not define.',
        );
    }

    /**
     * @return list<string> the keys found by $pattern in the files below $directory that English does not define
     */
    private function missingKeys(string $directory, string $extension, string $pattern): array
    {
        $translations = $this->englishTranslations();
        $missing = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            if ($file->getExtension() !== $extension) {
                continue;
            }

            preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[2] as $key) {
                if (!array_key_exists($key, $translations)) {
                    $missing[$key] = true;
                }
            }
        }

        $missing = array_keys($missing);
        sort($missing);

        return $missing;
    }

    /**
     * @return array<string, mixed>
     */
    private function englishTranslations(): array
    {
        $PMF_LANG = [];
        $LANG_CONF = [];
        require PMF_ROOT_DIR . '/translations/language_en.php';

        return $PMF_LANG + $LANG_CONF;
    }
}
