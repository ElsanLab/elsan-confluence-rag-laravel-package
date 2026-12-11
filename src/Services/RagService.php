<?php

namespace Elsan\ConfluenceRag\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RagService
{
    private const TOP_K = 20;

    // Must match the vector(1024) column of confluenceChunk
    private const EMBEDDING_DIMENSIONS = 1024;

    private string $azureEndpoint;

    private string $azureApiKey;

    private string $azureModel;

    private string $azureApiVersion;

    private string $azureEmbeddingModel;

    public function __construct()
    {
        $this->azureEndpoint = rtrim(config('confluencerag.azure_endpoint'), '/');
        $this->azureApiKey = config('confluencerag.azure_api_key');
        $this->azureModel = config('confluencerag.azure_generative_model');
        $this->azureApiVersion = config('confluencerag.azure_api_version');
        $this->azureEmbeddingModel = config('confluencerag.azure_embedding_model');
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{answer: string, sources: array<int, array{title: string, url: string}>, usage: array{promptTokens: int, completionTokens: int, totalTokens: int}}
     */
    public function ask(string $spaceKey, string $question, array $history = []): array
    {
        // For retrieval, prepend the last assistant answer so follow-up questions find relevant chunks
        $retrievalQuery = $this->buildRetrievalQuery($question, $history);
        $queryEmbedding = $this->generateEmbedding($retrievalQuery);
        $chunks = $this->searchSimilarChunks($queryEmbedding, $retrievalQuery, $spaceKey);

        if (empty($chunks)) {
            return [
                'answer' => "Je n'ai pas trouvé d'information pertinente dans la documentation pour répondre à cette question.",
                'sources' => [],
                'usage' => ['promptTokens' => 0, 'completionTokens' => 0, 'totalTokens' => 0],
            ];
        }

        $context = $this->buildContext($chunks);
        ['answer' => $answer, 'usedSourceIndices' => $usedIndices, 'usage' => $usage] = $this->generateAnswer($question, $context, $history);

        $sources = collect($chunks)
            ->only($usedIndices)
            ->unique('pageId')
            ->map(fn ($chunk) => ['title' => $chunk->pageTitle, 'url' => $chunk->pageUrl])
            ->values()
            ->toArray();

        return compact('answer', 'sources', 'usage');
    }

    /**
     * Builds a richer query for vector search by including the last assistant turn,
     * so follow-up questions ("précise le point 2") retrieve contextually relevant chunks.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     */
    private function buildRetrievalQuery(string $question, array $history): string
    {
        $lastAssistant = collect($history)
            ->where('role', 'assistant')
            ->last();

        if ($lastAssistant) {
            // Truncate to avoid overshooting embedding token limits
            $previousAnswer = mb_substr($lastAssistant['content'], 0, 300);

            return "{$previousAnswer}\n\n{$question}";
        }

        return $question;
    }

    /** @return float[] */
    public function generateEmbedding(string $text): array
    {
        return $this->generateEmbeddings([$text])[0];
    }

    /**
     * @param  string[]  $texts
     * @return float[][] — same order as input
     */
    public function generateEmbeddings(array $texts): array
    {
        $url = "{$this->azureEndpoint}/models/embeddings?api-version={$this->azureApiVersion}";

        $response = Http::withHeaders(['api-key' => $this->azureApiKey])
            ->post($url, [
                'model' => $this->azureEmbeddingModel,
                'input' => $texts,
                'dimensions' => self::EMBEDDING_DIMENSIONS,
            ]);

        if ($response->failed()) {
            Log::error('Azure AI embedding error', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException('Embedding generation failed: '.$response->status());
        }

        $data = $response->json('data');
        usort($data, fn ($a, $b) => $a['index'] <=> $b['index']);

        return array_column($data, 'embedding');
    }

    /** @return object[] */
    private function searchSimilarChunks(array $embedding, string $query, string $spaceKey): array
    {
        $vector = '['.implode(',', $embedding).']';

        // Vector search — semantic similarity (no threshold: ranking is left to RRF)
        $vectorResults = DB::table('confluenceChunk')
            ->select(['id', 'pageId', 'pageTitle', 'pageUrl', 'content'])
            ->where('spaceKey', $spaceKey)
            ->orderByRaw('embedding <=> ?::vector', [$vector])
            ->limit(self::TOP_K * 2)
            ->get();

        // Full-text search — lexical match (handles acronyms and near-typos)
        $ftsResults = DB::table('confluenceChunk')
            ->select(['id', 'pageId', 'pageTitle', 'pageUrl', 'content'])
            ->whereRaw(
                "to_tsvector('french', \"pageTitle\" || ' ' || content) @@ websearch_to_tsquery('french', ?)",
                [$query]
            )
            ->where('spaceKey', $spaceKey)
            ->orderByRaw(
                "ts_rank(to_tsvector('french', \"pageTitle\" || ' ' || content), websearch_to_tsquery('french', ?)) DESC",
                [$query]
            )
            ->limit(self::TOP_K * 2)
            ->get();

        return $this->reciprocalRankFusion($vectorResults->all(), $ftsResults->all());
    }

    /**
     * Merges two ranked lists via Reciprocal Rank Fusion.
     * RRF score = sum of 1/(k + rank) for each list the document appears in.
     *
     * @param  object[]  $listA
     * @param  object[]  $listB
     * @return object[]
     */
    private function reciprocalRankFusion(array $listA, array $listB, int $k = 60): array
    {
        $scores = [];

        foreach ($listA as $rank => $row) {
            $scores[$row->id] = ($scores[$row->id] ?? 0) + 1 / ($k + $rank + 1);
        }

        foreach ($listB as $rank => $row) {
            $scores[$row->id] = ($scores[$row->id] ?? 0) + 1 / ($k + $rank + 1);
        }

        arsort($scores);
        $topIds = array_slice(array_keys($scores), 0, self::TOP_K);

        $allRows = collect(array_merge($listA, $listB))->keyBy('id');

        return collect($topIds)
            ->map(fn ($id) => $allRows->get($id))
            ->filter()
            ->values()
            ->all();
    }

    private function buildContext(array $chunks): string
    {
        return collect($chunks)
            ->map(fn ($chunk, $i) => '### Source '.($i + 1)." : {$chunk->pageTitle}\n\n{$chunk->content}")
            ->implode("\n\n---\n\n");
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{answer: string, usedSourceIndices: int[], usage: array{promptTokens: int, completionTokens: int, totalTokens: int}}
     */
    private function generateAnswer(string $question, string $context, array $history = []): array
    {
        $url = "{$this->azureEndpoint}/models/chat/completions?api-version={$this->azureApiVersion}";

        $historyMessages = array_map(
            fn ($turn) => ['role' => $turn['role'], 'content' => $turn['content']],
            $history,
        );

        $response = Http::withHeaders(['api-key' => $this->azureApiKey])
            ->post($url, [
                'model' => $this->azureModel,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => implode("\n", [
                            'Tu es un assistant de support pour ELSAN.',
                            'Réponds uniquement en te basant sur la documentation fournie dans le contexte.',
                            "Si l'information n'est pas dans le contexte, dis-le clairement.",
                            'Réponds en français, de façon concise et structurée.',
                            '',
                            'Réponds UNIQUEMENT avec un objet JSON valide contenant exactement deux champs :',
                            '{ "answer": "<ta réponse>", "usedSourceIndices": [<indices 0-based des sources utilisées>] }',
                            "N'inclus dans usedSourceIndices que les sources dont le contenu a réellement servi à formuler ta réponse. Pour le answer, utilise le format markdown",
                        ]),
                    ],
                    ...$historyMessages,
                    [
                        'role' => 'user',
                        'content' => "Documentation disponible :\n\n{$context}\n\n---\n\nQuestion : {$question}",
                    ],
                ],
            ]);

        if ($response->failed()) {
            Log::error('Azure AI error', ['status' => $response->status(), 'body' => $response->body()]);
            throw new \RuntimeException('Answer generation failed: '.$response->status());
        }

        $content = $response->json('choices.0.message.content');
        $parsed = json_decode($content, true);

        return [
            'answer' => $parsed['answer'] ?? $content,
            'usedSourceIndices' => array_values(array_filter(
                $parsed['usedSourceIndices'] ?? [],
                fn ($i) => is_int($i)
            )),
            'usage' => [
                'promptTokens' => (int) $response->json('usage.prompt_tokens', 0),
                'completionTokens' => (int) $response->json('usage.completion_tokens', 0),
                'totalTokens' => (int) $response->json('usage.total_tokens', 0),
            ],
        ];
    }
}
