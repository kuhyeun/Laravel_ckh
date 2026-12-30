<!-- 생산일정관리 ( 4004 ) / 생산관리 > 생산일정관리 — 조회 전용 간트 ( 서버 production.schedule.list )
     - 작업지시 공정( work_order_op ) 하나 = 막대 두 가지 ( 11-27 ) · 행 = 설비( 기본 ) 또는 공정
         계획( 연한 바탕 + 테두리 ) = 공정 기간( 시작 ~ 기한 · 작업지시에서 입력 — 시작이 없으면 앞 공정 기한부터 ) — 아직 시작 안 한 공정도 보인다 · 기한이 지났는데 미완료면 빨간 테두리
         실제( 진한 색 ) = 실적을 등록한 날 ( 첫 실적일 ~ 마지막 실적일 / 완료만 하는 공정 = 시작일 ~ 완료일 )
     - [주 / 월] 보기 · ◀ ▶ 기간 이동 · [오늘] · [설비별 / 공정별]
     - **조회 전용** ( 11-05 사용자 결정 ) — 끌기 · 저장 없음. 날짜 · 설비를 바꾸려면 작업지시에서
     - 막대 : 상태 색 · 누르면 작업지시서( 보기 — 작업지시 조회 권한이 있을 때 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 공통 검색바 ( 기간은 아래 기간 이동 ) -->
        <SearchBar :model-value="search" :fields="SEARCH_FIELDS" :blank="blankFilters" :loading="loading" @search="load">
            <BaseSelect v-model="search.process_idx" :options="processFilter" class="w-32" />
            <BaseSelect v-model="search.status" :options="STATUS_FILTER" class="w-32" />
        </SearchBar>

        <!-- 본문 머리 : 기간 이동 · 보기 · 행 기준 -->
        <div class="flex items-center gap-2 px-3 py-1.5 border border-b-0 border-gray-200 bg-gray-50/70 shrink-0">
            <BaseButton variant="secondary" @click="shift(-1)">◀</BaseButton>
            <span class="min-w-[11rem] text-center text-base font-semibold">{{ periodLabel }}</span>
            <BaseButton variant="secondary" @click="shift(1)">▶</BaseButton>
            <BaseButton variant="secondary" @click="goToday">오늘</BaseButton>
            <span class="text-xs text-gray-400">{{ loading ? '불러오는 중…' : `지시 공정 ${opCount.toLocaleString()} 건` }}</span>
            <!-- 막대 보이기 ( 12-30 ) : 계획 · 실적 — 둘 다 끌 수는 없다 -->
            <div class="flex items-center gap-3 ml-3">
                <BaseCheckbox v-for="k in KINDS" :key="`${k.key}-${shownKey}`" :model-value="shown[k.key]" @update:modelValue="v => setShown(k.key, v)">{{ k.label }}</BaseCheckbox>
            </div>
            <div class="flex-1"></div>
            <div class="inline-flex rounded border border-gray-300 overflow-hidden">
                <button v-for="g in GROUPS" :key="g.key" type="button" class="px-3 h-[30px] text-sm" :class="group === g.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="group = g.key">{{ g.label }}</button>
            </div>
            <div class="inline-flex rounded border border-gray-300 overflow-hidden">
                <button v-for="l in LABELS" :key="l.key" type="button" class="px-3 h-[30px] text-sm" :class="labelBy === l.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="setLabelBy(l.key)">{{ l.label }}</button>
            </div>
            <div class="inline-flex rounded border border-gray-300 overflow-hidden">
                <button v-for="v in VIEWS" :key="v.key" type="button" class="px-3 h-[30px] text-sm" :class="view === v.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="setView(v.key)">{{ v.label }}</button>
            </div>
        </div>

        <GanttTimeline ref="gantt" class="flex-1 min-h-0 border border-gray-200"
            :rows="rows" :items="ganttItems" item-key="id" row-key="row_id"
            :from="range.from" :days="range.days" :day-width="view === 'week' ? 120 : 80" :label-width="170"
            :row-title="group === 'equipment' ? '설비' : '공정'"
            :bar-style="barStyle" :bar-text="barText" :bar-title="barTitle"
            @item-click="openWorkOrder" />

        <!-- 범례 -->
        <div class="flex items-center gap-3 pt-1.5 text-[11px] text-gray-500 shrink-0">
            <span class="inline-flex items-center gap-1"><span class="w-6 h-3 rounded-sm border-[1.5px]" :style="{ background: PLAN_BG, borderColor: STATUS_COLOR.active }"></span><b class="font-semibold text-gray-600">계획</b> 공정 기간( 시작 ~ 기한 )</span>
            <span class="inline-flex items-center gap-1"><span class="w-6 h-3 rounded-sm" :style="{ background: STATUS_COLOR.active }"></span><b class="font-semibold text-gray-600">실적</b> 등록한 날</span>
            <span class="text-gray-300">|</span>
            <span v-for="s in OP_STATUSES" :key="s.value" class="inline-flex items-center gap-1"><span class="w-3 h-3 rounded-sm" :style="{ background: s.bar }"></span>{{ s.label }}</span>
            <span class="inline-flex items-center gap-1"><span class="w-6 h-3 rounded-sm border-[1.5px]" :style="{ background: PLAN_BG, borderColor: COLORS.red500 }"></span>기한 지남</span>
            <span class="ml-2 text-gray-400">막대에 마우스를 올리면 자세히{{ canViewWo ? ' · 누르면 작업지시서' : '' }}</span>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, nextTick, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import GanttTimeline from '@core/Components/Common/GanttTimeline.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { withSpec, fmtNum } from '@core/Utils/format';
import { addDays, parseYmd, todayYmd, thisMonth, shiftMonth, monthLabel } from '@core/Utils/calendar';
import { COLORS, STATUS_COLOR } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();
const modalStore = useModalStore();
const today = todayYmd();

// ---- 상태 ( 지시 공정 — 대기 · 진행 · 완료 ) · 막대 색 ----
const OP_STATUSES = [
    { value: 'WAIT', label: '대기', bar: STATUS_COLOR.idle,   text: COLORS.white },
    { value: 'RUN',  label: '진행', bar: STATUS_COLOR.active, text: COLORS.white },
    { value: 'DONE', label: '완료', bar: STATUS_COLOR.done,   text: COLORS.white },
];
const STATUS_FILTER = [{ value: '', label: '상태 전체' }, ...OP_STATUSES.map(s => ({ value: s.value, label: s.label }))];
// 계획 막대 = 연한 바탕 + 상태 색 테두리 · 글자 진하게 / 실제 막대 = 상태 색 채움 ( 11-27 )
const PLAN_BG = '#f8fafc';
const barStyle = (o) => {
    const s = OP_STATUSES.find(x => x.value === o.status);
    return o.kind === 'PLAN'
        ? { background: PLAN_BG, color: COLORS.gray700, border: `1.5px solid ${isLate(o) ? COLORS.red500 : s?.bar}` }   // 기한 지남 = 테두리 색만 빨강 ( 굵기 같게 — 12-02 · 바깥 링을 덧그리면 두꺼워 보였다 )
        : { background: s?.bar, color: s?.text };
};
// 기한 지남 = 계획 끝이 오늘보다 앞인데 미완료 ( 계획 막대만 빨간 테두리 — barStyle )
const isLate = (o) => o.kind === 'PLAN' && o.status !== 'DONE' && !!o.plan_end && o.plan_end < today;

// ---- 검색 ( 서버 applyKeyword 의 키 ) ----
const SEARCH_FIELDS = [
    { value: 'wo_no',     label: '지시번호' },
    { value: 'item_code', label: '품번' },
    { value: 'item_name', label: '품명' },
    { value: 'order_no',  label: '수주번호' },
];
const blankFilters = () => ({ process_idx: '', status: '' });
const search = reactive({ keyword: '', search_field: '', ...blankFilters() });

// ---- 보기 : 주( 월 ~ 일 7일 ) / 월( 그 달 1일 ~ 말일 ) ----
const VIEWS  = [{ key: 'week', label: '주' }, { key: 'month', label: '월' }];
const GROUPS = [{ key: 'equipment', label: '설비별' }, { key: 'process', label: '공정별' }];
// 막대 글자 ( 12-30 ) : 품목명 또는 품번 하나 + 수량 — 고른 것은 이 브라우저에 기억
const LABELS = [{ key: 'name', label: '품목명' }, { key: 'code', label: '품번' }];
const LABEL_KEY = 'mes.schedule.labelBy';
const labelBy = ref((() => { try { return localStorage.getItem(LABEL_KEY) === 'code' ? 'code' : 'name'; } catch (e) { return 'name'; } })());
function setLabelBy(k) { labelBy.value = k; try { localStorage.setItem(LABEL_KEY, k); } catch (e) { /* 무시 */ } }
// 막대 보이기 ( 12-30 ) : 계획 · 실적 체크 — 하나만 남으면 그것은 끌 수 없다 · 이 브라우저에 기억
const KINDS = [{ key: 'PLAN', label: '계획' }, { key: 'ACTUAL', label: '실적' }];
const SHOWN_KEY = 'mes.schedule.shown';
const shown = reactive((() => {
    try { const v = JSON.parse(localStorage.getItem(SHOWN_KEY) ?? 'null'); if (v && (v.PLAN || v.ACTUAL)) return { PLAN: !!v.PLAN, ACTUAL: !!v.ACTUAL }; } catch (e) { /* 무시 */ }
    return { PLAN: true, ACTUAL: true };
})());
const shownKey = ref(0);   // 끄기를 막았을 때 체크 표시를 되돌리려고 다시 그린다
function setShown(k, v) {
    const other = k === 'PLAN' ? 'ACTUAL' : 'PLAN';
    if (!v && !shown[other]) { showFlash('계획 · 실적 중 하나는 보여야 합니다.', true); shownKey.value++; return; }
    shown[k] = !!v;
    try { localStorage.setItem(SHOWN_KEY, JSON.stringify({ PLAN: shown.PLAN, ACTUAL: shown.ACTUAL })); } catch (e) { /* 무시 */ }
}
const view   = ref('week');
const group  = ref('equipment');
const thisMonday = (() => { const d = parseYmd(today); return addDays(today, -((d.getDay() + 6) % 7)); })();
const weekFrom = ref(thisMonday);
const month    = ref(thisMonth());
const range = computed(() => {
    if (view.value === 'week') return { from: weekFrom.value, days: 7 };
    const first = `${month.value}-01`;
    const d = parseYmd(first);
    return { from: first, days: new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate() };
});
const periodLabel = computed(() => view.value === 'week'
    ? `${weekFrom.value.slice(5).replace('-', '/')} ~ ${addDays(weekFrom.value, 6).slice(5).replace('-', '/')}`
    : monthLabel(month.value));
const gantt = ref(null);
function shift(n) {
    if (view.value === 'week') weekFrom.value = addDays(weekFrom.value, 7 * n);
    else month.value = shiftMonth(month.value, n);
    load();
}
function goToday() {
    weekFrom.value = thisMonday;
    month.value = thisMonth();
    load().then(() => nextTick(() => gantt.value?.scrollToToday()));
}
function setView(v) {
    view.value = v;
    if (v === 'month') month.value = weekFrom.value.slice(0, 7);
    load().then(() => nextTick(() => gantt.value?.scrollToToday()));
}

// ---- 불러오기 ( 처음은 검색바 auto-search ) ----
const processes  = ref([]);
const equipments = ref([]);
const ops        = ref([]);
const canViewWo  = ref(false);
const loading    = ref(false);
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('production.schedule.list'), { params: {
            from: range.value.from, to: addDays(range.value.from, range.value.days - 1),
            keyword: search.keyword.trim() || undefined, search_field: search.search_field || undefined,
            process_idx: search.process_idx || undefined, status: search.status || undefined,
        } });
        processes.value  = data.processes ?? [];
        equipments.value = data.equipments ?? [];
        ops.value        = data.ops ?? [];
        canViewWo.value  = data.can_view_wo === true;
    } catch (e) {
        showFlash('생산일정을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
onMounted(() => nextTick(() => gantt.value?.scrollToToday()));

// ---- 행 · 막대 ----
const NONE = '__none';   // 설비 미지정
const processFilter = computed(() => [{ value: '', label: '공정 전체' }, ...processes.value.map(p => ({ value: p.id, label: p.name }))]);
const procName = (id) => processes.value.find(p => Number(p.id) === Number(id))?.name ?? '';
// 공정을 거르면 그 공정을 맡는 설비 · 그 공정만
const rows = computed(() => {
    const pf = search.process_idx ? Number(search.process_idx) : null;
    if (group.value === 'equipment') {
        const eqs = equipments.value.filter(e => !pf || e.processes.includes(pf));
        return [...eqs.map(e => ({ id: e.id, label: e.name, sub: e.process_names.join(' · ') })), { id: NONE, label: '설비 미지정', sub: '공정에 설비를 아직 안 정함' }];
    }
    return processes.value.filter(p => !pf || Number(p.id) === pf).map(p => ({ id: p.id, label: p.name, sub: p.equipments.join(' · ') }));
});
const ganttItems = computed(() => ops.value.filter(o => shown[o.kind] !== false).map(o => ({ ...o, row_id: group.value === 'equipment' ? (o.equipment ?? NONE) : o.process })));
const opCount = computed(() => new Set(ops.value.map(o => o.op_idx)).size);

// 막대 글자 : 품목명 또는 품번 · 수량 ( 12-30 · 공정 · 지시번호 · OP 는 툴팁에 — 행이 공정 · 설비라 공정은 뺐다 ) — 고른 값이 비면 다른 값
const barItem  = (o) => (labelBy.value === 'code' ? (o.item_code || o.item_name) : (o.item_name || o.item_code)) || o.item;
const barText  = (o) => `${barItem(o)} · ${fmtNum(o.target)}${o.spec_unit ? ' ' + o.spec_unit : ''}`;
const barTitle = (o) => [
    `${o.wo_no} ${o.seq_label} ${procName(o.process)} · ${OP_STATUSES.find(s => s.value === o.status)?.label}`,
    `${withSpec(o.item, o.item_spec)} · 지시 ${fmtNum(o.target)} · 실적 ${fmtNum(o.done)} ${o.spec_unit ?? ''}`,
    `계획 ${o.plan_start ? `${o.plan_start} ~ ${o.plan_end}` : '없음'}`,
    `실적 ${o.act_start ? `${o.act_start} ~ ${o.act_end}` : '실적 없음'}`,
    isLate(o) ? '⚠ 기한이 지났습니다' : '',
].filter(Boolean).join('\n');

// 막대 → 작업지시서 ( 보기 — 여기서는 고치지 않는다 )
function openWorkOrder(o) {
    if (!canViewWo.value) return;
    modalStore.open(WorkOrderForm, {
        order: { sheet_idx: o.sheet_idx, work_order_idx: o.work_order_idx },
        canWrite: false,
        canDelete: false,
        modalTitle: `작업지시서 [ ${o.wo_no} ]`,
    }, { size: 'xl' });
}
</script>
