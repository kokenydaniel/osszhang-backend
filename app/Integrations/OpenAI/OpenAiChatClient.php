<?php

namespace App\Integrations\OpenAI;

use OpenAI\Laravel\Facades\OpenAI;

class OpenAiChatClient
{

    public function chat(array $messages, array $options = []): array
    {
        $model = (string) ($options['model'] ?? $this->defaultModel());
        $result = OpenAI::chat()->create($this->payload($model, $messages, $options));

        return [
            'content' => (string) ($result->choices[0]->message->content ?? ''),
            'model' => (string) ($result->model ?? $model),
            'usage' => $this->normalizeUsage($result->usage ?? null),
        ];
    }

    public function chatJson(array $messages, array $options = []): array
    {
        $model = (string) ($options['model'] ?? $this->defaultModel());
        $result = OpenAI::chat()->create($this->payload($model, $messages, $options, [
            'response_format' => ['type' => 'json_object'],
        ]));

        $content = (string) ($result->choices[0]->message->content ?? '');

        return [
            'content' => json_decode($content, true) ?? [],
            'model' => (string) ($result->model ?? $model),
            'usage' => $this->normalizeUsage($result->usage ?? null),
        ];
    }

    /**
     * JSON chat with a single image (vision). The image is passed as a
     * data URI so no public URL for the private receipt photo is needed.
     * Returns the same shape as chatJson().
     */
    public function chatJsonWithImage(string $prompt, string $imageDataUri, array $options = []): array
    {
        return $this->chatJson([
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $imageDataUri]],
                ],
            ],
        ], $options);
    }

    /**
     * Newer reasoning-style models (gpt-5*, gpt-6*, o*) reject any
     * temperature other than the default (1) with a 400 error, e.g.
     * "Unsupported value: 'temperature' does not support 0 with this
     * model." Omit the parameter for them instead of sending a value
     * the API will refuse.
     */
    public static function supportsCustomTemperature(string $model): bool
    {
        return preg_match('/^(gpt-[56]|o[1-9])/', strtolower(trim($model))) !== 1;
    }

    private function payload(string $model, array $messages, array $options, array $extra = []): array
    {
        $payload = array_merge([
            'model' => $model,
            'messages' => $messages,
            'temperature' => $this->defaultTemperature(),
        ], $extra, $options);

        if (! self::supportsCustomTemperature($model)) {
            unset($payload['temperature']);
        }

        return $payload;
    }

    private function defaultModel(): string
    {
        return (string) config('openai.model', 'gpt-4o-mini');
    }

    private function defaultTemperature(): float
    {
        return (float) config('openai.temperature', 0.7);
    }

    private function normalizeUsage(mixed $usage): array
    {
        if ($usage === null) {
            return [
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'cached_tokens' => 0,
                'reasoning_tokens' => 0,
            ];
        }

        $prompt = (int) ($usage->promptTokens ?? $usage->prompt_tokens ?? 0);
        $completion = (int) ($usage->completionTokens ?? $usage->completion_tokens ?? 0);
        $total = (int) ($usage->totalTokens ?? $usage->total_tokens ?? ($prompt + $completion));

        $promptDetails = $usage->promptTokensDetails ?? $usage->prompt_tokens_details ?? null;
        $completionDetails = $usage->completionTokensDetails ?? $usage->completion_tokens_details ?? null;

        $cached = 0;
        if (is_object($promptDetails)) {
            $cached = (int) ($promptDetails->cachedTokens ?? $promptDetails->cached_tokens ?? 0);
        } elseif (is_array($promptDetails)) {
            $cached = (int) ($promptDetails['cached_tokens'] ?? 0);
        }

        $reasoning = 0;
        if (is_object($completionDetails)) {
            $reasoning = (int) ($completionDetails->reasoningTokens ?? $completionDetails->reasoning_tokens ?? 0);
        } elseif (is_array($completionDetails)) {
            $reasoning = (int) ($completionDetails['reasoning_tokens'] ?? 0);
        }

        return [
            'prompt_tokens' => max(0, $prompt),
            'completion_tokens' => max(0, $completion),
            'total_tokens' => max(0, $total),
            'cached_tokens' => max(0, $cached),
            'reasoning_tokens' => max(0, $reasoning),
        ];
    }
}
