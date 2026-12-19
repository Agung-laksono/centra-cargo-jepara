<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AiRecipientParserService
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Ekstrak data penerima paket Indonesia dari pesan chat menjadi JSON valid saja (tanpa markdown atau teks lain).
Format JSON wajib:
{"recipient_name":"","recipient_phone":"","street_address":"","village":"","district":"","city":"","province":""}
Aturan:
- Perbaiki typo atau singkatan wilayah Indonesia (mis. Jaksel->Kota Jakarta Selatan, Sby->Kota Surabaya, Jateng->Jawa Tengah, Jogja->DI Yogyakarta).
- Pisahkan nama jalan/gang/blok/RT/RW/patokan ke street_address; isi village (kelurahan/desa), district (kecamatan), city (kota/kabupaten), province dari alamat atau konteks pesan.
- Jangan ulangi nama kelurahan/kecamatan/kota/provinsi di street_address jika sudah dimasukkan ke field wilayah.
- Abaikan info barang, koli, harga, atau ongkir. Jika tidak ada info untuk suatu field, isi "".
PROMPT;

    public function __construct(protected ConsumerMessageParserService $localParser) {}

    /**
     * Mengambil konfigurasi AI aktif dari database global (fallback ke config/services.php & .env).
     *
     * @return array{adapter: string, preset: string, base_url: string, api_key: string, model: string}
     */
    public function getConfig(): array
    {
        $saved = [];
        try {
            $saved = Setting::withoutGlobalScope('expedition')
                ->whereNull('expedition_id')
                ->whereIn('key', ['ai_adapter', 'ai_preset', 'ai_base_url', 'ai_api_key', 'ai_model'])
                ->pluck('value', 'key')
                ->toArray();
        } catch (\Throwable) {
            $saved = [];
        }

        $adapter = trim((string) ($saved['ai_adapter'] ?? config('services.ai.adapter', 'openai_compatible')));
        $preset = trim((string) ($saved['ai_preset'] ?? config('services.ai.preset', 'deepseek')));
        $baseUrl = trim((string) ($saved['ai_base_url'] ?? config('services.ai.base_url', 'https://api.deepseek.com/v1')));
        $apiKey = trim((string) ($saved['ai_api_key'] ?? config('services.ai.api_key', '')));
        $model = trim((string) ($saved['ai_model'] ?? config('services.ai.model', 'deepseek-chat')));

        return [
            'adapter' => $adapter !== '' ? $adapter : 'openai_compatible',
            'preset' => $preset !== '' ? $preset : 'deepseek',
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'model' => $model !== '' ? $model : 'deepseek-chat',
        ];
    }

    /**
     * Mem-parsing pesan konsumen menggunakan AI dan memetakan ID wilayah resmi dari database.
     *
     * @return array<string, mixed>
     */
    public function parseMessage(string $rawMessage): array
    {
        $config = $this->getConfig();
        $this->ensureConfigured($config);

        $trimmedMessage = trim($rawMessage);
        $cacheKey = 'ai_recipient_parse_'.sha1(implode('|', [
            $config['adapter'],
            $config['base_url'],
            $config['model'],
            $trimmedMessage,
        ]));

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            $cached['meta']['cached'] = true;

            return $cached;
        }

        $rawContent = $this->requestCompletion($config, self::SYSTEM_PROMPT, $trimmedMessage, 350);
        $decoded = $this->decodeJsonContent($rawContent);
        $resolved = $this->localParser->resolveRecipientData($decoded);

        $result = [
            'recipient' => $resolved['recipient'],
            'wilayah' => $resolved['wilayah'],
            'warnings' => $resolved['warnings'],
            'meta' => [
                'provider' => $config['preset'],
                'model' => $config['model'],
                'cached' => false,
            ],
        ];

        Cache::put($cacheKey, $result, now()->addHours(24));

        return $result;
    }

    /**
     * Menguji koneksi ke provider AI dengan pesan singkat.
     *
     * @param  array<string, mixed>  $overrideConfig
     * @return array{provider: string, model: string, reply: string}
     */
    public function testConnection(array $overrideConfig = []): array
    {
        $saved = $this->getConfig();
        $config = [
            'adapter' => trim((string) ($overrideConfig['ai_adapter'] ?? $saved['adapter'])) ?: 'openai_compatible',
            'preset' => trim((string) ($overrideConfig['ai_preset'] ?? $saved['preset'])) ?: 'custom',
            'base_url' => trim((string) ($overrideConfig['ai_base_url'] ?? $saved['base_url'])),
            'api_key' => trim((string) (($overrideConfig['ai_api_key'] ?? '') !== '' ? $overrideConfig['ai_api_key'] : $saved['api_key'])),
            'model' => trim((string) ($overrideConfig['ai_model'] ?? $saved['model'])),
        ];

        $this->ensureConfigured($config);

        $reply = $this->requestCompletion(
            $config,
            'Balas dengan JSON valid saja: {"ok":true}',
            'Tes koneksi.',
            60
        );

        $decoded = $this->decodeJsonContent($reply);

        return [
            'provider' => $config['preset'],
            'model' => $config['model'],
            'reply' => json_encode($decoded) ?: $reply,
        ];
    }

    /**
     * @param  array{adapter: string, preset: string, base_url: string, api_key: string, model: string}  $config
     */
    protected function ensureConfigured(array $config): void
    {
        $requiresKey = $config['preset'] !== 'ollama';
        if ($requiresKey && $config['api_key'] === '') {
            throw new RuntimeException('API Key AI belum dikonfigurasi. Hubungi Owner/Super Admin untuk mengisinya di menu Pengaturan → Integrasi.');
        }

        if ($config['model'] === '') {
            throw new RuntimeException('Nama model AI belum diisi di Pengaturan → Integrasi.');
        }

        if ($config['adapter'] === 'openai_compatible' && $config['base_url'] === '') {
            throw new RuntimeException('Base URL AI belum diisi di Pengaturan → Integrasi.');
        }
    }

    /**
     * @param  array{adapter: string, preset: string, base_url: string, api_key: string, model: string}  $config
     */
    protected function requestCompletion(array $config, string $systemPrompt, string $userPrompt, int $maxTokens): string
    {
        return match ($config['adapter']) {
            'gemini' => $this->callGemini($config, $systemPrompt, $userPrompt, $maxTokens),
            'anthropic' => $this->callAnthropic($config, $systemPrompt, $userPrompt, $maxTokens),
            default => $this->callOpenAiCompatible($config, $systemPrompt, $userPrompt, $maxTokens),
        };
    }

    /**
     * @param  array{adapter: string, preset: string, base_url: string, api_key: string, model: string}  $config
     */
    protected function callOpenAiCompatible(array $config, string $systemPrompt, string $userPrompt, int $maxTokens): string
    {
        $base = rtrim($config['base_url'], '/');
        $endpoint = str_ends_with($base, '/chat/completions') ? $base : $base.'/chat/completions';

        $headers = ['Content-Type' => 'application/json'];
        if ($config['api_key'] !== '') {
            $headers['Authorization'] = 'Bearer '.$config['api_key'];
        }

        $payload = [
            'model' => $config['model'],
            'temperature' => 0.1,
            'max_tokens' => $maxTokens,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'response_format' => ['type' => 'json_object'],
        ];

        $response = Http::withHeaders($headers)->timeout(25)->post($endpoint, $payload);

        // Beberapa provider lokal/custom tidak mendukung response_format: json_object -> coba ulang tanpa field tsb
        if ($response->status() === 400 && str_contains(strtolower($response->body()), 'response_format')) {
            unset($payload['response_format']);
            $response = Http::withHeaders($headers)->timeout(25)->post($endpoint, $payload);
        }

        $this->throwIfFailed($response, $config['preset']);

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('Respons AI kosong atau tidak berformat teks.');
        }

        return $content;
    }

    /**
     * @param  array{adapter: string, preset: string, base_url: string, api_key: string, model: string}  $config
     */
    protected function callGemini(array $config, string $systemPrompt, string $userPrompt, int $maxTokens): string
    {
        $base = rtrim($config['base_url'] !== '' ? $config['base_url'] : 'https://generativelanguage.googleapis.com/v1beta', '/');
        $endpoint = "{$base}/models/{$config['model']}:generateContent?key={$config['api_key']}";

        $response = Http::withHeaders(['Content-Type' => 'application/json'])
            ->timeout(25)
            ->post($endpoint, [
                'systemInstruction' => [
                    'parts' => [['text' => $systemPrompt]],
                ],
                'contents' => [
                    ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
                ],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'maxOutputTokens' => $maxTokens,
                    'responseMimeType' => 'application/json',
                ],
            ]);

        $this->throwIfFailed($response, 'Gemini');

        $content = $response->json('candidates.0.content.parts.0.text');
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('Respons Gemini kosong.');
        }

        return $content;
    }

    /**
     * @param  array{adapter: string, preset: string, base_url: string, api_key: string, model: string}  $config
     */
    protected function callAnthropic(array $config, string $systemPrompt, string $userPrompt, int $maxTokens): string
    {
        $base = rtrim($config['base_url'] !== '' ? $config['base_url'] : 'https://api.anthropic.com/v1', '/');
        $endpoint = str_ends_with($base, '/messages') ? $base : $base.'/messages';

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'x-api-key' => $config['api_key'],
            'anthropic-version' => '2023-06-01',
        ])
            ->timeout(25)
            ->post($endpoint, [
                'model' => $config['model'],
                'max_tokens' => $maxTokens,
                'temperature' => 0.1,
                'system' => $systemPrompt,
                'messages' => [
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        $this->throwIfFailed($response, 'Anthropic');

        $content = $response->json('content.0.text');
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('Respons Anthropic kosong.');
        }

        return $content;
    }

    protected function throwIfFailed(Response $response, string $provider): void
    {
        if ($response->successful()) {
            return;
        }

        $apiMsg = $response->json('error.message')
            ?? $response->json('message')
            ?? substr(strip_tags($response->body()), 0, 200);

        throw new RuntimeException("Gagal menghubungi AI ({$provider}, HTTP {$response->status()}): {$apiMsg}");
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJsonContent(string $rawContent): array
    {
        $clean = trim($rawContent);
        $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*```$/', '', $clean) ?? $clean;

        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Fallback jika AI menambahkan teks di luar objek JSON
        if (preg_match('/\{[\s\S]*\}/', $clean, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new RuntimeException('Format jawaban AI tidak valid JSON.');
    }
}
