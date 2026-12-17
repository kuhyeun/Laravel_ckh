// 생산계획 상태 ( 화면 상태 — 서버 ProductionPlan::DISPLAY_STATUSES ) · 색은 STATUS_COLOR ( style-guide §7 )
import { COLORS, PLAN_TONE, STATUS_COLOR } from '@core/Utils/colors';
import { itemLabel, itemMain } from '@core/Utils/format';

// color : 글자( 목록 상태 칸 ) · 달력 막대 ( 11-25 · MES_1125 #4 — 계획은 점선 / 작업지시는 색을 채운 막대로 서로 바꿨다 )
//   tone : 막대 색 { fill 바탕 · line 점선 테두리 · text 글자 } — 색은 PLAN_TONE ( colors.js )
export const PLAN_STATUSES = [
    { value: 'PLANNED',  label: '계획',      color: STATUS_COLOR.active,    tone: PLAN_TONE.plan },
    { value: 'PARTIAL',  label: '지시 일부', color: STATUS_COLOR.attention, tone: PLAN_TONE.plan },
    { value: 'DIRECTED', label: '지시 완료', color: STATUS_COLOR.done,      tone: PLAN_TONE.plan },
    { value: 'CANCELED', label: '취소',      color: STATUS_COLOR.off,       tone: PLAN_TONE.canceled },
];

// 거르기 ( 기본 = 지시가 남은 계획 )
export const PLAN_STATUS_FILTER = [
    { value: '',     label: '전체' },
    { value: 'OPEN', label: '지시 남음' },
    { value: 'PLANNED',  label: '계획' },
    { value: 'PARTIAL',  label: '지시 일부' },
    { value: 'DIRECTED', label: '지시 완료' },
    { value: 'CANCELED', label: '취소' },
];

export const planStatusLabel = (v) => PLAN_STATUSES.find(s => s.value === v)?.label ?? v;
export const planStatusColor = (v) => PLAN_STATUSES.find(s => s.value === v)?.color ?? STATUS_COLOR.idle;
// 달력 막대 { background, color, border } — 계획 = 옅은 바탕 + 점선 ( 아직 지시가 아니라 「예정」 )
export const planBarStyle = (v) => {
    const st = PLAN_STATUSES.find(s => s.value === v) ?? PLAN_STATUSES[0];
    return { background: st.tone.fill, color: st.tone.text, border: `1.5px dashed ${st.tone.line}` };
};
// 범례 ( 달력 막대 색은 계획 · 취소 두 가지 — 12-17 ) · 견본 ( 막대와 같은 모양 )
export const PLAN_LEGEND = [
    { value: 'PLAN',     label: '계획', tone: PLAN_TONE.plan },
    { value: 'CANCELED', label: '취소', tone: PLAN_TONE.canceled },
];
export const planSwatchStyle = (st) => ({ background: st.tone.fill, border: `1.5px dashed ${st.tone.line}` });

// ---- 작업지시서 막대 ( 생산계획 달력 · 달력 배치 모달에 같이 — 11-23 ) ----
//   11-25 ( MES_1125 #4 ) : 색을 채운 막대 ( 확정된 일 ) — 계획( 옅은 바탕 + 점선 )과 구분 · 글자 앞 '지시' / 보기만 ( 끌기 · 체크 없음 )
//   막대 전체를 한 색으로 채운다 ( 왼쪽 띠 없음 ) — 색은 PLAN_TONE ( 테이블 막대와 같은 한 벌 · 12-17 )
//   색은 세 가지 ( 12-17 ) : 진행( 대기 포함 ) · 완료 · 기한( due_date )이 지났는데 완료가 아니면 지연
export const SHEET_STATES = [
    { value: 'RUN',  label: '진행 중', tone: PLAN_TONE.run },
    { value: 'DONE', label: '완료', tone: PLAN_TONE.done },
    { value: 'LATE', label: '지연', tone: PLAN_TONE.late },
];
export const sheetState = (s, today) => s.status === 'DONE' ? 'DONE' : (s.due_date && s.due_date < today) ? 'LATE' : 'RUN';
const SHEET_STATUS_TEXT = { WAIT: '대기', RUN: '진행', DONE: '완료' };
export const sheetBarStyle = (s, today) => {
    const st = SHEET_STATES.find(x => x.value === sheetState(s, today)) ?? SHEET_STATES[0];
    return { background: st.tone.fill, color: st.tone.text };
};
export const sheetSwatchStyle = (st) => ({ background: st.tone.fill });
const lineItems = (s) => s.lines.length > 1 ? `${itemMain(s.lines[0])} 외 ${s.lines.length - 1}` : itemMain(s.lines[0]);
export const sheetBarText  = (s) => `지시 ${s.sheet_no} · ${lineItems(s)} · ${s.progress}%`;
export const sheetBarTitle = (s, today, fmt) => {
    const late = sheetState(s, today) === 'LATE';
    const rows = s.lines.map(l => `${l.wo_no} ${itemLabel(l)} · 지시 ${fmt(l.target_qty)} · 입고 ${fmt(l.received_qty)}${l.spec_unit ? ' ' + l.spec_unit : ''}`);
    return [`작업지시서 ${s.sheet_no} · ${SHEET_STATUS_TEXT[s.status] ?? s.status}${late ? ' ( 지연 )' : ''} · 진척 ${s.progress}%`, `${s.start_date} ~ ${s.due_date ?? '기한 없음'}`, ...rows].join('\n');
};
