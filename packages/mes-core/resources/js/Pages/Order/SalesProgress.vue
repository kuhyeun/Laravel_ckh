<!-- 수주진행관리 ( SAL-03 · 2002 ) / 수주관리 > 수주진행관리 — docs/screens/30-수주.md §10 · 조회만
     - 한 행 = 수주, ▸ 로 줄 펼침( 줄이 하나면 한 행 — 스타일 가이드 §5 트리 )
     - 줄마다 지시 · 원자재 입고 / 출고 · 공정 요약 · 생산 · 출하검사 · 출하 · 진행 단계 · 납기 지연
     - 줄 클릭 → 공정 상세 모달( SalesProgressDetail ) / 머리 클릭 → 펼침 · 접기
     - 한 줄에 작업지시가 여럿이면 그 줄 아래로 지시마다 한 행 ( 지시 수량 · 생산 · 공정 · 원자재 출고 · 상태 — 11-12 )
     - 선택 품목 출하 ( 12-01 · 출하관리 쓰기 권한 ) : 「출하 가능」( 생산 − 출하 − 출하대기 )이 있는 줄만 체크 · 머리 체크 = 그 수주의 출하 가능 줄 전부
       → [선택 품목 출하] = 새 출하 창( ShipmentForm presetSoLines )에 담김 · 고객사가 섞이면 막음 · 저장하면 목록 새로 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">

        <SearchBar
            :model-value="search"
            :date-bases="DATE_BASES"
            :fields="SEARCH_FIELDS"
            :loading="loading"
            :blank="blankFilters"
            @search="loadFirstPage"
        >
            <PartnerSelect v-model="search.partner_idx" :options="partners" class="w-44" all-label="고객사 전체" />
            <BaseSelect v-model="search.status" :options="PROGRESS_STATUS_FILTER" class="w-32" />
            <!-- <label class="flex items-center gap-1.5 text-sm text-gray-600 whitespace-nowrap">
                <input v-model="search.late" type="checkbox" true-value="1" false-value="" class="accent-blue-600" /> 납기 지연만
            </label> -->
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">수주 진행 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <!-- 선택 품목 출하 ( 12-01 · 출하관리 쓰기 권한 ) — 출하 가능( 생산 − 출하 − 출하대기 )이 있는 수주 줄을 체크 → 새 출하 창에 담는다 -->
                    <BaseButton v-if="canShip" variant="primary" :disabled="!shipChecked.length" @click="openShip">선택 품목 출하 ( {{ shipChecked.length }} )</BaseButton>
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton :rows="exportRows" :columns="shownExportColumns" filename="수주진행" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <!-- 체크 칸은 출하 권한이 있을 때만 — 권한( formData )을 읽은 뒤 한 번만 그린다 ( 12-01 · 전에는 :key 로 두 번 그려 깜빡였다 ) -->
                <DataGrid
                    v-if="ctxReady"
                    ref="mainGrid"
                    :loading="loading"
                    setting-key="main"
                    class="flex-1"
                    :data="gridRows"
                    :columns="shownColumns"
                    :options="gridOptions"
                    :pagination="paging"
                    empty-text="조건에 맞는 수주가 없습니다."
                    @row-click="onRowClick"
                    @select="onSelect"
                    @page="onPage"
                    @sort="onSort"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import SalesProgressDetail from '@core/Components/Order/SalesProgressDetail.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { ditto, escapeHtml } from '@core/Utils/gridTree';
import { COLORS, STATUS_COLOR } from '@core/Utils/colors';
import { PROGRESS_STATUS_FILTER, progressLabel, progressColor } from '@core/Components/Order/orderCodes';
import { inspectLabel, inspectColor } from '@core/Components/Shipment/shipmentCodes';
import { woStatusLabel, woStatusColor } from '@core/Components/Production/productionCodes';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ShipmentForm from '@core/Components/Shipment/ShipmentForm.vue';
import ShippingInspectionForm from '@core/Components/Quality/ShippingInspectionForm.vue';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();
const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

