// 생산계획 동작 ( 생산계획관리 달력 · 목록 / 생산계획관리 ( 테이블 ) 공용 · 12-17 — ProductionPlan.vue 에서 옮김 )
//   계획 등록 · 수정 창 / 수주 목록에서 등록 / 고른 계획 → 작업지시서 / 고른 계획 삭제
//   canWrite · canDelete : 생산계획 권한( ref · computed ) · checked : 고른 계획 번호 Set( reactive ) · reload : 저장 · 삭제 뒤 다시 불러오기
//   placeIn : 등록 창의 일정 배치 — calendar 달력 · table 테이블
//   movePlan : 막대를 끌어 놓은 날짜로 저장 ( 바로 옮겨 보이고 실패하면 되돌린다 )
import { ref } from 'vue';
import { route } from 'ziggy-js';
import ProductionPlanForm from '@core/Components/Production/ProductionPlanForm.vue';
import PlanDirectChoice from '@core/Components/Production/PlanDirectChoice.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import { planPreset } from '@core/Components/Production/orderLineBoard';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { withSpec, itemLabel } from '@core/Utils/format';

export function usePlanActions({ canWrite, canDelete, checked, reload, placeIn = 'calendar' }) {
    const modalStore = useModalStore();
    const { showFlash } = useToast();
    const busy = ref(false);

    // 고른 수주 품목 → 계획 등록 창 ( 품목 · 공정 · 자재가 다르면 저장할 때 계획 여러 건으로 나뉜다 )
    function openFromOrders(rows) { openForm(null, '', planPreset(rows)); }

    // ---- 창 ----
    function openForm(p, presetDate = '', preset = null) {
        modalStore.open(ProductionPlanForm, {
            placeIn, plan: p, presetDate, preset, canWrite: canWrite.value, canDelete: canDelete.value,
            onSaved: (saved, warnings, list = []) => {
                reload();
                if (saved) {
                    // 여러 품목을 한 번에 등록하면 계획 여러 건 ( 12-03 )
                    const base = list.length > 1 ? `계획 ${list.length}건( ${list.map(p => p.plan_no).join(' · ')} )을 등록했습니다.` : `${saved.plan_no} 를 저장했습니다.`;
                    showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
                } else {
                    showFlash('계획을 지웠습니다.');
                }
            },
            modalTitle: p ? `생산계획 [ ${p.plan_no} ]` : '생산계획 등록',
        }, { size: 'xl', closeOnClickOutside: false });
    }

    // 고른 계획 → 작업지시서 ( 12-15 ) — 2건 이상이면 「계획마다 따로 / 하나로 묶기」를 먼저 고른다 ( PlanDirectChoice )
    //   따로 : 계획마다 작업지시서 창을 차례로 ( 착수 · 기한 = 그 계획 날짜 · 창 제목 「1 / 2」 ) — 저장하면 다음 창 · 중간에 닫으면 남은 계획은 체크된 채
    //   묶기 : 지시서 하나 · 계획마다 줄 하나 · 착수 = 가장 이른 시작 · 기한 = 가장 늦은 완료 ( 전과 같음 )
    //   줄 = 남은 계획 수량 · 그 계획의 수주 줄들 ( 줄마다 남은 몫 )
    const planLine = (p) => ({
        item_idx: p.item_idx,
        item_label: withSpec(itemLabel(p), p.item_spec),
        target_qty: p.remain_qty,
        production_plan_idx: p.production_plan_idx,
        plan_no: p.plan_no,
        sources: (p.sources ?? []).filter(x => x.remain_qty > 0).map(x => ({
            sales_order_line_idx: x.sales_order_line_idx, order_no: x.order_no, line_no: x.line_no,
            partner_name: x.partner_name, due_date: x.due_date, remaining: x.remain_qty, qty: x.remain_qty,
        })),
    });
    function openWorkOrder(rows) {
        if (!rows.length) return;
        if (rows.length === 1) return openPlanSheet(rows, rows, 0, []);
        modalStore.open(PlanDirectChoice, {
            plans: rows,
            onNext: (mode) => mode === 'merge'
                ? openMerged(rows)
                : (() => { const queue = [...rows].sort((a, b) => (a.start_date + a.plan_no).localeCompare(b.start_date + b.plan_no)); openPlanSheet(queue, queue, 0, []); })(),
            modalTitle: `작업지시 만들기 [ 생산계획 ${rows.length}건 ]`,
        }, { size: 'lg' });
    }
    function openMerged(rows) {
        modalStore.open(WorkOrderForm, {
            placeIn,
            prefill: {
                start_date: rows.map(p => p.start_date).sort()[0],
                due_date:   rows.map(p => p.end_date).sort().at(-1),
                lines: rows.map(planLine),
            },
            canWrite: true,
            onSaved: (sheet) => {
                checked.clear();
                reload();
                showFlash(`작업지시서 ${sheet.sheet_no} 를 만들었습니다.`);
            },
            modalTitle: `작업지시서 등록 [ 생산계획 ${rows.length}건 ]`,
        }, { size: 'xl', closeOnClickOutside: false });
    }
    // 계획 하나 → 지시서 하나 ( queue 의 i 번째 ) — 저장하면 다음 계획
    function openPlanSheet(queue, all, i, made) {
        const p = queue[i];
        const n = queue.length;
        modalStore.open(WorkOrderForm, {
            placeIn,
            prefill: { start_date: p.start_date, due_date: p.end_date, lines: [planLine(p)] },
            canWrite: true,
            onSaved: (sheet, warnings, opts) => {
                if (opts?.silent || sheet?.canceled || sheet?.canceled_line) return;   // 새 지시서 저장만
                checked.delete(p.production_plan_idx);
                made.push(sheet.sheet_no);
                reload();
                if (i + 1 < n) {
                    showFlash(`작업지시서 ${sheet.sheet_no} 를 만들었습니다. ( ${i + 1} / ${n} )`);
                    setTimeout(() => openPlanSheet(queue, all, i + 1, made));   // 지금 창이 닫힌 뒤 다음 창
                } else {
                    showFlash(n > 1 ? `작업지시서 ${made.length}건( ${made.join(' · ')} )을 만들었습니다.` : `작업지시서 ${sheet.sheet_no} 를 만들었습니다.`);
                }
            },
            modalTitle: n > 1 ? `작업지시서 등록 [ ${p.plan_no} · ${i + 1} / ${n} ]` : `작업지시서 등록 [ ${p.plan_no} ]`,
        }, { size: 'xl', closeOnClickOutside: false });
    }

    // rows : 같은 계획을 가리키는 객체들 ( 달력은 계획 하나 · 테이블은 줄과 그 안의 계획 )
    async function movePlan(p, start, end, rows = [p]) {
        const before = { start_date: p.start_date, end_date: p.end_date };
        const put = (d) => rows.forEach(x => Object.assign(x, d));
        put({ start_date: start, end_date: end });
        try {
            await window.axios.post(route('production.plan.move'), { production_plan_idx: p.production_plan_idx, start_date: start, end_date: end });
            // 한쪽 날짜만 바뀌면 기간을 늘리거나 줄인 것
            const resized = before.start_date === start || before.end_date === end;
            showFlash(`${p.plan_no} : ${start} ~ ${end} 로 ${resized ? '기간을 바꿨습니다' : '옮겼습니다'}.`);
        } catch (err) {
            put(before);
            showFlash(err.response?.status === 422 ? Object.values(err.response.data.errors ?? {}).flat().join(' / ') : '옮기지 못했습니다.', true);
        }
    }

    async function removeChecked() {
        const ids = [...checked];
        const r = await showAlert('계획 삭제', `고른 계획 ${ids.length}건을 지웁니다.\n( 작업지시가 있는 계획은 지울 수 없습니다 · 취소된 지시만 있으면 계획 취소 )`, 'warning', 'confirm');
        if (!r.isConfirmed) return;
        busy.value = true;
        try {
            const { data } = await window.axios.post(route('production.plan.del'), { production_plan_idxs: ids });
            checked.clear();
            reload();
            showFlash(`삭제 ${data.deleted}건` + (data.canceled ? ` · 취소 ${data.canceled}건` : ''));
        } catch (e) {
            const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ') : '지우지 못했습니다.';
            showFlash(msg, true);
        } finally {
            busy.value = false;
        }
    }

    return { busy, openForm, openFromOrders, openWorkOrder, movePlan, removeChecked };
}
