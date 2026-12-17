<!-- 검사불량이력 ( 12-01 · 품질관리 6005 · 6006 · 6007 · 6008 — 한 화면을 메뉴 넷이 같이 쓴다 · 조회만 ) — 서버 Quality/InspectionDefectController
     - 메뉴 page_options.insp_type : ALL = 탭 [ 전체 · 수입검사 · 공정검사 · 출하검사 ] / INCOMING · PROCESS · SHIPPING = 그 검사로 고정( 탭 없음 )
     - 공정검사 = 공정검사 + 외주 품질검사( 구분 칸에 「외주」 )
     - 보기 ( 12-17 ) : [불량 목록] · [검사자별 합계] — 누가 · 몇 건 · 얼마나 · 얼마 동안 검사했나( 불량이 없는 검사까지 · 취소 제외 ) · 검사 시간 = 시작 ~ 종료( 겹친 시간은 한 번 )
     - 목록 : 서버 페이징 · 정렬 · 엑셀 / 위 요약 : 건수 · 불량 수량 합( 단위별 ) · 많은 유형 상위 3 · 검사 합계( 시간 · 건수 )
     - 칸 : 공통( 발생일시 · 품목 · LOT · 불량 수량 · 유형 · 사유 · 검사자 ) + 탭별( 수입 = 입고번호 · 구매처 / 공정 = 작업지시 · 공정 · 초 · 중 · 종물 / 출하 = 출하번호 · 고객사 / 전체 = 구분 · 근거 번호 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 탭 ( 검사불량이력 메뉴만 ) -->
        <PageTabs v-if="fixedType === 'ALL'" :tabs="visibleTabs" :model-value="tab" @update:model-value="switchTab" />

        <SearchBar :model-value="search" :date-bases="[{ value: 'occurred_at', label: '발생일' }]" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirst">
            <BaseSelect v-model="search.defect_type" :options="typeFilter" class="w-36" :disabled="byPerson" :title="byPerson ? PERSON_HINT : null" />
            <label class="inline-flex items-center gap-1.5 text-sm select-none whitespace-nowrap" :class="byPerson ? 'text-gray-400' : 'text-gray-600 cursor-pointer'" :title="byPerson ? PERSON_HINT : null">
                <input type="checkbox" class="accent-blue-600" :disabled="byPerson" v-model="search.with_canceled" true-value="1" false-value="" /> 취소 포함
            </label>
        </SearchBar>

        <!-- 요약 — 높이 고정 ( 12-01 · 유형 상위 줄 수에 따라 칸이 늘면 아래 목록이 밀려 깜빡였다 ) -->
        <div class="grid grid-cols-4 gap-3 mb-3 shrink-0">
            <div class="h-[92px] overflow-hidden px-4 py-3 rounded border border-gray-200 bg-white">
                <p class="text-xs text-gray-500">불량 건수</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">{{ summary.count.toLocaleString() }}<span class="ml-1 text-sm font-normal text-gray-500">건</span></p>
            </div>
            <div class="h-[92px] overflow-hidden px-4 py-3 rounded border border-gray-200 bg-white">
                <p class="text-xs text-gray-500">불량 수량</p>
                <p class="mt-1 text-xl font-semibold tabular-nums text-red-600">
                    <template v-if="summary.qty.length">
                        <span v-for="(u, k) in summary.qty" :key="k" class="mr-3">{{ fmtNum(u.qty) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ u.unit }}</span></span>
                    </template>
                    <span v-else class="text-gray-400">0</span>
                </p>
            </div>
            <div class="h-[92px] overflow-hidden px-4 py-3 rounded border border-gray-200 bg-white">
                <p class="text-xs text-gray-500">많은 불량 유형</p>
                <p v-if="!summary.top.length" class="mt-1 text-sm text-gray-400">—</p>
                <ol v-else class="mt-1 space-y-0.5 text-sm">
                    <li v-for="(t, k) in summary.top" :key="k" class="flex justify-between gap-2">
                        <span class="truncate"><span class="text-gray-400 mr-1">{{ k + 1 }}</span>{{ t.name }}</span>
                        <span class="shrink-0 tabular-nums text-gray-600">{{ t.count }}건</span>
                    </li>
                </ol>
            </div>
            <!-- 검사 합계 ( 12-17 ) — 불량이 없는 검사까지 · 검사자마다 잰 시간의 합 -->
            <div class="h-[92px] overflow-hidden px-4 py-3 rounded border border-gray-200 bg-white">
                <p class="text-xs text-gray-500">검사 시간</p>
                <p class="mt-1 text-xl font-semibold tabular-nums">{{ minText(people.total.minutes) }}</p>
                <p class="text-xs text-gray-500 truncate">검사자 {{ people.total.people }}명 · 검사 {{ people.total.count.toLocaleString() }}건<template v-if="people.total.no_time"> · 시간 미입력 {{ people.total.no_time.toLocaleString() }}건</template></p>
            </div>
        </div>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="inline-flex shrink-0 rounded border border-gray-300 overflow-hidden">
                        <button v-for="m in VIEWS" :key="m.key" type="button" class="h-[26px] px-3 text-[13px] border-l border-gray-300 first:border-l-0"
                            :class="view === m.key ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="view = m.key">{{ m.label }}</button>
                    </div>
                    <span class="text-xs text-gray-400 truncate" :title="byPerson ? PERSON_NOTE : null">{{ byPerson ? `${people.rows.length.toLocaleString()} 명 · ${PERSON_NOTE}` : `${paging.total.toLocaleString()} 건` }}</span>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton v-if="byPerson" :grid="grid" layout="inspection_defect.person" :rows="personExport" :columns="personColumns" :filename="`${listTitle} - 검사자별 합계`" />
                    <ExcelExportButton v-else :grid="grid" :layout="`inspection_defect.${tab}`" :rows="exportRows" :columns="columns" :filename="listTitle" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <!-- 탭마다 칸이 달라 key 로 다시 그린다 ( 열 설정도 탭별 ) -->
                <DataGrid v-if="byPerson" :key="`person_${tab}`" ref="grid" :loading="loading" setting-key="person" class="flex-1" :data="personRows" :columns="personColumns" :options="{}"
                    empty-text="조건에 맞는 검사가 없습니다." />
                <DataGrid v-else :key="tab" ref="grid" :loading="loading" :setting-key="`list_${tab}`" class="flex-1" :data="rows" :columns="columns" :options="{}"
                    :pagination="paging" empty-text="조건에 맞는 불량이 없습니다." @page="onPage" @sort="onSort" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { useToast } from '@core/Composables/useToast';
import { COLORS, cancelBadgeHtml } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';
import { itemLabel, fmtNum, minText, minutesBetween, runTimeText } from '@core/Utils/format';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();

// 메뉴 옵션 — ALL 이면 탭 · 아니면 그 검사로 고정
const fixedType = usePage().props.pageOptions?.insp_type ?? 'ALL';
const TABS = [{ key: 'ALL', label: '전체' }, { key: 'INCOMING', label: '수입검사' }, { key: 'PROCESS', label: '공정검사' }, { key: 'SHIPPING', label: '출하검사' }];
const allowed = ref(['ALL', 'INCOMING', 'PROCESS', 'SHIPPING']);
const visibleTabs = computed(() => TABS.filter(t => allowed.value.includes(t.key)));
const tab = ref(fixedType);
const listTitle = computed(() => ({ ALL: '검사불량이력', INCOMING: '수입검사 불량이력', PROCESS: '공정검사 불량이력', SHIPPING: '출하검사 불량이력' })[tab.value]);

const INSP_LABEL = { INCOMING: '수입', PROCESS: '공정', SUBCON: '외주', SHIPPING: '출하' };
const SEARCH_FIELDS = [
    { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'lot_no', label: 'LOT' },
    { value: 'ref_no', label: '근거 번호' }, { value: 'reason', label: '사유' },
];
const blankFilters = () => ({ defect_type: '', with_canceled: '' });
const search = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });
const defectTypes = ref([]);
const typeFilter = computed(() => [{ value: '', label: '유형 전체' }, ...defectTypes.value]);

