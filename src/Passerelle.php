<?php

declare(strict_types=1);

namespace Nativia\Passerelle;

/** Calls a Passerelle server with its secret key. For your backend only, never in an app or a page. */
class Passerelle
{
    use Operations;

    public const VERSION = '0.5.4';

    private readonly string $url;

    private readonly \Closure $transport;

    /**
     * @param string $url Your Passerelle server, e.g. https://pay.myshop.cm
     * @param int $timeout In seconds. A payment waits for the operator's answer, which can take a while
     * @param ?callable(string, string, array<string, string>, ?string): array{int, string} $transport Sends a
     *   request (method, URL, headers, body) and returns the status and the body, or throws. cURL by default
     */
    public function __construct(
        string $url,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly int $timeout = 30,
        ?callable $transport = null,
    ) {
        $this->url = rtrim($url, '/');
        $this->transport = $transport === null ? $this->curl(...) : $transport(...);
    }

    /**
     * @param array<string, int> $query
     * @param ?array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$this->apiKey}",
            'User-Agent' => 'passerelle-php/' . self::VERSION,
        ];
        if ($idempotencyKey !== null) {
            if (preg_match('/^[\x20-\x7e]{1,255}$/D', $idempotencyKey) !== 1) {
                throw new \InvalidArgumentException('An idempotency key is 1 to 255 characters, without accents or line breaks');
            }
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            // Cast to an object: PHP writes an empty array as [], and the API expects {}.
            $json = json_encode((object) array_filter($body, static fn ($v) => $v !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $url = $this->url . $path . ($query === [] ? '' : '?' . http_build_query($query));

        try {
            [$status, $text] = ($this->transport)($method, $url, $headers, $json);
        } catch (\Exception $e) {
            throw new ConnectionException("$method $url: {$e->getMessage()}", $idempotencyKey, $e);
        }

        $data = json_decode($text, true);
        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }
        $error = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : [];
        $type = $error['type'] ?? null;
        throw new ApiException(
            $error['message'] ?? "$method $url: HTTP $status, not an answer from Passerelle",
            $status,
            $type === null ? null : (ErrorType::tryFrom($type) ?? $type),
            $error['param'] ?? null,
            $idempotencyKey,
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    private function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_map(static fn ($name, $value) => "$name: $value", array_keys($headers), $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body ?? '');
        }
        $text = curl_exec($curl);
        if (!is_string($text)) {
            throw new \RuntimeException(curl_error($curl));
        }

        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $text];
    }
}
