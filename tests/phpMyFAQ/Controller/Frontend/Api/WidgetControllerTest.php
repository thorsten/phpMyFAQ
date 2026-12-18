<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Language;
use phpMyFAQ\Search;
use phpMyFAQ\Strings;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\Visits;
use phpMyFAQ\Widget\WidgetContentReader;
use phpMyFAQ\Widget\WidgetFaq;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(WidgetController::class)]
#[UsesNamespace('phpMyFAQ')]
final class WidgetControllerTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->configuration = $this->createTestConfiguration();
        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);
    }

    private function faq(int $id = 7): WidgetFaq
    {
        return new WidgetFaq(
            id: $id,
            language: 'en',
            question: 'How do I reset my password?',
            answer: '<p>Use the form.</p>',
            excerpt: 'Use the form.',
            url: 'https://faq.example.com/content/1/' . $id . '/en/how-do-i-reset-my-password.html',
            categoryIds: [1],
        );
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), associative: true, flags: JSON_THROW_ON_ERROR);
    }

    public function testBootstrapReturnsLanguageFaqUrlAndEveryLabel(): void
    {
        $controller = new WidgetController(
            $this->createStub(WidgetContentReader::class),
            $this->createStub(Visits::class),
            $this->createStub(Search::class),
        );

        $response = $controller->bootstrap(new Request(['lang' => 'en']));
        $data = $this->decode($response);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('en', $data['language']);
        $this->assertSame($this->configuration->getDefaultUrl(), $data['faqUrl']);
        $this->assertSame(
            [
                'open', 'close', 'title', 'searchLabel', 'startHeading', 'resultsHeading', 'resultsCount',
                'noResults', 'loading', 'error', 'notAvailable', 'back', 'openInFaq', 'visitFaq', 'suggestions',
            ],
            array_keys($data['labels']),
        );
        foreach ($data['labels'] as $key => $label) {
            $this->assertNotSame('', $label, $key);
        }
    }

    public function testAnUnsupportedLanguageFallsBackToTheDefaultLanguage(): void
    {
        $controller = new WidgetController(
            $this->createStub(WidgetContentReader::class),
            $this->createStub(Visits::class),
            $this->createStub(Search::class),
        );

        foreach (['xx', '', '../../etc/passwd', 'en<script>'] as $lang) {
            $data = $this->decode($controller->bootstrap(new Request(['lang' => $lang])));
            $this->assertSame($this->configuration->getDefaultLanguage(), $data['language'], $lang);
        }
    }

    public function testARegionalLanguageIsKeptWhenSupportedAndFallsBackToItsBaseLanguage(): void
    {
        $controller = new WidgetController(
            $this->createStub(WidgetContentReader::class),
            $this->createStub(Visits::class),
            $this->createStub(Search::class),
        );

        $expected = [
            'pt_br' => 'pt_br',
            'PT_BR' => 'pt_br',
            'de_de' => 'de',
            'xx_yy' => $this->configuration->getDefaultLanguage(),
        ];
        foreach ($expected as $lang => $language) {
            $data = $this->decode($controller->bootstrap(new Request(['lang' => $lang])));
            $this->assertSame($language, $data['language'], $lang);
        }

        $this->assertSame('en', Language::$language);
        $this->assertSame('en', Translation::getInstance()->getCurrentLanguage());
    }

    public function testTheRequestLanguageDoesNotOutliveTheRequest(): void
    {
        $controller = new WidgetController(
            $this->createStub(WidgetContentReader::class),
            $this->createStub(Visits::class),
            $this->createStub(Search::class),
        );

        $controller->bootstrap(new Request(['lang' => 'de']));

        $this->assertSame('en', Language::$language);
        $this->assertSame('en', Translation::getInstance()->getCurrentLanguage());
    }

    public function testStartListPassesTheContextAndShapesTheFaqs(): void
    {
        $content = $this->createMock(WidgetContentReader::class);
        $content
            ->expects($this->once())
            ->method('startList')
            ->with([1, 2], ['billing', 'returns'], 'invoice')
            ->willReturn([$this->faq()]);

        $controller = new WidgetController($content, $this->createStub(Visits::class), $this->createStub(Search::class));
        $response = $controller->startList(new Request([
            'categories' => '1, 2,abc,-4,2',
            'tags' => ' billing ,returns,,',
            'q' => ' invoice ',
        ]));

        $this->assertSame(
            [
                'faqs' => [[
                    'id' => 7,
                    'language' => 'en',
                    'question' => 'How do I reset my password?',
                    'excerpt' => 'Use the form.',
                    'url' => 'https://faq.example.com/content/1/7/en/how-do-i-reset-my-password.html',
                ]],
            ],
            $this->decode($response),
        );
    }

    public function testSearchReturnsHitsAndDoesNotLogTheTerm(): void
    {
        $content = $this->createStub(WidgetContentReader::class);
        $content->method('search')->willReturn([$this->faq()]);
        $search = $this->createMock(Search::class);
        $search->expects($this->never())->method('logSearchTerm');

        $controller = new WidgetController($content, $this->createStub(Visits::class), $search);
        $data = $this->decode($controller->search(new Request(['q' => 'password'])));

        $this->assertCount(1, $data['faqs']);
        $this->assertArrayNotHasKey('answer', $data['faqs'][0]);
    }

    public function testShowReturnsTheFaqAndCountsOneView(): void
    {
        $content = $this->createStub(WidgetContentReader::class);
        $content->method('faq')->willReturn($this->faq(7));
        $visits = $this->createMock(Visits::class);
        $visits->expects($this->once())->method('logViews')->with(7);

        $controller = new WidgetController($content, $visits, $this->createStub(Search::class));
        $response = $controller->show(new Request(), 7);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(
            [
                'id' => 7,
                'language' => 'en',
                'question' => 'How do I reset my password?',
                'answer' => '<p>Use the form.</p>',
                'url' => 'https://faq.example.com/content/1/7/en/how-do-i-reset-my-password.html',
            ],
            $this->decode($response),
        );
    }

    public function testShowAnswersNotFoundAndCountsNothingForAnUnreadableFaq(): void
    {
        $content = $this->createStub(WidgetContentReader::class);
        $content->method('faq')->willReturn(null);
        $visits = $this->createMock(Visits::class);
        $visits->expects($this->never())->method('logViews');

        $controller = new WidgetController($content, $visits, $this->createStub(Search::class));
        $response = $controller->show(new Request(), 811);

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        $this->assertSame(['error' => Translation::getString('msgWidgetNotAvailable')], $this->decode($response));
    }

    public function testLogSearchStoresACommittedTerm(): void
    {
        $search = $this->createMock(Search::class);
        $search->expects($this->once())->method('logSearchTerm')->with('reset password');

        $controller = new WidgetController($this->createStub(WidgetContentReader::class), $this->createStub(Visits::class), $search);
        $response = $controller->logSearch(new Request(request: ['term' => '  reset password ', 'lang' => 'en']));

        $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    public function testLogSearchIgnoresShortTermsAndCutsLongOnes(): void
    {
        $search = $this->createMock(Search::class);
        $search->expects($this->once())->method('logSearchTerm')->with(str_repeat('a', 255));

        $controller = new WidgetController($this->createStub(WidgetContentReader::class), $this->createStub(Visits::class), $search);

        $this->assertSame(
            Response::HTTP_NO_CONTENT,
            $controller->logSearch(new Request(request: ['term' => 'ab']))->getStatusCode(),
        );
        $this->assertSame(
            Response::HTTP_NO_CONTENT,
            $controller->logSearch(new Request(request: ['term' => str_repeat('a', 400)]))->getStatusCode(),
        );
    }
}
