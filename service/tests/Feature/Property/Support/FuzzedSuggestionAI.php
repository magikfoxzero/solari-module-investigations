<?php

namespace Tests\Feature\Property\Support;

use Illuminate\Http\UploadedFile;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Exceptions\AIServiceException;
use NewSolari\AIService\Support\AIResults;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * A stand-in for the ai-service client that never calls a provider: the duplicate and connection
 * answers are fuzzed raw model JSON (decoded), passed through AIResults as both real clients
 * (ClaudeAIService, HttpAIService) pass theirs, so the suggestion analysis gets exactly what a real
 * client could hand it for some model answer. The ids it names are the entities it was sent
 * (readable and restricted nodes), the same id twice, ids of other investigations' nodes, made-up
 * ones and values of the wrong type; confidences out of range, as text, "1e400" (INF once parsed);
 * texts empty, blank, long and multibyte. Sometimes it fails as the clients do (AIServiceException)
 * or with another exception. Every other method fails the test if called.
 */
final class FuzzedSuggestionAI implements AIServiceInterface
{
    /** @var list<string> node ids of other investigations (a model may name anything) */
    public array $foreignIds = [];

    /** @var list<list<array{id: string, type: string, label: string, content: string}>> what the analysis sent */
    public array $sent = [];

    public int $answers = 0;

    public function __construct(public SeededRandom $r) {}

    public function detectSemanticDuplicates(array $entities): array
    {
        $this->sent[] = $entities;
        $this->maybeFail();
        $raw = ['duplicates' => $this->list(fn (): mixed => $this->pair($entities, 'id1', 'id2') + [
            'confidence' => $this->confidence(),
            'reason' => $this->text(200),
        ])];

        return AIResults::duplicates($this->maybeMangle($raw, 'duplicates'));
    }

    public function suggestMissingConnections(array $entities, array $existingConnections): array
    {
        $this->sent[] = $entities;
        $this->maybeFail();
        $raw = ['suggestions' => $this->list(fn (): mixed => $this->pair($entities, 'fromId', 'toId') + [
            'type' => $this->text(80),
            'label' => $this->text(160),
            'confidence' => $this->confidence(),
            'reason' => $this->text(200),
        ])];

        return AIResults::connectionSuggestions($this->maybeMangle($raw, 'suggestions'));
    }

    private function maybeFail(): void
    {
        if ($this->r->chance(6)) {
            throw $this->r->chance(70)
                ? new AIServiceException('fuzzed provider failure', 'The AI service is unavailable - please try again later')
                : new \RuntimeException('fuzzed client failure');
        }
        $this->answers++;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<mixed>
     */
    private function maybeMangle(array $raw, string $key): array
    {
        return match ($this->r->int(0, 19)) {
            0 => [],                                         // no list at all
            1 => [$key => $this->r->pick(['', 'none', 0, null, true])],
            2 => [$key => ['not an object', 42, null]],
            default => $raw,
        };
    }

    /** @return list<mixed> */
    private function list(callable $entry): array
    {
        $list = [];
        for ($n = $this->r->int(0, 7); $n > 0; $n--) {
            $list[] = $this->r->chance(8) ? $this->r->pick(['text', 7, null]) : $entry();
        }
        // the same answer twice, or the pair reversed
        if ($list !== [] && $this->r->chance(30)) {
            $copy = $this->r->pick($list);
            if (is_array($copy) && $this->r->chance(50)) {
                $keys = array_keys($copy);
                [$a, $b] = [$keys[0], $keys[1]];
                [$copy[$a], $copy[$b]] = [$copy[$b], $copy[$a]];
            }
            $list[] = $copy;
        }

        return $list;
    }

    /**
     * @param  list<array{id: string, type: string, label: string, content: string}>  $entities
     * @return array<string, mixed>
     */
    private function pair(array $entities, string $first, string $second): array
    {
        $ids = array_column($entities, 'id');
        $id = function () use ($ids): mixed {
            return match (true) {
                $ids !== [] && $this->r->chance(75) => $this->r->pick($ids),
                $this->foreignIds !== [] && $this->r->chance(50) => $this->r->pick($this->foreignIds),
                $this->r->chance(50) => $this->r->uuid(),
                default => $this->r->pick(['', 12, null, ['nested'], ' ']),
            };
        };
        $a = $id();
        $b = $this->r->chance(15) ? $a : $id();

        return $this->r->chance(5) ? [$first => $a] : [$first => $a, $second => $b];
    }

    private function confidence(): mixed
    {
        return $this->r->pick([null, 'high', 0, 0.0, -0.5, 0.01, 0.5, 0.7, 0.85, 0.95, 1, 1.0, 1.5, 85, '0.9', '95', '1e400', '-1e400', 1e308, true, ['x']]);
    }

    private function text(int $long): mixed
    {
        return match ($this->r->int(0, 9)) {
            0 => null,
            1 => '',
            2 => '   ',
            3 => str_repeat('related to ', intdiv($long, 11) + 1),
            4 => str_repeat('é', $long),
            5 => 42,
            6 => ['a', 'b'],
            default => $this->r->pick(['works_at', 'Works At', 'knows', 'same person', 'Located in', 'associated_with']),
        };
    }

    public function chat(string $prompt, array $options = []): string
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function chatWithImages(string $prompt, array $images, array $options = []): string
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function moderate(string $content): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function summarizeText(string $text): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function summarizeFile(UploadedFile $file): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function processStoredFile(string $fileContent, string $mimeType, string $extension, string $action = 'summarize'): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function extractStructuredData(string $fileContent, string $mimeType, string $systemPrompt, int $maxTokens = 4096): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function summarizeInvestigation(array $nodes, array $connections): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function analyzeCorrelations(array $nodes, array $connections): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function generateMindMap(UploadedFile $file, string $detailLevel = 'standard'): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function simplePrompt(string $prompt, string $systemPrompt, int $maxTokens = 1024, ?string $model = null): string
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function chatPrompt(string $prompt, int $maxTokens = 500): string
    {
        throw new \LogicException('not used by the suggestion analysis');
    }

    public function simplePromptWithUsage(string $prompt, string $systemPrompt = '', int $maxTokens = 4096, ?string $model = null): array
    {
        throw new \LogicException('not used by the suggestion analysis');
    }
}
