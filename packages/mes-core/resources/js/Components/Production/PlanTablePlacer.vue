<!-- 일정 배치 — 테이블 ( 12-17 · 생산계획관리 ( 테이블 ) 에서 연 생산계획 · 작업지시서 창의 [테이블에서 배치] ) — 모달 본체 ( size: full )
     - 달력 배치( WorkOrderCalendar )와 받는 값 · 적용 방식이 같다 : 작성 중인 것을 맨 위 줄에 올려 다른 계획 · 작업지시와 날짜를 견준다
     - 맨 위 막대 : 끌어서 옮김 · 양쪽 끝으로 늘리고 줄임 · 날짜 칸을 누르면 그 날을 시작일로( 기간 유지 ) · 위쪽 날짜 칸으로 직접
     - 이 지시서의 출처 계획은 바로 아래 노란 줄로 · 다른 줄은 보기만
     - [이 날짜로 적용] → onApply( 시작, 끝 ) — DB 저장은 등록 창의 [저장] -->
<template>
    <div class="mt-2 flex flex-col flex-1 min-h-0 h-full text-sm">
        <div class="flex items-center gap-2 pb-2 shrink-0 flex-wrap">
            <BaseButton size="sm" variant="secondary" title="한 주 앞으로" @click="shift(-7)">◀</BaseButton>
            <span class="min-w-[12.5rem] text-center text-base font-semibold whitespace-nowrap">{{ from }} ~ {{ to }}</span>
            <BaseButton size="sm" variant="secondary" title="한 주 뒤로" @click="shift(7)">▶</BaseButton>
            <BaseButton size="sm" variant="secondary" @click="goDraft">{{ T.go }}</BaseButton>
            <span class="w-px h-5 bg-gray-200 mx-1"></span>
            <span class="text-xs text-gray-500">{{ T.start }}</span>
            <BaseDatePicker v-model="draft.start" class="w-36" :disabled="!editable" @update:modelValue="onStartPicked" />
            <span class="text-gray-400">~</span>
            <span class="text-xs text-gray-500">{{ T.end }}</span>
            <BaseDatePicker v-model="draft.end" class="w-36" :disabled="!editable" />
            <span class="text-xs" :class="invalid ? 'text-red-500 font-medium' : 'text-gray-500'">{{ invalid ? `${T.end}이 ${T.start}보다 앞입니다` : `${span}일` }}</span>
            <span class="w-px h-5 bg-gray-200 mx-1"></span>
            <BaseCheckbox v-model="showPlans" variant="checkbox">{{ T.plans }}</BaseCheckbox>
            <BaseCheckbox v-model="showWos" variant="checkbox">{{ T.wos }}</BaseCheckbox>
            <div class="flex-1"></div>
            <div class="inline-flex rounded border border-gray-300 overflow-hidden shrink-0">
                <button v-for="l in LENGTHS" :key="l.days" type="button" class="px-3 h-[30px] text-sm" :class="days === l.days ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="setDays(l.days)">{{ l.label }}</button>
            </div>
            <BaseButton v-if="editable" size="sm" variant="primary" :disabled="invalid || !changed" @click="apply">이 날짜로 적용</BaseButton>
        </div>
        <p v-if="notice" class="mb-2 text-xs text-amber-700 shrink-0">{{ notice }}</p>

        <PlanTimeline ref="timeline" class="flex-1 min-h-0" :rows="shown" :columns="columns" :from="from" :days="days" :loading="loading"
            :draft="draftBar" :draft-movable="editable" :day-clickable="editable" :marked="isMine" @move="onMove" @day-click="onDay" />

        <div class="flex items-center gap-3 pt-1.5 text-[11px] text-gray-500 shrink-0 flex-wrap">
            <span class="inline-flex items-center gap-1"><span class="w-5 h-3" :style="{ background: COLORS.gray800 }"></span>{{ T.self }} ( 작성 중 )</span>
            <span v-for="l in LEGEND" :key="l.label" class="inline-flex items-center gap-1"><span class="w-5 h-3" :style="{ background: l.color }"></span>{{ l.label }}</span>
            <span v-if="planIdxs.length" class="inline-flex items-center gap-1"><span class="w-5 h-3 border border-gray-300 bg-amber-50"></span>이 지시서의 출처 계획</span>
            <span v-if="editable" class="ml-2 text-gray-400">맨 위 막대를 끌어 옮기거나 양쪽 끝으로 기간을 바꿉니다 · 날짜 칸을 누르면 그 날이 {{ T.day }} · [이 날짜로 적용] 뒤 등록 창에서 저장</span>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import PlanTimeline from '@core/Components/Production/PlanTimeline.vue';
import { COLS, LEGEND, LENGTHS, mondayOf } from '@core/Components/Production/planTable';
import { COLORS } from '@core/Utils/colors';
import { addDays, diffDays, todayYmd } from '@core/Utils/calendar';

