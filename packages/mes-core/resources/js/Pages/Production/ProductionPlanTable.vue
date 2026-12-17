<!-- 생산계획관리 ( 테이블 ) ( 4007 ) / 생산관리 — 계획 · 작업지시를 한 줄씩, 날짜를 오른쪽으로 쭉 ( 12-17 · 서버 production.planTable.list )
     - 줄 = 생산계획 하나 또는 작업지시 품목 하나 · 지시로 넘어간 계획은 빼고 그 지시만 ( 일부만 지시했으면 계획은 남은 수량으로 남는다 )
     - 계획 등록 · 고른 계획 → 작업지시 · 삭제 · [수주 목록] 탭은 생산계획관리와 같은 것 ( usePlanActions · OrderLineBoard · 권한도 생산계획관리 · 작업지시관리 것 )
     - 날짜 칸 : 시작 ~ 완료예정 안의 날을 색으로 채운다 ( 그날 일이 있는지만 — 주 / 야 구분 없음 )
     - 왼쪽 항목은 가로로 넘겨도 고정 · 기본은 줄여서 날짜를 넓게 · [자세히] 면 모두 보이고 품명까지만 고정
     - 왼쪽 항목의 너비는 머리 칸 경계를 끌어 바꾸고 · 표시 · 이름 · 순서는 [열 설정] ( 사용자마다 저장 — useTableColumns )
     - 줄을 누르면 생산계획 창 · 작업지시서 창 ( 그 화면 권한대로 )
     - 계획 막대는 끌어서 날짜를 옮기고 양쪽 끝으로 기간을 바꾼다 ( 놓으면 저장 ) · 작업지시는 보기만 · 여기서 연 등록 창의 일정 배치도 이 표로 ( PlanTablePlacer )
     - 표 자체는 PlanTimeline · 열 · 색은 planTable.js -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <PageTabs v-if="can.PLAN?.read !== false" :tabs="PAGE_TABS" :model-value="pageTab" @update:model-value="openTab">
            <template #label="{ tab: t }">
                {{ t.label }}
                <span v-if="t.key === 'orders' && openCount" class="ml-1 px-1.5 rounded-full bg-blue-50 text-blue-700 text-xs font-semibold">{{ openCount }}</span>
            </template>
        </PageTabs>
        <OrderLineBoard v-if="boardOpened" v-show="pageTab === 'orders'" ref="board" kind="plan" :can-write="canWrite" @pick="openFromOrders" />

        <div v-show="pageTab === 'main'" class="flex flex-col flex-1 min-h-0">
        <div class="flex items-center gap-1 pb-2 min-h-[38px] shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openForm(null)">+ 계획 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checked.size || busy" @click="removeChecked">삭제</BaseButton>
            <BaseButton v-if="canDirect" size="sm" variant="secondary" :disabled="!checkedPlans.length" @click="openWorkOrder(checkedPlans)">작업지시 등록 ( {{ checkedPlans.length }} )</BaseButton>
            <span v-if="checked.size" class="text-xs text-gray-400">고른 계획 {{ checked.size }} <button type="button" class="ml-1 hover:underline" @click="checked.clear()">선택 해제</button></span>
        </div>

        <SearchBar :model-value="search" :fields="SEARCH_FIELDS" :blank="blankFilters" :loading="loading" @search="load">
            <BaseSelect v-model="search.kind" :options="KIND_FILTER" class="w-36" />
        </SearchBar>

        <!-- 본문 머리 : 기간 이동 · 길이 -->
        <div class="flex items-center gap-2 px-3 py-1.5 border border-b-0 border-gray-200 bg-gray-50/70 shrink-0">
            <BaseButton variant="secondary" title="한 주 앞으로" @click="shift(-7)">◀</BaseButton>
            <span class="min-w-[13rem] text-center text-base font-semibold whitespace-nowrap">{{ from }} ~ {{ to }}</span>
            <BaseButton variant="secondary" title="한 주 뒤로" @click="shift(7)">▶</BaseButton>
            <BaseButton variant="secondary" @click="goToday">오늘</BaseButton>
            <span class="text-xs text-gray-400 whitespace-nowrap">{{ loading ? '불러오는 중…' : `계획 ${count('PLAN')} 건 · 작업지시 ${count('WO')} 건` }}</span>
            <span v-if="more" class="text-xs text-red-600">너무 많아 일부만 보입니다 — 검색으로 줄이세요</span>
            <div class="flex-1"></div>
            <span class="shrink-0" title="번호 · 설비 · 고객 · 공정 · 상태까지 봅니다"><BaseCheckbox v-model="detail" variant="checkbox">자세히</BaseCheckbox></span>
            <GridSettingButton :grid="settingApi" />
            <div class="inline-flex rounded border border-gray-300 overflow-hidden shrink-0">
                <button v-for="l in LENGTHS" :key="l.days" type="button" class="px-3 h-[30px] text-sm" :class="days === l.days ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="setDays(l.days)">{{ l.label }}</button>
            </div>
        </div>

        <PlanTimeline ref="timeline" class="flex-1 min-h-0" :rows="rows" :columns="cols" :from="from" :days="days" :loading="loading" :ready="ready" :resizer="resizer" :pin-to="detail ? 'name' : ''"
            :checkable="canDirect || canDelete" :checked="checked" :clickable="r => can[r.kind]?.read === true" :movable="r => r.kind === 'PLAN' && canWrite"
            @row-click="open" @toggle="toggle" @toggle-all="toggleAll" @move="(r, start, end) => movePlan(r.plan, start, end, [r, r.plan])" />

        <!-- 범례 -->
        <div class="flex items-center gap-3 pt-1.5 text-[11px] text-gray-500 shrink-0">
            <span v-for="l in LEGEND" :key="l.label" class="inline-flex items-center gap-1"><span class="w-5 h-3" :style="{ background: l.color }"></span>{{ l.label }}</span>
            <span><b class="text-red-600">빨간 완료예정</b> 기한이 지났거나 납기보다 늦음</span>
            <span class="ml-2 text-gray-400">줄을 누르면 생산계획 · 작업지시서를 엽니다<template v-if="canWrite"> · 계획 막대를 끌면 날짜를 옮기고 양쪽 끝을 끌면 기간을 바꿉니다</template></span>
        </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import OrderLineBoard from '@core/Components/Production/OrderLineBoard.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import { openOrderCount } from '@core/Components/Production/orderLineBoard';