// ---- 칸 ----
const struck = (r, html) => r.is_canceled ? `<span style="color:${COLORS.gray400};text-decoration:line-through">${html}</span>` : html;
const esc = (v) => escapeHtml(v ?? '');
const COL = {
    occurred_at: { header: '발생일시', name: 'occurred_at', width: 130, align: 'center', sortable: true, formatter: ({ row }) => struck(row, row.occurred_at) },
    insp:        { header: '구분', name: 'insp_type', width: 70, align: 'center', formatter: ({ row }) => struck(row, INSP_LABEL[row.insp_type] ?? row.insp_type) + (row.is_canceled ? ` ${cancelBadgeHtml()}` : '') },
    ref_no:      { header: '근거 번호', name: 'ref_no', width: 170, formatter: ({ row }) => struck(row, esc(row.ref_no)) },
    txn_no:      { header: '입고번호', name: 'txn_no', width: 150, formatter: ({ row }) => struck(row, esc(row.txn_no)) },
    supplier:    { header: '구매처', name: 'partner_name', width: 140, formatter: ({ row }) => struck(row, esc(row.partner_name)) },
    wo_no:       { header: '작업지시', name: 'wo_no', width: 160, formatter: ({ row }) => struck(row, esc(row.wo_no)) + (row.insp_type === 'SUBCON' ? ` <span style="color:${COLORS.amber700}">외주</span>` : '') },
    op_name:     { header: '공정', name: 'op_name', width: 120, formatter: ({ row }) => struck(row, esc(row.op_name)) },
    stage:       { header: '초 · 중 · 종', name: 'stage', width: 80, align: 'center', formatter: ({ row }) => struck(row, esc(row.stage)) },
    shipment_no: { header: '출하번호', name: 'shipment_no', width: 170, formatter: ({ row }) => struck(row, esc(row.shipment_no)) },
    customer:    { header: '고객사', name: 'partner_name', width: 140, formatter: ({ row }) => struck(row, esc(row.partner_name)) },
    partner:     { header: '거래처', name: 'partner_name', width: 140, formatter: ({ row }) => struck(row, esc(row.partner_name)) },
    item:        { header: '품목', name: 'item_code', minWidth: 200, sortable: true, formatter: ({ row }) => struck(row, esc(itemLabel(row))) },
    spec:        { header: '규격', name: 'item_spec', width: 110, formatter: ({ row }) => struck(row, esc(row.item_spec)) },
    lot:         { header: 'LOT', name: 'lot_no', width: 150, formatter: ({ row }) => struck(row, esc(row.lot_no)) },
    qty:         { header: '불량 수량', name: 'qty', width: 100, align: 'right', sortable: true,
                   formatter: ({ row }) => struck(row, `<span style="color:${row.is_canceled ? COLORS.gray400 : COLORS.red600};font-weight:600">${fmtNum(row.qty)}</span> ${esc(row.spec_unit)}`) },
    type:        { header: '불량 유형', name: 'defect_type', width: 110, align: 'center', sortable: true, formatter: ({ row }) => struck(row, esc(row.defect_type)) },
    reason:      { header: '사유', name: 'reason', minWidth: 160, formatter: ({ row }) => struck(row, esc(row.reason)) },
    inspector:   { header: '검사자', name: 'inspector', width: 90, align: 'center', formatter: ({ row }) => struck(row, esc(row.inspector)) },
    time:        { header: '검사 시간', name: 'insp_time', width: 230, align: 'center', formatter: ({ row }) => struck(row, esc(timeText(row))) },   // 시작 ~ 종료 ( 12-17 )
};
const timeText = (r) => r.insp_started_at && r.insp_ended_at ? `${runTimeText(r.insp_started_at, r.insp_ended_at)} ( ${minText(minutesBetween(r.insp_started_at, r.insp_ended_at))} )` : '';
const TAIL = ['item', 'spec', 'lot', 'qty', 'type', 'reason', 'inspector', 'time'];
const LAYOUT = {
    ALL:      ['occurred_at', 'insp', 'ref_no', 'partner', ...TAIL],
    INCOMING: ['occurred_at', 'txn_no', 'supplier', ...TAIL],
    PROCESS:  ['occurred_at', 'wo_no', 'op_name', 'stage', ...TAIL],
    SHIPPING: ['occurred_at', 'shipment_no', 'customer', ...TAIL],
};
const columns = computed(() => LAYOUT[tab.value].map(k => COL[k]));

