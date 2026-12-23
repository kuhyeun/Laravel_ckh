<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Menu\Services\MenuPermissionService;
use Tests\TestCase;

class SkfiFloorTest extends TestCase
{
    private const TIME = '2026-12-23T11:30:50+09:00';

    private const REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const NEXT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const PIN = ['x' => 1200, 'y' => 2000, 'size' => 95, 'rotation' => 270, 'zone' => ''];

    private const PLAN = [
        'version' => 3, 'aspect' => 1600, 'image' => '', 'pins' => [],
        'zones' => [['name' => '가공', 'color' => 2, 'rings' => [[
            ['x' => 0, 'y' => 0], ['x' => 1200, 'y' => 0], ['x' => 1000, 'y' => 2000],
        ]]]],
        'aisles' => [['x1' => 0, 'y1' => 1200, 'x2' => 2000, 'y2' => 1400, 'cx' => 1500, 'cy' => 900, 'width' => 100]],
        'walls' => [['x1' => 0, 'y1' => 50, 'x2' => 1000, 'y2' => 150, 'width' => 20, 'height' => 120]],
        'fixtures' => [['type' => 'rack', 'name' => '자재', 'x' => 500, 'y' => 650, 'size' => 100, 'rotation' => 45]],
    ];

    private const CONFIG = '/config/equipment';

    private const MONITOR = '/production/monitor/location';

    private const FLOOR = 'https://skfi.test/api/v1/mobile-layout/floor';

    private const MODELS = 'https://skfi.test/api/v1/factory-models';

    private array $floor;

    private array $live;

    private bool $writer = true;

    private bool $delete = true;

