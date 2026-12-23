<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Production\Services\MonitorData;
use MesCore\Production\Services\MonitorMesContext;
use MesCore\Production\Services\SkfiTimeline;
use Tests\TestCase;

class SkfiMonitorTest extends TestCase
{
    private const TIME = '2026-12-23T01:05:25.1234567+09:00';
    private const LIVE = [
        'server_time' => self::TIME,
        'data' => [
            ['machine_id' => 'PLC-01', 'name' => 'A', 'status' => 'Run', 'is_online' => true,
                'main_program' => 'MAIN.NC', 'part_count' => 501, 'cumulative_good_count' => 490],
            ['machine_id' => 'PLC-02', 'name' => 'B', 'status' => 'Run', 'is_online' => true, 'collection_paused' => true],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(1, 5, 25));
        config(['services.skfi' => ['url' => 'https://skfi.test/', 'key' => 'test-key'], 'cache.default' => 'array']);
        Http::preventStrayRequests();
        $this->mock(MonitorMesContext::class)->shouldReceive('read')->andReturn([
            'equipments' => [
                ['equipment_idx' => 7, 'equipment_name' => '설비 가', 'equipment_code' => 'MX', 'plc_code' => ' plc-01 '],
                ['equipment_idx' => 8, 'equipment_name' => '설비 나', 'equipment_code' => 'PLC-02', 'plc_code' => null],
            ],
        ]);
    }

    public function test_screens_have_separate_read_permissions_and_the_query_cannot_change_the_screen(): void
    {
        Http::fake(['*/monitoring' => Http::response(self::LIVE), '*/spectrum' => Http::response(['server_time' => self::TIME, 'data' => []])]);
        foreach (['overview' => 'ProductionOverview', 'rate' => 'EquipmentRate', 'result' => 'ProductionResult',
            'info' => 'ProductionInfo', 'status' => 'EquipmentStatus', 'location' => 'LocationStatus'] as $screen => $page) {
            $route = Route::getRoutes()->getByName("production.monitor.$screen");
            $this->assertContains(UserAuth::class, $route->middleware());
            $this->assertContains(MenuAuth::class.":Monitor/$page,can_read", $route->middleware());
            $this->assertSame($screen, $route->defaults['screen']);
        }
        $this->withoutMiddleware()->getJson('/production/monitor/status?screen=result')
            ->assertOk()->assertJsonPath('equipments.0.state', 'RUN')
            ->assertJsonMissingPath('equipments.0.production')->assertJsonMissingPath('feed');
        Http::assertSentCount(2);
    }

