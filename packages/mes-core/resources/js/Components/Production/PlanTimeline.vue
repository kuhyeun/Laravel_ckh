<!-- 계획 · 작업지시 날짜 표 ( 12-17 · 생산계획관리 ( 테이블 ) · 배치 창 PlanTablePlacer 공용 )
     - 왼쪽 = 항목 열( 가로로 넘겨도 고정 · pinTo 를 주면 그 열까지만 ) · 오른쪽 = 날짜( from 부터 days 일 ) · 줄마다 시작 ~ 완료예정 날을 색으로 채운다
     - 날짜 칸은 하루마다 td 를 만들지 않고 한 칸에 바탕( 주말 · 오늘 · 칸 선 ) + 막대로 그린다 ( 줄 × 날짜가 많아도 가볍게 )
     - 막대 끌기 ( movable 인 줄 ) : 통째로 옮기기 · 양쪽 끝으로 늘리고 줄이기 — 놓으면 move( 줄, 시작, 끝 ) · 저장은 화면이 · 가장자리에서는 옆으로 넘어간다
     - draft { start_date, end_date, label, color } : 작성 중인 것 — 머리 바로 아래 고정 줄 ( 왼쪽 항목 대신 label ) · 끌 수 있다( draftMovable )
     - dayClickable : 날짜 칸을 누르면 day-click( 날짜 ) — 줄 누르기 대신
     - columns 는 보일 열만 · resizer( useTableColumns ) 를 주면 머리 칸 경계를 끌어 너비 조절 -->
