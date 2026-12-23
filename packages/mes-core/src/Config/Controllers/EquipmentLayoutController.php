<?php

namespace MesCore\Config\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use MesCore\Config\Models\Equipment;
use MesCore\Http\Controller;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Production\Services\SkfiClient;
use MesCore\Production\Services\SkfiFloor;
use MesCore\Production\Services\SkfiFloorClient;
use MesCore\Production\Services\SkfiFloorException;

final class EquipmentLayoutController extends Controller
{
    private const MENU = 'Config/EquipmentManage';

    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private SkfiFloorClient $skfi, private MenuPermissionService $permissions) {}

    private function editor(Request $request): bool
    {
        // 위치별 상태정보는 설비관리 권한이 있는 사용자에게도 항상 조회 전용이다.
        return $request->routeIs('config.equipment.*') && $this->permissions->canPageForMe(self::MENU, 'can_write');
    }

    private function equipment(): array
    {
        return Equipment::where('is_use', 'Y')->whereNotNull('plc_code')->orderBy('equipment_idx')
            ->get(['equipment_idx', 'equipment_name', 'plc_code'])->toArray();
    }

    private function floorId(Request $request): string
    {
        $id = $request->query('floor_id', 'default');
        if (! SkfiFloorClient::validFloorId($id)) {
            throw new SkfiFloorException(422, '배치도 식별자를 확인하세요.');
        }

        return $id;
    }

    private function modelKey(array $equipment, string $floorId): string
    {
        return 'skfi:floor:models:'.$floorId.':'.hash('sha256', serialize([config('services.skfi'), $equipment]));
    }

    public function layout(Request $request, SkfiClient $monitor): JsonResponse
    {
        $floor = $this->skfi->floor($this->floorId($request));
        $snapshot = $monitor->snapshot('status');
        if (! $snapshot['machines'] && $snapshot['warnings']) {
            throw new SkfiFloorException(502, $snapshot['warnings'][0]);
        }

        $equipment = $this->equipment();
        $view = new SkfiFloor($floor, $snapshot['machines'], $equipment);
        // 모델을 하나 열 때마다 도면 전체와 실시간 설비 목록을 다시 전송하지 않는다.
        Cache::put($this->modelKey($equipment, $floor['floor_id']), $view->modelIds(), 10);
        $token = $request->query('layout_token');
        $editor = $this->editor($request);
        $canDelete = $editor && $this->permissions->canPageForMe(self::MENU, 'can_delete');

        return response()->json($view->read($snapshot, $editor, is_string($token) ? $token : null, $canDelete), 200, self::HEADERS);
    }

    public function stream(Request $request): JsonResponse
    {
        $origin = $request->getSchemeAndHttpHost();
        if (! filter_var($origin, FILTER_VALIDATE_URL)
            || ($request->headers->has('Origin') && $request->headers->all('Origin') !== [$origin])) {
            throw new SkfiFloorException(403, '현재 MES 주소에서만 실시간 연결을 요청할 수 있습니다.');
        }
        $body = $request->isJson() ? $request->json()->all() : [];
        if (array_keys($body) !== ['layout_token'] || ! is_string($body['layout_token'])
            || ! preg_match('/\A[a-f0-9]{64}\z/', $body['layout_token'])) {
            throw new SkfiFloorException(422, '배치도 확인 정보가 필요합니다.');
        }

        $url = $this->skfi->streamUrl($request->isSecure());
        $view = new SkfiFloor($this->skfi->floor($this->floorId($request)), $this->skfi->machines(), $this->equipment());
        $ticket = $this->skfi->streamTicket($origin, $view->streamMachines($body['layout_token']));

        return response()->json(['url' => $url] + $ticket, 200, self::HEADERS);
    }

    public function save(Request $request): JsonResponse
    {
        // Laravel의 빈 문자열 → null 변환 이전 원문이 필요하다 (최초 revision, 배경 이미지, 구역명).
        $raw = $request->getContent();
        if (strlen($raw) > 2_000_512) {
            throw new SkfiFloorException(413, '도면을 포함한 배치도는 최대 2MB입니다.');
        }
        $body = json_decode($raw, true, 12);
        if (! $request->isJson() || ! is_string($body['revision'] ?? null) || ! is_string($body['layout_token'] ?? null)
            || ! array_key_exists('data', $body) || ($body['data'] !== null && ! is_array($body['data']))) {
            throw new SkfiFloorException(422, '배치도와 버전 정보를 확인하세요.');
        }

        $floor = $this->skfi->floor($this->floorId($request));
        if (($floor['can_write'] ?? false) !== true) {
            throw new SkfiFloorException(403, 'SKFI에서 배치도 편집 권한과 설비 조회 범위를 확인하세요.');
        }
        $equipment = $this->equipment();
        $view = new SkfiFloor($floor, $this->skfi->machines(), $equipment);
        $data = $view->forSave($body['revision'], $body['layout_token'], $body['data']);
        $revision = $this->skfi->save($body['revision'], $data, $floor['floor_id']);
        Cache::forget($this->modelKey($equipment, $floor['floor_id']));

        return response()->json(['revision' => $revision, 'layout_token' => $view->token($revision)], 200, self::HEADERS);
    }

    public function manage(Request $request): JsonResponse
    {
        // 첫 등록 전에는 목록 버전이 빈 문자열이다. 라라벨의 null 변환 전 본문으로 비교한다.
        $raw = $request->getContent();
        $body = $request->isJson() && strlen($raw) <= 4096 ? json_decode($raw, true, 4) : null;
        $action = $body['action'] ?? null;
        $id = $body['floor_id'] ?? null;
        if (! in_array($action, ['create', 'rename', 'delete'], true) || ! SkfiFloorClient::validFloorId($id)
            || ! is_string($body['catalog_revision'] ?? null)) {
            throw new SkfiFloorException(422, '배치도와 목록 버전을 확인하세요.');
        }
        if (! $this->editor($request) || ($action === 'delete' && ! $this->permissions->canPageForMe(self::MENU, 'can_delete'))) {
            throw new SkfiFloorException(403, '배치도 관리 권한을 확인하세요.');
        }
        $payload = ['catalog_revision' => $body['catalog_revision']];
        if ($action === 'delete') {
            if ($id === 'default') {
                throw new SkfiFloorException(422, '기본 배치도는 삭제할 수 없습니다.');
            }
            if (! is_string($body['revision'] ?? null) || ! is_string($body['layout_token'] ?? null)) {
                throw new SkfiFloorException(422, '삭제할 배치도의 버전을 확인하세요.');
            }
            $payload['revision'] = $body['revision'];
        } else {
            $name = $body['name'] ?? null;
            if (! is_string($name) || preg_match('/\p{Cc}/u', $name) || trim($name) === ''
                || strlen(mb_convert_encoding(trim($name), 'UTF-16LE', 'UTF-8')) > 80) {
                throw new SkfiFloorException(422, '배치도 이름을 1~40자로 입력하세요.');
            }
            $payload['name'] = trim($name);
        }

        $floor = $this->skfi->floor($id);
        if (($floor['can_manage_floors'] ?? false) !== true) {
            throw new SkfiFloorException(403, 'SKFI의 배치도 관리 기능과 편집 권한을 확인하세요.');
        }
        if ($floor['catalog_revision'] !== $payload['catalog_revision']) {
            throw new SkfiFloorException(409, '배치도 목록이 변경되었습니다. 목록을 다시 불러오세요.');
        }
        if ($action === 'delete') {
            $equipment = $this->equipment();
            $view = new SkfiFloor($floor, $this->skfi->machines(), $equipment);
            $view->checkDeletion($payload['revision'], $body['layout_token']);
        }
        $result = $this->skfi->manage($action, $id, $payload);
        if ($action === 'delete') {
            Cache::forget($this->modelKey($equipment, $id));
        }

        return response()->json($result, 200, self::HEADERS);
    }

    // 편집자는 공유 보관함을 사용한다. 모니터링 사용자는 현재 배치도에 지정된 모델만 읽는다.
    private function visibleModels(string $floorId): array
    {
        $equipment = $this->equipment();

        return Cache::remember($this->modelKey($equipment, $floorId), 10,
            fn () => (new SkfiFloor($this->skfi->floor($floorId), $this->skfi->machines(), $equipment))->modelIds());
    }

    public function models(Request $request): JsonResponse
    {
        $floorId = $this->floorId($request);
        $library = $this->skfi->models();
        $editor = $this->editor($request);
        $models = $library['models'];
        if (! $editor) {
            $allowed = $this->visibleModels($floorId);
            $models = array_values(array_filter($models, fn ($model) => in_array($model['id'] ?? null, $allowed, true)));
        }

        return response()->json([
            'models' => $models,
            'can_upload' => $editor && ($library['can_upload'] ?? false) === true,
            'can_delete' => $editor && ($library['can_delete'] ?? false) === true
                && $this->permissions->canPageForMe(self::MENU, 'can_delete'),
        ], 200, self::HEADERS);
    }

    public function model(Request $request, string $id): Response
    {
        $floorId = $this->floorId($request);
        if (! $this->editor($request) && ! in_array($id, $this->visibleModels($floorId), true)) {
            throw new SkfiFloorException(404, '배치도에 해당 모델이 없습니다.');
        }

        return response($this->skfi->model($id), 200, ['Content-Type' => 'application/octet-stream'] + self::HEADERS);
    }

    public function upload(Request $request): JsonResponse
    {
        $name = $request->query('name');
        if ($request->header('Content-Type') !== 'application/octet-stream' || ! is_string($name)) {
            throw new SkfiFloorException(422, '모델 이름과 전송 형식을 확인하세요.');
        }

        return response()->json($this->skfi->upload($name, $request->getContent()), 200, self::HEADERS);
    }

    public function delete(string $id): JsonResponse
    {
        return response()->json($this->skfi->delete($id), 200, self::HEADERS);
    }
}