// 받는 값은 WorkOrderCalendar 와 같다
const props = defineProps({
    kind:      { type: String,   default: 'sheet' },     // sheet 작업지시서 · plan 생산계획
    planIdx:   { type: Number,   default: null },        // kind=plan : 이 계획 ( 저장된 것 — 표에서 뺀다 )
    startDate: { type: String,   default: '' },
    dueDate:   { type: String,   default: '' },
    title:     { type: String,   default: '' },          // 품목 · 수량 요약
    sheetNo:   { type: String,   default: '' },
    sheetIdx:  { type: Number,   default: null },        // 이 지시서 ( 저장된 것 — 표에서 뺀다 )
    planIdxs:  { type: Array,    default: () => [] },    // 이 지시서 줄의 출처 계획
    editable:  { type: Boolean,  default: false },
    onApply:   { type: Function, default: null },        // ( 시작, 끝 )
});
const emit = defineEmits(['close']);

const T = props.kind === 'plan'
    ? { self: '이 계획',   go: '계획으로', start: '생산 시작일', end: '완료 예정일', day: '시작일', plans: '다른 계획', wos: '작업지시' }
    : { self: '이 지시서', go: '지시서로', start: '착수 예정일', end: '생산 기한',   day: '착수일', plans: '계획',      wos: '다른 작업지시' };
const columns = COLS.filter(c => !c.full || c.name === 'equip');

// ---- 작성 중인 것 ( 날짜가 비었으면 오늘 하루 ) ----
const first = props.startDate || props.dueDate || todayYmd();
const draft = reactive({ start: first, end: props.dueDate && props.dueDate >= first ? props.dueDate : first });
const invalid = computed(() => !draft.start || !draft.end || draft.end < draft.start);
const span    = computed(() => invalid.value ? 0 : diffDays(draft.start, draft.end) + 1);
const changed = computed(() => draft.start !== props.startDate || draft.end !== props.dueDate);
const draftBar = computed(() => ({
    // 날짜가 잘못된 동안은 막대가 안 그려진다 ( 끝 < 시작 )
    start_date: draft.start || '9999-12-31', end_date: draft.end || '0000-01-01', color: COLORS.gray800,
    label: `${props.sheetNo || `${T.self} ( 작성 중 )`} · ${props.title}`,
}));

// ---- 기간 ----
const from = ref(mondayOf(draft.start));
const days = ref(28);
const to   = computed(() => addDays(from.value, days.value - 1));
const timeline = ref(null);
function shift(n) { from.value = addDays(from.value, n); load(); }
function setDays(n) { days.value = n; load(); }
function goDraft() { from.value = mondayOf(draft.start || todayYmd()); timeline.value?.scrollToStart(); load(); }

// ---- 옮기기 ----
function onMove(row, start, end) {
    draft.start = start;
    draft.end   = end;
}
function onDay(date) {
    const n = invalid.value ? 0 : span.value - 1;
    draft.start = date;
    draft.end   = addDays(date, n);
}
// 시작일을 날짜 칸으로 바꿔 끝보다 뒤가 되면 끝을 같은 날로 · 보고 있는 기간 밖이면 그리로
function onStartPicked(v) {
    if (!v) return;
    if (draft.end && draft.end < v) draft.end = v;
    if (v < from.value || v > to.value) goDraft();
}

// ---- 다른 계획 · 작업지시 ----
const rows    = ref([]);
const loading = ref(false);
const notice  = ref('');
const showPlans = ref(true);
const showWos   = ref(true);
const isSelf = (r) => r.kind === 'PLAN'
    ? props.kind === 'plan' && Number(r.production_plan_idx) === Number(props.planIdx)
    : props.kind !== 'plan' && Number(r.sheet_idx) === Number(props.sheetIdx);
const isMine = (r) => r.kind === 'PLAN' && props.planIdxs.some(i => Number(i) === Number(r.production_plan_idx));
const shown  = computed(() => {
    const list = rows.value.filter(r => !isSelf(r) && (r.kind === 'PLAN' ? showPlans.value : showWos.value));
    return [...list.filter(isMine), ...list.filter(r => !isMine(r))];
});
let reqNo = 0;
async function load() {
    const no = ++reqNo;
    loading.value = true;
    notice.value  = '';
    try {
        const { data } = await window.axios.get(route('production.planTable.list'), { params: { from: from.value, to: to.value } });
        if (no === reqNo) rows.value = data.rows ?? [];
    } catch (e) {
        if (no !== reqNo) return;
        rows.value   = [];
        notice.value = `계획 · 작업지시를 불러오지 못했습니다. ${T.self}만 표시합니다.`;
    } finally {
        if (no === reqNo) loading.value = false;
    }
}
onMounted(load);

function apply() {
    if (invalid.value) return;
    props.onApply?.(draft.start, draft.end);
    emit('close');
}
</script>
