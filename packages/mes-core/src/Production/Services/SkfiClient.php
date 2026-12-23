<?php

namespace MesCore\Production\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** SKFI WebAddon 외부 조회 API. 인증 정보와 원본 응답은 Laravel 안에서만 사용한다. */
class SkfiClient
{
    public function snapshot(string $screen): array
    {
        $warnings = [];
        $now = CarbonImmutable::now();
        $live = $this->get('monitoring', [], $now, $warnings);
        $machines = $live['data'] ?? [];
        if (isset($live['server_time'])) {
            $now = CarbonImmutable::parse($live['server_time']);
        }

        $analytics = $spectrum = $cycles = $hourly = [];
        if ($machines) {
            $day = $now->toDateString();
            $range = ['from' => $day, 'to' => $day];
            if (in_array($screen, ['overview', 'result', 'info', 'location'], true)) {
                // period=today는 품질을 제공하지 않으므로 현지 자정부터의 기간을 지정한다.
                $analytics = $this->get('analytics', ['from' => $day], $now, $warnings)['data']['machines'] ?? [];
            }
            if (in_array($screen, ['rate', 'info', 'status', 'location'], true)) {
                $history = $this->get('spectrum', [], $now, $warnings);
                if ($history && !str_starts_with($history['server_time'], $day)) {
                    $warnings[] = '날짜가 바뀌어 가동 이력을 다시 조회합니다.';
                } else {
                    $spectrum = $history['data'] ?? [];
                }
            }
            if ($screen === 'result') {
                // 완료 시각 기준 최신순.
                $cycles = $this->get('production-cycles', [
                    'from' => $now->startOfDay()->toIso8601String(), 'pageSize' => 14,
                ], $now, $warnings)['data'] ?? [];
                $hourly = $this->hourly(array_column($machines, 'machine_id'), $range, $now, $warnings);
            }
        }

        return compact('now', 'machines', 'analytics', 'spectrum', 'cycles', 'hourly', 'warnings');
    }

    // 사이클마다 생산한 개수는 서로 다르므로 SKFI가 집계한 시간별 생산량을 사용한다.
    private function hourly(array $ids, array $range, CarbonImmutable $now, array &$warnings): array
    {
        $totals = $coverage = array_fill(0, 24, 0);
        $batches = array_chunk($ids, 20);
        // 통계 API 제한은 한 번에 20대. 일부 묶음만 합산한 값은 표시하지 않는다.
        foreach ($batches as $chunk) {
            $query = $range + ['bucket' => 'hour'];
            if (count($ids) > 20) {
                $query['machineIds'] = implode(',', $chunk);
            }
            $report = $this->get('statistics/production', $query, $now, $warnings);
            if (!$report) {
                return [];
            }
            $series = collect($report['current']['series'])->firstWhere('key', 'production');
            if (!is_array($series['points'] ?? null)) {
                $warnings[] = 'SKFI 시간대별 생산량을 확인할 수 없습니다.';
                return [];
            }
            foreach ($series['points'] as $point) {
                if (preg_match('/^(\d{4}-\d\d-\d\d) ([01]\d|2[0-3]):00$/', $point['label'] ?? '', $match)
                    && $match[1] === $range['from'] && is_numeric($point['value'] ?? null)) {
                    $hour = (int) $match[2];
                    $totals[$hour] += (int) $point['value'];
                    ++$coverage[$hour];
                }
            }
        }
        $sum = 0;
        $rows = [];
        $complete = true;
        foreach ($totals as $h => $qty) {
            // 집계가 빠진 시간 이후에는 정확한 누적값을 알 수 없다.
            $complete = $complete && $coverage[$h] === count($batches);
            $sum += $qty;
            $rows[] = ['h' => $h, 'actual' => $complete && $h <= $now->hour ? $sum : null];
        }

        return $rows;
    }

    private function get(string $path, array $query, CarbonImmutable $now, array &$warnings): ?array
    {
        $base = rtrim(trim((string) config('services.skfi.url')), '/');
        $key = trim((string) config('services.skfi.key'));
        if ($base === '' || $key === '') {
            $warnings[] = 'SKFI API 주소와 키를 설정하세요.';
            return null;
        }

        $host = parse_url($base, PHP_URL_HOST);
        $local = in_array(strtolower((string) $host), ['localhost', '127.0.0.1', '[::1]'], true);
        if (!$host || !in_array(parse_url($base, PHP_URL_SCHEME), $local ? ['https', 'http'] : ['https'], true)) {
            $warnings[] = 'SKFI API 주소를 확인하세요. 원격 연결에는 HTTPS가 필요합니다.';
            return null;
        }

        // 같은 사업장의 여러 TV가 조회하는 응답만 잠시 공유한다. 날짜와 키가 바뀌면 분리한다.
        $cacheKey = 'skfi:'.hash('sha256', serialize([$base, $key, $path, $query, $now->toDateString()]));
        // 여러 화면의 생산량·최근 사이클이 같은 조회 시각을 보도록 10초 경계에 함께 만료한다.
        $clock = CarbonImmutable::now();
        $expires = $clock->addSeconds(10 - $clock->second % 10)->startOfSecond();
        return Cache::remember($cacheKey, $expires, function () use ($base, $key, $path, $query, $now, &$warnings) {
            if (in_array($path, ['analytics', 'production-cycles'], true)) {
                $query['to'] = $now->format('Y-m-d\TH:i:s.uP');
            }
            $label = match ($path) {
                'monitoring' => '실시간 현황',
                'analytics' => '생산량과 품질',
                'spectrum' => '가동 이력',
                'production-cycles' => '최근 생산 사이클',
                'statistics/production' => '시간대별 생산량',
            };
            try {
                $response = Http::acceptJson()->withHeaders(['X-API-Key' => $key])
                    ->withoutRedirecting()->connectTimeout(2)->timeout(5)
                    ->get($base.'/api/v1/'.$path, $query);
            } catch (ConnectionException) {
                $warnings[] = "SKFI {$label}에 연결할 수 없습니다.";
                return null;
            }

            if (!$response->successful()) {
                $warnings[] = match ($response->status()) {
                    401 => 'SKFI API 키를 확인하세요.',
                    403 => "SKFI {$label} 조회 권한과 기능 사용 설정을 확인하세요.",
                    429 => 'SKFI 요청 한도를 초과했습니다.',
                    default => "SKFI {$label} 조회에 실패했습니다.",
                };
                return null;
            }

            $body = $response->json();
            $valid = match ($path) {
                'monitoring', 'spectrum' => is_array($body['data'] ?? null)
                    && is_string($body['server_time'] ?? null) && strtotime($body['server_time']) !== false,
                'analytics' => is_array($body['data']['machines'] ?? null),
                'production-cycles' => is_array($body['data'] ?? null),
                'statistics/production' => is_array($body['current']['series'] ?? null),
            };
            if (!$valid) {
                $warnings[] = "SKFI {$label} 응답 형식을 확인하세요.";
                return null;
            }

            return $body;
        });
    }
}
