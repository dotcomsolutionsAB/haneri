<?php

namespace App\Support;

use Illuminate\Http\Request;

class TrafficAttribution
{
    /**
     * Extract normalized traffic source & attribution metadata from request header or body.
     *
     * @return array{source: ?string, attribution: ?array<string, mixed>}
     */
    public static function fromRequest(Request $request): array
    {
        $raw = $request->header('X-Attribution');
        $parsed = null;

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $parsed = $decoded;
            }
        } elseif (is_array($request->input('attribution'))) {
            $parsed = $request->input('attribution');
        }

        if (! is_array($parsed)) {
            $sourceOnly = trim((string) $request->input('source', ''));

            return [
                'source' => $sourceOnly !== '' ? mb_substr($sourceOnly, 0, 80) : null,
                'attribution' => null,
            ];
        }

        $source = trim((string) ($parsed['source'] ?? ''));
        if ($source === '') {
            return ['source' => null, 'attribution' => null];
        }

        $clean = [
            'source' => mb_substr($source, 0, 80),
            'utm_source' => self::cleanStr($parsed['utm_source'] ?? null, 100),
            'utm_medium' => self::cleanStr($parsed['utm_medium'] ?? null, 100),
            'utm_campaign' => self::cleanStr($parsed['utm_campaign'] ?? null, 150),
            'utm_content' => self::cleanStr($parsed['utm_content'] ?? null, 150),
            'referrer' => self::cleanStr($parsed['referrer'] ?? null, 300),
            'landing_page' => self::cleanStr($parsed['landing_page'] ?? null, 300),
            'captured_at' => self::cleanStr($parsed['captured_at'] ?? null, 40),
        ];

        return [
            'source' => $clean['source'],
            'attribution' => array_filter($clean, static fn ($v) => $v !== null),
        ];
    }

    private static function cleanStr(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $max);
    }
}
