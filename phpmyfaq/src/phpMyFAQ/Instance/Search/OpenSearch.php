<?php

/**
 * phpMyFAQ OpenSearch instance class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-11-20
 */

declare(strict_types=1);

namespace phpMyFAQ\Instance\Search;

use Exception;
use OpenSearch\Client;
use OpenSearch\Exception\HttpException;
use phpMyFAQ\Bootstrap\SearchClientFactory;
use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\OpenSearchConfiguration;
use phpMyFAQ\Core\Exception as CoreException;
use phpMyFAQ\Enums\FaqStatus;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Class OpenSearch
 *
 * @package phpMyFAQ\Instance
 */
readonly class OpenSearch
{
    /**
     * @var array<string, mixed>
     */
    private array $mappings;

    private Client $client;

    private OpenSearchConfiguration $openSearchConfiguration;

    /**
     * @param Client|null $client Client to use instead of the one of the Configuration
     * @throws Exception
     */
    public function __construct(
        private Configuration $configuration,
        ?Client $client = null,
    ) {
        $this->client = $client ?? $this->configuration->getOpenSearch();
        $this->openSearchConfiguration = $this->configuration->getOpenSearchConfig();

        $this->mappings = [
            'properties' => [
                'id' => ['type' => 'integer'],
                'lang' => ['type' => 'keyword'],
                'solution_id' => ['type' => 'integer'],
                'question' => [
                    'type' => 'text',
                    'analyzer' => 'autocomplete',
                ],
                'answer' => [
                    'type' => 'text',
                    'analyzer' => 'autocomplete',
                ],
                'keywords' => [
                    'type' => 'text',
                    'analyzer' => 'autocomplete',
                ],
                'category_id' => ['type' => 'integer'],
                'content_type' => ['type' => 'keyword'],
                'slug' => ['type' => 'keyword'],
            ],
        ];
    }

    /**
     * Returns an instance for the index operations of the admin panel (create, import, drop): its
     * client has no web response timeout, so a large bulk import is not cut off.
     *
     * @throws Exception
     */
    public function withLongRunningClient(): self
    {
        return new self(
            $this->configuration,
            SearchClientFactory::buildLongRunningOpenSearchClient($this->openSearchConfiguration),
        );
    }

    /**
     * Creates the OpenSearch index.
     *
     * @throws Exception
     */
    public function createIndex(): bool
    {
        try {
            $result = $this->client->indices()->exists(['index' => $this->openSearchConfiguration->getIndex()]);

            if (!$result) {
                $this->client->indices()->create($this->getParams());
            }

            return $this->putMapping();
        } catch (HttpException|ClientExceptionInterface $e) {
            throw new CoreException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Returns the basic phpMyFAQ index structure as a raw array.
     *
     * @return array{index: string, body: array<string, mixed>}
     */
    private function getParams(): array
    {
        return [
            'index' => $this->openSearchConfiguration->getIndex(),
            'body' => [
                'settings' => [
                    'number_of_shards' => $this->getNumberOfShards(),
                    'number_of_replicas' => $this->getNumberOfReplicas(),
                    'analysis' => [
                        'filter' => [
                            'autocomplete_filter' => [
                                'type' => 'edge_ngram',
                                'min_gram' => 1,
                                'max_gram' => 20,
                            ],
                            'Language_stemmer' => [
                                'type' => 'stemmer',
                                'name' => $this->getStemmingLanguage(),
                            ],
                        ],
                        'analyzer' => [
                            'autocomplete' => [
                                'type' => 'custom',
                                'tokenizer' => $this->getTokenizer(),
                                'filter' => [
                                    'lowercase',
                                    'autocomplete_filter',
                                    'Language_stemmer',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The constants below come from content/core/config/constants_opensearch.php, which is
     * only loaded when OpenSearch is enabled at bootstrap. Fall back to the shipped defaults
     * so an index can be created even when that file was not included.
     */
    private function getNumberOfShards(): int
    {
        if (defined('PMF_OPENSEARCH_NUMBER_SHARDS')) {
            return (int) constant('PMF_OPENSEARCH_NUMBER_SHARDS');
        }

        return 2;
    }

    private function getNumberOfReplicas(): int
    {
        if (defined('PMF_OPENSEARCH_NUMBER_REPLICAS')) {
            return (int) constant('PMF_OPENSEARCH_NUMBER_REPLICAS');
        }

        return 0;
    }

    private function getTokenizer(): string
    {
        if (defined('PMF_OPENSEARCH_TOKENIZER')) {
            return (string) constant('PMF_OPENSEARCH_TOKENIZER');
        }

        return 'standard';
    }

    private function getStemmingLanguage(): string
    {
        if (!defined('PMF_OPENSEARCH_STEMMING_LANGUAGE')) {
            return 'english';
        }

        /** @var mixed $stemmingLanguages */
        $stemmingLanguages = constant('PMF_OPENSEARCH_STEMMING_LANGUAGE');
        if (!is_array($stemmingLanguages)) {
            return 'english';
        }

        /** @var mixed $stemmer */
        $stemmer = $stemmingLanguages[$this->configuration->getDefaultLanguage()] ?? 'english';

        return is_string($stemmer) && $stemmer !== '' ? $stemmer : 'english';
    }

    /**
     * Puts phpMyFAQ OpenSearch mapping into index.
     *
     * @throws Exception
     */
    public function putMapping(): bool
    {
        $response = $this->getMapping();
        $indexMapping = $response[$this->openSearchConfiguration->getIndex()] ?? null;
        $currentMappings = is_array($indexMapping) ? $indexMapping['mappings'] ?? null : null;

        if (!is_array($currentMappings) || $currentMappings === []) {
            $params = [
                'index' => $this->openSearchConfiguration->getIndex(),
                'body' => $this->mappings,
            ];

            $this->client->indices()->putMapping($params);
        }

        return true;
    }

    /**
     * Returns the current mapping.
     *
     * @throws Exception
     */
    public function getMapping(): array
    {
        return $this->client->indices()->getMapping();
    }

    /**
     * Deletes the OpenSearch index.
     *
     * @throws Exception
     */
    public function dropIndex(): array
    {
        try {
            return $this->client->indices()->delete(['index' => $this->openSearchConfiguration->getIndex()]);
        } catch (HttpException|ClientExceptionInterface $e) {
            throw new CoreException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Indexing of a FAQ
     *
     * @param array<string, int|string|null> $faq
     */
    public function index(array $faq): array
    {
        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => (string) ($faq['solution_id'] ?? ''),
            'body' => [
                'id' => (int) ($faq['id'] ?? 0),
                'lang' => (string) ($faq['lang'] ?? ''),
                'question' => (string) ($faq['question'] ?? ''),
                'answer' => strip_tags((string) ($faq['answer'] ?? '')),
                'keywords' => (string) ($faq['keywords'] ?? ''),
                'category_id' => (int) ($faq['category_id'] ?? 0),
                'content_type' => 'faq',
            ],
        ];

        try {
            return $this->client->index($params);
        } catch (HttpException|ClientExceptionInterface $e) {
            $this->configuration->getLogger()->error('OpenSearch index error.', [$e->getMessage()]);
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Bulk indexing of all FAQs
     *
     * @param array<int, array<string, mixed>> $faqs
     * @return array<string, mixed>
     */
    public function bulkIndex(array $faqs): array
    {
        $params = ['body' => []];
        $i = 1;

        foreach ($faqs as $faq) {
            if (FaqStatus::Published->value !== ($faq['status'] ?? null)) {
                continue;
            }

            $params['body'][] = [
                'index' => [
                    '_index' => $this->openSearchConfiguration->getIndex(),
                    '_id' => (string) ($faq['solution_id'] ?? ''),
                ],
            ];

            $params['body'][] = [
                'id' => (int) ($faq['id'] ?? 0),
                'lang' => (string) ($faq['lang'] ?? ''),
                'question' => (string) ($faq['title'] ?? ''),
                'answer' => strip_tags((string) ($faq['content'] ?? '')),
                'keywords' => (string) ($faq['keywords'] ?? ''),
                'category_id' => (int) ($faq['category_id'] ?? 0),
                'content_type' => 'faq',
            ];

            if (($i % 1000) === 0) {
                try {
                    $responses = $this->client->bulk($params);
                } catch (HttpException|ClientExceptionInterface $e) {
                    return ['error' => $e->getMessage()];
                }

                $params = ['body' => []];
                unset($responses);
            }

            ++$i;
        }

        // Nothing left to send — every FAQ was filtered out (e.g. none published) or the
        // last full batch drained the buffer; an empty bulk request would be rejected.
        if ($params['body'] === []) {
            return ['success' => []];
        }

        // Send the last batch if it exists
        try {
            return ['success' => $this->client->bulk($params)];
        } catch (HttpException|ClientExceptionInterface $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Updates a FAQ document
     *
     * @param array<string, int|string|null> $faq
     * @return array<array-key, mixed>
     */
    public function update(array $faq): array
    {
        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => (string) ($faq['solution_id'] ?? ''),
            'body' => [
                'doc' => [
                    'id' => (int) ($faq['id'] ?? 0),
                    'lang' => (string) ($faq['lang'] ?? ''),
                    'question' => (string) ($faq['question'] ?? ''),
                    'answer' => strip_tags((string) ($faq['answer'] ?? '')),
                    'keywords' => (string) ($faq['keywords'] ?? ''),
                    'category_id' => (int) ($faq['category_id'] ?? 0),
                    'content_type' => 'faq',
                ],
            ],
        ];

        try {
            return $this->client->update($params);
        } catch (HttpException|ClientExceptionInterface $e) {
            $this->configuration->getLogger()->error('OpenSearch update error.', [$e->getMessage()]);
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Deletes a FAQ document
     *
     * @return array<array-key, mixed>
     */
    public function delete(int $solutionId): array
    {
        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => (string) $solutionId,
        ];

        try {
            return $this->client->delete($params);
        } catch (HttpException|ClientExceptionInterface $e) {
            $this->configuration->getLogger()->error('OpenSearch delete error.', [$e->getMessage()]);
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Checks if OpenSearch is available
     */
    public function isAvailable(): bool
    {
        try {
            return $this->client->ping();
        } catch (Exception $exception) {
            $this->configuration->getLogger()->error('OpenSearch ping failed.', [$exception->getMessage()]);
            return false;
        }
    }

    /**
     * Indexing of a custom page
     *
     * @param array<string, mixed> $page
     */
    public function indexCustomPage(array $page): array
    {
        // Only index active pages
        if (($page['active'] ?? null) === 'n') {
            // Delete from index if it exists (in case it was previously active)
            return $this->deleteCustomPage((int) ($page['id'] ?? 0), (string) ($page['lang'] ?? ''));
        }

        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => 'page_' . (string) ($page['id'] ?? '') . '_' . (string) ($page['lang'] ?? ''),
            'body' => [
                'id' => (int) ($page['id'] ?? 0),
                'lang' => (string) ($page['lang'] ?? ''),
                'question' => (string) ($page['page_title'] ?? ''),
                'answer' => strip_tags((string) ($page['content'] ?? '')),
                'keywords' => '',
                'category_id' => 0,
                'content_type' => 'page',
                'slug' => (string) ($page['slug'] ?? ''),
            ],
        ];

        try {
            return $this->client->index($params);
        } catch (Exception $e) {
            $this->configuration->getLogger()->error('Index custom page error.', [$e->getMessage()]);
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Updates a custom page document
     *
     * @param array<string, mixed> $page
     * @return array<array-key, mixed>
     */
    public function updateCustomPage(array $page): array
    {
        // Only index active pages - delete from index if inactive
        if (($page['active'] ?? null) === 'n') {
            return $this->deleteCustomPage((int) ($page['id'] ?? 0), (string) ($page['lang'] ?? ''));
        }

        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => 'page_' . (string) ($page['id'] ?? '') . '_' . (string) ($page['lang'] ?? ''),
            'body' => [
                'doc' => [
                    'id' => (int) ($page['id'] ?? 0),
                    'lang' => (string) ($page['lang'] ?? ''),
                    'question' => (string) ($page['page_title'] ?? ''),
                    'answer' => strip_tags((string) ($page['content'] ?? '')),
                    'keywords' => '',
                    'category_id' => 0,
                    'content_type' => 'page',
                    'slug' => (string) ($page['slug'] ?? ''),
                ],
            ],
        ];

        try {
            return $this->client->update($params);
        } catch (Exception $e) {
            // If document doesn't exist, try to create it
            if (str_contains($e->getMessage(), 'document_missing_exception')) {
                return $this->indexCustomPage($page);
            }
            $this->configuration->getLogger()->error('Update custom page error.', [$e->getMessage()]);
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Deletes a custom page document
     *
     * @return array<array-key, mixed>
     */
    public function deleteCustomPage(int $pageId, string $lang): array
    {
        $params = [
            'index' => $this->openSearchConfiguration->getIndex(),
            'id' => 'page_' . $pageId . '_' . $lang,
        ];

        try {
            return $this->client->delete($params);
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Bulk indexing of custom pages
     *
     * @param array<int, array<string, mixed>> $pages
     * @return array<string, mixed>
     */
    public function bulkIndexCustomPages(array $pages): array
    {
        $params = ['body' => []];
        $i = 1;

        foreach ($pages as $page) {
            if ('n' === ($page['active'] ?? 'n')) {
                continue;
            }

            $params['body'][] = [
                'index' => [
                    '_index' => $this->openSearchConfiguration->getIndex(),
                    '_id' => 'page_' . (string) ($page['id'] ?? '') . '_' . (string) ($page['lang'] ?? ''),
                ],
            ];

            $params['body'][] = [
                'id' => (int) ($page['id'] ?? 0),
                'lang' => (string) ($page['lang'] ?? ''),
                'question' => (string) ($page['page_title'] ?? ''),
                'answer' => strip_tags((string) ($page['content'] ?? '')),
                'keywords' => '',
                'category_id' => 0,
                'content_type' => 'page',
                'slug' => (string) ($page['slug'] ?? ''),
            ];

            if (($i % 1000) === 0) {
                try {
                    $responses = $this->client->bulk($params);
                } catch (HttpException|ClientExceptionInterface $e) {
                    return ['error' => $e->getMessage()];
                }

                $params = ['body' => []];
                unset($responses);
            }

            ++$i;
        }

        // Send the last batch if it exists
        $responses = null;
        if ($params['body'] !== []) {
            try {
                $responses = $this->client->bulk($params);
            } catch (HttpException|ClientExceptionInterface $e) {
                return ['error' => $e->getMessage()];
            }
        }

        if ($responses !== null) {
            return ['success' => $responses];
        }

        return ['success' => true];
    }
}