import PlanTimeline from '@core/Components/Production/PlanTimeline.vue';
import { COLS, LEGEND, LENGTHS, mondayOf } from '@core/Components/Production/planTable';
import { useModalStore } from '@core/Stores/modalStore';
import { usePlanActions } from '@core/Composables/usePlanActions';
import { useTableColumns } from '@core/Composables/useTableColumns';
import { useToast } from '@core/Composables/useToast';
import { addDays, todayYmd } from '@core/Utils/calendar';

defineOptions({ layout: AppLayout });
const modalStore = useModalStore();
const { showFlash } = useToast();

// ---- 권한 ( 생산계획관리 · 작업지시관리 화면의 권한 — 서버가 목록과 함께 ) ----
const can       = ref({});
const canWrite  = computed(() => can.value.PLAN?.write === true);
const canDelete = computed(() => can.value.PLAN?.delete === true);
const canDirect = computed(() => can.value.WO?.write === true);

// ---- 검색 ( 서버 applyKeyword 의 키 ) ----
const SEARCH_FIELDS = [
    { value: 'plan_no',   label: '계획번호' },
    { value: 'wo_no',     label: '지시번호' },
    { value: 'order_no',  label: '수주번호' },
    { value: 'partner',   label: '고객' },
    { value: 'item_code', label: '품번' },
    { value: 'item_name', label: '품명' },
];
const KIND_FILTER  = [{ value: '', label: '계획 + 작업지시' }, { value: 'PLAN', label: '계획만' }, { value: 'WO', label: '작업지시만' }];
const blankFilters = () => ({ kind: '' });
const search = reactive({ keyword: '', search_field: '', ...blankFilters() });

// ---- 기간 : 이번 주 월요일부터 오른쪽으로 ----
const thisMonday = mondayOf(todayYmd());
const from = ref(thisMonday);
const days = ref(14);
const to   = computed(() => addDays(from.value, days.value - 1));
const timeline = ref(null);
function shift(n) { from.value = addDays(from.value, n); load(); }
function goToday() { from.value = thisMonday; timeline.value?.scrollToStart(); load(); }
function setDays(n) { days.value = n; load(); }

