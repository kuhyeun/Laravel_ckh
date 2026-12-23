<?php

namespace MesCore\Production\Services;

use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;

final class SkfiFloorClient
{
    private const FLOOR = 'mobile-layout/floor';

    private const MODELS = 'factory-models';

    private const TICKET = 'monitoring/stream-ticket';

    private const MAX_MESH = 4_800_008;

    private function call(string $method, string $path, ?string $body = null, string $type = 'application/json'): array
    {
        try {
            $connection = new SkfiConnection;
        } catch (InvalidArgumentException $e) {
            throw new SkfiFloorException(503, $e->getMessage());
        }
        $request = $connection->request()->timeout(15);
        if ($body !== null) {
            $request->withBody($body, $type);
        }
        try {
            $response = $request->send($method, $path);
        } catch (ConnectionException) {
            throw new SkfiFloorException(502, 'SKFI에 연결할 수 없습니다.');
        }

        $result = $response->json();
        if (! $response->successful()) {
            if ($path === self::TICKET) {
                $status = $response->status();
                throw new SkfiFloorException(in_array($status, [400, 403, 404, 413, 429, 503], true) ? $status : 502,
                    'SKFI 실시간 연결을 사용할 수 없습니다. 모니터링 조회 권한과 연결 상태를 확인하세요.');
            }
            $code = $result['code'] ?? null;
            throw match ($response->status()) {
                400, 415, 422 => new SkfiFloorException(422, '배치도 또는 3D 모델의 형식과 범위를 확인하세요.'),
                401 => new SkfiFloorException(502, 'SKFI API 키를 확인하세요.'),
                403 => new SkfiFloorException(403, match (true) {
                    $path === 'monitoring' => 'SKFI 실시간 현황 조회 권한을 확인하세요.',
                    $method === 'GET' => 'SKFI의 배치도 조회 권한(layouts:read)과 기능 설정을 확인하세요.',
                    default => 'SKFI의 배치도 편집 권한(layouts:write)을 확인하세요.',
                }),
                404 => str_starts_with($path, self::FLOOR.'?')
                    ? new SkfiFloorException(404, '선택한 배치도를 찾을 수 없습니다. 배치도 목록을 다시 불러오세요.', 'floor_not_found')
                    : new SkfiFloorException(404, 'SKFI에서 배치도 API 또는 3D 모델을 찾을 수 없습니다.'),
                409 => match (true) {
                    $code === 'floor_name_conflict' => new SkfiFloorException(409, '같은 이름의 배치도가 있습니다.', $code),
                    $code === 'floor_limit' => new SkfiFloorException(409, '배치도를 더 만들 수 없습니다. 배치도 수를 확인하세요.', $code),
                    $code === 'floor_scope_conflict' && str_contains($path, 'action=delete') => new SkfiFloorException(409, '보호된 설비가 있는 배치도는 삭제할 수 없습니다.', $code),
                    $code === 'factory_model_missing' => new SkfiFloorException(409, '보관함에 없는 모델입니다. 다시 선택하세요.', $code),
                    // 전체 초기화 등 보호된 위치를 잃는 작업은 다시 불러와도 해결되지 않는다. 편집을 유지한다.
                    $code === 'floor_scope_conflict' => new SkfiFloorException(422, 'SKFI에서 보호된 설비가 있어 전체 초기화나 배치 형식 변경을 할 수 없습니다. 기존 배치에서 수정하세요.', $code),
                    $method === 'DELETE' => new SkfiFloorException(409, '배치도에서 사용 중인 모델입니다.'),
                    $method === 'POST' => new SkfiFloorException(409, 'SKFI 모델 보관 한도에 도달했습니다.'),
                    default => new SkfiFloorException(409, '배치도가 변경되었습니다. 최신 배치를 다시 불러오세요.'),
                },
                413 => new SkfiFloorException(413, '도면은 최대 2MB, 3D 모델은 삼각형 10만 개까지 지원합니다.'),
                429 => new SkfiFloorException(429, 'SKFI 요청 한도를 초과했습니다. 잠시 후 다시 시도하세요.'),
                default => new SkfiFloorException(502, 'SKFI에서 요청을 처리하지 못했습니다.'),
            };
        }
        if (! is_array($result)) {
            throw new SkfiFloorException(502, 'SKFI 응답 형식을 확인하세요.');
        }

        return $result;
    }

