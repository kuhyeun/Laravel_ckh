<!-- 공구 관리 ( 9003 · 11-30 ) / 설비관리 > 공구 관리 — 서버 Equip/ToolController
     - 공구 = 품목( 대분류 공구 ) · 수량으로만 관리( LOT 없음 ) · 품목관리에는 안 나온다
     - [공구 목록] 현재고( 창고 합 ) · 적정 재고 — 모자라면 빨갛게 · [부족만 보기]
         행 클릭 → 상세 창( ToolDetailModal — 정보 · [정보 수정] · 창고별 재고 · 최근 입출고 · [입고] [출고] ) / [+ 등록] → 정보 창( ToolForm ) / 체크 → [삭제] = 미사용
         [입고] 구매 외( 반납 · 기타 ) · [출고] 지급 · 폐기 · 기타 — 하나를 체크했으면 그 공구로 연다 ( ToolStockForm )
     - [입출고 이력] 구매 입고( 입고관리 ) · 입고 · 출고 — 기간 · 구분 · 검색어 / 체크 → [취소] ( 공구 입고 · 출고만 · 역분개 )
     - [구매요청] ( 11-30 ) 체크한 공구로 요청 창( ToolRequestForm ) → 구매관리 「공구 요청」 탭에서 발주 · 목록의 요청 중 · 입고 예정
       [구매요청 내역] 요청 한 건 + 공구( 트리 ) · 상태( 요청 → 일부 발주 → 발주 완료 → 입고 완료 / 반려 · 취소 · 완료 처리 ) · 체크 → [요청 취소]( 발주 전 · 본인 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 탭 -->
        <div class="flex items-center gap-1 border-b border-gray-200 mb-2 shrink-0">
            <button v-for="t in TABS" :key="t.key" type="button" class="px-4 py-2 text-sm border-b-2 -mb-px"
                :class="tab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="switchTab(t.key)">
                {{ t.label }}
                <span v-if="t.key === 'tools' && shortCount" class="ml-1 px-1.5 rounded-full bg-red-50 text-red-600 text-xs font-semibold">부족 {{ shortCount }}</span>
            </button>
        </div>

        <!-- ===== 공구 목록 ===== -->
        <template v-if="tab === 'tools'">
            <div class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openTool(null)">+ 등록</BaseButton>
                <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checkedTools.length || busy" @click="deleteChecked">삭제</BaseButton>
                <span v-if="canWrite" class="w-px h-5 bg-gray-200 mx-1"></span>
                <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="openStock('IN')">입고</BaseButton>
                <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="openStock('OUT')">출고</BaseButton>
                <span v-if="canWrite" class="w-px h-5 bg-gray-200 mx-1"></span>
                <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openRequest">구매요청</BaseButton>
            </div>

            <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
                <BaseSelect v-model="search.is_use" :options="USE_FILTER_OPTIONS" class="w-28" />
                <BaseSelect v-model="search.tool_group" :options="groupFilterOptions" class="w-36" />
                <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" v-model="search.short_only" true-value="1" false-value="" @change="loadTools" /> 부족만 보기
                </label>
                <BaseSelect v-model="search.search_field" :options="TOOL_FIELDS" class="w-32" />
                <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="loadTools" />
                <BaseButton variant="primary" :disabled="loading" @click="loadTools">조회</BaseButton>
                <BaseButton variant="secondary" @click="resetSearch">초기화</BaseButton>
            </div>

            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">공구 목록 · <span class="text-xs text-gray-400">{{ tools.length }} 건</span></span>
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="toolGrid" />
                        <ExcelExportButton :grid="toolGrid" layout="tool.list" :rows="toolExportRows" :columns="toolExportColumns" filename="공구목록" />
                    </div>
                </div>
                <div class="flex-1 min-h-0">
                    <DataGrid ref="toolGrid" :loading="loading" setting-key="tools" class="h-full" :data="tools" :columns="toolColumns"
                        :options="{ rowHeaders: 'checkbox' }" empty-text="등록된 공구가 없습니다." @row-click="openTool" @select="sel => checkedTools = sel" />
                </div>
            </div>
        </template>

        <!-- ===== 입출고 이력 ===== -->
        <template v-else-if="tab === 'history'">
            <div v-if="canWrite" class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton size="sm" variant="danger" :disabled="!checkedHist.length || busy" @click="cancelChecked">취소</BaseButton>
                <span class="text-xs text-gray-400 ml-1">공구 관리의 입고 · 출고만 취소할 수 있습니다. ( 구매 입고는 입고관리에서 )</span>
            </div>
            <SearchBar :model-value="hist" :date-bases="HIST_DATE_BASES" :fields="HIST_FIELDS" :loading="histLoading" :blank="histBlank" @search="loadHistFirst">
                <BaseSelect v-model="hist.kind" :options="KIND_OPTIONS" class="w-32" />
                <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" v-model="hist.with_canceled" true-value="1" false-value="" /> 취소 포함
                </label>
            </SearchBar>
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">입출고 이력 · <span class="text-xs text-gray-400">{{ histPaging.total.toLocaleString() }} 건</span></span>
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="histGrid" />
                        <ExcelExportButton :grid="histGrid" layout="tool.history" :rows="histExportRows" :columns="histColumns" filename="공구입출고이력" />
                    </div>
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="histGrid" :loading="histLoading" setting-key="history" class="flex-1" :data="histRows" :columns="histColumns"
                        :options="canWrite ? { rowHeaders: 'checkbox' } : {}" :pagination="histPaging" empty-text="조건에 맞는 입출고가 없습니다."
                        @select="sel => checkedHist = sel.filter(r => r.cancelable)" @page="onHistPage" @sort="onHistSort" />
                </div>
            </div>
        </template>

        <!-- ===== 구매요청 내역 ( 11-30 ) ===== -->
        <template v-else-if="tab === 'requests'">
            <div v-if="canWrite" class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton size="sm" variant="danger" :disabled="!checkedReq.length || busy" @click="cancelRequests">요청 취소</BaseButton>
                <span class="text-xs text-gray-400 ml-1">발주 전( 「요청」 상태 )인 내 요청만 취소할 수 있습니다.</span>
            </div>
            <SearchBar :model-value="req" :date-bases="REQ_DATE_BASES" :fields="REQ_FIELDS" :loading="reqLoading" :blank="reqBlank" @search="loadReqFirst">
                <BaseSelect v-model="req.status" :options="REQ_STATUS_OPTIONS" class="w-32" />
                <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" v-model="req.mine" true-value="1" false-value="" /> 내 요청만
                </label>
            </SearchBar>
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">구매요청 내역 · <span class="text-xs text-gray-400">{{ reqPaging.total.toLocaleString() }} 건</span></span>
                    <GridSettingButton :grid="reqGrid" />
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="reqGrid" :loading="reqLoading" setting-key="requests" class="flex-1" :data="reqRows" :columns="reqColumns"
                        :options="reqGridOptions" :pagination="reqPaging" empty-text="구매요청이 없습니다."
                        @select="sel => checkedReq = sel.filter(r => !r.is_line)" @page="onReqPage" @sort="onReqSort" />
                </div>
            </div>
        </template>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ToolForm from '@core/Components/Equip/ToolForm.vue';
import ToolDetailModal from '@core/Components/Equip/ToolDetailModal.vue';
import ToolStockForm from '@core/Components/Equip/ToolStockForm.vue';
import ToolRequestForm from '@core/Components/Equip/ToolRequestForm.vue';
import { ditto, pick, mergeSingleLine, escapeHtml } from '@core/Utils/gridTree';
import { itemLabel, fmtNum } from '@core/Utils/format';
import { requestStatusLabel, requestStatusColor, REQUEST_STATUSES } from '@core/Components/Purchase/purchaseCodes';
import { KIND_OPTIONS, KIND_CLASS } from '@core/Components/Equip/toolCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });

const modalStore = useModalStore();
const { showFlash } = useToast();

const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

const TABS = [{ key: 'tools', label: '공구 목록' }, { key: 'history', label: '입출고 이력' }, { key: 'requests', label: '구매요청 내역' }];
const tab  = ref('tools');
const busy = ref(false);
const num  = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);

