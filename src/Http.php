<?php
declare(strict_types=1);

namespace CommitAtlas;

use RuntimeException;

final class Http implements GitHubApi
{
    public function __construct(private readonly string $token = '') {}

    public function request(string $url, ?array $body = null, ?string $file = null): array
    {
        $github = str_starts_with($url, 'https://api.github.com/');
        $headers = ['User-Agent: CommitAtlas/0.1', 'Accept: application/json'];
        if ($github && $this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
            $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
        }
        $out = $file === null ? null : fopen($file, 'wb');
        if ($file !== null && $out === false) {
            throw new RuntimeException('Cannot open download');
        }
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $file === null ? 45 : 120,
            CURLOPT_FOLLOWLOCATION => !$github,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt_array($ch, [CURLOPT_HTTPHEADER => $headers, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR)]);
        }
        if ($out !== null) {
            curl_setopt($ch, CURLOPT_FILE, $out);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }
        try {
            $raw = curl_exec($ch);
            if ($raw === false) {
                throw new RuntimeException('Network failure: ' . curl_error($ch));
            }
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            return ['status'=>$code, 'headers'=>$responseHeaders, 'body'=>$out === null ? $raw : null];
        } finally {
            curl_close($ch);
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    public function github(string $path, ?array $body = null): array
    {
        $response = $this->request('https://api.github.com/' . ltrim($path, '/'), $body);
        if ($response['status'] !== 200) {
            throw new RuntimeException('GitHub HTTP ' . $response['status']);
        }
        return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
    }
}