// ---- 검색 ----
const DATE_BASES = [
    { value: 'order_date', label: '수주일' },
    { value: 'due_date',   label: '납품일' },
];
// 검색 조건 ( 서버 SalesProgressController applyKeyword 의 키 — 통합검색은 SearchBar 가 붙인다 )
const SEARCH_FIELDS = [
    { value: 'order_no',       label: '수주번호' },
    { value: 'order_name',     label: '프로젝트명' },
    { value: 'customer_po_no', label: '고객 발주번호' },
    { value: 'item_code',      label: '품번' },
    { value: 'item_name',      label: '품명' },
];
const blankFilters = () => ({ partner_idx: '', status: '', late: '' });
const search = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', ...blankFilters() });

const partners = ref([]);

// ---- 그리드 ----
// 출하 권한이 있으면 체크 칸 ( 12-01 ) — 머리를 체크하면 그 수주의 줄도 같이( cascading ) · 출하 가능이 없는 행은 체크 못 함
const canShip = ref(false);
const ctxReady = ref(false);   // formData 를 읽었나 ( 그리드는 그 뒤 한 번만 )
const gridOptions = computed(() => canShip.value
    ? { rowHeaders: 'checkbox', treeColumnOptions: { name: 'order_no', useIcon: false, useCascadingCheckbox: true } }
    : { treeColumnOptions: { name: 'order_no', useIcon: false, useCascadingCheckbox: false } });

const lineLike = (row) => !row.is_wo && (row.is_line || row._single);
const onLine   = (fn) => ({ row }) => lineLike(row) ? fn(row) : '';
// 지시 행 ( 줄에 지시가 여럿일 때 ) 은 woFn · 줄 행은 lineFn
const onLineOrWo = (lineFn, woFn) => ({ row }) => row.is_wo ? woFn(row) : lineLike(row) ? lineFn(row) : '';
const tint     = (color, text, bold = false) => `<span style="color:${color}${bold ? ';font-weight:600' : ''}">${text}</span>`;
const muted    = (text) => tint(COLORS.gray400, text);

// 원자재 출고 : 날짜 + 다 나가지 않았으면 n / m
const matOut = (r) => {
    if (!r.mat_count) return r.wo_count ? muted('자재 없음') : '';
    if (!r.mat_out_at) return muted('출고 전');
    return r.mat_done >= r.mat_count ? r.mat_out_at : `${r.mat_out_at} ${tint(STATUS_COLOR.attention, `${r.mat_done}/${r.mat_count}`)}`;
};
// 공정 요약 : 지금 공정 + 상태 · 완료 n / m
const opCell = (r) => {
    if (!r.op_total) return '';
    const count = muted(` · ${r.op_done}/${r.op_total}`);
    if (r.op_state === 'DONE') return tint(STATUS_COLOR.done, '완료', true) + count;
    const name = escapeHtml(r.op_current ?? '');
    return r.op_state === 'RUN'
        ? tint(STATUS_COLOR.active, `${name} 진행`, true) + count
        : tint(STATUS_COLOR.idle, `${name} 대기`) + count;
};
// 진척 「한 수량 / 전체 단위」 ( 11-30 · 단위를 붙임 — 다른 목록과 같이 )
const qtyOf = (done, total, color, unit = '') => `${tint(color, fmtNum(done))} ${muted(`/ ${fmtNum(total)}${unit ? ' ' + escapeHtml(unit) : ''}`)}`;

