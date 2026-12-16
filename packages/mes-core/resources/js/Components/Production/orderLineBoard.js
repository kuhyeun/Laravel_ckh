// [수주 목록] 탭 ( 12-16 · 생산계획관리 · 작업지시관리 ) — 탭 숫자 · 고른 수주 줄 → 등록 창에 넘길 값
import { route } from 'ziggy-js';
import { withSpec } from '@core/Utils/format';
import { todayYmd } from '@core/Utils/calendar';

export const BOARD_ROUTES = { plan: 'production.plan.orderBoard', workOrder: 'production.workOrder.orderBoard' };

// 탭 숫자 = 미계획 / 미작업지시 건수 ( 못 불러오면 0 — 숫자만 )
export async function openOrderCount(kind) {
    try {
        return (await window.axios.get(route(BOARD_ROUTES[kind]), { params: { count: 1 } })).data.count ?? 0;
    } catch (e) {
        return 0;
    }
}

// 생산계획 등록 창 : 담을 수주 줄( 남은 수량 ) · 시작 = 오늘 · 완료 = 가장 이른 납품일( 지났으면 오늘 )
export function planPreset(rows) {
    const today = todayYmd();
    const due = rows.map(r => r.due_date).filter(Boolean).sort()[0] ?? today;
    return {
        start_date: today, end_date: due > today ? due : today,
        lines: rows.map(r => ({ ...r, qty: String(r.remain_qty), directed_qty: 0 })),
    };
}

// 작업지시서 등록 창( prefill ) : 계획이 있는 수량은 그 계획에 이어진 줄로 · 나머지는 품목 · 공정 · 자재가 같은 것끼리 한 줄로
//   날짜 : 모두 계획에서 온 줄이면 계획 날짜 · 아니면 착수 = 오늘( 창 기본 ) · 기한 = 가장 이른 납품일
export function workOrderPrefill(rows) {
    const groups = new Map();
    const add = (key, r, qty, plan) => {
        if (!groups.has(key)) {
            groups.set(key, {
                item_idx: r.item_idx, item_label: withSpec(`${r.item_code} ${r.item_name}`, r.item_spec), target_qty: 0, sources: [],
                ...(plan ? { production_plan_idx: plan.production_plan_idx, plan_no: plan.plan_no } : {}),
            });
        }
        const g = groups.get(key);
        g.target_qty = Number((g.target_qty + qty).toFixed(6));
        g.sources.push({ sales_order_line_idx: r.sales_order_line_idx, order_no: r.order_no, line_no: r.line_no, partner_name: r.partner_name, due_date: r.due_date, remaining: qty, qty });
    };
    const plans = [];
    let noPlan  = false;
    for (const r of rows) {
        let left = r.remain_qty;
        for (const p of r.plans ?? []) {
            const q = Number(Math.min(left, p.remain_qty).toFixed(6));
            if (q <= 0) continue;
            add(`P${p.production_plan_idx}`, r, q, p);
            plans.push(p);
            left = Number((left - q).toFixed(6));
        }
        if (left > 0) {
            add(`N|${r.item_idx}|${r.routing_key}|${r.material_key}`, r, left, null);
            noPlan = true;
        }
    }
    const out = { lines: [...groups.values()] };
    if (!noPlan && plans.length) {
        out.start_date = plans.map(p => p.start_date).sort()[0];
        out.due_date   = plans.map(p => p.end_date).sort().at(-1);
    } else {
        out.due_date = rows.map(r => r.due_date).filter(Boolean).sort()[0];
    }
    return out;
}