// 선택지 ( 등록 · 입출고 창 )
const formData = ref({ equipments: [], warehouses: [], users: [], partners: [], in_reasons: {}, out_reasons: {}, me: null });
const { options: codeOptions } = useCommonCode(['TOOL_GROUP']);

// ===== 공구 목록 =====
const USE_FILTER_OPTIONS = [{ value: 'Y', label: '사용중' }, { value: 'N', label: '미사용' }, { value: '', label: '전체' }];
const TOOL_FIELDS = [{ value: '', label: '통합검색' }, { value: 'item_code', label: '공구코드' }, { value: 'item_name', label: '공구명' }, { value: 'spec', label: '규격' }, { value: 'location', label: '보관 위치' }];
const groupFilterOptions = computed(() => [{ value: '', label: '분류 전체' }, ...codeOptions('TOOL_GROUP')]);
const blankSearch = () => ({ is_use: 'Y', tool_group: '', short_only: '', search_field: '', keyword: '' });
const search = reactive(blankSearch());

const toolGrid     = ref(null);
const tools        = ref([]);
const loading      = ref(false);
const checkedTools = ref([]);
const shortCount   = computed(() => tools.value.filter(t => t.short && t.is_use === 'Y').length);

const toolColumns = [
    { header: '공구코드', name: 'item_code', width: 120, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '공구명', name: 'item_name', minWidth: 180, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '규격', name: 'spec', width: 130, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '분류', name: 'tool_group_name', width: 100, align: 'center', sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '현재고', name: 'stock_qty', width: 110, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => {
          const t = `${num(row.stock_qty)} ${escapeHtml(row.spec_unit ?? '')}`;
          return row.short ? `<span style="color:${COLORS.red600};font-weight:600">${t}</span>` : t;
      } },
    { header: '적정 재고', name: 'safety_stock', width: 100, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.safety_stock > 0 ? `${num(row.safety_stock)} ${escapeHtml(row.spec_unit ?? '')}` : '' },
    { header: '부족', name: 'lack_qty', width: 90, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.lack_qty > 0 ? `<span style="color:${COLORS.red600}">${num(row.lack_qty)}</span>` : '' },
    { header: '요청 중', name: 'pending_qty', width: 80, align: 'right', className: 'cursor-pointer',
      formatter: ({ value }) => value > 0 ? `<span style="color:${COLORS.amber700}">${num(value)}</span>` : '' },
    { header: '입고 예정', name: 'incoming_qty', width: 80, align: 'right', className: 'cursor-pointer',
      formatter: ({ value }) => value > 0 ? `<span style="color:${COLORS.blue700}">${num(value)}</span>` : '' },
    { header: '주 구매처', name: 'partner_name', width: 130, className: 'cursor-pointer', escapeHTML: true },
    { header: '주 사용 설비', name: 'equipment_name', width: 130, className: 'cursor-pointer', escapeHTML: true },
    { header: '보관 위치', name: 'location', width: 120, className: 'cursor-pointer', escapeHTML: true },
    { header: '구매 단가', name: 'std_buy_price', width: 100, align: 'right', className: 'cursor-pointer', formatter: ({ value }) => value ? num(value) : '' },
    { header: '비고', name: 'remark', minWidth: 160, className: 'cursor-pointer', escapeHTML: true },
    { header: '사용', name: 'is_use', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '사용' : `<span style="color:${COLORS.gray400}">미사용</span>` },
];
const toolExportColumns = [
    { header: '공구코드', name: 'item_code' }, { header: '공구명', name: 'item_name' }, { header: '규격', name: 'spec' }, { header: '분류', name: 'tool_group_name' },
    { header: '현재고', name: 'stock_qty' }, { header: '적정 재고', name: 'safety_stock' }, { header: '부족', name: 'lack_qty' }, { header: '단위', name: 'spec_unit' },
    { header: '요청 중', name: 'pending_qty' }, { header: '입고 예정', name: 'incoming_qty' }, { header: '주 구매처', name: 'partner_name' },
    { header: '주 사용 설비', name: 'equipment_name' }, { header: '보관 위치', name: 'location' }, { header: '구매 단가', name: 'std_buy_price' },
    { header: '비고', name: 'remark' }, { header: '사용', name: 'is_use_label' },
];
const toolExportRows = () => tools.value.map(t => ({ ...t, is_use_label: t.is_use === 'Y' ? '사용' : '미사용' }));

