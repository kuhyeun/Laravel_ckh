import { route } from 'ziggy-js';

const modelPath = /^\/v1\/factory-models(?:\/([0-9a-f]{64}))?$/;
export const floorPath = '/v1/mobile-layout/floor';

export async function requestFloorTicket(floorId, token, signal) {
    const { data } = await window.axios.post(route('production.monitor.location.stream'),
        { layout_token: token }, { params: { floor_id: floorId }, signal, background: true, timeout: 10000 });
    return data;
}

// SKFI 편집기의 요청 중 배치도·모델 API만 같은 출처의 MES 메뉴 권한으로 보낸다.
export function createFloorApi(manage, floorId) {
    const prefix = manage ? 'config.equipment.' : 'production.monitor.location.';
    return async (path, options = {}) => {
        const { method = 'GET', signal, body, responseType, params } = options;
        const [resource, query] = path.split('?');
        const model = resource.match(modelPath);
        const id = model?.[1];
        const config = { method, signal, responseType, params: { ...params, floor_id: floorId }, background: true, timeout: 30000 };
        let name;
        if (resource === floorPath && method === 'GET') {
            name = 'layout';
        } else if (manage && resource === floorPath && method === 'POST') {
            name = 'layout.manage';
            config.params = {};
            config.data = { ...body, floor_id: floorId };
        } else if (manage && resource === floorPath && method === 'PUT') {
            name = 'layout.save';
            config.method = 'POST';
            config.data = body;
        } else if (model && method === 'GET') {
            name = id ? 'models.show' : 'models';
        } else if (manage && model && !id && method === 'POST') {
            name = 'models.upload';
            config.params = { name: new URLSearchParams(query).get('name') };
            config.headers = { 'Content-Type': 'application/octet-stream' };
            config.data = body;
        } else if (manage && id && method === 'DELETE') {
            name = 'models.delete';
        } else {
            throw new Error('허용되지 않은 배치도 요청입니다.');
        }

        try {
            const { data } = await window.axios({ ...config, url: route(prefix + name, id ? { id } : {}) });
            if (!data || typeof data !== 'object') throw new Error();
            return data;
        } catch (error) {
            if (signal?.aborted) throw error;
            const { status, data } = error.response ?? {};
            const fallback = status === 403 ? 'MES 메뉴 권한과 SKFI 배치도 API 권한을 확인하세요.'
                : status === 413 ? '파일 크기가 서버의 업로드 제한을 초과했습니다.'
                : 'SKFI에 연결할 수 없습니다. 서버 주소와 API 키를 확인하세요.';
            const message = typeof data?.message === 'string' && (status < 500 || data.code === 'skfi_floor')
                ? data.message : fallback;
            throw Object.assign(new Error(message), { status, code: data?.code, requestPath: resource });
        }
    };
}

// SKFI에서 내보낸 JSON을 가져올 때만 설비관리의 PLC 코드 조회 권한을 사용한다.
// 저장할 때는 서버가 같은 시점의 PLC 연결과 배치 버전을 다시 확인한다.
export async function importFloorPins(plan, allowed, signal) {
    const { data } = await window.axios.get(route('config.equipment.list'), {
        params: { is_use: 'Y' }, signal, timeout: 15000,
    });
    const key = id => String(id ?? '').trim().toLowerCase();
    const mapping = new Map();
    for (const equipment of data.equipments) {
        const id = 'mes-' + equipment.equipment_idx;
        const code = key(equipment.plc_code);
        if (code && allowed.has(id)) mapping.set(code, id);
    }
    if (!mapping.size) throw new Error('설비가 포함된 SKFI 파일은 PLC 코드를 조회할 수 있는 관리자가 가져올 수 있습니다. 연결된 설비를 확인하세요.');
    const pins = [];
    const seen = new Set();
    for (const pin of plan.pins) {
        const id = mapping.get(key(pin.id));
        if (!id) continue;
        if (seen.has(id)) throw new Error('같은 설비가 배치 파일에 두 번 들어 있습니다.');
        pins.push({ ...pin, id });
        seen.add(id);
    }
    if (!pins.length) throw new Error('파일의 설비 ID와 일치하는 PLC 코드가 없습니다.');
    plan.pins = pins;
}

// 편집기와 3D 뷰어가 동일한 SKFI 모듈과 스타일을 공유한다.
let assets;
export function loadFloorAssets() {
    if (!assets) {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = '/skfi-floor/floor.css';
        const style = new Promise((resolve, reject) => {
            link.onload = resolve;
            link.onerror = reject;
            document.head.appendChild(link);
        });
        // 개발 중에는 이 모듈만 Vite에서 내려오므로 배치도 JS도 CSS와 같은 MES 주소에서 읽는다.
        const entry = new URL('floor.js?v=multiple-floors', link.href).href;
        assets = Promise.all([import(/* @vite-ignore */ entry), style])
            .then(([module]) => module)
            .catch(() => {
                link.remove();
                assets = null;
                throw new Error('공장 배치도 화면을 불러오지 못했습니다. MES의 SKFI 화면 파일을 확인하세요.');
            });
    }
    return assets;
}
