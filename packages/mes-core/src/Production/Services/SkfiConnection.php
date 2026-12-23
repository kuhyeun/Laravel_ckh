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
        $host = parse_url($this->base, PHP_URL_HOST);
        if (! $host || ! in_array(parse_url($this->base, PHP_URL_SCHEME), self::local($host) ? ['https', 'http'] : ['https'], true)) {
            throw new InvalidArgumentException('SKFI API 주소를 확인하세요. 원격 연결에는 HTTPS가 필요합니다.');
        }
    }

    public static function local(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true);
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
