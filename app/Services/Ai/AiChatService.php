<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiChatService
{
    /**
     * Nginx gives up on a request after 120 seconds, so every attempt together must finish
     * before that. Otherwise the person sees a gateway error instead of our message.
     */
    private const TOTAL_BUDGET_SECONDS = 105;

    /** The least time worth giving the backup provider. */
    private const MIN_ATTEMPT_SECONDS = 20;

    /** Used when the configured DeepSeek model has been retired. */
    private const DEEPSEEK_CURRENT_MODEL = 'deepseek-flash';

    public function isConfigured(): bool
    {
        return (bool) config('services.deepseek.api_key') || (bool) config('services.openai.api_key');
    }

    /**
     * Ask for JSON and get it back decoded. Throws AiException when no provider returns valid
     * JSON, so callers never store, show or charge for an empty or cut-off answer.
     *
     * @return array<string, mixed>
     */
    public function json(array $messages, int $timeout = 70): array
    {
        return $this->ask($messages, $timeout)['data'];
    }

    /**
     * The raw JSON text plus the provider that wrote it.
     *
     * @return array{content: string, provider: string}
     */
    public function chatJson(array $messages, int $timeout = 60): array
    {
        $answer = $this->ask($messages, $timeout);

        return ['content' => $answer['content'], 'provider' => $answer['provider']];
    }

    /**
     * @return array{content: string, data: array<string, mixed>, provider: string}
     */
    private function ask(array $messages, int $timeout): array
    {
        $startedAt = microtime(true);
        $errors = [];

        foreach (['deepseek', 'openai'] as $provider) {
            if (! config("services.{$provider}.api_key")) {
                continue;
            }

            $left = self::TOTAL_BUDGET_SECONDS - (int) ceil(microtime(true) - $startedAt);
            if ($left < self::MIN_ATTEMPT_SECONDS) {
                $errors[] = "{$provider}: skipped, no time left";
                break;
            }

            try {
                $response = $provider === 'deepseek'
                    ? $this->callDeepseek($messages, min($timeout, $left))
                    : $this->callOpenAi($messages, min($timeout, $left));

                return $this->read($response, $provider);
            } catch (\Throwable $e) {
                $errors[] = "{$provider}: {$e->getMessage()}";
                Log::warning('AI provider failed', ['provider' => $provider, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            }
        }

        throw new AiException('No AI provider gave a usable answer. '.implode(' | ', $errors));
    }

    private function callDeepseek(array $messages, int $timeout): Response
    {
        $send = fn (array $extra) => Http::withToken(config('services.deepseek.api_key'))
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($timeout)
            ->post('https://api.deepseek.com/chat/completions', array_merge([
                'messages' => $messages,
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => 8000,
            ], $extra));

        $response = $send(['model' => config('services.deepseek.model', self::DEEPSEEK_CURRENT_MODEL)]);

        // A retired model name is refused with a 4xx. Try once more with the current one.
        if (in_array($response->status(), [400, 404, 422], true)) {
            Log::warning('DeepSeek refused the configured model; using the current one.', ['status' => $response->status()]);
            $response = $send([
                'model' => self::DEEPSEEK_CURRENT_MODEL,
                'thinking' => ['type' => 'disabled'],
            ]);
        }

        return $response;
    }

    private function callOpenAi(array $messages, int $timeout): Response
    {
        return Http::withToken(config('services.openai.api_key'))
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($timeout)
            ->post(rtrim(config('services.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions', [
                'model' => config('services.openai.model', 'gpt-4o-mini'),
                'messages' => $messages,
                'response_format' => ['type' => 'json_object'],
            ]);
    }

    /**
     * @return array{content: string, data: array<string, mixed>, provider: string}
     */
    private function read(Response $response, string $provider): array
    {
        if (! $response->successful()) {
            throw new AiException('HTTP '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        if ($response->json('choices.0.finish_reason') === 'length') {
            throw new AiException('The answer was cut off.');
        }

        $content = trim((string) $response->json('choices.0.message.content'));
        // Some models wrap JSON in a code fence even in JSON mode.
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $content);
        $data = json_decode((string) $content, true);

        if (! is_array($data) || $data === []) {
            throw new AiException('The answer was not valid JSON.');
        }

        return ['content' => $content, 'data' => $data, 'provider' => $provider];
    }
}