const columns = [
    { header: '수주번호', name: 'order_no', width: 200, sortable: true, className: 'cursor-pointer', lockHide: true,
      formatter: ({ row }) => row.is_wo ? muted(`└ ${escapeHtml(row.wo_no)}`) : row.is_line ? `${row.order_no} - ${row.line_no}` : row.is_repair ? `${row.order_no} ${muted('현물수정')}` : row.order_no },
    { header: '수주일', name: 'order_date', width: 95, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => r.order_date ?? '') },
    { header: '고객사', name: 'partner_name', width: 130, sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => escapeHtml(r.partner_name)) },
    { header: '프로젝트명', name: 'order_name', width: 140, className: 'cursor-pointer',
      formatter: ditto(r => escapeHtml(r.order_name)) },
    { header: '품목', name: 'item_summary', minWidth: 190, sortable: true, className: 'cursor-pointer', escapeHTML: true,
      formatter: ({ row }) => lineLike(row) ? itemLabel(row) : row.item_summary },
    { header: '규격', name: 'item_spec', width: 100, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '재질', name: 'item_material', width: 80, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '수량', name: 'qty', width: 90, align: 'right', className: 'cursor-pointer',
      formatter: onLineOrWo(r => `${fmtNum(r.qty)} ${r.spec_unit ?? ''}`, r => tint(COLORS.gray500, `지시 ${fmtNum(r.wo_qty)}`)) },
    { header: '납기', name: 'next_due_date', width: 95, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => {
          const d = lineLike(row) ? row.due_date : row.next_due_date;
          return d ? (row.late ? tint(STATUS_COLOR.bad, d, true) : d) : '';
      } },
    { header: '작업지시', name: 'wo_label', width: 160, className: 'cursor-pointer',
      formatter: onLineOrWo(r => r.wo_count ? escapeHtml(r.wo_label) : muted('미지시'), r => tint(woStatusColor(r.wo_status), woStatusLabel(r.wo_status), true)) },
    { header: '원자재 입고', name: 'mat_in_at', width: 110, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: onLine(r => r.mat_in_at ?? '') },
    { header: '원자재 출고', name: 'mat_out_at', width: 110, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: onLineOrWo(matOut, r => matOut({ ...r, wo_count: 1 })) },
    { header: '공정', name: 'op_current', width: 150, className: 'cursor-pointer',
      formatter: onLineOrWo(opCell, opCell) },
    { header: '생산', name: 'produced_qty', width: 120, align: 'right', className: 'cursor-pointer',
      formatter: onLineOrWo(r => qtyOf(r.produced_qty, r.qty, r.produced_qty + 0.000001 >= r.qty ? STATUS_COLOR.done : COLORS.gray700, r.spec_unit),
          r => qtyOf(r.wo_made, r.wo_qty, r.wo_made + 0.000001 >= r.wo_qty ? STATUS_COLOR.done : COLORS.gray700, r.spec_unit)) },
    // 출하검사 ( 12-03 ) : 합격 · 부분 합격 · 불합격 · 검사 대기 ( 날짜 뺌 ) — 누르면 그 출하검사 창( 조회만 )
    { header: '출하검사', name: 'ship_insp', width: 100, align: 'center', className: 'cursor-pointer',
      formatter: onLine(r => r.ship_insp === 'NONE' ? '' : `<span style="text-decoration:underline;text-underline-offset:2px" title="누르면 출하검사 보기">${tint(inspectColor(r.ship_insp), inspectLabel(r.ship_insp), true)}</span>`) },
    { header: '출하', name: 'shipped_qty', width: 160, align: 'right', className: 'cursor-pointer',
      // 12-14 : 공정 중 현물 전환분( repair_qty )은 현물수정 수주로 나간다 — 출하 + 전환 ≥ 수량이면 완료 색 · 「현물 n」 을 앞에
      formatter: onLine(r => (r.pending_ship_qty > 0 ? tint(STATUS_COLOR.attention, `대기 ${fmtNum(r.pending_ship_qty)} · `) : '')
          + (r.repair_qty > 0 ? `<span title="공정 중 현물 전환 — 현물수정 수주로 출하">${muted(`현물 ${fmtNum(r.repair_qty)} · `)}</span>` : '')
          + qtyOf(r.shipped_qty, r.qty, r.shipped_qty + (r.repair_qty ?? 0) + 0.000001 >= r.qty ? STATUS_COLOR.done : COLORS.gray700, r.spec_unit)) },
    { header: '출하일', name: 'shipped_at', width: 95, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: onLine(r => r.shipped_at ?? '') },
    // 출하 가능 ( 12-01 ) = 생산 − 출하 − 출하대기 ( 수주 남은 수량까지 · 확정 수주의 진행 중 줄 ) — 있으면 [선택 품목 출하] 로 바로
    { header: '출하 가능', name: 'ship_avail', width: 100, align: 'right', className: 'cursor-pointer',
      formatter: onLine(r => r.ship_avail > 0 ? tint(STATUS_COLOR.active, `${fmtNum(r.ship_avail)} ${escapeHtml(r.spec_unit ?? '')}`, true) : '') },
    // 머리( 줄 여럿 ) : 가장 늦은 줄의 단계 · 지시한 줄과 안 한 줄이 섞이면 「일부 미지시」 · 뒤 숫자 = 완료한 품목 / 전체 품목 ( 11-27 )
    { header: '진행', name: 'stage', width: 150, align: 'center', className: 'cursor-pointer',
      formatter: ({ row }) => row.is_wo ? '' : tint(progressColor(row.stage), headStageLabel(row), true)
          + (!lineLike(row) && row.line_count > 1 ? muted(` · 완료 ${row.line_done}/${row.line_count}`) : '') },
];

