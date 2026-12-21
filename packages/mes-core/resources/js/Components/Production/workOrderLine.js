// 작업지시서의 품목 줄 ( 화면 상태 ) — WorkOrderForm( 지시서 ) 과 WorkOrderLinePanel( 줄 편집 )이 함께 쓴다
//   줄 하나 = 지금의 작업지시 하나 ( 품목 · 수량 · 라우팅 · 공정 · 자재 · 생산 LOT · 수주 연결 )
import { route } from 'ziggy-js';
import { itemLabel } from '@core/Utils/format';

let keySeq = 0;
export const nextKey = () => ++keySeq;

export const blankOp = (extra = {}) => ({
    _key: nextKey(), work_order_op_idx: null, process_idx: '', routing_line_idx: null, source_routing_line_idx: null, start_date: '', due_date: '',
    crews: [blankCrew()],   // 「설비 - 작업자」 묶음 [{ _k, equipment_idx, worker_idxs }] ( 11-25 · 첫 묶음 = 대표 · 설비 없는 공정은 설비 '' 묶음 하나 )
    insp_first: 'N', insp_middle: 'N', insp_last: 'N', ...extra,
});

// 「설비 - 작업자」 묶음 ( 11-25 ) — 화면에서는 늘 한 줄 이상 ( 빈 줄 = 설비 미지정 · 작업자 없음 )
export const blankCrew = (equipment_idx = '') => ({ _k: nextKey(), equipment_idx, worker_idxs: [] });
const toCrews = (o) => {
    const list = Array.isArray(o.crews) ? o.crews
        : (o.equipment_idx || o.worker_idx ? [{ equipment_idx: o.equipment_idx, worker_idxs: o.worker_idx ? [o.worker_idx] : [] }] : []);
    const crews = list.map(c => ({ _k: nextKey(), equipment_idx: c.equipment_idx ?? '', worker_idxs: (c.worker_idxs ?? []).map(Number) }));
    return crews.length ? crews : [blankCrew()];
};
// 서버 공정 → 화면 공정
export const toOps = (list) => list.map(({ equipment_idx, worker_idx, crews, ...o }) => blankOp({
    ...o, start_date: o.start_date ?? '', due_date: o.due_date ?? '', crews: toCrews({ equipment_idx, worker_idx, crews }),
}));

export const blankLine = (extra = {}) => ({
    _key: nextKey(), work_order_idx: null, wo_no: '', lot_no: '', status: 'WAIT', source: 'MANUAL',
    item_idx: '', target_qty: '', scan_qty: 1, run_qty_mode: '', lot_rule_idx: '', routing_idx: '', ops: [], sources: [],
    spec_unit: '',          // 품목 단위 ( 줄 목록 「50 EA」 — 12-02 )
    bom: null,              // 품목을 새로 고를 때 받은 BOM 미리보기
    savedMaterials: [],     // 저장된 줄의 자재 사본
    savedItem: '',          // 저장된 품목 이름 ( 지금은 고를 수 없는 품목일 때 표시 )
    production_plan_idx: null, plan_no: '',   // 출처 생산계획 ( 계획에서 만든 지시 )
    rework: null,           // 부적합품 처리 ( 12-09 ) : { type: REMAKE · REWORK( 재작업 12-21 ) , defect_idx? , start_op_idx? } — defect_idx · start_op_idx 는 새로 만들 때만
    item_kind: '',          // 품목 소분류 ( SEMI = 반제품 표시 )
    parent_work_order_idx: null, parent_wo_no: '', parent_item: '',   // 저장된 반제품 지시의 부모( 완제품 지시 ) — 이력
    // 반제품 함께 지시 ( 저장 전 화면에서만 ) : _semiOf = 이 반제품을 쓰는 완제품 줄의 _key · _semiPer = 완제품 1개당 · _semiAuto = 자동으로 넣은 수량( 같으면 완제품 수량을 따라간다 )
    _semiOf: null, _semiPer: null, _semiAuto: null, _semiStock: null,
    _semiParts: null,       // 완제품 줄 : 서버가 준 하위 반제품 목록 ( 체크를 다시 켤 때 )
    ...extra,
});

// 서버의 줄( toForm ) → 화면 줄
export const lineFromServer = (o) => blankLine({
    work_order_idx: o.work_order_idx, wo_no: o.wo_no, lot_no: o.lot_no, status: o.status, source: o.source,
    item_idx: o.item_idx, target_qty: String(o.target_qty), scan_qty: String(o.scan_qty), run_qty_mode: o.run_qty_mode ?? '',
    lot_rule_idx: o.lot_rule_idx ?? '', routing_idx: o.routing_idx ?? '',
    ops: toOps(o.ops), sources: o.sources.map(s => ({ ...s, qty: String(s.qty_in) })),
    savedMaterials: o.materials ?? [], savedItem: o.item_spec ? `${itemLabel(o)} · ${o.item_spec}` : itemLabel(o),
    production_plan_idx: o.production_plan_idx ?? null, plan_no: o.plan_no ?? '',
    rework: o.rework ? { type: o.rework } : null,
    item_kind: o.item_kind ?? '',
    spec_unit: o.spec_unit ?? '',
    parent_work_order_idx: o.parent_work_order_idx ?? null,
    parent_wo_no: o.parent_wo_no ?? '', parent_item: o.parent_item ?? '',
    _origLastOp: o.ops.at(-1)?.work_order_op_idx ?? null,   // 진행 중 지시 : 저장 때 마지막 공정이 바뀌는지 ( 12-09 )
});

