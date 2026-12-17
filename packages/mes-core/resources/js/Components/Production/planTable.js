// 계획 · 작업지시 날짜 표( PlanTimeline )의 열 · 색 · 글자 — 생산계획관리 ( 테이블 ) 와 배치 창( PlanTablePlacer )이 같이 쓴다 ( 12-17 )
//   줄 = 서버 production.planTable.list 의 rows ( kind PLAN 계획 · WO 작업지시 품목 )
import { planStatusLabel } from '@core/Components/Production/planCodes';
import { fmtNum, itemLabel, withSpec } from '@core/Utils/format';
import { addDays, parseYmd, todayYmd } from '@core/Utils/calendar';
import { COLORS, PLAN_TONE } from '@core/Utils/colors';

export const KINDS = {
    PLAN: { label: '계획', color: PLAN_TONE.plan.fill, text: PLAN_TONE.plan.text },
    WO:   { label: '지시', color: PLAN_TONE.run.fill, text: COLORS.white },
};
const DONE_COLOR = PLAN_TONE.done.fill;
const LATE_COLOR = PLAN_TONE.late.fill;   // 기한이 지났는데 안 끝난 작업지시 ( 달력의 지연과 같음 )
export const LEGEND = [
    { label: '계획', color: KINDS.PLAN.color },
    { label: '작업지시 ( 진행 중 )', color: KINDS.WO.color },
    { label: '작업지시 완료', color: DONE_COLOR },
    { label: '작업지시 ( 지연 )', color: LATE_COLOR },
];
export const barColor = (r) => r.kind !== 'WO' ? KINDS.PLAN.color : r.finished ? DONE_COLOR : isOver(r) ? LATE_COLOR : KINDS.WO.color;

const WO_STATUS = { WAIT: '대기', RUN: '진행', DONE: '완료' };
export const statusLabel = (r) => r.kind === 'PLAN' ? planStatusLabel(r.status) : (WO_STATUS[r.status] ?? r.status);

// 보는 기간
export const LENGTHS  = [{ days: 14, label: '2주' }, { days: 28, label: '4주' }, { days: 56, label: '8주' }, { days: 91, label: '13주' }];
export const mondayOf = (date) => addDays(date, -((parseYmd(date).getDay() + 6) % 7));

// ---- 왼쪽 항목 ( full = [자세히] 를 켰을 때만 ) ----
const today     = todayYmd();
const isOver    = (r) => !r.finished && r.end_date < today;         // 기한이 지났는데 안 끝남
const isAfter   = (r) => !!r.due_date && r.end_date > r.due_date;   // 완료예정이 납기보다 늦음
const md        = (s) => s ? (s.slice(0, 4) === today.slice(0, 4) ? s.slice(5) : s.slice(2)) : '';   // 다른 해면 27-01-05
const equipText = (s) => { const a = (s || '').split(', ').filter(Boolean); return a.length > 1 ? `${a[0]} 외 ${a.length - 1}` : (a[0] ?? ''); };
export const COLS = [
    { name: 'kind',    header: '구분',     width: 54,  align: 'text-center' },
    { name: 'no',      header: '번호',     width: 130, text: r => r.no, full: true },
    { name: 'equip',   header: '설비',     width: 96,  text: r => equipText(r.equipment), full: true },
    { name: 'partner', header: '고객',     width: 92,  text: r => r.partner, full: true },
    { name: 'code',    header: '품번',     width: 96,  text: r => r.item_code },
    { name: 'name',    header: '품명',     width: 120, text: r => r.item_name },
    { name: 'qty',     header: '수량',     width: 66,  align: 'text-right', text: r => fmtNum(r.qty) },
    { name: 'op',      header: '공정',     width: 44,  align: 'text-center', text: r => r.op_total ? `${r.op_done}/${r.op_total}` : '', full: true },
    { name: 'end',     header: '완료예정', width: 76,  align: 'text-center', text: r => md(r.end_date), cls: r => isOver(r) || isAfter(r) ? 'text-red-600 font-semibold' : '' },
    { name: 'due',     header: '납기',     width: 76,  align: 'text-center', text: r => md(r.due_date) },
    { name: 'status',  header: '상태',     width: 66,  align: 'text-center', text: r => statusLabel(r), full: true },
];

export const rowTitle = (r) => [
    `${r.kind === 'PLAN' ? '생산계획' : '작업지시'} ${r.no} · ${statusLabel(r)}${r.plan_no ? ` ( 계획 ${r.plan_no} )` : ''}`,
    `${r.start_date} ~ ${r.end_date}${r.due_date ? ` · 납기 ${r.due_date}` : ''}`,
    `${withSpec(itemLabel(r), r.item_spec)} · ${fmtNum(r.qty)} ${r.spec_unit ?? ''}${r.plan?.directed_qty > 0 ? ` ( 계획 ${fmtNum(r.plan.qty)} 중 지시 안 한 수량 )` : ''}`,
    [r.partner, r.order_no].filter(Boolean).join(' · '),
    r.equipment ? `설비 ${r.equipment}` : '',
].filter(Boolean).join('\n');