// ---- 검사자별 합계 ( 12-17 ) ----
const VIEWS = [{ key: 'LIST', label: '불량 목록' }, { key: 'PERSON', label: '검사자별 합계' }];
const view  = ref('LIST');
const byPerson = computed(() => view.value === 'PERSON');
const PERSON_HINT = '검사자별 합계에는 쓰지 않는 조건입니다 ( 취소하지 않은 검사 전부 )';
const PERSON_NOTE = '불량이 없는 검사도 포함 · 같은 사람의 겹친 시간은 한 번만 · 초중종은 검사 수량 · 불량률에서 제외';
const people = reactive({ rows: [], total: { people: 0, count: 0, timed: 0, no_time: 0, minutes: 0 } });
const KINDS  = [['INCOMING', '수입'], ['PROCESS', '공정'], ['STAGE', '초중종'], ['SUBCON', '외주'], ['SHIPPING', '출하']];
const average = (m, n) => !n ? '' : (m / n < 1 ? '1분 미만' : minText(Math.round(m / n)));
const units = (list, fn) => (list ?? []).map(fn).filter(Boolean).join(' · ');
// 그리드 · 엑셀이 같은 글자를 쓴다
const personRows = computed(() => people.rows.map(p => ({
    inspector: p.inspector,
    kinds:     KINDS.filter(([k]) => p.kinds[k]).map(([k, label]) => `${label} ${p.kinds[k]}`).join(' · '),
    count:     fmtNum(p.count),
    qty:       units(p.units, u => u.qty ? `${fmtNum(u.qty)} ${u.unit}`.trim() : ''),
    fail_qty:  units(p.units, u => u.fail_qty ? `${fmtNum(u.fail_qty)} ${u.unit}`.trim() : '') || '0',
    rate:      units(p.units, u => u.rate === null ? '' : `${fmtNum(u.rate)}%${p.units.length > 1 ? ` ${u.unit}` : ''}`),
    minutes:   p.timed ? minText(p.minutes) : '',
    average:   average(p.minutes, p.timed),
    no_time:   p.no_time ? `${fmtNum(p.no_time)}건` : '',
})));
const plain = (key, style = '') => ({ row }) => `<span style="${style}">${esc(row[key]) || `<span style="color:${COLORS.gray400}">—</span>`}</span>`;
const personColumns = [
    { header: '검사자',      name: 'inspector', width: 130, formatter: plain('inspector') },
    { header: '검사 종류',   name: 'kinds',     minWidth: 220, formatter: plain('kinds') },
    { header: '검사 건수',   name: 'count',     width: 90,  align: 'right', formatter: plain('count') },
    { header: '검사 수량',   name: 'qty',       width: 160, align: 'right', formatter: plain('qty') },
    { header: '불량 수량',   name: 'fail_qty',  width: 130, align: 'right', formatter: ({ row }) => `<span style="color:${row.fail_qty === '0' ? COLORS.gray400 : COLORS.red600}">${esc(row.fail_qty)}</span>` },
    { header: '불량률',      name: 'rate',      width: 120, align: 'right', formatter: plain('rate') },
    { header: '검사 시간',   name: 'minutes',   width: 130, align: 'right', formatter: plain('minutes', 'font-weight:600') },
    { header: '건당 평균',   name: 'average',   width: 110, align: 'right', formatter: plain('average') },
    { header: '시간 미입력', name: 'no_time',   width: 100, align: 'right', formatter: plain('no_time') },
];
const personExport = () => [...personRows.value, {
    inspector: '합계', kinds: '', count: fmtNum(people.total.count), qty: '', fail_qty: '', rate: '',
    minutes: minText(people.total.minutes), average: average(people.total.minutes, people.total.timed), no_time: people.total.no_time ? `${fmtNum(people.total.no_time)}건` : '',
}];

