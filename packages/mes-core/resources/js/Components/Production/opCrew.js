// 작업지시에서 정한 설비 · 작업자 묶음( op.crews = [{ equipment_idx, worker_idxs }] )으로 실적 · 작업 시작 창의 기본값 ( 12-02 )
//   1) 로그인한 사람이 지정 작업자면 → 나 + 내 묶음의 설비
//   2) 아니면 → 첫 묶음의 설비 + 그 묶음의 첫 작업자 ( 작업자 없는 묶음이면 로그인 계정 )
//   3) 정한 게 없으면 → 대표 설비( op.equipment_idx ) + 로그인 계정 ( 예전과 같다 )
//   skip : 이미 진행 중인 [{ equipment_idx, operator_idx }] — 작업 시작 창은 그 묶음을 건너뛰고 다음 묶음으로 ( 같은 설비 · 작업자 중복 시작은 막히므로 )
const same = (a, b) => String(a ?? '') === String(b ?? '');

function crewPairs(op) {
    const out = [];
    (op?.crews ?? []).forEach(c => {
        const ws = c.worker_idxs?.length ? c.worker_idxs : [null];
        ws.forEach(w => out.push({ equipment_idx: c.equipment_idx ?? '', operator_idx: w ?? '' }));
    });
    return out.filter(p => p.equipment_idx !== '' || p.operator_idx !== '');
}

export function crewDefault(op, me, { skip = [] } = {}) {
    const pairs = crewPairs(op);
    if (!pairs.length) return { equipment_idx: op?.equipment_idx ?? '', operator_idx: me ?? '' };
    const resolved = pairs.map(p => ({ equipment_idx: p.equipment_idx, operator_idx: p.operator_idx === '' ? (me ?? '') : p.operator_idx }));
    const ordered  = [...resolved.filter(p => same(p.operator_idx, me)), ...resolved.filter(p => !same(p.operator_idx, me))];
    const busy = (p) => skip.some(s => same(s.equipment_idx, p.equipment_idx) && same(s.operator_idx, p.operator_idx));
    return ordered.find(p => !busy(p)) ?? ordered[0];
}

// 설비를 바꿨을 때 : 지금 작업자가 그 설비 묶음에 없으면 그 묶음의 첫 작업자 ( 묶음이 없거나 작업자가 없으면 null = 그대로 )
export function crewWorkerFor(op, equipmentIdx, currentWorker) {
    const crew = (op?.crews ?? []).find(c => same(c.equipment_idx, equipmentIdx));
    if (!crew || !crew.worker_idxs?.length) return null;
    if (crew.worker_idxs.some(w => same(w, currentWorker))) return null;
    return crew.worker_idxs[0];
}
