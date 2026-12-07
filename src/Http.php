<?php
declare(strict_types=1);

namespace CommitAtlas;

use RuntimeException;

final class Http implements GitHubApi
{
    private ?\CurlHandle $githubHandle = null;
    private ?\CurlHandle $archiveHandle = null;
    private array $lastHeaders = [];
    private array $telemetry = ['graphql_requests'=>0,'graphql_seconds'=>0.0,'rest_requests'=>0,'rest_seconds'=>0.0,'search_requests'=>0,'search_seconds'=>0.0,'http_status'=>[]];
    private array $blocked = [];
    private array $limits = [];
    public function __construct(private readonly string $token = '') {}

    public function telemetry(): array
    {
        return $this->telemetry + ['remaining'=>(int)($this->lastHeaders['x-ratelimit-remaining'] ?? -1),'rate_limits'=>$this->limits];
    }

    public static function retryAt(array $headers, int $now): int
    {
        $retry=$now+60;
        if (isset($headers['retry-after'])) {
            $value=$headers['retry-after'];
            $retry=max($retry,ctype_digit((string)$value)?$now+(int)$value:(strtotime($value)?:0));
        }
        if (($headers['x-ratelimit-remaining'] ?? null)==='0') {
            $retry=max($retry,(int)($headers['x-ratelimit-reset'] ?? 0)+1);
        }
        return $retry;
    }

    public function request(string $url, ?array $body = null, ?string $file = null): array
    {
        $github = str_starts_with($url, 'https://api.github.com/');
        $headers = ['User-Agent: CommitAtlas/0.1', 'Accept: application/json'];
        if ($github && $this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
            $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
            $headers[] = 'X-Github-Next-Global-ID: 1';
        }
        $out = $file === null ? null : fopen($file, 'wb');
        if ($file !== null && $out === false) {
            throw new RuntimeException('Cannot open download');
        }
        $responseHeaders = [];
        // Retain the connection and TLS session across serial API queries.
        $ch = $github ? ($this->githubHandle ??= curl_init()) : ($this->archiveHandle ??= curl_init());
        curl_reset($ch);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $file === null ? 30 : 300,
            CURLOPT_ENCODING => '',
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
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    public function github(string $path, ?array $body = null): array
    {
        $resource = $path === 'graphql' ? 'graphql' : (str_starts_with($path,'search/')?'search':'rest');
        if (($this->blocked[$resource] ?? 0)>time()) {
            throw new RateLimit($this->blocked[$resource],resource:$resource);
        }
        $start = microtime(true);
        ++$this->telemetry[$resource.'_requests'];
        try {
            $response = $this->request('https://api.github.com/' . ltrim($path, '/'), $body);
        } finally {
            $this->telemetry[$resource.'_seconds'] += microtime(true)-$start;
        }
        $this->lastHeaders = $response['headers'];
        $headers = $response['headers'];
        $status=(string)$response['status'];
        $this->telemetry['http_status'][$resource][$status]=($this->telemetry['http_status'][$resource][$status]??0)+1;
        if(isset($headers['x-ratelimit-limit']))$this->limits[$resource]=[
            'limit'=>(int)($headers['x-ratelimit-limit']??-1),
            'remaining'=>(int)($headers['x-ratelimit-remaining']??-1),
            'reset_at'=>(int)($headers['x-ratelimit-reset']??0),
        ];
        $decoded = json_decode($response['body'], true);
        $message = strtolower((string)($decoded['message'] ?? ''));
        $errors = $decoded['errors'] ?? [];
        foreach ($errors as $error) {
            $message .= ' '.strtolower((string)($error['message'] ?? ''));
        }
        $limited = $response['status']===429 || str_contains($message,'rate limit')
            || (in_array($response['status'],[403,503],true) && isset($headers['retry-after']))
            || (($headers['x-ratelimit-remaining'] ?? null)==='0' && $response['status']!==200);
        if ($limited) {
            $this->blocked[$resource] = self::retryAt($headers,time());
            if($response['status']===200 && $resource==='graphql' && is_array($decoded['data']??null)){
                $decoded['_retry_at']=$this->blocked[$resource];
                return $decoded;
            }
            throw new RateLimit($this->blocked[$resource],resource:$resource);
        }
        if ($response['status'] !== 200) {
            throw new RuntimeException('GitHub HTTP ' . $response['status']);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('GitHub returned invalid JSON');
        }
        if (($headers['x-ratelimit-remaining'] ?? null)==='0') {
            $this->blocked[$resource] = self::retryAt($headers,time());
        }
        return $decoded;
    }
}
