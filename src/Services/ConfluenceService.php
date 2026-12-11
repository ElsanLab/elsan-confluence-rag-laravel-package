<?php

namespace Elsan\ConfluenceRag\Services;

use Elsan\ConfluenceRag\Models\ConfluenceChunk;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ConfluenceService
{
    private const CHUNK_SIZE = 600;

    private const CHUNK_OVERLAP = 80;

    private const PAGE_LIMIT = 50;

    private string $baseUrl;

    private string $email;

    private string $apiToken;

    public function __construct(
        private RagService $ragService,
    ) {
        $this->baseUrl = rtrim(config('confluencerag.confluence_base_url'), '/');
        $this->email = config('confluencerag.confluence_email');
        $this->apiToken = config('confluencerag.confluence_api_token');
    }

    /**
     * @return array<int, array{pageId: string, pageTitle: string, spaceKey: string, pageUrl: string, content: string, chunkIndex: int, confluenceUpdatedAt: string}>
     */
    public function fetchChunks(string $spaceKey): array
    {
        $chunks = [];
        $start = 0;

        do {
            $response = Http::withBasicAuth($this->email, $this->apiToken)
                ->retry(3, 500, function ($exception) {
                    // Retry only on transient errors (network, rate limit, 5xx)
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    $status = $exception instanceof RequestException ? $exception->response->status() : null;

                    return in_array($status, [429, 500, 502, 503, 504], true);
                }, throw: false)
                ->get("{$this->baseUrl}/wiki/rest/api/content", [
                    'spaceKey' => $spaceKey,
                    'expand' => 'body.storage,version',
                    'limit' => self::PAGE_LIMIT,
                    'start' => $start,
                    'type' => 'page',
                    'status' => 'current',
                ]);

            if ($response->failed()) {
                Log::error('Confluence API error', ['status' => $response->status(), 'body' => $response->body()]);
                throw new \RuntimeException("Failed to fetch Confluence pages for space {$spaceKey} (HTTP {$response->status()}, start={$start})");
            }

            $data = $response->json();
            $results = $data['results'] ?? [];

            foreach ($results as $page) {
                $pageId = $page['id'];
                $pageTitle = $page['title'];
                $updatedAt = $page['version']['when'] ?? now()->toISOString();
                $pageUrl = "{$this->baseUrl}/wiki/spaces/{$spaceKey}/pages/{$pageId}";
                $rawHtml = $page['body']['storage']['value'] ?? '';
                $text = $this->stripHtml($rawHtml);

                if (empty(trim($text))) {
                    continue;
                }

                $pageChunks = $this->chunkText($text);

                foreach ($pageChunks as $index => $chunkContent) {
                    $chunks[] = [
                        'pageId' => $pageId,
                        'pageTitle' => $pageTitle,
                        'spaceKey' => $spaceKey,
                        'pageUrl' => $pageUrl,
                        'content' => $chunkContent,
                        'chunkIndex' => $index,
                        'confluenceUpdatedAt' => $updatedAt,
                    ];
                }
            }

            $start += self::PAGE_LIMIT;
            $hasMore = ($data['size'] ?? 0) === self::PAGE_LIMIT;
        } while ($hasMore);

        return $chunks;
    }

    private function stripHtml(string $html): string
    {
        $text = preg_replace('/<style[^>]*>.*?<\/style>/si', '', $html);
        $text = preg_replace('/<script[^>]*>.*?<\/script>/si', '', $text);
        $text = preg_replace('/<(br|p|li|h[1-6]|tr|div)[^>]*>/i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /** @return string[] */
    private function chunkText(string $text): array
    {
        $words = explode(' ', $text);
        $chunks = [];
        $current = [];
        $currentSize = 0;

        foreach ($words as $word) {
            $current[] = $word;
            $currentSize++;

            if ($currentSize >= self::CHUNK_SIZE) {
                $chunks[] = implode(' ', $current);
                $current = array_slice($current, -self::CHUNK_OVERLAP);
                $currentSize = count($current);
            }
        }

        if (! empty($current)) {
            $chunks[] = implode(' ', $current);
        }

        return $chunks;
    }

    public function syncSpace(string $spaceKey, bool $force = false): void
    {
        $allChunks = $this->fetchChunks($spaceKey);

        // Filter out unchanged chunks
        $toSync = array_filter($allChunks, function ($chunk) use ($force) {
            if ($force) {
                return true;
            }

            $existing = ConfluenceChunk::where('pageId', $chunk['pageId'])
                ->where('chunkIndex', $chunk['chunkIndex'])
                ->value('confluenceUpdatedAt');

            return $existing === null || $existing !== $chunk['confluenceUpdatedAt'];
        });

        $toSync = array_values($toSync);
        $skipped = count($allChunks) - count($toSync);
        $synced = 0;

        $batches = array_chunk($toSync, 100);

        foreach ($batches as $batch) {
            $embeddings = $this->ragService->generateEmbeddings(
                // Include the page title so title-based queries match the chunk semantically
                array_map(fn ($chunk) => "{$chunk['pageTitle']}\n\n{$chunk['content']}", $batch)
            );

            foreach ($batch as $j => $chunk) {
                $vector = '['.implode(',', $embeddings[$j]).']';

                DB::statement(
                    'INSERT INTO "confluenceChunk" ("pageId", "pageTitle", "spaceKey", "content", "pageUrl", "chunkIndex", "confluenceUpdatedAt", embedding, "createdAt", "updatedAt")
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?::vector, NOW(), NOW())
                     ON CONFLICT ("pageId", "chunkIndex") DO UPDATE SET
                        "pageTitle" = EXCLUDED."pageTitle",
                        content = EXCLUDED.content,
                        "pageUrl" = EXCLUDED."pageUrl",
                        "confluenceUpdatedAt" = EXCLUDED."confluenceUpdatedAt",
                        embedding = EXCLUDED.embedding,
                        "updatedAt" = NOW()',
                    [
                        $chunk['pageId'],
                        $chunk['pageTitle'],
                        $chunk['spaceKey'],
                        $chunk['content'],
                        $chunk['pageUrl'],
                        $chunk['chunkIndex'],
                        $chunk['confluenceUpdatedAt'],
                        $vector,
                    ]
                );

                $synced++;
            }
        }
    }
}