    private string $mesh;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config([
            'database.default' => 'floor_test',
            'database.connections.floor_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'cache.default' => 'array',
            'services.skfi' => ['url' => 'https://skfi.test/', 'key' => 'monitor-key'],
        ]);
        DB::connection('floor_test')->getPdo()->exec(<<<'SQL'
            CREATE TABLE equipment (equipment_idx INTEGER PRIMARY KEY, equipment_code, equipment_name, plc_code, is_use);
            INSERT INTO equipment VALUES
                (1,'MC01','사용 설비',' plc-alpha ','Y'),
                (2,'PLC-Beta','PLC-Beta',NULL,'Y'),
                (3,'MC03','미사용','PLC-Beta','N'),
                (4,'MC04','중복1','PLC-C','Y'),
                (5,'MC05','중복2','plc-c','Y'),
                (6,'MC06','접근 불가','PLC-D','Y'),
                (7,'MC07','SKFI 목록 중복','PLC-E','Y'),
                (8,'MC08','SKFI에 없음','PLC-F','Y');
        SQL);
        $this->mock(MenuPermissionService::class)->shouldReceive('canPageForMe')
            ->andReturnUsing(fn ($menu, $action) => $menu === 'Config/EquipmentManage'
                && ($action === 'can_write' ? $this->writer : $this->delete));
        // SKFI API 문서의 삼각형 1개짜리 SKM1 모델
        $this->mesh = base64_decode('U0tNMQEAAAAAAAAAAAAAAAAAAAAAAAD/AAAAPwAAAAAAAAAAAAAA/wAAAACF61E/AAAAAAAAAP8=');
        $this->id = hash('sha256', $this->mesh);
        $this->floor = [
            'revision' => self::REV, 'server_time' => self::TIME, 'can_write' => true,
            'allowed_machine_ids' => ['PLC-Alpha', 'PLC-Beta', 'PLC-C', 'PLC-E', 'PLC-F'],
            'data' => ['pins' => [
                ['id' => 'plc-alpha', 'modelAsset' => $this->id, 'modelName' => '선반'] + self::PIN,
                ['id' => 'PLC-Beta', 'model' => 'gantry'] + self::PIN,
            ]] + self::PLAN,
        ];
        $this->live = [
            ['machine_id' => 'PLC-ALPHA', 'name' => 'private-name', 'status' => 'Run', 'is_online' => true,
                'timestamp' => self::TIME, 'progress' => 73, 'spindle_load' => 55, 'private' => 'private-field'],
            ['machine_id' => 'PLC-Beta'], ['machine_id' => 'PLC-C'], ['machine_id' => 'PLC-D'],
            ['machine_id' => 'PLC-E'], ['machine_id' => 'plc-e'],
        ];
        Http::preventStrayRequests();
    }

    private function skfi(?callable $override = null): void
    {
        Http::fake(function (Request $request) use ($override) {
            $url = $request->url();
            $method = $request->method();
            $this->assertSame(['monitor-key'], $request->header('X-API-Key'));
            if ($override && ($response = $override($request)) !== null) {
                return $response;
            }

            return match (true) {
                str_ends_with($url, '/monitoring') => Http::response(['server_time' => self::TIME, 'data' => $this->live]),
                str_ends_with($url, '/spectrum') => Http::response(['server_time' => self::TIME, 'data' => ['plc-alpha' => '012', 'PLC-Beta' => '112']]),
                $url === self::FLOOR && $method === 'GET' => Http::response($this->floor),
                $url === self::FLOOR && $method === 'PUT' => Http::response(['revision' => self::NEXT]),
                $url === self::MODELS && $method === 'GET' => Http::response([
                    'models' => [['id' => $this->id, 'name' => '선반'], ['id' => str_repeat('0', 64), 'name' => '미배치']],
                    'can_upload' => true, 'can_delete' => true,
                ]),
                $url === self::MODELS.'/'.$this->id && $method === 'GET' => Http::response([
                    'id' => $this->id, 'triangles' => 1, 'bytes' => strlen($this->mesh), 'mesh_base64' => base64_encode($this->mesh),
                ]),
                default => $this->fail("Unexpected request $method $url"),
            };
        });
    }

    private function edit(): array
    {
        $layout = $this->getJson(self::CONFIG.'/layout')->assertOk()->json();

        return array_intersect_key($layout, array_flip(['revision', 'layout_token', 'data']));
    }

    public function test_floor_endpoints_check_their_own_roles_and_the_model_id_format(): void
    {
        foreach (['config.equipment' => 'Config/EquipmentManage', 'production.monitor.location' => 'Monitor/LocationStatus'] as $prefix => $menu) {
            foreach (['layout', 'models', 'models.show'] as $name) {
                $route = Route::getRoutes()->getByName("$prefix.$name");
                $this->assertContains(UserAuth::class, $route->middleware());
                $this->assertContains(MenuAuth::class.":$menu,can_read", $route->middleware());
                $this->assertEqualsCanonicalizing(['GET', 'HEAD'], $route->methods());
            }
        }
        foreach (['layout.save', 'models.upload', 'models.delete'] as $name) {
            $route = Route::getRoutes()->getByName("config.equipment.$name");
            $this->assertContains(MenuAuth::class.':Config/EquipmentManage,can_write', $route->middleware());
            $this->assertNull(Route::getRoutes()->getByName("production.monitor.location.$name"));
        }
        $this->assertContains(MenuAuth::class.':Config/EquipmentManage,can_delete', $route->middleware());
        $this->assertSame('[a-f0-9]{64}', $route->wheres['id']);
    }

    public function test_only_one_to_one_plc_matches_are_shown_and_unchanged_map_is_not_retransmitted(): void
    {
        $this->skfi();
        $layout = $this->getJson(self::MONITOR.'/layout?can_write=1')->assertOk()->assertJsonPath('can_write', false)
            ->assertJsonPath('allowed_machine_ids', ['mes-1'])->assertJsonCount(1, 'data.pins')
            ->assertJsonPath('data.pins.0.id', 'mes-1')->assertJsonPath('machines.0.name', '사용 설비')
            ->assertJsonPath('machines.0.progress', 73)->assertJsonPath('machines.0.spindle_load', 55)
            ->assertJsonPath('spectrum.mes-1', '012')->assertJsonPath('spectrum_time', self::TIME)
            ->assertJsonPath('unchanged', false)->assertJsonCount(1, 'machines');
        $this->assertTrue($layout->headers->hasCacheControlDirective('no-store'));
        foreach (['PLC-', 'plc-', 'private-', 'monitor-key', 'plc_code', 'gantry'] as $secret) {
            $this->assertStringNotContainsString($secret, $layout->getContent());
        }
        $poll = self::MONITOR.'/layout?layout_token='.$layout->json('layout_token');
        $this->getJson($poll)->assertJsonPath('unchanged', true)->assertJsonMissingPath('data')->assertJsonCount(1, 'machines');
        DB::table('equipment')->where('equipment_idx', 1)->update(['plc_code' => 'PLC-Beta']);
        $this->getJson($poll)->assertJsonPath('unchanged', false)->assertJsonPath('data.pins.0.model', 'gantry');
        $this->writer = false;
        $this->getJson(self::CONFIG.'/layout')->assertJsonPath('can_write', false);
    }

    public function test_writing_restores_canonical_ids_keeps_hidden_pins_drawings_and_empty_strings(): void
    {
        $this->skfi();
        $edit = $this->edit();
        $edit['data']['pins'][0]['x'] = 4000;
        $response = $this->postJson(self::CONFIG.'/layout', $edit)->assertOk()->assertJsonPath('revision', self::NEXT);
        $this->assertNotSame($edit['layout_token'], $response->json('layout_token'));
        $expected = $this->floor['data'];
        $expected['pins'][0]['id'] = 'PLC-Alpha';
        $expected['pins'][0]['x'] = 4000;
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::FLOOR
            && json_decode($r->body(), true) === ['revision' => self::REV, 'data' => $expected]);
    }

    public function test_save_rechecks_eligibility_and_refuses_unknown_duplicate_or_stale_equipment(): void
    {
        $this->skfi();
        $edit = $this->edit();
        foreach (['mes-2', 'mes-3', 'mes-4', 'mes-6', 'mes-7', 'mes-8', 'PLC-Alpha', 'mes-1'] as $id) {
            $invalid = $edit;
            $invalid['data']['pins'][] = ['id' => $id] + self::PIN;
            $this->postJson(self::CONFIG.'/layout', $invalid)->assertUnprocessable();
        }
        $this->postJson(self::CONFIG.'/layout', ['data' => null] + $edit)->assertUnprocessable();
        $this->postJson(self::CONFIG.'/layout', ['revision' => ''] + $edit)->assertConflict();
        $this->postJson(self::CONFIG.'/layout', ['layout_token' => 'bad'] + $edit)->assertConflict();
        $this->floor['can_write'] = false;
        $this->postJson(self::CONFIG.'/layout', $edit)->assertForbidden();
        $this->floor['can_write'] = true;
        DB::table('equipment')->where('equipment_idx', 1)->update(['plc_code' => 'PLC-Beta']);
        $this->postJson(self::CONFIG.'/layout', $edit)->assertConflict();
        DB::table('equipment')->where('equipment_idx', 1)->update(['plc_code' => 'PLC-Alpha']);
        $this->live = [];
        $this->postJson(self::CONFIG.'/layout', $edit)->assertConflict();
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    public function test_first_layout_and_legacy_grid_are_supported_and_model_conflicts_are_reported(): void
    {
        $this->floor['data'] = null;
        $this->floor['revision'] = '';
        $this->skfi(function (Request $r) {
            if ($r->method() === 'PUT') {
                $body = json_decode($r->body(), true);
                if ($body['revision'] === '') {
                    $this->assertSame(self::PLAN, $body['data']);

                    return Http::response(['revision' => self::NEXT]);
                }
                $this->assertEquals(['x' => 7500, 'y' => 2500, 'id' => 'PLC-Beta', 'size' => 100, 'rotation' => 0, 'zone' => ''],
                    $body['data']['pins'][0]);

                return Http::response(['code' => 'factory_model_missing', 'message' => 'private'], 409);
            }

            return null;
        });
        $this->postJson(self::CONFIG.'/layout', ['data' => self::PLAN] + $this->edit())->assertOk();
        $this->floor['revision'] = self::NEXT;
        $this->floor['data'] = ['version' => 1, 'columns' => 2, 'rows' => 2, 'image' => '', 'pins' => [['id' => 'PLC-Beta', 'zone' => '', 'slot' => 1]]];
        $this->postJson(self::CONFIG.'/layout', ['data' => self::PLAN] + $this->edit())->assertConflict()
            ->assertJsonPath('code', 'factory_model_missing')->assertDontSee('private');
    }

    public function test_reset_rejected_by_skfi_does_not_force_discarding_the_editor_draft(): void
    {
        $this->floor['data']['pins'] = [];
        $this->skfi(fn (Request $r) => $r->method() === 'PUT'
            ? Http::response(['code' => 'floor_scope_conflict', 'message' => 'private'], 409)
            : null);
        $this->postJson(self::CONFIG.'/layout', ['data' => null] + $this->edit())
            ->assertUnprocessable()->assertJsonPath('code', 'floor_scope_conflict')->assertDontSee('private');
    }

    public function test_read_only_model_library_and_blobs_are_limited_to_visible_pins(): void
    {
        $this->skfi();
        $this->getJson(self::MONITOR.'/models')->assertOk()->assertJsonPath('can_upload', false)
            ->assertJsonPath('can_delete', false)->assertJsonCount(1, 'models');
        $this->getJson(self::MONITOR.'/models/'.str_repeat('0', 64))->assertNotFound();
        $blob = $this->getJson(self::MONITOR.'/models/'.$this->id)->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($this->mesh, $blob->getContent());
        Http::assertSentCount(4); // 보관함, 도면, 설비 목록, 모델 본문은 각각 한 번씩만 조회
        DB::table('equipment')->where('equipment_idx', 1)->update(['is_use' => 'N']);
        $this->getJson(self::MONITOR.'/models/'.$this->id)->assertNotFound();
        $this->delete = false;
        $this->getJson(self::CONFIG.'/models')->assertJsonPath('can_upload', true)
            ->assertJsonPath('can_delete', false)->assertJsonCount(2, 'models');
    }

    public function test_upload_and_delete_are_binary_and_content_addressed_and_mesh_tampering_is_rejected(): void
    {
        $this->skfi(function (Request $r) {
            if ($r->method() === 'POST') {
                $this->assertSame(self::MODELS.'?name='.rawurlencode('가공 1'), $r->url());
                $this->assertTrue($r->hasHeader('Content-Type', 'application/octet-stream'));
                $this->assertSame($this->mesh, $r->body());

                return Http::response(['id' => $this->id, 'name' => '가공 1', 'triangles' => 1, 'bytes' => strlen($this->mesh)]);
            }
            if ($r->method() === 'DELETE') {
                $this->assertSame(self::MODELS.'/'.$this->id, $r->url());

                return Http::response(['id' => $this->id]);
            }
            if ($r->url() === self::MODELS.'/'.$this->id) {
                return Http::response(['id' => $this->id, 'bytes' => strlen($this->mesh), 'mesh_base64' => base64_encode('SKM2'.substr($this->mesh, 4))]);
            }

            return null;
        });
        $upload = fn ($data) => $this->call('POST', self::CONFIG.'/models?name='.rawurlencode('가공 1'), [], [], [],
            ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $data);
        $upload('bad')->assertUnprocessable();
        $upload($this->mesh)->assertOk()->assertJsonPath('id', $this->id);
        $this->getJson(self::CONFIG.'/models/'.$this->id)->assertStatus(502);
        $this->deleteJson(self::CONFIG.'/models/'.$this->id)->assertOk()->assertJsonPath('id', $this->id);
    }

    public function test_missing_api_key_blocks_layout_and_model_requests(): void
    {
        config(['services.skfi.key' => '']);
        Http::fake();
        $this->getJson(self::CONFIG.'/layout')->assertStatus(503);
        $this->getJson(self::CONFIG.'/models')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_read_denial_is_not_silently_replaced_by_a_local_plan(): void
    {
        $this->skfi(fn () => Http::response(['message' => 'internal details'], 403));
        $this->getJson(self::CONFIG.'/layout')->assertForbidden()->assertSee('layouts:read')->assertDontSee('internal details');
        config(['services.skfi.url' => 'http://remote.test']);
        $this->getJson(self::MONITOR.'/layout')->assertStatus(503);
        Http::assertSentCount(1);
    }
}