<template>
    <div ref="scroller" class="overflow-auto border border-gray-200 bg-white">
        <table class="plan-table text-xs" :class="[ready ? '' : 'invisible', resizer?.resizing.value || drag.active ? 'select-none' : '', drag.active ? 'is-dragging' : '']" :style="{ width: `${leftWidth + days * dw}px` }">
            <colgroup>
                <col v-if="checkWidth" :style="{ width: `${checkWidth}px` }">
                <col v-for="c in cols" :key="c.name" :style="{ width: `${c.width}px` }">
                <col :style="{ width: `${days * dw}px` }">
            </colgroup>
            <thead>
                <tr>
                    <th v-if="checkWidth" class="pt-fix left-0"><input type="checkbox" class="row-check align-middle" title="보이는 계획 모두 고르기" :disabled="!checkRows.length" :checked="allChecked" @change="emit('toggle-all', !allChecked)" /></th>
                    <th v-for="c in cols" :key="c.name" :class="c.fixed ? 'pt-fix' : ''" :style="c.fixed ? { left: `${c.left}px` } : null" :title="c.header">
                        <div class="truncate">{{ c.header }}</div>
                        <span v-if="resizer" class="pt-grip" :class="resizer.resizing.value === c.name ? 'is-on' : ''" title="끌어서 너비 바꾸기 · 두 번 누르면 기본 너비" @pointerdown="e => resizer.startResize(e, c.name)" @dblclick="resizer.resetWidth(c.name)"></span>
                    </th>
                    <th class="pt-days">
                        <div class="flex h-10">
                            <div v-for="d in dayList" :key="d.date" class="shrink-0 flex flex-col items-center justify-center border-r border-gray-200 leading-tight font-medium text-[11px]"
                                :class="d.date === today ? 'bg-blue-600 text-white' : d.dow === 0 ? 'bg-gray-200 text-red-600' : d.dow === 6 ? 'bg-gray-200 text-blue-700' : ''" :style="{ width: `${dw}px` }">
                                <span>{{ d.date.slice(5) }}</span>
                                <span>{{ d.wd }}</span>
                            </div>
                        </div>
                    </th>
                </tr>
                <!-- 작성 중 ( 세로로 넘겨도 보이게 머리에 ) -->
                <tr v-if="draft" class="pt-draft">
                    <th :colspan="cols.length + (checkWidth ? 1 : 0)" class="pt-fix left-0"><div class="truncate text-left px-1" :title="draft.label">{{ draft.label }}</div></th>
                    <th class="pt-days" :class="dayClickable ? 'cursor-pointer' : ''" @click="onDayClick">
                        <div class="relative h-full" :style="{ background: dayBackground }">
                            <div v-if="barOf(draftRow)" class="pt-bar" :class="draftMovable ? 'is-movable' : ''" :style="barOf(draftRow)" @pointerdown="e => onBarDown(e, draftRow, 'move')">
                                <template v-if="draftMovable">
                                    <span v-if="!barOf(draftRow).clipStart" class="pt-end left-0" @pointerdown.stop="e => onBarDown(e, draftRow, 'start')"></span>
                                    <span v-if="!barOf(draftRow).clipEnd" class="pt-end right-0" @pointerdown.stop="e => onBarDown(e, draftRow, 'end')"></span>
                                </template>
                            </div>
                        </div>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="!rows.length"><td :colspan="cols.length + 1 + (checkWidth ? 1 : 0)"><div class="sticky left-0 w-[40rem] max-w-full py-8 text-center text-gray-400">{{ loading ? '불러오는 중…' : '이 기간에 계획 · 작업지시가 없습니다.' }}</div></td></tr>
                <tr v-for="r in shownRows" :key="r.key" class="pt-row" :class="[clickable(r) ? 'cursor-pointer' : '', marked(r) ? 'is-marked' : '']" :title="drag.active ? '' : rowTitle(r)" @click="onRowClick(r)">
                    <td v-if="checkWidth" class="pt-cell pt-fix left-0 text-center" @click.stop="canCheck(r) && emit('toggle', r)">
                        <input type="checkbox" class="row-check align-middle" :disabled="!canCheck(r)" :title="canCheck(r) ? '' : '이미 작업지시로 넘어간 줄입니다'" :checked="canCheck(r) && checked.has(r.production_plan_idx)" @click.stop @change="emit('toggle', r)" />
                    </td>
                    <td v-for="c in cols" :key="c.name" class="pt-cell truncate" :class="[c.align, c.fixed ? 'pt-fix' : '', c.cls?.(r)]" :style="c.fixed ? { left: `${c.left}px` } : null">
                        <span v-if="c.name === 'kind'" class="inline-block px-1.5 rounded-sm font-medium" :style="{ background: KINDS[r.kind].color, color: KINDS[r.kind].text }">{{ KINDS[r.kind].label }}</span>
                        <template v-else>{{ c.text(r) }}</template>
                    </td>
                    <td class="pt-days relative" :class="dayClickable ? 'cursor-pointer' : ''" :style="{ background: dayBackground }" @click="e => dayClickable && (e.stopPropagation(), onDayClick(e))">
                        <div v-if="barOf(r)" class="pt-bar" :class="movable(r) ? 'is-movable' : ''" :style="barOf(r)" @pointerdown="e => movable(r) && onBarDown(e, r, 'move')">
                            <template v-if="movable(r)">
                                <span v-if="!barOf(r).clipStart" class="pt-end left-0" @pointerdown.stop="e => onBarDown(e, r, 'start')"></span>
                                <span v-if="!barOf(r).clipEnd" class="pt-end right-0" @pointerdown.stop="e => onBarDown(e, r, 'end')"></span>
                            </template>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
        <!-- 끄는 동안 옮겨질 날짜 -->
        <Teleport to="body">
            <div v-if="drag.active" class="fixed z-[10000] px-2 py-1 rounded bg-gray-800 text-white text-xs pointer-events-none whitespace-nowrap" :style="tipStyle">{{ dragged.start_date }} ~ {{ dragged.end_date }} · {{ diffDays(dragged.start_date, dragged.end_date) + 1 }}일</div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue';
import { KINDS, barColor, rowTitle } from '@core/Components/Production/planTable';
import { addDays, diffDays, parseYmd, todayYmd } from '@core/Utils/calendar';
import { COLORS } from '@core/Utils/colors';