async function loadTools() {
    loading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== ''));
        const { data } = await window.axios.get(route('equip.tool.list'), { params });
        tools.value = data.rows ?? [];
        checkedTools.value = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '공구 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function resetSearch() {
    Object.assign(search, blankSearch());
    loadTools();
}

// 행 클릭 → 상세 창( 정보 보기 · [정보 수정] · 창고별 재고 · 입출고 · [입고] [출고] ) / [+ 등록] → 정보 창 → 등록하면 그 공구의 상세 창 ( 12-01 · 계측기와 같은 방식 )
function openTool(row) {
    if (row) { openDetail(row); return; }
    modalStore.open(ToolForm, {
        tool: null, equipments: formData.value.equipments, partners: formData.value.partners, canWrite: canWrite.value,
        onSaved: async (t) => {
            showFlash(`${t.item_code} 등록되었습니다.`);
            await loadTools();
            const r = tools.value.find(x => x.item_idx === t.item_idx);
            if (r) openDetail(r);
        },
        modalTitle: '공구 등록',
    }, { size: 'lg', closeOnClickOutside: false });
}
function openDetail(row) {
    modalStore.open(ToolDetailModal, {
        tool: row, opts: formData.value, canWrite: canWrite.value, onChange: () => { loadTools(); if (histMounted.value) loadHistory(); },
        modalTitle: `공구 [ ${row.item_code} · ${row.item_name} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

function openStock(mode) {
    const one = checkedTools.value.length === 1 ? checkedTools.value[0] : null;
    modalStore.open(ToolStockForm, {
        mode, tool: one, opts: formData.value,
        onSaved: (d) => {
            showFlash(`${d.txn_no} ${mode === 'OUT' ? '출고' : '입고'}되었습니다.${d.warnings?.length ? ' ⚠ ' + d.warnings.join(' / ') : ''}`);
            loadTools();
            if (histMounted.value) loadHistory();
        },
        modalTitle: mode === 'OUT' ? '공구 출고' : '공구 입고 ( 구매 외 )',
    }, { size: 'md', closeOnClickOutside: false });
}

async function deleteChecked() {
    const active = checkedTools.value.filter(t => t.is_use === 'Y');
    if (!active.length) { showFlash('선택한 공구는 이미 미사용입니다.', true); return; }
    const names = active.slice(0, 3).map(t => t.item_name).join(', ') + (active.length > 3 ? ` 외 ${active.length - 3}건` : '');
    const r = await showAlert('공구 삭제', `선택한 ${active.length}건( ${names} )을 미사용 처리합니다.\n입출고 이력은 그대로 남습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('equip.tool.del'), { item_idxs: active.map(t => t.item_idx) });
        showFlash(`${data.changed}건이 미사용 처리되었습니다.`);
        loadTools();
    } catch (e) {
        showFlash(e.response?.status === 403 ? '삭제 권한이 없습니다.' : '삭제에 실패했습니다.', true);
    } finally {
        busy.value = false;
    }
}

