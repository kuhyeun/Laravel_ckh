<!-- 생산실적현황 > 일정 · 카드 보기 ( 11-30 ) — 품목 줄마다 큰 카드 : 지금 얼마나 · 얼마나 더 · 기한까지 며칠
     - 숫자 : 수주( 수주에 연결된 지시만 · 12-07 ) · 지시 · 생산( 생산 입고 ) · 불량( 공정 불량 합 · 12-07 ) · 남은 수량 · 기한 D-day ( 3일↑ 회색 · 1~2일 주황 · 오늘 · 지남 빨강 )
     - 막대 둘 : 수량 진척( 입고 ÷ 지시 ) / 기간 경과( 착수 ~ 기한 중 오늘까지 ) → 수량이 늦으면 「n%p 늦음」 · 남은 날 하루 필요량
     - 공정 : 생산 공정마다 작은 막대( 공정 실적 ÷ 지시 ) · 상태 — 서버 ops ( 수량 공정만 )
     - 완료도 같은 큰 카드 ( 12-02 · 초록 테두리 · D-day · 기간 막대 · 하루 필요량 없이 ) · 카드를 누르면 실적 상세( open )
     - 위 칩 : 지연 · 오늘/내일 마감 · 진행 · 대기 · 완료 — 누르면 그 상태만 ( 다시 누르면 전체 )
     - [☑ 완료 보기] 기본 켬 ( 12-02 · 11-30 에는 기본 숨김 ) — 끄면 완료 줄 · 줄이 모두 완료인 지시서를 숨긴다
     - 데이터 = opHistory.schedule 그대로 -->
