<!-- 성적서 관리 ( 12-01 · Document/CertManage ) — 서버 Document/CertController ( DATA 관리 메뉴 — 도면 · CAD · NC 와 같은 Document ) · 새 테이블 없이 첨부 파일을 모아 본다
     - [수주] 왼쪽 수주 목록( 성적서 수 ) · 오른쪽 고른 수주의 성적서 — 수주 창 첨부 탭과 같은 파일( ref_type sales_order · 구분 성적서만 · 여기서 올리면 성적서 )
     - [LOT]  수입 · 공정 · 출하 검사 창에서 올린 파일 — LOT 별로 찾는다( 출하 · 공정은 LOT 이 여럿일 수 있음 ) · 조회 · 받기만( 올리기 · 지우기는 각 검사 창 )
     - 권한 : 보기 · 받기 = 읽기 / [수주] 올리기 = 쓰기 / 지우기 = 쓰기 ( 서버 — 수주 첨부와 같은 규칙 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-1 border-b border-gray-200 mb-2 shrink-0">
            <button v-for="t in TABS" :key="t.key" type="button" class="px-4 py-2 text-sm border-b-2 -mb-px"
                :class="tab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="tab = t.key">
                {{ t.label }}
            </button>
        </div>

        <!-- [수주] -->
        <template v-if="tab === 'ORDER'">
            <SearchBar :model-value="os" :date-bases="[{ value: 'order_date', label: '수주일' }]" :fields="ORDER_FIELDS" :loading="oLoading" :blank="oBlank" :url-keyword="false" @search="oFirst">
                <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" v-model="os.certs_only" true-value="1" false-value="" /> 성적서 있는 것만
                </label>
            </SearchBar>
            <div class="flex-1 min-h-0 flex gap-3">
                <div class="w-[46%] min-w-[420px] shrink-0 flex flex-col border border-gray-200 overflow-hidden">
                    <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                        <span class="text-sm font-semibold text-gray-600">수주 · <span class="text-xs text-gray-400">{{ oPaging.total.toLocaleString() }} 건</span></span>
                        <GridSettingButton :grid="oGrid" />
                    </div>
                    <div class="flex-1 min-h-0 flex flex-col">
                        <DataGrid ref="oGrid" :loading="oLoading" setting-key="orders" class="flex-1" :data="oRows" :columns="ORDER_COLS" :options="{}"
                            :pagination="oPaging" active-field="sales_order_idx" :active-key="picked?.sales_order_idx ?? null"
                            empty-text="조건에 맞는 수주가 없습니다." @row-click="r => picked = r" @page="oPage" @sort="oSortBy" />
                    </div>
                </div>
                <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                    <div v-if="!picked" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 수주를 고르세요.</div>
                    <template v-else>
                        <div class="shrink-0 px-3 py-2 border-b bg-gray-50/70">
                            <p class="text-sm font-semibold text-gray-700">{{ picked.order_no }} <span class="font-normal text-gray-500">· {{ picked.partner_name }}</span></p>
                            <p class="text-xs text-gray-500">{{ [picked.order_date, picked.order_name, picked.customer_po_no ? `고객 PO ${picked.customer_po_no}` : ''].filter(Boolean).join(' · ') }}</p>
                        </div>
                        <div class="flex-1 min-h-0 overflow-y-auto p-3">
                            <AttachFiles :key="picked.sales_order_idx" ref-type="sales_order" :ref-id="picked.sales_order_idx" category="CERT" fixed-category only-category
                                :readonly="!canWrite" @change="onFiles" />
                            <p class="mt-2 text-xs text-gray-400">수주 창의 첨부 탭과 같은 파일입니다 — 여기서 올린 성적서는 수주에서도 보입니다.</p>
                        </div>
                    </template>
                </div>
            </div>
        </template>

        <!-- [LOT] -->
        <template v-else>
            <SearchBar :model-value="ls" :date-bases="[{ value: 'created_at', label: '올린 날' }]" :fields="LOT_FIELDS" :loading="lLoading" :blank="lBlank" :url-keyword="false" @search="lFirst">
                <BaseSelect v-model="ls.insp_type" :options="INSP_OPTIONS" class="w-28" />
                <BaseSelect v-model="ls.category" :options="categoryFilter" class="w-28" />
            </SearchBar>
            <!-- 왼쪽 LOT 목록 · 오른쪽 고른 LOT 의 성적서 ( 12-02 · 수주 탭과 같은 모양 ) -->
            <div class="flex-1 min-h-0 flex gap-3">
                <div class="w-[46%] min-w-[420px] shrink-0 flex flex-col border border-gray-200 overflow-hidden">
                    <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                        <span class="text-sm font-semibold text-gray-600">LOT · <span class="text-xs text-gray-400">{{ lPaging.total.toLocaleString() }} 건</span></span>
                        <div class="flex items-center gap-1.5">
                            <GridSettingButton :grid="lGrid" />
                            <ExcelExportButton layout="cert.lots" :rows="lExport" :columns="FILE_COLS" filename="검사 성적서" />
                        </div>
                    </div>
                    <div class="flex-1 min-h-0 flex flex-col">
                        <DataGrid ref="lGrid" :loading="lLoading" setting-key="lotGroups" class="flex-1" :data="lRows" :columns="LOT_COLS" :options="{}"
                            :pagination="lPaging" active-field="lot_no" :active-key="lotPicked?.lot_no ?? null"
                            empty-text="조건에 맞는 성적서가 없습니다." @row-click="pickLot" @page="lPage" />
                    </div>
                </div>
                <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                    <div v-if="!lotPicked" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 LOT 을 고르세요.</div>
                    <template v-else>
                        <div class="shrink-0 px-3 py-2 border-b bg-gray-50/70">
                            <p class="text-sm font-semibold text-gray-700">{{ lotPicked.lot_no }} <span class="font-normal text-gray-500">· {{ itemLabel(lotPicked) }}</span></p>
                            <p class="text-xs text-gray-500">{{ [lotPicked.item_spec, lotPicked.partner_text].filter(Boolean).join(' · ') }}</p>
                        </div>
                        <div class="flex-1 min-h-0 overflow-y-auto p-3">
                            <p v-if="filesLoading" class="py-6 text-center text-xs text-gray-400">불러오는 중…</p>
                            <p v-else-if="!lotFiles.length" class="py-6 text-center text-xs text-gray-400">성적서가 없습니다.</p>
                            <table v-else class="w-full table-fixed text-xs">
                                <colgroup><col class="w-12"><col class="w-44"><col><col class="w-14"><col class="w-52"></colgroup>
                                <thead><tr class="border-b text-gray-500">
                                    <th class="py-1.5 px-2 text-left font-medium">검사</th>
                                    <th class="py-1.5 px-2 text-left font-medium">관련 번호</th>
                                    <th class="py-1.5 px-2 text-left font-medium">파일</th>
                                    <th class="py-1.5 px-2 text-left font-medium">구분</th>
                                    <th class="py-1.5 px-2 text-left font-medium">올린 사람 · 시각</th>
                                </tr></thead>
                                <tbody>
                                    <tr v-for="f in lotFiles" :key="f.attachment_idx" class="border-b last:border-b-0 hover:bg-gray-50">
                                        <td class="py-1.5 px-2">{{ INSP_LABEL[f.insp_type] ?? f.insp_type }}</td>
                                        <td class="py-1.5 px-2 truncate" :title="[f.ref_no, f.partner_name].filter(Boolean).join(' · ')">{{ f.ref_no }}<span v-if="f.partner_name" class="text-gray-400"> · {{ f.partner_name }}</span></td>
                                        <td class="py-1.5 px-2 break-all"><a :href="route('document.cert.download', f.attachment_idx)" class="text-blue-700 hover:underline">{{ f.file_name }}</a> <span class="text-gray-400">{{ sizeText(f.file_size) }}</span></td>
                                        <td class="py-1.5 px-2 text-gray-600">{{ nameOf('ATTACH_TYPE', f.category_code) }}</td>
                                        <td class="py-1.5 px-2 text-gray-500 truncate">{{ f.created_by }} · {{ f.created_at }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <p class="mt-2 text-xs text-gray-400">올리기 · 지우기는 각 검사 창( 수입 · 공정 · 출하 )에서 합니다.</p>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { useToast } from '@core/Composables/useToast';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { COLORS } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';
import { itemLabel } from '@core/Utils/format';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();
const page     = usePage();
const canWrite = computed(() => (page.props.permissions?.[page.props.menuCode] ?? {}).can_write === true);

const TABS = [{ key: 'ORDER', label: '수주' }, { key: 'LOT', label: 'LOT' }];
const tab  = ref('ORDER');
const esc  = (v) => escapeHtml(v ?? '');
const errText = (e, fallback) => e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : (e.response?.status === 403 ? '권한이 없습니다.' : fallback);
const clean = (o) => Object.fromEntries(Object.entries(o).filter(([, v]) => v !== '' && v !== null && v !== undefined));

// ---- [수주] ----
const ORDER_FIELDS = [{ value: 'order_no', label: '수주번호' }, { value: 'partner_name', label: '고객사' }, { value: 'order_name', label: '수주명' }, { value: 'customer_po_no', label: '고객 PO' }];
const oBlank = () => ({ certs_only: '' });
const os = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', search_field: '', ...oBlank() });
const ORDER_COLS = [
    { header: '수주번호', name: 'order_no', width: 140, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '수주일', name: 'order_date', width: 96, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '고객사', name: 'partner_name', minWidth: 120, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '수주명', name: 'order_name', minWidth: 120, className: 'cursor-pointer', escapeHTML: true },
    { header: '성적서', name: 'cert_count', width: 64, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `<b style="color:${COLORS.blue700}">${value}</b>` : `<span style="color:${COLORS.gray400}">0</span>` },
];
const oGrid    = ref(null);
const oRows    = ref([]);
const oLoading = ref(false);
const oPaging  = reactive({ page: 1, perPage: 50, total: 0 });
const oSort    = reactive({ key: '', dir: '' });
const picked   = ref(null);

async function oLoad() {
    oLoading.value = true;
    try {
        const params = clean({ ...os, page: oPaging.page, perPage: oPaging.perPage, ...(oSort.key ? { sort: oSort.key, dir: oSort.dir } : {}) });
        const { data } = await window.axios.get(route('document.cert.orders'), { params });
        oRows.value = data.rows ?? [];
        Object.assign(oPaging, { total: data.total ?? 0, page: data.page ?? 1, perPage: data.perPage ?? oPaging.perPage });
        if (picked.value) picked.value = oRows.value.find(r => r.sales_order_idx === picked.value.sales_order_idx) ?? picked.value;
    } catch (e) {
        showFlash(errText(e, '수주를 불러오지 못했습니다.'), true);
    } finally {
        oLoading.value = false;
    }
}
function oFirst() { oPaging.page = 1; oLoad(); }
function oPage({ page: p, perPage }) { oPaging.page = p; oPaging.perPage = perPage; oLoad(); }
function oSortBy({ key, dir }) { oSort.key = key; oSort.dir = dir; oFirst(); }
// 올리거나 지우면 목록의 성적서 수만 바로
function onFiles(n) {
    const r = oRows.value.find(x => x.sales_order_idx === picked.value?.sales_order_idx);
    if (r && r.cert_count !== n) { r.cert_count = n; oRows.value = [...oRows.value]; }
}

// ---- [LOT] ----
const INSP_LABEL   = { INCOMING: '수입', PROCESS: '공정', SHIPPING: '출하' };
const INSP_OPTIONS = [{ value: '', label: '검사 전체' }, { value: 'INCOMING', label: '수입검사' }, { value: 'PROCESS', label: '공정검사' }, { value: 'SHIPPING', label: '출하검사' }];
const LOT_FIELDS   = [{ value: 'lot_no', label: 'LOT' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'ref_no', label: '관련 번호' }, { value: 'file_name', label: '파일' }];
const { options: codeOptions, nameOf } = useCommonCode(['ATTACH_TYPE']);
const categoryFilter = computed(() => [{ value: '', label: '구분 전체' }, ...codeOptions('ATTACH_TYPE')]);
const lBlank = () => ({ insp_type: '', category: 'CERT' });
const ls = reactive({ date_basis: 'created_at', from: '', to: '', keyword: '', search_field: '', ...lBlank() });
const sizeText = (n) => n >= 1048576 ? `${(n / 1048576).toFixed(1)}MB` : n >= 1024 ? `${Math.round(n / 1024)}KB` : `${n}B`;
// 왼쪽 LOT 목록 ( 12-02 )
const LOT_COLS = [
    { header: 'LOT', name: 'lot_no', width: 190, className: 'cursor-pointer', escapeHTML: true },
    { header: '품목', name: 'item_code', minWidth: 140, className: 'cursor-pointer', formatter: ({ row }) => esc(itemLabel(row)) },
    { header: '검사', name: 'insp', width: 90, align: 'center', className: 'cursor-pointer', formatter: ({ row }) => (row.insp ?? []).map(t => INSP_LABEL[t] ?? t).join(' · ') },
    { header: '성적서', name: 'file_count', width: 60, align: 'right', className: 'cursor-pointer', formatter: ({ value }) => `<b style="color:${COLORS.blue700}">${value}</b>` },
    { header: '마지막 올림', name: 'last_at', width: 96, align: 'center', className: 'cursor-pointer', formatter: ({ value }) => value ? value.slice(0, 10) : '' },
];
// 엑셀 = 파일 줄 그대로
const FILE_COLS = [
    { header: '올린 날', name: 'created_at', width: 124, align: 'center' },
    { header: '검사', name: 'insp_type', width: 56, align: 'center', formatter: ({ value }) => INSP_LABEL[value] ?? value },
    // LOT 이 여럿이면 한 줄로 「첫 LOT 외 n」 · 마우스를 올리면 전부 ( 12-01 · 줄 높이가 늘어 다른 목록과 달라 보였다 )
    { header: 'LOT', name: 'lot_text', width: 220,
      formatter: ({ row }) => !row.lots.length ? `<span style="color:${COLORS.gray400}">—</span>`
          : `<span title="${esc(row.lots.join('\n'))}">${esc(row.lots[0])}${row.lots.length > 1 ? ` <span style="color:${COLORS.gray500}">외 ${row.lots.length - 1}</span>` : ''}</span>` },
    { header: '품목', name: 'item_code', minWidth: 150, formatter: ({ row }) => esc(itemLabel(row)) },
    { header: '규격', name: 'item_spec', width: 90, escapeHTML: true },
    { header: '관련 번호', name: 'ref_no', width: 200, escapeHTML: true },
    { header: '거래처', name: 'partner_name', width: 110, escapeHTML: true },
    { header: '파일', name: 'file_name', minWidth: 160,
      formatter: ({ row }) => `<a href="${route('document.cert.download', row.attachment_idx)}" title="${esc(row.file_name)}" style="color:${COLORS.blue700}" class="hover:underline">${esc(row.file_name)}</a> <span style="color:${COLORS.gray400}">${sizeText(row.file_size)}</span>` },
    { header: '구분', name: 'category_code', width: 70, align: 'center', formatter: ({ value }) => esc(nameOf('ATTACH_TYPE', value)) },
    { header: '올린 사람', name: 'created_by', width: 86, align: 'center', escapeHTML: true },
];
const lGrid    = ref(null);
const lRows    = ref([]);
const lLoading = ref(false);
const lPaging  = reactive({ page: 1, perPage: 50, total: 0 });

const lParams = (extra = {}) => clean({ ...ls, ...extra });
// 고른 LOT · 그 LOT 의 파일 ( 같은 조건으로 )
const lotPicked    = ref(null);
const lotFiles     = ref([]);
const filesLoading = ref(false);
async function pickLot(row) {
    lotPicked.value = row;
    filesLoading.value = true;
    try {
        lotFiles.value = (await window.axios.get(route('document.cert.lots'), { params: lParams({ lot_no: row.lot_no }) })).data.rows ?? [];
    } catch (e) {
        lotFiles.value = [];
        showFlash(errText(e, '성적서를 불러오지 못했습니다.'), true);
    } finally {
        filesLoading.value = false;
    }
}
async function lLoad() {
    lLoading.value = true;
    try {
        const { data } = await window.axios.get(route('document.cert.lotGroups'), { params: lParams({ page: lPaging.page, perPage: lPaging.perPage }) });
        lRows.value = data.rows ?? [];
        Object.assign(lPaging, { total: data.total ?? 0, page: data.page ?? 1, perPage: data.perPage ?? lPaging.perPage });
        // 고른 LOT 이 새 목록에 있으면 파일도 다시 · 없으면 비움
        const keep = lotPicked.value && lRows.value.find(r => r.lot_no === lotPicked.value.lot_no);
        if (keep) pickLot(keep); else { lotPicked.value = null; lotFiles.value = []; }
    } catch (e) {
        showFlash(errText(e, '성적서를 불러오지 못했습니다.'), true);
    } finally {
        lLoading.value = false;
    }
}
function lFirst() { lPaging.page = 1; lLoad(); }
function lPage({ page: p, perPage }) { lPaging.page = p; lPaging.perPage = perPage; lLoad(); }
async function lExport() {
    const { data } = await window.axios.get(route('document.cert.lots'), { params: lParams({ export: 1 }) });
    return (data.rows ?? []).map(r => ({ ...r, insp_type: INSP_LABEL[r.insp_type] ?? r.insp_type, item_code: itemLabel(r), category_code: nameOf('ATTACH_TYPE', r.category_code) }));
}
</script>