const props = defineProps({
    rows:         { type: Array,    default: () => [] },
    columns:      { type: Array,    required: true },
    from:         { type: String,   required: true },
    days:         { type: Number,   required: true },
    loading:      { type: Boolean,  default: false },
    pinTo:        { type: String,   default: '' },               // 이 열까지만 고정 ( 비우면 왼쪽 항목 모두 · 그 열이 숨겨졌으면 모두 )
    ready:        { type: Boolean,  default: true },
    resizer:      { type: Object,   default: null },             // { resizing, startResize, resetWidth }
    checkable:    { type: Boolean,  default: false },            // 체크 칸 ( 계획 줄만 켜진다 )
    checked:      { type: Set,      default: () => new Set() },  // production_plan_idx
    clickable:    { type: Function, default: () => false },
    movable:      { type: Function, default: () => false },
    marked:       { type: Function, default: () => false },      // 눈에 띄게 할 줄 ( 배치 창의 출처 계획 )
    draft:        { type: Object,   default: null },
    draftMovable: { type: Boolean,  default: false },
    dayClickable: { type: Boolean,  default: false },
});
const emit = defineEmits(['row-click', 'toggle', 'toggle-all', 'move', 'day-click']);
const today = todayYmd();
const to    = computed(() => addDays(props.from, props.days - 1));

const WD = ['일', '월', '화', '수', '목', '금', '토'];
const dayList = computed(() => Array.from({ length: props.days }, (_, i) => {
    const date = addDays(props.from, i);
    const dow  = parseYmd(date).getDay();
    return { date, dow, wd: WD[dow] };
}));

// ---- 체크 ( 계획 줄만 ) ----
const checkWidth = computed(() => props.checkable ? 34 : 0);
const canCheck   = (r) => r.kind === 'PLAN';
const checkRows  = computed(() => props.rows.filter(canCheck));
const allChecked = computed(() => checkRows.value.length > 0 && checkRows.value.every(r => props.checked.has(r.production_plan_idx)));

// ---- 열 자리 : 고정은 날짜가 적어도 DAY_ROOM 만큼 보이는 데까지 — 넘는 열은 같이 넘어간다 ( 왼쪽이 화면을 다 덮으면 날짜를 볼 수 없다 ) ----
const DAY_ROOM = 200;
const boxWidth = ref(0);
const cols = computed(() => {
    let left = checkWidth.value, fixed = true;
    const pin  = props.columns.findIndex(c => c.name === props.pinTo);
    return props.columns.map((c, i) => {
        fixed = fixed && (pin < 0 || i <= pin) && (!boxWidth.value || left + c.width <= boxWidth.value - DAY_ROOM);
        const x = { ...c, left, fixed };
        left += c.width;
        return x;
    });
});
const leftWidth = computed(() => cols.value.reduce((a, c) => a + c.width, checkWidth.value));

// 하루 너비 : 최소 40px · 화면이 남으면 나눠 채운다
const scroller = ref(null);
let resizeObs = null;
onMounted(() => {
    resizeObs = new ResizeObserver(([e]) => { boxWidth.value = e.contentRect.width; });
    resizeObs.observe(scroller.value);
});
const dw = computed(() => Math.max(40, Math.floor((boxWidth.value - leftWidth.value) / props.days)));

// 날짜 칸 바탕 ( 주말 회색 · 오늘 옅은 파랑 · 칸 선 ) — 모든 줄이 같은 바탕 하나
const dayBackground = computed(() => `linear-gradient(to right, ${dayList.value.map((d, i) => {
    const c = d.date === today ? COLORS.blue50 : d.dow === 0 || d.dow === 6 ? COLORS.gray100 : COLORS.white;
    const a = i * dw.value, b = a + dw.value;
    return `${c} ${a}px ${b - 1}px, ${COLORS.gray200} ${b - 1}px ${b}px`;
}).join(', ')})`);