// ===== 구매요청 ( 11-30 ) =====
function openRequest() {
    modalStore.open(ToolRequestForm, {
        tools: checkedTools.value.filter(t => t.is_use === 'Y'), known: tools.value,
        onSaved: (d) => { showFlash(`${d.request_no} 구매요청을 올렸습니다.`); loadTools(); },
        modalTitle: '공구 구매요청',
    }, { size: 'xl', closeOnClickOutside: false });
}

const REQ_DATE_BASES = [{ value: 'request_date', label: '요청일' }];
const REQ_FIELDS = [{ value: 'request_no', label: '요청번호' }, { value: 'item', label: '공구' }, { value: 'reason', label: '사유' }];
const REQ_STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, { value: 'OPEN', label: '진행 중' }, ...REQUEST_STATUSES.map(s => ({ value: s.value, label: s.label }))];
const reqBlank = () => ({ status: '', mine: '' });
const req = reactive({ date_basis: 'request_date', from: '', to: '', keyword: '', search_field: '', ...reqBlank() });
const reqGrid    = ref(null);
const reqRows    = ref([]);
const reqLoading = ref(false);
const checkedReq = ref([]);
const reqPaging  = reactive({ page: 1, perPage: 50, total: 0 });
const reqSort    = reactive({ key: '', dir: '' });
const reqGridOptions = computed(() => ({ ...(canWrite.value ? { rowHeaders: 'checkbox' } : {}), treeColumnOptions: { name: 'request_no', useIcon: false, useCascadingCheckbox: false } }));
const rq = (r, v) => `${num(v)} ${escapeHtml(r.spec_unit ?? '')}`.trimEnd();
const reqColumns = [
    { header: '요청번호', name: 'request_no', width: 170, sortable: true,
      formatter: ({ row }) => row.is_line ? `<span style="color:${COLORS.gray400}">${escapeHtml(row.request_no)}</span>` : escapeHtml(row.request_no) },
    { header: '요청일', name: 'request_date', width: 100, align: 'center', sortable: true, formatter: ditto(r => r.request_date ?? '') },
    { header: '필요일', name: 'need_date', width: 100, align: 'center', sortable: true, formatter: ditto(r => r.need_date ?? '') },
    { header: '공구', name: 'item_summary', minWidth: 200, escapeHTML: true, formatter: pick(r => r.item_summary, r => itemLabel(r)) },
    { header: '규격', name: 'item_spec', width: 110, escapeHTML: true },
    { header: '요청 수량', name: 'qty', width: 100, align: 'right', formatter: pick(() => '', r => rq(r, r.qty)) },
    { header: '발주', name: 'ordered_qty', width: 90, align: 'right', formatter: pick(() => '', r => r.ordered_qty ? rq(r, r.ordered_qty) : '') },
    { header: '입고', name: 'received_qty', width: 90, align: 'right', formatter: pick(() => '', r => r.received_qty ? rq(r, r.received_qty) : '') },
    { header: '상태', name: 'status', width: 90, align: 'center', sortable: true,
      formatter: ({ row }) => row.is_line ? '' : `<span style="color:${requestStatusColor(row.status)};font-weight:600">${requestStatusLabel(row.status)}</span>` },
    { header: '요청자', name: 'requester', width: 90, align: 'center', formatter: ditto(r => escapeHtml(r.requester ?? '')) },
    { header: '사유', name: 'reason', minWidth: 140, formatter: ditto(r => escapeHtml(r.reason ?? '')) },
    { header: '발주번호', name: 'orders', width: 150, formatter: ({ row }) => row.is_line ? '' : escapeHtml((row.orders ?? []).map(o => o.order_no).join(', ')) },
    { header: '반려 사유', name: 'reject_reason', minWidth: 160,
      formatter: ({ row }) => row.is_line || row.status !== 'REJECTED' ? '' : `<span style="color:${COLORS.red600}">${escapeHtml(row.reject_reason ?? '')}</span> · ${escapeHtml(row.handled_by ?? '')}` },
];
function reqParams(extra = {}) {
    const p = { ...req, ...extra };
    if (reqSort.key) Object.assign(p, { sort: reqSort.key, dir: reqSort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function loadRequests() {
    reqLoading.value = true;
    try {
        const { data } = await window.axios.get(route('equip.tool.requests'), { params: reqParams({ page: reqPaging.page, perPage: reqPaging.perPage }) });
        reqRows.value     = mergeSingleLine(data.rows ?? [], { prefer: 'head', lockChildren: true });
        reqPaging.total   = data.total ?? 0;
        reqPaging.page    = data.page ?? 1;
        reqPaging.perPage = data.perPage ?? reqPaging.perPage;
        checkedReq.value  = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '구매요청 내역을 불러오지 못했습니다.', true);
    } finally {
        reqLoading.value = false;
    }
}
function loadReqFirst() { reqPaging.page = 1; loadRequests(); }
function onReqPage({ page: p, perPage }) { reqPaging.page = p; reqPaging.perPage = perPage; loadRequests(); }
function onReqSort({ key, dir }) { reqSort.key = key; reqSort.dir = dir; loadReqFirst(); }

async function cancelRequests() {
    const target = checkedReq.value.filter(r => r.status === 'REQUESTED');
    if (!target.length) { showFlash('취소할 수 있는 요청( 발주 전 「요청」 상태 )을 고르세요.', true); return; }
    const nos = target.slice(0, 3).map(r => r.request_no).join(', ') + (target.length > 3 ? ` 외 ${target.length - 3}건` : '');
    const r = await showAlert('구매요청 취소', `선택한 ${target.length}건( ${nos} )을 취소합니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        await window.axios.post(route('equip.tool.requestCancel'), { purchase_request_idxs: target.map(x => x.purchase_request_idx) });
        showFlash(`${target.length}건을 취소했습니다.`);
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ') : (e.response?.status === 403 ? '권한이 없습니다.' : '취소하지 못했습니다.'), true);
    } finally {
        busy.value = false;
        loadRequests();
    }
}

// ===== 입출고 이력 =====
const HIST_DATE_BASES = [{ value: 'occurred_at', label: '일시' }];
const HIST_FIELDS = [{ value: 'item_code', label: '공구코드' }, { value: 'item_name', label: '공구명' }, { value: 'txn_no', label: '전표번호' }, { value: 'remark', label: '비고' }];
const histBlank = () => ({ kind: '', with_canceled: '' });
const hist = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', search_field: '', ...histBlank() });
const histGrid    = ref(null);
const histRows    = ref([]);
const histLoading = ref(false);
const histMounted = ref(false);
const checkedHist = ref([]);
const histPaging  = reactive({ page: 1, perPage: 50, total: 0 });
const histSort    = reactive({ key: '', dir: '' });

const struck = (row, html) => row.canceled ? `<span style="color:${COLORS.gray400};text-decoration:line-through">${html}</span>` : html;
const histColumns = [
    { header: '일시', name: 'occurred_at', width: 130, align: 'center', sortable: true, formatter: ({ row }) => struck(row, row.occurred_at) },
    { header: '전표번호', name: 'txn_no', width: 130, sortable: true, formatter: ({ row }) => struck(row, escapeHtml(row.txn_no)) },
    { header: '구분', name: 'kind', width: 80, align: 'center', sortable: true,
      formatter: ({ row }) => row.canceled ? `<span style="color:${COLORS.gray400}">${row.kind_label} · 취소</span>` : `<span class="${KIND_CLASS[row.kind] ?? ''}" style="font-weight:600">${row.kind_label}</span>` },
    { header: '사유', name: 'reason_label', width: 70, align: 'center' },
    { header: '공구', name: 'item_code', minWidth: 240, sortable: true, formatter: ({ row }) => struck(row, `${escapeHtml(row.item_name)} [${escapeHtml(row.item_code)}]`) },
    { header: '규격', name: 'spec', width: 110, escapeHTML: true },
    { header: '수량', name: 'signed_qty', width: 100, align: 'right',
      formatter: ({ row }) => struck(row, `<span style="color:${row.signed_qty < 0 ? COLORS.red600 : COLORS.blue700}">${row.signed_qty > 0 ? '+' : ''}${num(row.signed_qty)}</span> ${escapeHtml(row.spec_unit ?? '')}`) },
    { header: '창고', name: 'warehouse_name', width: 110, escapeHTML: true },
    { header: '설비', name: 'equipment_name', width: 120, escapeHTML: true },
    { header: '작업자', name: 'worker_name', width: 90, align: 'center', escapeHTML: true },
    { header: '구매처', name: 'partner_name', width: 120, escapeHTML: true },
    { header: '비고', name: 'remark', minWidth: 140, escapeHTML: true },
    { header: '처리자', name: 'created_by', width: 90, align: 'center', escapeHTML: true },
];

function histParams(extra = {}) {
    const p = { ...hist, ...extra };
    if (histSort.key) Object.assign(p, { sort: histSort.key, dir: histSort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function loadHistory() {
    histLoading.value = true;
    try {
        const { data } = await window.axios.get(route('equip.tool.history'), { params: histParams({ page: histPaging.page, perPage: histPaging.perPage }) });
        histRows.value     = data.rows ?? [];
        histPaging.total   = data.total ?? 0;
        histPaging.page    = data.page ?? 1;
        histPaging.perPage = data.perPage ?? histPaging.perPage;
        checkedHist.value  = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '입출고 이력을 불러오지 못했습니다.', true);
    } finally {
        histLoading.value = false;
    }
}
function loadHistFirst() { histPaging.page = 1; histMounted.value = true; loadHistory(); }
function onHistPage({ page: p, perPage }) { histPaging.page = p; histPaging.perPage = perPage; loadHistory(); }
function onHistSort({ key, dir }) { histSort.key = key; histSort.dir = dir; loadHistFirst(); }
async function histExportRows() {
    const { data } = await window.axios.get(route('equip.tool.history'), { params: histParams({ export: 1 }) });
    return (data.rows ?? []).map(r => ({ ...r, kind: r.canceled ? `${r.kind_label} ( 취소 )` : r.kind_label, item_code: `${r.item_name} [${r.item_code}]`, signed_qty: `${r.signed_qty} ${r.spec_unit ?? ''}` }));
}

async function cancelChecked() {
    const target = checkedHist.value;
    if (!target.length) { showFlash('취소할 수 있는 입출고( 공구 입고 · 출고 )를 고르세요.', true); return; }
    const nos = target.slice(0, 3).map(r => r.txn_no).join(', ') + (target.length > 3 ? ` 외 ${target.length - 3}건` : '');
    const r = await showAlert('입출고 취소', `선택한 ${target.length}건( ${nos} )을 취소합니다.\n재고가 그만큼 되돌아갑니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('equip.tool.cancel'), { stock_txn_idxs: [...new Set(target.map(r => r.stock_txn_idx))] });
        showFlash(`${data.canceled.length}건을 취소했습니다.`);
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : (e.response?.status === 403 ? '권한이 없습니다.' : '취소하지 못했습니다.'), true);
    } finally {
        busy.value = false;
        loadHistory();
        loadTools();
    }
}

// 탭 : 이력은 처음 열 때 SearchBar 가 기본 기간을 채워 조회 · 다시 열면 그 조건으로 다시 읽기
function switchTab(key) {
    tab.value = key;   // 이력 · 요청 탭은 검색바가 다시 그려지며 지금 조건으로 조회 ( SearchBar autoSearch )
    if (key === 'tools') loadTools();
}

onMounted(async () => {
    loadTools();
    try {
        const { data } = await window.axios.get(route('equip.tool.formData'));
        formData.value = data;
    } catch (e) {
        showFlash('선택지를 불러오지 못했습니다.', true);
    }
});
</script>
