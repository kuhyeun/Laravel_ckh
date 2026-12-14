// 외주 공정 출고 건 상태 ( 11-25 · MES_1125 #6 — 공정실적관리 개편 ) — SubconOpModal · OpResultWoModal 이 같이 쓴다
import { route } from 'ziggy-js';
import SubconInspectionForm from '@core/Components/Outsourcing/SubconInspectionForm.vue';
import { showAlert } from '@core/Utils/message';
import { failMsg } from '@core/Composables/useToast';

// 출고 건 → 상태 ( 출고 중 · 검사 대기 · 일부 입고 · 입고 완료 · 취소 )
export function subconState(s) {
    if (s.is_canceled) return { label: '취소', cls: 'bg-red-50 text-red-600' };   // 12-14 : 연한 빨강 ( 줄은 취소선 · 배지는 inline-block 이라 선이 안 그어진다 )
    if (s.waiting > 0) return { label: '검사 대기', cls: 'bg-amber-50 text-amber-700' };
    if (!(s.received_qty > 0)) return { label: '출고 중', cls: 'bg-blue-50 text-blue-700' };
    if (s.left_qty > 1e-6) return { label: '일부 입고', cls: 'bg-amber-50 text-amber-700' };
    return { label: '입고 완료', cls: 'bg-green-50 text-green-700' };
}

// 이 공정의 출고 건 ( 외주 입고 화면 목록 API — 지시 번호로 찾고 공정으로 거른다 · 취소 포함 )
export async function loadSubconIssues(woNo, opIdx) {
    const { data } = await window.axios.get(route('outsourcing.receipt.issues'), {
        params: { keyword: woNo, search_field: 'wo_no', include_canceled: 1, perPage: 200, _t: Date.now() },
    });
    return (data.rows ?? []).filter(r => r.work_order_op_idx === opIdx);
}

// 검사 대기 입고 → 외주 품질검사 창 ( 12-14 · SubconOpModal [검사] · 공정실적 창 입고 내역 [검사] )
//   receiptIdx 가 있으면 그 입고 · 없으면 그 출고( issueIdx )의 검사 대기 중 먼저 들어온 것 → 없으면 false
//   검사 창 · 선택지는 외주 품질검사 화면과 같다 ( outsourcing.inspection.* — 권한은 부르는 쪽이 ctx.subcon_inspect 로 거른다 )
export async function openSubconInspection(modalStore, { woNo, opIdx, issueIdx = null, receiptIdx = null }, onDone) {
    const [fd, rows] = await Promise.all([
        window.axios.get(route('outsourcing.inspection.formData')).then(({ data }) => data),
        window.axios.get(route('outsourcing.inspection.receipts'), {
            params: { keyword: woNo, search_field: 'wo_no', status: 'WAIT', perPage: 200, _t: Date.now() },
        }).then(({ data }) => data.rows ?? []),
    ]);
    const row = rows.find(r => r.work_order_op_idx === opIdx
        && (!issueIdx || r.subcon_issue_idx === issueIdx) && (!receiptIdx || r.subcon_receipt_idx === receiptIdx));
    if (!row) return false;
    modalStore.open(SubconInspectionForm, {
        modalTitle: `외주 품질검사 [ ${row.receipt_no} ]`,
        receipt: row, inspectors: fd.inspectors ?? [], me: fd.me ?? '', now: fd.now, canWrite: true,
        onDone,
    }, { size: 'lg', closeOnClickOutside: false });
    return true;
}

// [출고 취소] ( 12-14 · SubconOpModal · 공정실적 창 외주 이력 ) — 입고( 검사 대기 포함 )가 없는 출고만 · 외주 출고 화면과 같은 API
export const canCancelIssue = (s) => !s.is_canceled && !(s.received_qty > 0) && !(s.waiting > 0);
export async function cancelSubconIssue(s, showFlash) {
    const r = await showAlert('출고 취소', `${s.issue_no} ( ${s.partner_name ?? ''} · ${s.qty} ) 출고를 취소합니다.\n앞 공정으로 수량이 돌아가고, 다시 외주 출고할 수 있습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return false;
    try {
        await window.axios.post(route('outsourcing.issue.cancel'), { subcon_issue_idx: s.subcon_issue_idx });
        showFlash(`${s.issue_no} 출고를 취소했습니다.`);
        return true;
    } catch (e) {
        showFlash(e.response?.status === 403 ? '외주 출고 취소 권한이 없습니다.' : failMsg(e), true);
        return false;
    }
}