// ---- 막대 ( 시작 ~ 완료예정 ) — 하루마다 칸 선이 보이게 ----
function barOf(r) {
    const s = r.start_date < props.from ? props.from : r.start_date;
    const e = r.end_date > to.value ? to.value : r.end_date;
    if (e < s) return null;
    const c = r.color ?? barColor(r);
    return {
        left: `${diffDays(props.from, s) * dw.value}px`, width: `${(diffDays(s, e) + 1) * dw.value}px`,
        background: `repeating-linear-gradient(to right, ${c} 0 ${dw.value - 1}px, ${COLORS.white} ${dw.value - 1}px ${dw.value}px)`,
        clipStart: s !== r.start_date, clipEnd: e !== r.end_date,   // 기간 밖으로 이어지는 쪽은 끝 손잡이 없음
    };
}

// ---- 끌기 ( 4px 넘게 움직여야 끌기 · 아니면 줄 누르기 ) ----
const drag = reactive({ key: null, row: null, mode: 'move', active: false, x: 0, y: 0, scroll: 0, px: 0, py: 0, delta: 0 });
const DRAFT = '__draft';
// 시작은 끝을 넘지 못하고 끝은 시작 앞으로 못 간다 ( 달력과 같게 )
function moved(r) {
    const { start_date: start, end_date: end } = r, d = drag.delta;
    if (drag.mode === 'start') { const s = addDays(start, d); return { start_date: s > end ? end : s, end_date: end }; }
    if (drag.mode === 'end')   { const e = addDays(end, d);   return { start_date: start, end_date: e < start ? start : e }; }
    return { start_date: addDays(start, d), end_date: addDays(end, d) };
}
const dragged   = computed(() => drag.row ? moved(drag.row) : { start_date: today, end_date: today });
const shownRows = computed(() => drag.active ? props.rows.map(r => r.key === drag.key ? { ...r, ...dragged.value } : r) : props.rows);
const draftRow  = computed(() => {
    const d = { key: DRAFT, ...props.draft };
    return drag.active && drag.key === DRAFT ? { ...d, ...dragged.value } : d;
});

let timer = null, justDragged = false;
const calcDelta = () => { drag.delta = Math.round((drag.px - drag.x + scroller.value.scrollLeft - drag.scroll) / dw.value); };
function onBarDown(e, r, mode) {
    if (e.button !== 0 || (r.key === DRAFT && !props.draftMovable)) return;
    const row = r.key === DRAFT ? { ...props.draft } : props.rows.find(x => x.key === r.key);
    Object.assign(drag, { key: r.key, row, mode, active: false, x: e.clientX, y: e.clientY, px: e.clientX, py: e.clientY, scroll: scroller.value.scrollLeft, delta: 0 });
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('pointercancel', cancel);
    window.addEventListener('keydown', onKey, true);
}
function onMove(e) {
    drag.px = e.clientX;
    drag.py = e.clientY;
    if (!drag.active) {
        if (Math.hypot(e.clientX - drag.x, e.clientY - drag.y) < 4) return;
        drag.active = true;
        timer = setInterval(edgeScroll, 30);
    }
    calcDelta();
}
// 포인터가 날짜 칸 가장자리에 있으면 그쪽으로 넘긴다
function edgeScroll() {
    const box = scroller.value.getBoundingClientRect();
    const left = box.left + cols.value.filter(c => c.fixed).reduce((a, c) => a + c.width, checkWidth.value);
    const step = drag.px > box.right - 30 ? 12 : drag.px < left + 30 ? -12 : 0;
    if (!step) return;
    scroller.value.scrollLeft += step;
    calcDelta();
}
function stop() {
    clearInterval(timer);
    window.removeEventListener('pointermove', onMove);
    window.removeEventListener('pointerup', onUp);
    window.removeEventListener('pointercancel', cancel);
    window.removeEventListener('keydown', onKey, true);
    if (drag.active) { justDragged = true; setTimeout(() => { justDragged = false; }); }   // 놓을 때 따라오는 누르기는 무시
    Object.assign(drag, { key: null, row: null, active: false, delta: 0 });
}
function onUp() {
    const { row, key, active } = drag;
    const next = dragged.value;
    stop();
    if (!active || (next.start_date === row.start_date && next.end_date === row.end_date)) return;
    emit('move', key === DRAFT ? null : row, next.start_date, next.end_date);   // 줄이 null = 작성 중인 것
}
const cancel = () => stop();
function onKey(e) { if (e.key === 'Escape' && drag.active) { e.stopPropagation(); e.preventDefault(); stop(); } }
onBeforeUnmount(() => { resizeObs?.disconnect(); stop(); });

