<?php

declare(strict_types=1);

namespace phpMyFAQ\Twig\Extensions;

use phpMyFAQ\Plugin\TemplateExtensionPoint;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Extension\AttributeExtension;
use Twig\Loader\ArrayLoader;

#[CoversClass(PluginTwigExtension::class)]
#[UsesNamespace('phpMyFAQ')]
final class ExtensionPointTemplatesTest extends TestCase
{
    use TestDatabaseTrait;

    private const string EXPRESSION = '/\{\{ phpMyFAQPlugin\(.*?\) \| raw \}\}/';

    private const array TEMPLATES = [
        'default/index.twig',
        'default/faq.twig',
        'admin/dashboard.twig',
    ];

    /**
     * @return list<array{string, string}> template, line (with its line break)
     */
    private function linesWithAnExtensionPoint(): array
    {
        $lines = [];
        foreach (self::TEMPLATES as $template) {
            $source = (string) file_get_contents(PMF_ROOT_DIR . '/assets/templates/' . $template);
            foreach (preg_split('/(?<=\n)/', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                if (str_contains($line, 'phpMyFAQPlugin(')) {
                    $lines[] = [$template, $line];
                }
            }
        }

        return $lines;
    }

    public function testEveryExtensionPointIsInTheTemplatesExactlyOnce(): void
    {
        $found = [];
        foreach ($this->linesWithAnExtensionPoint() as [, $line]) {
            preg_match_all("/phpMyFAQPlugin\\('([a-z_.]+)'/", $line, $matches);
            array_push($found, ...$matches[1]);
        }

        $expected = array_map(static fn(TemplateExtensionPoint $point): string => $point->value, TemplateExtensionPoint::cases());
        sort($found);
        sort($expected);
        $this->assertSame($expected, $found);
    }

    public function testAnExtensionPointNeverStandsOnALineOfItsOwn(): void
    {
        foreach ($this->linesWithAnExtensionPoint() as [$template, $line]) {
            $rest = trim((string) preg_replace(self::EXPRESSION, '', $line));

            $this->assertNotSame('', $rest, sprintf('An extension point of %s stands alone on its line.', $template));
        }
    }

    public function testWithoutPluginsEachLineRendersAsItDidBeforeTheExtensionPointWasAdded(): void
    {
        $this->createTestConfiguration();
        $twig = new Environment(new ArrayLoader(), ['autoescape' => false]);
        $twig->addExtension(new AttributeExtension(PluginTwigExtension::class));
        $variables = ['id' => 7, 'lang' => 'en', 'question' => 'Q?', 'answer' => '<p>A</p>'];

        foreach ($this->linesWithAnExtensionPoint() as [$template, $line]) {
            $withoutPoint = (string) preg_replace(self::EXPRESSION, '', $line);

            $this->assertSame(
                $twig->createTemplate($withoutPoint)->render($variables),
                $twig->createTemplate($line)->render($variables),
                sprintf('A line of %s changes the page when no plugin is active.', $template),
            );
        }
    }
}
