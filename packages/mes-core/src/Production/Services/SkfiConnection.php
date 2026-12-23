<?php

namespace MesCore\Production\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

final readonly class SkfiConnection
{
    private string $base;

    private string $key;

    public function __construct()
    {
        $this->base = rtrim(trim((string) config('services.skfi.url')), '/');
        $this->key = trim((string) config('services.skfi.key'));
        if ($this->base === '' || $this->key === '') {
            throw new InvalidArgumentException('SKFI API 주소와 키를 설정하세요.');
        }
        $parts = parse_url($this->base);
        if (empty($parts['host']) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path'])
            || ($parts['port'] ?? 1) < 1 || preg_match('/[\s\\\\]/', $this->base)) {
            throw new InvalidArgumentException('SKFI API 주소를 확인하세요. HTTP 또는 HTTPS 서버 주소를 입력하세요.');
        }
    }

    public function request(): PendingRequest
    {
        return Http::baseUrl($this->base.'/api/v1')->acceptJson()->withHeaders(['X-API-Key' => $this->key])
            ->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    public function cacheKey(string $path, array $query, string $date): string
    {
        return 'skfi:'.hash('sha256', serialize([$this->base, $this->key, $path, $query, $date]));
    }
}