<template>
    <div class="p-4 space-y-5">
        <!-- 상태 칩 -->
        <div class="flex items-center flex-wrap gap-2">
            <button v-for="c in CHIPS" :key="c.key" type="button" class="h-8 px-3 rounded-full border text-sm inline-flex items-center gap-1.5 transition-colors"
                :class="filter === c.key ? c.on : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'" @click="filter = filter === c.key ? '' : c.key">
                {{ c.label }} <b class="tabular-nums">{{ counts[c.key] ?? 0 }}</b>
            </button>
            <label class="ml-2 inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none">
                <input type="checkbox" class="accent-blue-600 w-4 h-4" v-model="showDone" /> 완료 보기
            </label>
            <span v-if="filter" class="text-xs text-gray-400">다시 누르면 전체</span>
        </div>

        <section v-for="s in shown" :key="s.sheet_idx">
            <!-- 지시서 제목 줄 -->
            <div class="flex items-baseline gap-3 mb-2">
                <span class="text-base font-semibold text-gray-800">{{ s.sheet_no }}</span>
                <span class="text-sm text-gray-500">{{ s.start_date }} ~ {{ s.due_date ?? '' }}</span>
                <span class="text-sm text-gray-500">품목 {{ s.lines.length }} · 진척 <b class="text-gray-700">{{ s.pct }}%</b></span>
            </div>

            <div class="space-y-3">
                <template v-for="c in s.cards" :key="c.work_order_idx">
                    <!-- 큰 카드 ( 완료도 같은 모양 — 12-02 · 완료는 D-day · 기간 막대 · 하루 필요량 없이 ) -->
                    <button type="button" class="w-full text-left rounded-xl border-2 bg-white px-5 py-4 hover:shadow-md transition-shadow" :class="CARD_BORDER[c.state]" @click="emit('open', c)">
                        <div class="flex items-center gap-3">
                            <span class="text-sm text-gray-500 tabular-nums">{{ c.wo_no }}</span>
                            <span class="text-lg font-semibold text-gray-900 truncate">{{ c.item_code }} {{ c.item_name }}</span>
                            <span v-if="c.item_kind === 'SEMI'" class="px-1.5 rounded bg-gray-100 text-xs text-gray-500">반제품</span>
                            <span class="ml-auto px-2.5 py-0.5 rounded-full text-sm font-semibold" :class="BADGE[c.state]">{{ STATE_LABEL[c.state] }}</span>
                        </div>

                        <!-- 숫자 -->
                        <div class="mt-3 grid gap-4 items-end" :class="c.order_qty != null ? 'grid-cols-[repeat(5,minmax(0,8rem))_1fr]' : 'grid-cols-[repeat(4,minmax(0,8rem))_1fr]'">
                            <div v-if="c.order_qty != null"><p class="num-l">수주</p><p class="num-v text-gray-800">{{ fmtNum(c.order_qty) }}<span class="num-u">{{ c.unit }}</span></p></div>
                            <div><p class="num-l">지시</p><p class="num-v text-gray-800">{{ fmtNum(c.target) }}<span class="num-u">{{ c.unit }}</span></p></div>
                            <div><p class="num-l">생산</p><p class="num-v text-blue-700">{{ fmtNum(c.recv) }}<span class="num-u">{{ c.unit }}</span></p></div>
                            <div><p class="num-l">남은 수량</p><p class="num-v" :class="c.left > 0 ? 'text-amber-700' : 'text-green-700'">{{ fmtNum(c.left) }}<span class="num-u">{{ c.unit }}</span></p></div>
                            <div><p class="num-l">불량</p><p class="num-v" :class="c.defect_qty > 0 ? 'text-red-600' : 'text-gray-400'">{{ fmtNum(c.defect_qty) }}<span class="num-u">{{ c.unit }}</span></p></div>
                            <div class="text-right">
                                <p class="num-l">기한</p>
                                <p class="flex items-baseline justify-end gap-2">
                                    <span class="text-lg text-gray-700 tabular-nums">{{ c.due ? `${c.due.slice(5)} (${dow(c.due)})` : '—' }}</span>
                                    <span v-if="c.dday !== null" class="text-2xl font-bold tabular-nums" :class="DDAY_CLASS[c.ddayTone]">{{ c.ddayText }}</span>
                                </p>
                                <p v-if="c.ddayNote" class="text-sm font-semibold" :class="DDAY_CLASS[c.ddayTone]">{{ c.ddayNote }}</p>
                            </div>
                        </div>

                        <!-- 막대 : 수량 · 기간 -->
                        <div class="mt-4 space-y-1.5">
                            <div class="flex items-center gap-3">
                                <span class="w-8 text-sm text-gray-500">수량</span>
                                <div class="flex-1 h-3.5 rounded-full bg-gray-100 overflow-hidden"><div class="h-full rounded-full bg-blue-500" :style="{ width: `${c.pctQty}%` }"></div></div>
                                <span class="w-12 text-right text-sm font-semibold tabular-nums text-blue-700">{{ c.pctQty }}%</span>
                            </div>
                            <div v-if="c.pctTime !== null" class="flex items-center gap-3">
                                <span class="w-8 text-sm text-gray-500">기간</span>
                                <div class="flex-1 h-3.5 rounded-full bg-gray-100 overflow-hidden"><div class="h-full rounded-full" :class="c.dday < 0 ? 'bg-red-400' : 'bg-slate-400'" :style="{ width: `${c.pctTime}%` }"></div></div>
                                <span class="w-12 text-right text-sm tabular-nums text-gray-500">{{ c.pctTime }}%</span>
                            </div>
                            <p class="pl-11 text-sm text-gray-500">
                                <template v-if="c.start && c.due">착수 {{ c.start.slice(5) }} ~ 기한 {{ c.due.slice(5) }} ( {{ c.totalDays }}일{{ c.elapsed !== null ? ` 중 ${c.elapsed}일` : '' }} )</template>
                                <template v-if="c.gap >= 10"> · <b class="text-red-600">기간보다 수량이 {{ c.gap }}%p 늦음</b></template>
                                <template v-else-if="c.pctTime !== null && c.left > 0 && c.gap <= -10"> · <b class="text-green-700">예정보다 {{ -c.gap }}%p 앞섬</b></template>
                                <template v-if="c.perDay"> · 남은 {{ c.daysLeft }}일 동안 하루 <b class="text-gray-800">{{ fmtNum(c.perDay) }} {{ c.unit }}</b> 필요</template>
                            </p>
                        </div>

                        <!-- 공정 -->
                        <div v-if="c.ops.length" class="mt-3 pt-3 border-t border-gray-100 flex items-center flex-wrap gap-x-2 gap-y-2">
                            <span class="w-8 text-sm text-gray-500">공정</span>
                            <template v-for="(o, i) in c.ops" :key="i">
                                <span v-if="i" class="text-gray-300">→</span>
                                <span class="inline-flex items-center gap-2 px-2.5 py-1 rounded-lg border" :class="OP_BOX[o.status] ?? OP_BOX.WAIT">
                                    <span class="text-sm font-medium text-gray-700">{{ o.label }}</span>
                                    <span class="w-14 h-2 rounded-full bg-gray-200 overflow-hidden"><span class="block h-full rounded-full" :class="o.status === 'DONE' ? 'bg-green-500' : 'bg-blue-500'" :style="{ width: `${o.pct}%` }"></span></span>
                                    <span class="text-sm tabular-nums text-gray-600">{{ fmtNum(o.qty) }}/{{ fmtNum(c.target) }}</span>
                                    <span class="text-xs font-semibold" :style="{ color: woStatusColor(o.status) }">{{ woStatusLabel(o.status) }}</span>
                                </span>
                            </template>
                        </div>
                    </button>
                </template>
            </div>
        </section>
        <p v-if="!shown.length" class="py-10 text-center text-sm text-gray-400">{{ filter ? '이 상태의 품목이 없습니다.' : !showDone && all.some(s => s.cards.length) ? '진행 중인 품목이 없습니다. ( 완료는 [완료 보기] )' : '조건에 맞는 작업지시서가 없습니다.' }}</p>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { fmtNum } from '@core/Utils/format';