// 진행 중 지시에서 뒤 공정을 빼 시작된 공정이 마지막이 되는가 ( 12-09 ) — 그 공정 · 실적 합 · 모든 공정 완료 여부 ( 아니면 null )
export const finishInfo = (l) => {
    const last = l.ops.at(-1);
    if (l.status !== 'RUN' || !last?.locked || last.work_order_op_idx === l._origLastOp) return null;
    return { op: last, qty: Number(last.qty) || 0, allDone: l.ops.every(o => o.status === 'DONE') };
};

// 품목을 고르면 : 품목 공정( ② ) · 사용 중 BOM · 회당 상승 기본값 ( 다른 품목의 수주 줄은 뺀다 )
//   수주 줄을 주면 그 줄의 수주 공정( ③ ) — docs/라우팅-3단계-설계.md
//   받은 값을 돌려준다 ( semi_parts — 하위 반제품 : 지시서의 "반제품 함께 지시" )
export async function applyItemDefaults(line, itemIdx, { isNew = true, salesOrderLineIdx = null } = {}) {
    const { data } = await window.axios.get(route('production.workOrder.itemDefaults'), {
        params: { item_idx: itemIdx, ...(salesOrderLineIdx ? { sales_order_line_idx: salesOrderLineIdx } : {}) },
    });
    line.routing_idx = data.routing_idx ?? '';
    line.ops         = toOps(data.ops ?? []);
    line.bom         = data.bom;
    line.spec_unit   = data.spec_unit ?? '';
    if (isNew) line.scan_qty = data.scan_qty ?? 1;
    line.sources = [];
    return data;
}

// 수주 줄을 처음 담을 때 : 공정 · 자재를 그 줄의 수주 공정( ③ ) · 수주 자재로 ( 수량은 그대로 )
export async function applyOrderRouting(line, salesOrderLineIdx) {
    const { data } = await window.axios.get(route('production.workOrder.itemDefaults'), {
        params: { item_idx: line.item_idx, sales_order_line_idx: salesOrderLineIdx },
    });
    line.routing_idx = data.routing_idx ?? '';
    line.ops         = toOps(data.ops ?? []);
    line.bom         = data.bom;   // 자재도 그 줄의 수주 자재로 ( 저장하면 다시 복사 )
    line.spec_unit   = data.spec_unit ?? line.spec_unit;
}

// 같은 지시에 담을 수 있는 수주 줄 : 공정 순서( routing_key ) · 자재 구성( material_key )이 첫 수주 줄과 같아야 한다
export const sameRouting = (line, soLine) => !line.sources.length
    || ((line.sources[0].routing_key ?? '') === (soLine.routing_key ?? '') && (line.sources[0].material_key ?? '') === (soLine.material_key ?? ''));

// 저장 payload 의 줄
export const linePayload = (l) => ({
    work_order_idx: l.work_order_idx,
    source:       l.sources.length ? 'ORDER' : l.source,
    item_idx:     l.item_idx === '' ? null : Number(l.item_idx),
    target_qty:   l.target_qty === '' ? null : l.target_qty,
    scan_qty:     l.scan_qty === '' ? null : l.scan_qty,
    run_qty_mode: l.run_qty_mode || null,   // 실적 기본 수량 ( 12-08 )
    lot_rule_idx: l.lot_rule_idx === '' ? null : Number(l.lot_rule_idx),
    routing_idx:  l.routing_idx === '' ? null : Number(l.routing_idx),
    ops: l.ops.map(o => ({
        work_order_op_idx: o.work_order_op_idx, process_idx: Number(o.process_idx), routing_line_idx: o.routing_line_idx,
        // 「설비 - 작업자」 묶음 ( 11-25 ) — 빈 줄은 뺀다 · 대표 칸 = 첫 설비 · 첫 작업자 ( 서버도 같은 규칙 )
        crews: o.crews.filter(c => c.equipment_idx !== '' || c.worker_idxs.length)
            .map(c => ({ equipment_idx: c.equipment_idx === '' ? null : Number(c.equipment_idx), worker_idxs: c.worker_idxs.map(Number) })),
        start_date: o.start_date || null, due_date: o.due_date || null, insp_first: o.insp_first, insp_middle: o.insp_middle, insp_last: o.insp_last,
    })),
    sources: l.sources.map(s => ({ sales_order_line_idx: s.sales_order_line_idx, qty: s.qty === '' ? null : s.qty })),
    production_plan_idx: l.production_plan_idx ?? null,
    finish_warehouse_idx: l._finishWh ? Number(l._finishWh) : null,   // 시작된 공정에서 마무리할 때 입고 창고 ( 12-09 · 저장 확인창에서 )
    ...(l.rework?.defect_idx && !l.work_order_idx ? { rework: { defect_idx: l.rework.defect_idx, action: l.rework.type, start_op_idx: l.rework.start_op_idx ?? null } } : {}),
});
