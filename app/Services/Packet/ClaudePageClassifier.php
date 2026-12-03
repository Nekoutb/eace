<?php

declare(strict_types=1);

namespace App\Services\Packet;

use App\Domain\Packet\PageClassifier;
use App\Services\Anthropic\AnthropicError;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Asks Claude what one scanned page is: a commercial invoice, a DGI tax
 * compliance certificate (ACF), or something else, and which vendor NIU it
 * shows. A forced tool call keeps the answer structured.
 */
final class ClaudePageClassifier implements PageClassifier
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const VERSION = '2023-06-01';

    public function __construct(
        private string $apiKey,
        private string $model,
    ) {}

    public function classify(string $bytes, string $mediaType): array
    {
        $response = Http::withHeaders([
            'x-api-key' => $this->apiKey,
            'anthropic-version' => self::VERSION,
            'content-type' => 'application/json',
        ])->timeout(60)->post(self::ENDPOINT, [
            'model' => $this->model,
            'max_tokens' => 200,
            'tools' => [[
                'name' => 'classify_page',
                'description' => 'Record what this scanned page is.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => [
                            'type' => 'string',
                            'enum' => ['invoice', 'acf', 'other'],
                            'description' => 'invoice: a commercial invoice page (facture), including its continuation pages. acf: a Cameroon DGI "Attestation de Conformité Fiscale". other: anything else (delivery note, purchase order, cover letter, receipt).',
                        ],
                        'niu' => [
                            'type' => ['string', 'null'],
                            'description' => 'The vendor (issuer) NIU printed on the page: a letter P or M, 12 digits, a letter. Null if none.',
                        ],
                    ],
                    'required' => ['type', 'niu'],
                ],
            ]],
            'tool_choice' => ['type' => 'tool', 'name' => 'classify_page'],
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mediaType, 'data' => base64_encode($bytes)]],
                    ['type' => 'text', 'text' => 'This is one page of a document packet sent by a Cameroonian vendor. Classify it.'],
                ],
            ]],
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Claude page classification failed: '.AnthropicError::describe($response));
        }

        foreach ((array) $response->json('content', []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && is_array($block['input'] ?? null)) {
                return self::mapResult($block['input']);
            }
        }

        return ['type' => 'unknown', 'niu' => null];
    }

    /**
     * @param  array<mixed>  $input
     * @return array{type: 'invoice'|'acf'|'other'|'unknown', niu: ?string}
     */
    public static function mapResult(array $input): array
    {
        $type = match ($input['type'] ?? null) {
            'invoice' => 'invoice',
            'acf' => 'acf',
            'other' => 'other',
            default => 'unknown',
        };

        $niu = is_string($input['niu'] ?? null) ? strtoupper(preg_replace('/\s+/', '', $input['niu']) ?? '') : '';

        return ['type' => $type, 'niu' => preg_match('/^[PM]\d{12}[A-Z]$/', $niu) === 1 ? $niu : null];
    }
}