import { woStatusLabel, woStatusColor } from '@core/Components/Production/productionCodes';

const props = defineProps({
    sheets: { type: Array, default: () => [] },   // opHistory.schedule 의 sheets ( 보일 것만 )
});
const emit = defineEmits(['open']);

const CHIPS = [
    { key: 'late', label: '지연',          on: 'border-red-300 bg-red-50 text-red-700' },
    { key: 'soon', label: '오늘·내일 마감', on: 'border-amber-300 bg-amber-50 text-amber-800' },
    { key: 'run',  label: '진행',          on: 'border-blue-300 bg-blue-50 text-blue-700' },
    { key: 'wait', label: '대기',          on: 'border-gray-400 bg-gray-100 text-gray-700' },
    { key: 'done', label: '완료',          on: 'border-green-300 bg-green-50 text-green-700' },
];
const STATE_LABEL = { late: '지연', soon: '마감 임박', run: '진행', wait: '대기', done: '완료' };
const BADGE       = { late: 'bg-red-100 text-red-700', soon: 'bg-amber-100 text-amber-800', run: 'bg-blue-100 text-blue-700', wait: 'bg-gray-100 text-gray-600', done: 'bg-green-100 text-green-700' };
const CARD_BORDER = { late: 'border-red-300', soon: 'border-amber-300', run: 'border-blue-200', wait: 'border-gray-200', done: 'border-green-200' };
const DDAY_CLASS  = { red: 'text-red-600', amber: 'text-amber-600', gray: 'text-gray-500' };
const OP_BOX      = { DONE: 'border-green-200 bg-green-50/50', RUN: 'border-blue-200 bg-blue-50/50', WAIT: 'border-gray-200 bg-gray-50' };