// ---- 조회 ----
const grid    = ref(null);
const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });
const summary = reactive({ count: 0, qty: [], top: [] });

function params(extra = {}) {
    const p = { ...search, tab: tab.value, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
const errText = (e, fallback) => e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : (e.response?.status === 403 ? '이 검사의 불량이력을 볼 권한이 없습니다.' : fallback);

async function load() {
    loading.value = true;
    try {
        const [list, sum, who] = await Promise.all([
            window.axios.get(route('quality.inspDefect.list'), { params: params({ page: paging.page, perPage: paging.perPage }) }),
            window.axios.get(route('quality.inspDefect.summary'), { params: params() }),
            window.axios.get(route('quality.inspDefect.inspectors'), { params: params() }),
        ]);
        rows.value     = list.data.rows ?? [];
        paging.total   = list.data.total ?? 0;
        paging.page    = list.data.page ?? 1;
        paging.perPage = list.data.perPage ?? paging.perPage;
        Object.assign(summary, sum.data);
        Object.assign(people, who.data);
    } catch (e) {
        showFlash(errText(e, '불량이력을 불러오지 못했습니다.'), true);
    } finally {
        loading.value = false;
    }
}
function loadFirst() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirst(); }
function switchTab(key) {
    tab.value = key;
    sort.key = ''; sort.dir = '';
    loadFirst();
}
async function exportRows() {
    const { data } = await window.axios.get(route('quality.inspDefect.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).map(r => ({ ...r, insp_type: (INSP_LABEL[r.insp_type] ?? r.insp_type) + (r.is_canceled ? ' ( 취소 )' : ''), item_code: itemLabel(r), insp_time: timeText(r), qty: `${r.qty} ${r.spec_unit ?? ''}`.trim() }));
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('quality.inspDefect.formData'));
        defectTypes.value = data.defect_types ?? [];
        allowed.value = data.tabs ?? allowed.value;
    } catch (e) { /* 선택지만 */ }
});
</script>
