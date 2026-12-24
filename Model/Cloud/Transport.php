<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Cloud;

/** The only outbound channel. Provider hosts and routes are deliberately not merchant input. */
class Transport
{
    private const MAX_BYTES = 2097152;

    public function send(string $provider, array $request, #[\SensitiveParameter] string $key, int $timeout): array
    {
        $url = $request['url'];
        $allowed = match ($provider) {
            'openai' => in_array($url, ['https://api.openai.com/v1/embeddings', 'https://api.openai.com/v1/chat/completions'], true),
            'gemini' => preg_match('~^https://generativelanguage\.googleapis\.com/v1beta/models/gemini-[a-zA-Z0-9._-]+:(batchEmbedContents|generateContent)$~D', $url),
            default => false
        };
        if (!$allowed || !preg_match('/^[\x21-\x7e]{8,512}$/D', $key)) {
            throw new \RuntimeException('Check the AI provider and its API key.');
        }
        $curl = curl_init($url);
        $raw = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($request['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    ($provider === 'gemini' ? 'x-goog-api-key: ' : 'Authorization: Bearer ') . $key
                ],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeout),
                CURLOPT_TIMEOUT_MS => $timeout,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$raw): int {
                    if (strlen($raw) + strlen($part) > self::MAX_BYTES) {
                        return 0;
                    }
                    $raw .= $part;
                    return strlen($part);
                }
            ]);
            $ok = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally {
            unset($curl);
        }
        if ($ok === false || $status !== 200) {
            throw new \RuntimeException('AI request failed. HTTP status ' . $status . '.');
        }
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('The AI service returned an invalid response.');
        }
        return $decoded;
    }
}