// ---- 날짜 ( 로컬 · "YYYY-MM-DD" ) ----
const pad   = (n) => String(n).padStart(2, '0');
const now   = new Date();
const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
const dayDiff = (a, b) => Math.round((Date.parse(`${b}T00:00:00Z`) - Date.parse(`${a}T00:00:00Z`)) / 86400000);
const DOW = ['일', '월', '화', '수', '목', '금', '토'];
const dow = (d) => DOW[new Date(`${d}T00:00:00Z`).getUTCDay()];

// 품목 줄 → 카드 값
function card(l, s) {
    const target = Number(l.target_qty) || 0, recv = Number(l.received_qty) || 0;
    const left   = Math.max(0, +(target - recv).toFixed(6));
    const pctQty = target > 0 ? Math.min(100, Math.round(recv / target * 100)) : 0;
    const start  = l.start_date ?? s.start_date ?? null;
    const due    = l.due_date ?? s.due_date ?? null;
    const dday   = due ? dayDiff(today, due) : null;
    let totalDays = null, elapsed = null, pctTime = null;
    if (start && due && due >= start) {
        totalDays = dayDiff(start, due) + 1;
        elapsed   = Math.min(totalDays, Math.max(0, dayDiff(start, today) + 1));
        pctTime   = Math.round(elapsed / totalDays * 100);
    }
    const done  = l.status === 'DONE';
    if (done) { elapsed = null; pctTime = null; }   // 끝난 품목 : 기간 경과 · 늦음 / 앞섬 은 뜻이 없다
    const state = done ? 'done' : dday !== null && dday < 0 ? 'late' : dday !== null && dday <= 1 ? 'soon' : l.status === 'RUN' ? 'run' : 'wait';
    const daysLeft = dday !== null && dday >= 0 ? dday + 1 : null;   // 오늘 포함
    return {
        ...l, target, recv, left, pctQty, start, due, dday, totalDays, elapsed, pctTime, state, daysLeft,
        unit: l.spec_unit ?? '',
        gap: pctTime === null ? 0 : pctTime - pctQty,
        perDay: !done && left > 0 && daysLeft ? Math.ceil(left / daysLeft) : null,
        ddayText: dday === null || done ? '' : dday === 0 ? 'D-day' : dday > 0 ? `D-${dday}` : `D+${-dday}`,
        ddayTone: dday === null ? 'gray' : dday <= 0 ? 'red' : dday <= 2 ? 'amber' : 'gray',
        ddayNote: dday === null || done ? '' : dday < 0 ? `${-dday}일 지남` : dday === 0 ? '⚠ 오늘 마감' : dday === 1 ? '⚠ 내일 마감' : '',
        ops: (l.ops ?? []).map(o => ({ ...o, pct: target > 0 ? Math.min(100, Math.round((Number(o.qty) || 0) / target * 100)) : 0 })),
    };
}

const filter   = ref('');
const showDone = ref(true);    // 완료 보기 ( 12-02 · 기본 켬 — 끄면 진행 중인 것만 )
const all = computed(() => props.sheets.map(s => {
    const cards = s.lines.map(l => card(l, s));
    const t = cards.reduce((a, c) => a + c.target, 0);
    return { ...s, cards, pct: t > 0 ? Math.round(cards.reduce((a, c) => a + Math.min(c.recv, c.target), 0) / t * 100) : 0 };
}));
const counts = computed(() => all.value.flatMap(s => s.cards).reduce((m, c) => ({ ...m, [c.state]: (m[c.state] ?? 0) + 1 }), {}));
const shown  = computed(() => all.value
    .map(s => ({ ...s, cards: s.cards.filter(c => filter.value ? c.state === filter.value : (showDone.value || c.state !== 'done')) }))
    .filter(s => s.cards.length));

console.log( shown );
</script>

<style scoped>
.num-l { font-size: 13px; color: theme('colors.gray.500'); }
.num-v { font-size: 30px; font-weight: 700; line-height: 1.15; font-variant-numeric: tabular-nums; }
.num-u { margin-left: 4px; font-size: 14px; font-weight: 500; color: theme('colors.gray.400'); }
</style>