// ---- 왼쪽 항목 ( 너비 · 열 설정 ) ----
const { columns, ready, resizing, startResize, resetWidth, openSettings } = useTableColumns(COLS, 'main');
// [자세히] : 끄면( 기본 ) 간단히 — 날짜를 더 넓게 · 열 설정을 열면 켠다 ( 설정 창의 열이 다 보이게 )
const detail     = ref(false);
const settingApi = { openSettings: () => { detail.value = true; openSettings(); } };
const resizer    = { resizing, startResize, resetWidth };
const cols = computed(() => columns.value.filter(c => !c.hidden && (detail.value || !c.full)));

// ---- 불러오기 ( 처음은 검색바가 한 번 · 늦게 온 앞 요청은 버린다 ) ----
const rows    = ref([]);
const more    = ref(false);
const loading = ref(false);
const count = (k) => rows.value.filter(r => r.kind === k).length.toLocaleString();
let reqNo = 0;
async function load() {
    const no = ++reqNo;
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('production.planTable.list'), { params: {
            from: from.value, to: to.value, kind: search.kind || undefined,
            keyword: search.keyword.trim() || undefined, search_field: search.search_field || undefined,
        } });
        if (no !== reqNo) return;
        rows.value = data.rows ?? [];
        more.value = data.more === true;
        can.value  = data.can ?? {};
        [...checked].forEach(id => { if (!planRows.value.some(r => r.production_plan_idx === id)) checked.delete(id); });
        if (openCount.value === null) loadOpenCount();   // 탭 숫자 처음 한 번
    } catch (e) {
        if (no === reqNo) showFlash('계획 · 작업지시를 불러오지 못했습니다.', true);
    } finally {
        if (no === reqNo) loading.value = false;
    }
}

// ---- 고르기 ( 계획 줄만 — 작업지시 · 삭제 ) ----
const checked      = reactive(new Set());
const planRows     = computed(() => rows.value.filter(r => r.kind === 'PLAN'));
const checkedPlans = computed(() => planRows.value.filter(r => checked.has(r.production_plan_idx)).map(r => r.plan));
const toggle = (r) => checked.has(r.production_plan_idx) ? checked.delete(r.production_plan_idx) : checked.add(r.production_plan_idx);
function toggleAll(on) {
    if (on) planRows.value.forEach(r => checked.add(r.production_plan_idx));
    else checked.clear();
}

// ---- [수주 목록] 탭 — 처음 열 때 불러오고 그 뒤로는 숨겨 둔다 · 탭을 옮기면 옮겨 간 쪽을 다시 불러온다 ----
const PAGE_TABS   = [{ key: 'main', label: '생산계획' }, { key: 'orders', label: '수주 목록' }];
const pageTab     = ref('main');
const boardOpened = ref(false);
const board       = ref(null);
const openCount   = ref(null);   // 미계획 수주 품목 수
async function loadOpenCount() { if (can.value.PLAN?.read) openCount.value = await openOrderCount('plan'); }
function openTab(key) {
    pageTab.value = key;
    if (key === 'main') load();
    else if (boardOpened.value) board.value?.reload();
    else boardOpened.value = true;
    loadOpenCount();
}
// 저장 · 삭제 뒤 : 표 + 수주 목록 + 탭 숫자
function reloadAll() {
    load();
    if (boardOpened.value) board.value?.reload();
    loadOpenCount();
}

// ---- 계획 등록 · 작업지시 · 삭제 ( 생산계획관리와 공용 ) ----
const { busy, openForm, openFromOrders, openWorkOrder, movePlan, removeChecked } = usePlanActions({ canWrite, canDelete, checked, reload: reloadAll, placeIn: 'table' });

// ---- 줄 → 생산계획 · 작업지시서 창 ----
function open(r) {
    const p = can.value[r.kind];
    if (!p?.read) return;
    if (r.kind === 'PLAN') return openForm(r.plan);
    modalStore.open(WorkOrderForm, {
        placeIn: 'table',
        order: { sheet_idx: r.sheet_idx, work_order_idx: r.work_order_idx }, canWrite: p.write, canDelete: p.delete,
        onSaved: () => reloadAll(),
        modalTitle: `작업지시서 [ ${r.sheet_no ?? r.no} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}
</script>
