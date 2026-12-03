<!-- 출하관리 「생산완료 품목」 탭 ( 11-27 ) — 생산 입고된 제품 LOT 1개 = 1행 ( 현품표 목록과 같은 기준 · shipment.manage.doneLots )
     - 칸 : 생산 입고 일시 · LOT · 지시 번호 · 품목 · 규격 · 입고 수량 · 지금 재고 · 출하 가능( 사용 창고 재고 − 출하대기 지정 ) · 수주 · 고객사
     - 기본 거르기 = 재고 있음 · 출하 가능이 0 인 줄은 체크해도 고른 것에 넣지 않는다 ( 흐리게 )
     - 체크 → select( 출하 가능한 행 ) — 부모가 [선택 품목 출하 ( N )] 를 그린다 / 다시 읽으면 체크는 풀린다 -->
<template>
    <div class="flex flex-col flex-1 min-h-0">
        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" :url-keyword="false" @search="load">
            <BaseSelect v-model="search.stock" :options="STOCK_OPTIONS" class="w-28" />
        </SearchBar>

        <div class="flex-1 min-w-0 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">생산완료 품목 · <span class="text-xs text-gray-400">{{ rows.length.toLocaleString() }} LOT</span>
                    <span class="ml-2 text-xs font-normal text-gray-400">체크한 LOT 을 [선택 품목 출하] 로 출하 등록 창에 담습니다 · 출하 가능이 0 인 LOT 은 담지 않습니다</span>
                </span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :rows="rows" :columns="columns" :grid="grid" filename="생산완료품목" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="doneLots" class="flex-1" :data="rows" :columns="columns" :options="{ rowHeaders: 'checkbox' }"
                    empty-text="조건에 맞는 생산완료 LOT 이 없습니다." @select="onSelect" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtQty } from '@core/Utils/format';
import { COLORS } from '@core/Utils/colors';

const emit = defineEmits(['select']);
const { showFlash } = useToast();

const DATE_BASES    = [{ value: 'in', label: '생산 입고 일시' }];
const SEARCH_FIELDS = [{ value: 'lot_no', label: 'LOT' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'wo_no', label: '지시 번호' }];
const STOCK_OPTIONS = [{ value: '', label: '재고 전체' }, { value: 'Y', label: '재고 있음' }, { value: 'N', label: '재고 없음' }];
const blankFilters  = () => ({ stock: 'Y' });
const search = reactive({ date_basis: 'in', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });

const esc  = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const dim  = (row, html) => Number(row.avail_qty) > 0 ? html : `<span style="color:${COLORS.gray400}">${html}</span>`;
const columns = [
    { header: '생산 입고 일시', name: 'in_at', width: 140, align: 'center', sortable: true, formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: 'LOT', name: 'lot_no', width: 180, sortable: true, formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: '지시 번호', name: 'wo_no', width: 150, formatter: ({ row, value }) => dim(row, esc(value ?? '-')) },
    { header: '품목', name: 'item_code', minWidth: 180, sortable: true, formatter: ({ row }) => dim(row, `${esc(row.item_code)} <span style="color:${COLORS.gray500}">${esc(row.item_name)}</span>`) },
    { header: '규격', name: 'item_spec', width: 140, formatter: ({ row, value }) => dim(row, esc(value ?? '-')) },
    { header: '입고 수량', name: 'in_qty', width: 95, align: 'right', formatter: ({ row, value }) => dim(row, fmtQty(value, row.spec_unit)) },
    { header: '지금 재고', name: 'stock_qty', width: 95, align: 'right', formatter: ({ row, value }) => dim(row, fmtQty(value, row.spec_unit)) },
    { header: '출하 가능', name: 'avail_qty', width: 95, align: 'right', sortable: true,
      formatter: ({ row, value }) => Number(value) > 0 ? `<b style="color:${COLORS.blue700}">${fmtQty(value, row.spec_unit)}</b>` : `<span style="color:${COLORS.gray400}">없음</span>` },
    { header: '수주', name: 'order_no', width: 150, formatter: ({ row, value }) => dim(row, esc(value ?? '-')) },
    { header: '고객사', name: 'partner_name', width: 150, formatter: ({ row, value }) => dim(row, esc(value ?? '-')) },
];

const grid    = ref(null);
const rows    = ref([]);
const loading = ref(false);

function onSelect(sel) {
    emit('select', sel.filter(r => Number(r.avail_qty) > 0));
}

async function load() {
    loading.value = true;
    try {
        const p = { ...search };
        delete p.date_basis;
        const { data } = await window.axios.get(route('shipment.manage.doneLots'), {
            params: { ...Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined)), _t: Date.now() },
        });
        rows.value = data.rows ?? [];
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}

defineExpose({ load });   // 첫 조회는 SearchBar( autoSearch )
</script>