const headStageLabel = (row) => (!lineLike(row) && row.stage === 'NONE' && row.line_directed > 0) ? '일부 미지시' : progressLabel(row.stage);

const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}

// 줄이 하나면 머리 + 그 줄을 한 행으로 ( 진행 · 지연은 줄 값 )
//   줄에 지시가 여럿이면( wos ) 그 줄 아래로 지시 행 ( is_wo — 줄 클릭과 같이 상세를 연다 )
const woRows = (line) => (line.wos ?? []).map(w => ({ ...w, is_wo: true, sales_order_line_idx: line.sales_order_line_idx, order_no: line.order_no, line_no: line.line_no }));
const withWos = (line) => (line.wos ?? []).length ? { ...line, _children: woRows(line), _attributes: { expanded: true } } : line;
const toGridRows = (list) => list.map(r => {
    if ((r._children ?? []).length === 1) {
        const { _children, ...head } = r;
        return withWos({ ...head, ..._children[0], is_line: false, _single: true });
    }
    return { ...r, _children: (r._children ?? []).map(withWos) };
});

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.progress.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = toGridRows(data.rows ?? []);
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}
// 체크 막기 ( 12-01 ) — 줄 = 출하 가능이 없으면 · 지시 행 = 늘 · 머리( 줄 여럿 ) = 출하 가능한 줄이 하나도 없으면
const canCheck = (r) => r.is_wo ? false : lineLike(r) ? r.ship_avail > 0 : (r._children ?? []).some(c => c.ship_avail > 0);
const markCheck = (r) => ({
    ...r,
    _attributes: { ...(r._attributes ?? {}), checkDisabled: !canCheck(r) },
    ...(r._children ? { _children: r._children.map(markCheck) } : {}),
});
const gridRows = computed(() => canShip.value ? rows.value.map(markCheck) : rows.value);

// 체크한 출하 줄 ( 머리 · 지시 행은 빼고 · 같은 줄 한 번 )
const shipChecked = ref([]);
function onSelect(sel) {
    const seen = new Set();
    shipChecked.value = (sel ?? []).filter(r => lineLike(r) && r.ship_avail > 0 && !seen.has(r.sales_order_line_idx) && seen.add(r.sales_order_line_idx));
}
// 선택 품목 출하 — 고객사가 하나일 때만 ( 한 출하 = 한 고객사 ) · 새 출하 창에 그 수주 줄을 담는다( ShipmentForm presetSoLines )
function openShip() {
    const list = shipChecked.value;
    if (!list.length) return;
    const partnersOf = [...new Set(list.map(r => r.partner_idx))];
    if (partnersOf.length > 1) {
        showFlash(`고객사가 다른 수주 품목은 한 출하에 담을 수 없습니다. ( ${[...new Set(list.map(r => r.partner_name))].join(', ')} ) 한 고객사만 고르세요.`, true);
        return;
    }
    modalStore.open(ShipmentForm, {
        modalTitle: `출하 등록 [ 선택 수주 품목 ${list.length}개 ]`,
        shipmentIdx: null,
        presetSoLines: { partner_idx: partnersOf[0], line_idxs: list.map(r => r.sales_order_line_idx) },
        canWrite: true,
        canDelete: false,
        onSaved: (text, warnings = []) => { showFlash(text, false, warnings); load(); },
    }, { size: 'xl', closeOnClickOutside: false });
}