    public static function validFloorId(mixed $id): bool
    {
        return $id === 'default' || (is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id));
    }

    private function floorPath(string $id): string
    {
        if (! self::validFloorId($id)) {
            throw new SkfiFloorException(422, '배치도 식별자를 확인하세요.');
        }

        return $id === 'default' ? self::FLOOR : self::FLOOR.'?floor_id='.$id;
    }

    public function floor(string $id = 'default'): array
    {
        $floor = $this->call('GET', $this->floorPath($id));
        $data = $floor['data'] ?? null;
        if (! is_string($floor['revision'] ?? null) || ! array_key_exists('data', $floor)
            || ! is_array($floor['allowed_machine_ids'] ?? null) || ! array_is_list($floor['allowed_machine_ids'])
            || ($data !== null && (! in_array($data['version'] ?? null, [1, 2, 3], true)
                || ! is_array($data['pins'] ?? null) || ! array_is_list($data['pins'])))) {
            throw new SkfiFloorException(502, 'SKFI 배치도 형식을 확인하세요.');
        }
        if (($data['version'] ?? null) === 1 && (! is_int($data['columns'] ?? null) || $data['columns'] < 2
            || ! is_int($data['rows'] ?? null) || $data['rows'] < 2)) {
            throw new SkfiFloorException(502, 'SKFI 배치도의 격자 정보를 확인하세요.');
        }
        foreach ($data['pins'] ?? [] as $pin) {
            if (! is_string($pin['id'] ?? null) || ! is_string($pin['zone'] ?? null)
                || ($data['version'] === 1 && ! is_int($pin['slot'] ?? null))) {
                throw new SkfiFloorException(502, 'SKFI 배치도의 설비 정보를 확인하세요.');
            }
        }

        // 구버전 SKFI는 쿼리를 무시하므로 다른 도면에서 기본 배치도를 읽거나 덮어쓰지 않도록 한다.
        if (! array_key_exists('floor_id', $floor)) {
            if ($id !== 'default') {
                throw new SkfiFloorException(409, '여러 배치도를 사용하려면 SKFI를 업데이트하세요.');
            }

            return [
                'floor_id' => 'default', 'floors' => [['id' => 'default', 'name' => '기본 배치도']],
                'catalog_revision' => '', 'can_manage_floors' => false,
            ] + $floor;
        }

        if ($floor['floor_id'] !== $id || ! is_array($floor['floors'] ?? null) || ! array_is_list($floor['floors'])
            || ! is_string($floor['catalog_revision'] ?? null) || ! preg_match('/\A(?:[a-f0-9]{32})?\z/', $floor['catalog_revision'])) {
            throw new SkfiFloorException(502, 'SKFI 배치도 목록을 확인할 수 없습니다.');
        }
        $entries = [];
        foreach ($floor['floors'] as $entry) {
            if (! self::validFloorId($entry['id'] ?? null) || isset($entries[$entry['id']])
                || ! is_string($entry['name'] ?? null) || trim($entry['name']) === '') {
                throw new SkfiFloorException(502, 'SKFI 배치도 목록의 형식을 확인하세요.');
            }
            $entries[$entry['id']] = ['id' => $entry['id'], 'name' => $entry['name']];
        }
        if (! isset($entries['default'], $entries[$id])) {
            throw new SkfiFloorException(502, 'SKFI 배치도 목록에 현재 배치도가 없습니다.');
        }
        $floor['floors'] = array_values($entries);

        return $floor;
    }

    public function manage(string $action, string $id, array $body): array
    {
        if (! in_array($action, ['create', 'rename', 'delete'], true) || ! self::validFloorId($id)) {
            throw new SkfiFloorException(422, '배치도 관리 요청을 확인하세요.');
        }
        $path = self::FLOOR.'?action='.$action.($action === 'create' ? '' : '&floor_id='.$id);
        $result = $this->call('PUT', $path, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $changed = $result['floor_id'] ?? null;
        if (! self::validFloorId($changed) || ($action === 'create' ? $changed === 'default' : $changed !== $id)
            || ! is_string($result['catalog_revision'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $result['catalog_revision'])) {
            throw new SkfiFloorException(502, 'SKFI 배치도 목록 변경 결과를 확인할 수 없습니다. 목록을 다시 불러오세요.');
        }

        return ['floor_id' => $changed, 'catalog_revision' => $result['catalog_revision']];
    }

    // 저장 직전에는 모니터링 화면의 10초 캐시를 쓰지 않는다.
    public function machines(): array
    {
        $live = $this->call('GET', 'monitoring');
        if (! is_array($live['data'] ?? null) || ! array_is_list($live['data'])) {
            throw new SkfiFloorException(502, 'SKFI 설비 목록을 확인할 수 없습니다.');
        }

        return $live['data'];
    }

    // 브라우저는 SKFI와 직접 연결한다. 자격 증명, 경로, 쿼리가 있는 주소를 전달하지 않는다.
    public function streamUrl(bool $secure): string
    {
        $url = trim((string) config('services.skfi.websocket_url'));
        if ($url === '') {
            $url = preg_replace('/^http/', 'ws', trim((string) config('services.skfi.url')));
        }
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        if (! filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])
            || array_diff(array_keys($parts), ['scheme', 'host', 'port'])
            || ($parts['port'] ?? 1) < 1
            || ! in_array($parts['scheme'] ?? '', $secure ? ['wss'] : ['ws', 'wss'], true)) {
            throw new SkfiFloorException(503, 'SKFI WebSocket 주소를 확인하세요. HTTPS 화면에서는 WSS가 필요합니다.');
        }

        return $url.'/ws/monitoring';
    }

    public function streamTicket(string $origin, array $machines): array
    {
        $body = json_encode(compact('origin', 'machines'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $result = $this->call('POST', self::TICKET, $body);
        if (! is_string($result['ticket'] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $result['ticket'])
            || ($result['expires_in'] ?? null) !== 20) {
            throw new SkfiFloorException(502, 'SKFI 실시간 연결 응답을 확인할 수 없습니다.');
        }

        return ['ticket' => $result['ticket'], 'expires_in' => $result['expires_in']];
    }

    public function save(string $revision, ?array $data, string $id = 'default'): string
    {
        $json = json_encode(compact('revision', 'data'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new SkfiFloorException(422, '배치도의 입력값을 확인하세요.');
        }
        $result = $this->call('PUT', $this->floorPath($id), $json);
        if (! is_string($result['revision'] ?? null) || $result['revision'] === '') {
            throw new SkfiFloorException(502, 'SKFI 배치도의 저장 결과를 확인할 수 없습니다. 다시 불러오세요.');
        }

        return $result['revision'];
    }

    public function models(): array
    {
        $library = $this->call('GET', self::MODELS);
        if (! is_array($library['models'] ?? null) || ! array_is_list($library['models'])) {
            throw new SkfiFloorException(502, 'SKFI 모델 보관함을 확인할 수 없습니다.');
        }

        return $library;
    }

    // 좌표, 면 및 재질의 유효성은 SKFI가 검증한다. 여기서는 메시의 헤더와 길이를 확인한다.
    private function validMesh(string $mesh): bool
    {
        return strlen($mesh) >= 56 && strlen($mesh) <= self::MAX_MESH
            && in_array(substr($mesh, 0, 4), ['SKM1', 'SKM2'], true)
            && strlen($mesh) === 8 + 48 * unpack('V', $mesh, 4)[1];
    }

    public function model(string $id): string
    {
        $model = $this->call('GET', self::MODELS.'/'.$id);
        $mesh = is_string($model['mesh_base64'] ?? null) ? base64_decode($model['mesh_base64'], true) : false;
        if (($model['id'] ?? null) !== $id || $mesh === false || ! $this->validMesh($mesh)
            || hash('sha256', $mesh) !== $id || ($model['bytes'] ?? null) !== strlen($mesh)) {
            throw new SkfiFloorException(502, 'SKFI 3D 모델 데이터가 올바르지 않습니다.');
        }

        return $mesh;
    }

    public function upload(string $name, string $mesh): array
    {
        if (strlen($mesh) > self::MAX_MESH) {
            throw new SkfiFloorException(413, '모델은 삼각형 10만 개까지 지원합니다.');
        }
        if ($name === '' || mb_strlen($name) > 80 || ! $this->validMesh($mesh)) {
            throw new SkfiFloorException(422, '3D 모델의 이름과 메시 형식을 확인하세요.');
        }

        $result = $this->call('POST', self::MODELS.'?name='.rawurlencode($name), $mesh, 'application/octet-stream');
        if (($result['id'] ?? null) !== hash('sha256', $mesh)) {
            throw new SkfiFloorException(502, '3D 모델 저장 결과를 확인할 수 없습니다.');
        }

        return array_intersect_key($result, array_flip(['id', 'name', 'triangles', 'bytes']));
    }

    public function delete(string $id): array
    {
        $this->call('DELETE', self::MODELS.'/'.$id);

        return ['id' => $id];
    }
}