    public function test_today_is_aggregated_by_the_api_and_counters_and_unjudged_parts_are_not_good_output(): void
    {
        Http::fake([
            '*/monitoring' => Http::response(self::LIVE),
            '*/analytics*' => Http::response(['data' => ['machines' => [
                ['machine_id' => 'plc-01', 'production' => 11, 'good_production' => 7, 'bad_production' => 1,
                    'pending_production' => 3, 'quality_available' => true],
                ['machine_id' => 'PLC-02', 'production' => 0, 'good_production' => 0, 'bad_production' => 0, 'quality_available' => false],
            ]]]),
            '*/production-cycles*' => Http::response(['data' => [[
                'machine_id' => 'PLC-01', 'cycle_key' => 'private-cycle', 'timestamp' => '2026-12-22T16:00:30Z',
                'part_count' => 501, 'main_program' => 'MAIN.NC', 'cycle_time' => 35.5, 'quality_status' => 'Bad',
            ]]]),
            '*/statistics/production*' => Http::response(['current' => ['series' => [['key' => 'production', 'points' => [
                ['label' => '2026-12-23 00:00', 'value' => 6], ['label' => '2026-12-23 01:00', 'value' => 5],
            ]]]]]),
        ]);

        $service = app(MonitorData::class);
        $result = $service->read('result');
        $this->assertSame([], $result['warnings']);
        [$a, $b] = $result['equipments'];
        $this->assertSame(['설비 가', 'MAIN.NC', 11, 7, 1, 3], [$a['name'], $a['program'], $a['production'], $a['good'], $a['bad'], $a['pending']]);
        $this->assertSame(['설비 나', 'UNKNOWN', '수집 중지', 0, null], [$b['name'], $b['state'], $b['reason'], $b['production'], $b['good']]);
        $this->assertSame([6, 11, null], array_slice(array_column($result['hourly'], 'actual'), 0, 3));
        $this->assertSame('01:00:30', $result['feed'][0]['at']);
        $this->assertSame('설비 가', $result['feed'][0]['equip']);
        $this->assertSame('Bad', $result['feed'][0]['quality']);
        $this->assertArrayNotHasKey('qty', $result['feed'][0]);
        foreach (['test-key', 'plc_code', 'PLC-01', 'private-cycle', 'part_count'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($result));
        }
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-API-Key', 'test-key')
            && str_starts_with($r->url(), 'https://skfi.test/api/v1/analytics?')
            && $r['from'] === '2026-12-23' && $r['to'] === '2026-12-23T01:05:25.123456+09:00');
        Http::assertSent(fn (Request $r) => ($r['from'] ?? '') === '2026-12-23T00:00:00+09:00'
            && $r['to'] === '2026-12-23T01:05:25.123456+09:00');
        $service->read('overview');
        Http::assertSentCount(4);
    }

    public function test_history_ignores_missing_and_incomplete_minutes_and_preserves_gaps(): void
    {
        $history = str_repeat('0', 55).'0331405333'.str_repeat('3', 60);
        Http::fake([
            '*/monitoring' => Http::response(self::LIVE),
            '*/spectrum' => Http::response(['server_time' => self::TIME, 'data' => ['plc-01' => $history]]),
        ]);
        $service = app(MonitorData::class);
        [$a, $b] = $service->read('rate')['equipments'];
        $this->assertSame([50, 75, null], array_slice($a['hourly'], 0, 3));
        $this->assertSame(63, $a['rate']);
        $this->assertNull($b['rate']);
        $status = $service->read('status')['equipments'][0];
        $this->assertSame([3, '01:02'], [$status['minutes'], $status['since']]);
        $this->assertSame(['RUN', 'STOP', 'IDLE', 'STOP', 'RUN'], array_column($status['segs'], 'state'));
        $this->assertSame('00:56', SkfiTimeline::read($history, 65, 'RUN', 'info')['started_at']);
        $this->assertNull(SkfiTimeline::read('333', 4, 'RUN', 'location')['minutes']);
        $this->assertSame(0, SkfiTimeline::read('141', 3, 'STOP', 'rate')['rate']);
        $this->assertNull(SkfiTimeline::read('333', 0, 'RUN', 'rate')['rate']);
        $this->assertSame(['UNKNOWN', '연결 끊김'], SkfiTimeline::status(['status' => 'Run', 'is_online' => false]));
        $this->assertSame(['STOP', '비상정지'], SkfiTimeline::status(['status' => 'Emergency', 'is_online' => true]));
    }

    public function test_optional_failure_does_not_discard_live_states_or_expose_upstream_errors(): void
    {
        Http::fake([
            '*/monitoring' => Http::response(self::LIVE),
            '*/analytics*' => Http::response(['message' => 'sensitive upstream error'], 403),
            '*/spectrum' => Http::failedConnection(),
        ]);
        $result = app(MonitorData::class)->read('info');
        $this->assertCount(2, $result['warnings']);
        $this->assertStringNotContainsString('sensitive', json_encode($result));
        $this->assertSame('RUN', $result['equipments'][0]['state']);
        $this->assertNull($result['equipments'][0]['production']);
        $this->assertNull($result['equipments'][0]['started_at']);
    }

    public function test_skfi_only_machines_and_statistics_batches_do_not_duplicate_production(): void
    {
        $machines = array_map(fn ($n) => [
            'machine_id' => sprintf('PLC-%02d', $n), 'name' => "CNC-$n", 'status' => 'Run', 'is_online' => true,
        ], range(1, 21));
        Http::fake([
            '*/monitoring' => Http::response(['server_time' => self::TIME, 'data' => $machines]),
            '*/analytics*' => Http::response(['data' => ['machines' => []]]),
            '*/production-cycles*' => Http::response(['data' => []]),
            '*/statistics/production*' => function (Request $request) {
                $size = count(explode(',', $request['machineIds']));
                $this->assertLessThanOrEqual(20, $size);
                return Http::response(['current' => ['series' => [['key' => 'production', 'points' => [
                    ['label' => '2026-12-23 00:00', 'value' => 2 * $size],
                ]]]]]);
            },
        ]);
        $result = app(MonitorData::class)->read('result');
        $this->assertCount(21, $result['equipments']);
        $this->assertSame('CNC-21', $result['equipments'][20]['name']);
        $this->assertSame(42, $result['hourly'][0]['actual']);
        $this->assertNull($result['hourly'][1]['actual']);
        Http::assertSentCount(5);
    }

    public function test_conflicting_plc_codes_do_not_assign_the_same_output_to_multiple_mes_machines(): void
    {
        Http::fake([
            '*/monitoring' => Http::response(self::LIVE),
            '*/analytics*' => Http::response(['data' => ['machines' => [['machine_id' => 'PLC-01', 'production' => 12]]]]),
            '*/spectrum' => Http::response(['server_time' => self::TIME, 'data' => []]),
        ]);
        $context = $this->mock(MonitorMesContext::class);
        $context->shouldReceive('read')->andReturn(['equipments' => [
            ['equipment_idx' => 1, 'equipment_name' => 'M1', 'equipment_code' => 'PLC-02', 'plc_code' => 'PLC-01'],
            ['equipment_idx' => 2, 'equipment_name' => 'M2', 'equipment_code' => 'MX2', 'plc_code' => 'plc-01'],
        ]]);
        $result = app(MonitorData::class)->read('location');
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame([], $result['equipments']);
    }

    public function test_location_requires_a_registered_matching_plc_even_if_equipment_code_matches(): void
    {
        Http::fake([
            '*/monitoring' => Http::response(self::LIVE),
            '*/analytics*' => Http::response(['data' => ['machines' => [['machine_id' => 'PLC-01', 'production' => 12]]]]),
            '*/spectrum' => Http::response(['server_time' => self::TIME, 'data' => []]),
        ]);
        $result = app(MonitorData::class)->read('location');
        $this->assertSame(['mes-7'], array_column($result['equipments'], 'id'));
        $this->assertSame([12], array_column($result['equipments'], 'production'));
        $this->assertSame(['mes-7', 'mes-8'], array_column(app(MonitorData::class)->read('status')['equipments'], 'id'));
    }

    public function test_unconfigured_skfi_keeps_mes_equipment_without_synthetic_measurements(): void
    {
        config(['services.skfi.key' => '']);
        Http::fake();
        $this->assertSame([], app(MonitorData::class)->read('location')['equipments']);
        $result = app(MonitorData::class)->read('status');
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame(['mes-7', 'mes-8'], array_column($result['equipments'], 'id'));
        $this->assertSame(['UNKNOWN', 'UNKNOWN'], array_column($result['equipments'], 'state'));
        $this->assertSame([null, null], array_column($result['equipments'], 'rate'));
        Http::assertNothingSent();
    }
}