function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// 줄 → 공정 상세 / 머리( 줄 여럿 ) → 펼침 · 접기
function onRowClick(row, columnName) {
    // 출하검사 칸 ( 12-03 ) → 그 출하검사 창 ( 조회만 )
    if (columnName === 'ship_insp' && lineLike(row) && row.ship_insp_line_idx) {
        modalStore.open(ShippingInspectionForm, { lineIdx: row.ship_insp_line_idx, readonly: true, modalTitle: `출하검사 [ ${row.order_no} - ${row.line_no} ]` }, { size: 'xl' });
        return;
    }
    if (lineLike(row) || row.is_wo) {
        modalStore.open(
            SalesProgressDetail,
            { lineIdx: row.sales_order_line_idx, shipInspOn: shipInspOn.value, modalTitle: `수주 진행 [ ${row.order_no} - ${row.line_no} ]` },
            { size: 'xl' }
        );
        return;
    }
    const grid = mainGrid.value?.gridInstance;
    if (grid && row.rowKey !== undefined) {
        grid.getRow(row.rowKey)?._attributes?.tree?.expanded ? grid.collapse(row.rowKey) : grid.expand(row.rowKey);
    }
}

// ---- 엑셀 : 줄 단위 ----
// 출하검사를 쓰지 않으면( 시스템 설정 ) 목록 · 엑셀에서 출하검사 칸을 뺀다 ( 11-27 )
const shipInspOn = ref(true);
const shownColumns       = computed(() => shipInspOn.value ? columns : columns.filter(c => c.name !== 'ship_insp'));
const shownExportColumns = computed(() => shipInspOn.value ? exportColumns : exportColumns.filter(c => c.name !== 'ship_insp_text'));

const exportColumns = [
    { header: '수주번호', name: 'order_no' },
    { header: '수주일', name: 'order_date' },
    { header: '고객사', name: 'partner_name' },
    { header: '프로젝트명', name: 'order_name' },
    { header: '품번', name: 'item_code' },
    { header: '품명', name: 'item_name' },
    { header: '규격', name: 'item_spec' },
    { header: '재질', name: 'item_material' },
    { header: '수량', name: 'qty' },
    { header: '단위', name: 'spec_unit' },
    { header: '납기', name: 'due_date' },
    { header: '작업지시', name: 'wo_label' },
    { header: '원자재 입고', name: 'mat_in_at' },
    { header: '원자재 출고', name: 'mat_out_at' },
    { header: '공정', name: 'op_text' },
    { header: '생산', name: 'produced_qty' },
    { header: '출하검사', name: 'ship_insp_text' },
    { header: '출하', name: 'shipped_qty' },
    { header: '출하 대기', name: 'pending_ship_qty' },
    { header: '출하일', name: 'shipped_at' },
    { header: '진행', name: 'stage_text' },
    { header: '납기 지연', name: 'late_text' },
];
async function exportRows() {
    const { data } = await window.axios.get(route('order.progress.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).flatMap(o => (o._children ?? []).map(l => ({
        ...l,
        order_no:       `${l.order_no}-${l.line_no}`,
        wo_label:       (l.wos ?? []).length ? l.wos.map(w => `${w.wo_no} ( ${fmtNum(w.wo_qty)} )`).join(', ') : l.wo_label,   // 지시가 여럿이면 지시별 수량
        op_text:        !l.op_total ? '' : l.op_state === 'DONE' ? `완료 ${l.op_done}/${l.op_total}` : `${l.op_current} ${l.op_state === 'RUN' ? '진행' : '대기'} ${l.op_done}/${l.op_total}`,
        ship_insp_text: l.ship_insp === 'NONE' ? '' : inspectLabel(l.ship_insp),
        stage_text:     progressLabel(l.stage),
        late_text:      l.late ? '지연' : '',
    })));
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('order.progress.formData'));
        partners.value = data.partners ?? [];
        shipInspOn.value = data.ship_insp_on !== false;
        canShip.value = data.can_ship === true;   // 선택 품목 출하 ( 12-01 · 출하관리 쓰기 )
    } catch (e) {
        partners.value = [];
    }
    ctxReady.value = true;
    // 첫 조회는 검색바가 보낸다
});
</script>
