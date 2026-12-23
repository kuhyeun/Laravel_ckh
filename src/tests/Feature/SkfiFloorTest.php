<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Models\User;
use MesCore\Http\HandleInertiaRequests;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Support\ApplySessionLifetime;
use MesCore\Support\NotifyStampHeader;
use Tests\TestCase;

class SkfiFloorTest extends TestCase
{
    private const TIME = '2026-12-23T11:30:50+09:00';

    private const REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const NEXT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const EXTRA = 'cccccccccccccccccccccccccccccccc';

    private const QUERY = '?floor_id='.self::EXTRA;

    private const CATALOG = [
        ['id' => 'default', 'name' => '기본 배치도'],
        ['id' => self::EXTRA, 'name' => '조립동'],
    ];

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

    private const TICKET = 'https://skfi.test/api/v1/monitoring/stream-ticket';

    private const SAMPLE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcde_-';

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
                $url === self::TICKET && $method === 'POST' => Http::response([
                    'ticket' => self::SAMPLE, 'expires_in' => 20, 'private' => 'internal details',
                ]),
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
        foreach (['layout.save', 'layout.manage', 'models.upload', 'models.delete'] as $name) {
            $route = Route::getRoutes()->getByName("config.equipment.$name");
            $this->assertContains(MenuAuth::class.':Config/EquipmentManage,can_write', $route->middleware());
            $this->assertNull(Route::getRoutes()->getByName("production.monitor.location.$name"));
        }
        $this->assertContains(MenuAuth::class.':Config/EquipmentManage,can_delete', $route->middleware());
        $this->assertSame('[a-f0-9]{64}', $route->wheres['id']);
    }

    private function extraFloor(?array $data): array
    {
        $this->floor += [
            'floor_id' => 'default', 'floors' => self::CATALOG,
            'catalog_revision' => self::REV, 'can_manage_floors' => true,
        ];

        return ['floor_id' => self::EXTRA, 'data' => $data] + $this->floor;
    }

    public function test_named_floor_editing_allows_new_pins_but_monitoring_and_stream_share_only_placed_machines(): void
    {
        DB::table('equipment')->where('equipment_idx', 2)->update(['plc_code' => 'PLC-Beta']);
        $extra = $this->extraFloor(['pins' => [['id' => 'PLC-Beta'] + self::PIN]] + self::PLAN);
        $this->skfi(fn (Request $r) => $r->url() === self::FLOOR.self::QUERY
            ? Http::response($r->method() === 'GET' ? $extra : ['revision' => self::NEXT])
            : null);
        $default = $this->getJson(self::MONITOR.'/layout')->assertOk()
            ->assertJsonPath('floor_id', 'default')->assertJsonPath('floors', self::CATALOG)
            ->assertJsonPath('can_manage_floors', false)->assertJsonCount(2, 'machines')->json();
        $monitor = $this->getJson(self::MONITOR.'/layout'.self::QUERY.'&layout_token='.$default['layout_token'])->assertOk()
            ->assertJsonPath('unchanged', false)->assertJsonPath('floor_id', self::EXTRA)
            ->assertJsonPath('can_delete_floor', false)->assertJsonCount(1, 'machines')
            ->assertJsonPath('allowed_machine_ids', ['mes-2'])->assertJsonPath('machines.0.machine_id', 'mes-2')
            ->assertJsonPath('data.pins.0.id', 'mes-2')->assertJsonPath('spectrum', ['mes-2' => '112'])->json();
        $this->assertNotSame($default['layout_token'], $monitor['layout_token']);
        $this->getJson(self::MONITOR.'/layout'.self::QUERY.'&layout_token='.$monitor['layout_token'])
            ->assertJsonPath('unchanged', true)->assertJsonPath('floors', self::CATALOG)->assertJsonMissingPath('data');
        $this->postJson(self::MONITOR.'/stream'.self::QUERY, ['layout_token' => $default['layout_token']])->assertConflict();
        $this->postJson(self::MONITOR.'/stream'.self::QUERY, ['layout_token' => $monitor['layout_token']])->assertOk();
        Http::assertSent(fn (Request $r) => $r->url() === self::TICKET
            && $r->data()['machines'] === [['id' => 'PLC-Beta', 'alias' => 'mes-2']]);

        // 같은 API 키와 같은 PLC 목록이라도 도면별 모델 접근 캐시는 분리한다.
        $this->getJson(self::MONITOR.'/models/'.$this->id.self::QUERY)->assertNotFound();
        $this->getJson(self::MONITOR.'/models'.self::QUERY)->assertJsonCount(0, 'models');
        $this->getJson(self::MONITOR.'/models/'.$this->id)->assertOk();
        $editor = $this->getJson(self::CONFIG.'/layout'.self::QUERY)->assertOk()->assertJsonCount(2, 'machines')
            ->assertJsonPath('can_manage_floors', true)->assertJsonPath('can_delete_floor', true)->json();
        $data = $editor['data'];
        $data['pins'][] = ['id' => 'mes-1'] + self::PIN;
        $write = ['data' => $data, 'revision' => self::REV, 'layout_token' => $editor['layout_token']];
        $this->postJson(self::CONFIG.'/layout', $write)->assertConflict();
        $this->postJson(self::CONFIG.'/layout'.self::QUERY, $write)->assertOk()->assertJsonPath('revision', self::NEXT);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === self::FLOOR.self::QUERY
            && array_column($r->data()['data']['pins'], 'id') === ['PLC-Beta', 'PLC-Alpha']);
    }

    public function test_an_empty_named_floor_does_not_inherit_default_auto_placement_or_issue_stream_tickets(): void
    {
        $extra = $this->extraFloor(null);
        $extra['revision'] = '';
        $this->skfi(fn (Request $r) => $r->url() === self::FLOOR.self::QUERY ? Http::response($extra) : null);
        $token = $this->getJson(self::MONITOR.'/layout'.self::QUERY)->assertOk()->assertJsonCount(0, 'machines')
            ->assertJsonCount(0, 'allowed_machine_ids')->assertJsonCount(0, 'spectrum')->assertJsonPath('data', null)->json('layout_token');
        $this->getJson(self::CONFIG.'/layout'.self::QUERY)->assertOk()->assertJsonCount(1, 'machines');
        $this->postJson(self::MONITOR.'/stream'.self::QUERY, ['layout_token' => $token])->assertForbidden();
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TICKET);
    }

    public function test_legacy_skfi_cannot_write_the_default_layout_through_a_named_floor_request(): void
    {
        $this->skfi(fn (Request $r) => $r->url() === self::FLOOR.self::QUERY ? Http::response($this->floor) : null);
        foreach (['?floor_id=', '?floor_id=DEFAULT', '?floor_id[]=default', '?floor_id=../schedule'] as $query) {
            $this->getJson(self::CONFIG.'/layout'.$query)->assertUnprocessable();
        }
        Http::assertNothingSent();
        $layout = $this->getJson(self::CONFIG.'/layout')->assertOk()->assertJsonPath('can_manage_floors', false)
            ->assertJsonPath('floor_id', 'default')->assertJsonCount(1, 'floors')->json();
        $this->getJson(self::MONITOR.'/layout'.self::QUERY)->assertConflict();
        $this->postJson(self::CONFIG.'/layout'.self::QUERY, $layout)->assertConflict();
        $this->postJson(self::CONFIG.'/layout/manage', [
            'action' => 'create', 'floor_id' => 'default', 'name' => '제2공장', 'catalog_revision' => '',
        ])->assertForbidden();
        $this->floor['floor_id'] = 'default';
        $this->floor['floors'] = self::CATALOG;
        $this->floor['catalog_revision'] = self::REV;
        $this->postJson(self::CONFIG.'/layout'.self::QUERY, $layout)->assertStatus(502);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    public function test_layout_catalog_checks_permissions_versions_names_and_forwards_only_the_required_fields(): void
    {
        $this->floor += [
            'floor_id' => 'default', 'floors' => [self::CATALOG[0]],
            'catalog_revision' => '', 'can_manage_floors' => true,
        ];
        $this->skfi(function (Request $r) {
            if ($r->method() !== 'PUT') {
                return null;
            }
            if ($r->url() === self::FLOOR.'?action=create') {
                $this->assertSame(['catalog_revision' => '', 'name' => '조립동'], $r->data());

                return Http::response(['floor_id' => self::EXTRA, 'catalog_revision' => self::NEXT, 'private' => 'secret']);
            }
            $this->assertSame(self::FLOOR.'?action=rename&floor_id=default', $r->url());

            return $r->data()['name'] === '조립동'
                ? Http::response(['code' => 'floor_name_conflict', 'message' => 'private'], 409)
                : Http::response(['floor_id' => 'default', 'catalog_revision' => self::NEXT]);
        });
        $url = self::CONFIG.'/layout/manage';
        $create = ['floor_id' => 'default', 'action' => 'create', 'name' => ' 조립동 ', 'catalog_revision' => ''];
        $this->writer = false;
        $this->postJson($url, $create)->assertForbidden();
        $this->writer = true;
        foreach (['', ' ', "a\nb", str_repeat('가', 41), str_repeat('🏭', 21), []] as $invalid) {
            $this->postJson($url, ['name' => $invalid] + $create)->assertUnprocessable();
        }
        $this->postJson($url, ['action' => 'save'] + $create)->assertUnprocessable();
        $this->postJson($url, ['action' => 'delete'] + $create)->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($url, ['catalog_revision' => self::REV] + $create)->assertConflict();
        $this->postJson($url, $create + ['revision' => '', 'layout_token' => 'private'])->assertOk()
            ->assertExactJson(['floor_id' => self::EXTRA, 'catalog_revision' => self::NEXT]);
        $this->postJson($url, ['action' => 'rename'] + $create)->assertConflict()
            ->assertJsonPath('code', 'floor_name_conflict')->assertDontSee('private');
        $this->postJson($url, ['action' => 'rename', 'name' => '가공동'] + $create)->assertOk()
            ->assertJsonPath('floor_id', 'default');
    }

    public function test_deleting_an_additional_floor_requires_both_permissions_no_hidden_pins_and_current_layout_token(): void
    {
        $extra = $this->extraFloor($this->floor['data']);
        $this->skfi(function (Request $r) use (&$extra) {
            if ($r->method() === 'PUT') {
                $this->assertSame(self::FLOOR.'?action=delete&floor_id='.self::EXTRA, $r->url());
                $this->assertSame(['catalog_revision' => self::REV, 'revision' => self::REV], $r->data());

                return Http::response(['floor_id' => self::EXTRA, 'catalog_revision' => self::NEXT]);
            }

            return $r->url() === self::FLOOR.self::QUERY ? Http::response($extra) : null;
        });
        $url = self::CONFIG.'/layout/manage';
        $layout = self::CONFIG.'/layout'.self::QUERY;
        $token = $this->getJson($layout)->assertJsonPath('can_delete_floor', false)->json('layout_token');
        $delete = [
            'action' => 'delete', 'floor_id' => self::EXTRA, 'catalog_revision' => self::REV,
            'revision' => self::REV, 'layout_token' => $token,
        ];
        $this->postJson($url, $delete)->assertConflict()->assertJsonPath('code', 'floor_scope_conflict');
        array_pop($extra['data']['pins']);
        $extra['can_delete_floor'] = false;
        $this->getJson($layout)->assertJsonPath('can_delete_floor', false);
        $this->postJson($url, $delete)->assertConflict()->assertJsonPath('code', 'floor_scope_conflict');
        $extra['can_delete_floor'] = true;
        $this->delete = false;
        $this->getJson($layout)->assertJsonPath('can_delete_floor', false);
        $this->postJson($url, $delete)->assertForbidden();
        $this->delete = true;
        $this->getJson($layout)->assertJsonPath('can_delete_floor', true);
        $this->postJson($url, ['layout_token' => 'forged'] + $delete)->assertConflict();
        $this->postJson($url, ['revision' => ''] + $delete)->assertConflict();
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
        $this->postJson($url, $delete)->assertOk()->assertJsonPath('floor_id', self::EXTRA);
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

    public function test_stream_uses_fresh_server_bindings_only_and_does_not_return_credentials_or_log_tickets(): void
    {
        $this->skfi();
        $route = Route::getRoutes()->getByName('production.monitor.location.stream');
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains(UserAuth::class, $route->middleware());
        $this->assertContains(MenuAuth::class.':Monitor/LocationStatus,can_read', $route->middleware());
        $this->assertNull(Route::getRoutes()->getByName('config.equipment.stream'));

        // 실제 로그인·메뉴 검사와 활동 로그 미들웨어를 통과시킨다.
        $this->withMiddleware()->withoutMiddleware([HandleInertiaRequests::class, ApplySessionLifetime::class, NotifyStampHeader::class]);
        config(['app.key' => str_repeat('x', 32)]);
        DB::connection()->getPdo()->exec(<<<'SQL'
            CREATE TABLE system_menu (menu_code, parent_menu_code, menu_name, url_path);
            CREATE TABLE activity_log (logged_at, account_idx, user_id, user_name, menu_code, menu_path,
                action, action_name, route_name, method, url, target, is_success, status_code, message, payload, ip, user_agent);
        SQL);
        $endpoint = 'http://smartmes.test:8080'.self::MONITOR.'/stream';
        $this->postJson($endpoint)->assertUnauthorized();
        $user = new User(['user_id' => 'viewer', 'is_use' => true, 'user_level' => 2]);
        $user->account_idx = 3;
        $permissions = app(MenuPermissionService::class);
        $permissions->shouldReceive('pageCodes')->with('Monitor/LocationStatus')->andReturn(['location']);
        $permissions->shouldReceive('can')->with($user, 'location', 'can_read')->andReturn(false, true);
        $this->actingAs($user)->withSession(['user_id' => 'viewer', 'user_level' => 2])->postJson($endpoint)->assertForbidden();
        Http::assertNothingSent();
        $token = $this->getJson(self::MONITOR.'/layout')->assertOk()->json('layout_token');
        $reply = $this->postJson($endpoint, ['layout_token' => $token], ['Origin' => 'http://smartmes.test:8080'])
            ->assertOk()->assertExactJson([
                'url' => 'wss://skfi.test/ws/monitoring', 'ticket' => self::SAMPLE, 'expires_in' => 20,
            ]);
        $this->assertTrue($reply->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(0, DB::table('activity_log')->count());
        Http::assertSent(fn (Request $r) => $r->url() === self::TICKET && $r->method() === 'POST'
            && $r->hasHeader('Content-Type', 'application/json') && $r->data() === [
                'origin' => 'http://smartmes.test:8080',
                'machines' => [['id' => 'PLC-Alpha', 'alias' => 'mes-1']],
            ]);
    }

    public function test_stream_rejects_cross_origin_requests_forged_mappings_and_invalid_websocket_addresses(): void
    {
        $this->skfi();
        $url = 'https://smartmes.test'.self::MONITOR.'/stream';
        $body = ['layout_token' => str_repeat('a', 64)];
        $this->postJson($url, $body, ['Origin' => 'https://another.test'])->assertForbidden();
        $this->postJson($url, $body, ['Origin' => 'null'])->assertForbidden();
        $this->postJson($url, $body + ['machines' => [['id' => 'PLC-Beta', 'alias' => 'mes-1']]])->assertUnprocessable();
        $this->postJson($url, ['layout_token' => []])->assertUnprocessable();
        $this->postJson($url.'?layout_token='.$body['layout_token'])->assertUnprocessable();
        $this->post($url, $body)->assertUnprocessable();
        foreach (['ws://localhost:5080', 'ws://skfi.test', 'https://skfi.test', 'wss://user:pass@skfi.test',
            'wss://skfi.test/path', 'wss://skfi.test?ticket=x', 'wss://skfi.test#fragment'] as $invalid) {
            config(['services.skfi.websocket_url' => $invalid]);
            $this->postJson($url, $body)->assertStatus(503);
        }
        Http::assertNothingSent();
    }

    public function test_remote_http_supports_layout_models_and_stream_tickets_with_one_api_key(): void
    {
        $server = 'http://skfi.test:5080';
        config(['services.skfi.url' => $server.'/']);
        Http::fake(function (Request $request) use ($server) {
            $this->assertSame(['monitor-key'], $request->header('X-API-Key'));
            $this->assertStringStartsWith($server.'/api/v1/', $request->url());

            return Http::response(match ($request->method().' '.parse_url($request->url(), PHP_URL_PATH)) {
                'GET /api/v1/mobile-layout/floor' => $this->floor,
                'GET /api/v1/monitoring' => ['server_time' => self::TIME, 'data' => $this->live],
                'GET /api/v1/spectrum' => ['server_time' => self::TIME, 'data' => []],
                'PUT /api/v1/mobile-layout/floor' => ['revision' => self::NEXT],
                'GET /api/v1/factory-models' => ['models' => [], 'can_upload' => true, 'can_delete' => true],
                'POST /api/v1/monitoring/stream-ticket' => ['ticket' => self::SAMPLE, 'expires_in' => 20],
            });
        });
        $edit = $this->edit();
        $this->getJson(self::CONFIG.'/models')->assertOk();
        $body = ['layout_token' => $edit['layout_token']];
        $url = 'http://smartmes.test'.self::MONITOR.'/stream';
        $this->postJson($url, $body)->assertOk()->assertJsonPath('url', 'ws://skfi.test:5080/ws/monitoring');
        config(['services.skfi.websocket_url' => 'ws://stream.test:5081']);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('url', 'ws://stream.test:5081/ws/monitoring');
        config(['services.skfi.websocket_url' => 'wss://stream.test']);
        $this->postJson('https://smartmes.test'.self::MONITOR.'/stream', $body)->assertOk()
            ->assertJsonPath('url', 'wss://stream.test/ws/monitoring');
        $this->postJson(self::CONFIG.'/layout', $edit)->assertOk()->assertJsonPath('revision', self::NEXT);
    }

    public function test_stream_refuses_stale_layout_missing_connections_and_changes_since_last_monitor_read(): void
    {
        $this->skfi();
        $body = ['layout_token' => $this->getJson(self::MONITOR.'/layout')->json('layout_token')];
        $url = self::MONITOR.'/stream';
        $this->floor['revision'] = self::NEXT;
        $this->postJson($url, $body)->assertConflict();
        $this->floor['revision'] = self::REV;
        DB::table('equipment')->where('equipment_idx', 1)->update(['plc_code' => 'PLC-Beta']);
        $this->postJson($url, $body)->assertConflict();
        DB::table('equipment')->where('equipment_idx', 1)->update(['plc_code' => 'PLC-Alpha']);
        $this->live = [];
        $this->postJson($url, $body)->assertConflict();
        $this->floor['allowed_machine_ids'] = [];
        $token = $this->getJson(self::MONITOR.'/layout')->json('layout_token');
        $this->postJson($url, ['layout_token' => $token])->assertForbidden();
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TICKET);
    }

    public function test_stream_supports_a_public_socket_origin_and_sanitizes_ticket_failures(): void
    {
        $status = 200;
        $this->skfi(function (Request $request) use (&$status) {
            if ($request->url() === self::TICKET && $status !== 200) {
                return Http::response(['message' => 'private', 'ticket' => 'bad'], $status === 0 ? 200 : $status);
            }

            return null;
        });
        $body = ['layout_token' => $this->edit()['layout_token']];
        $url = 'http://smartmes.test'.self::MONITOR.'/stream';
        config(['services.skfi.websocket_url' => 'ws://localhost:5080/']);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('url', 'ws://localhost:5080/ws/monitoring');
        config(['services.skfi.websocket_url' => 'wss://skfi-public.test:443']);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('url', 'wss://skfi-public.test:443/ws/monitoring');
        foreach ([403, 429, 503, 401, 0] as $status) {
            $this->postJson($url, $body)->assertStatus(in_array($status, [0, 401], true) ? 502 : $status)
                ->assertDontSee('private')->assertJsonMissingPath('ticket');
        }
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
        $this->getJson(self::MONITOR.'/layout')->assertForbidden()->assertDontSee('internal details');
        Http::assertSentCount(2);
    }

    public function test_invalid_api_addresses_do_not_receive_the_api_key(): void
    {
        Http::fake();
        foreach (['skfi.test', 'ftp://skfi.test', 'http://', 'http://skfi.test:0', 'http://user:pass@skfi.test',
            'http://bad host', 'http://skfi.test?key=x', 'https://skfi.test#fragment'] as $invalid) {
            config(['services.skfi.url' => $invalid]);
            $this->getJson(self::MONITOR.'/layout')->assertStatus(503);
        }
        Http::assertNothingSent();
    }
}