// 날짜 말풍선 : 화면 오른쪽 끝이면 포인터 왼쪽으로
const tipStyle = computed(() => ({ top: `${drag.py + 16}px`, ...(drag.px > window.innerWidth - 230 ? { right: `${window.innerWidth - drag.px + 10}px` } : { left: `${drag.px + 14}px` }) }));

// ---- 누르기 ----
function onRowClick(r) { if (!justDragged && props.clickable(r)) emit('row-click', r); }
function onDayClick(e) {
    if (!props.dayClickable || justDragged) return;
    const i = Math.floor((e.clientX - e.currentTarget.getBoundingClientRect().left) / dw.value);
    if (i >= 0 && i < props.days) emit('day-click', addDays(props.from, i));
}

defineExpose({ scrollToStart: () => { if (scroller.value) scroller.value.scrollLeft = 0; } });
</script>

<style scoped>
/* 고정 칸이 비쳐 보이지 않게 border-collapse 대신 칸마다 오른쪽 · 아래 선 */
.plan-table { table-layout: fixed; border-collapse: separate; border-spacing: 0; }
.plan-table th,
.plan-table td { height: 28px; padding: 0 6px; border-right: 1px solid theme('colors.gray.200'); border-bottom: 1px solid theme('colors.gray.200'); white-space: nowrap; }
.plan-table th { position: sticky; top: 0; z-index: 20; background: theme('colors.gray.100'); font-weight: 600; padding: 0 2px; }
.plan-table .pt-cell { background: theme('colors.white'); }
.plan-table .pt-fix { position: sticky; z-index: 10; }
.plan-table th.pt-fix { z-index: 30; background: theme('colors.gray.100'); }
.plan-table .pt-days { padding: 0; border-right: 0; }
.plan-table .pt-row:hover .pt-cell { background: theme('colors.blue.50'); }
.plan-table .is-marked .pt-cell { background: theme('colors.amber.50'); }
/* 작성 중 줄 ( 머리 41px 아래 고정 ) */
.plan-table .pt-draft th { top: 41px; height: 34px; border-bottom: 2px solid theme('colors.gray.400'); background: theme('colors.white'); }
.plan-table .pt-draft .pt-days > div { height: 32px; }
/* 막대 · 양쪽 끝 손잡이 */
.plan-table .pt-bar { position: absolute; top: 0; bottom: 0; }
.plan-table .pt-bar.is-movable { cursor: grab; touch-action: none; }
.plan-table .pt-bar.is-movable:hover { filter: brightness(0.94); }
.plan-table.is-dragging,
.plan-table.is-dragging * { cursor: grabbing !important; }
.plan-table .pt-end { position: absolute; top: 0; bottom: 0; width: 8px; cursor: ew-resize; }
.plan-table .pt-bar:hover .pt-end { background: rgb(0 0 0 / 0.18); }
/* 너비 손잡이 ( 머리 칸 오른쪽 경계 ) */
.plan-table .pt-grip { position: absolute; top: 0; right: 0; bottom: 0; width: 8px; cursor: col-resize; touch-action: none; }
.plan-table .pt-grip:hover,
.plan-table .pt-grip.is-on { background: linear-gradient(to left, theme('colors.blue.500') 2px, transparent 2px); }
</style>
