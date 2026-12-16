<!-- 기타출고 창 ( 12-16 ) — 출고관리 · 제품출고 [기타출고] 탭의 [+ 기타출고]
     품목 고르기 → 그 품목의 LOT × 창고 재고에서 낼 LOT 마다 수량( 여러 LOT 한 번에 ) → 출고일시 · 사유( 공통 ) → [출고]
     - LOT 마다 전표 하나 ( miscSaveMany — 한 줄이라도 실패하면 전부 되돌림 ) · 사유 필수 · 취소 · 일시 수정은 이 탭의 이력에서
     - 품목을 고르기 전에도 빈 표 · 아래 칸까지 모두 보인다 ( 고를 때 창이 움직이지 않게 · 표 높이 고정 )
     - 권한 = 자재 : 출고관리 쓰기 · 제품 : 제품출고 쓰기 ( 서버 라우트 ) · 품목 구분도 서버 라우트가 정한다 -->
<template>
    <div class="mt-3 text-sm flex flex-col gap-3">
        <FormField label="품목" required>
            <ItemPicker v-model="itemIdx" :remote="{ types: [isProduct ? 'PRODUCT' : 'MATERIAL'] }" class="w-full" placeholder="출고할 품목 선택" @select="onItem" />
        </FormField>

        <div class="border border-gray-200 rounded overflow-hidden">
            <div class="flex items-center gap-2 px-2.5 py-1.5 bg-gray-50 border-b border-gray-200">
                <span class="text-xs font-semibold text-gray-600">LOT 재고 <span class="font-normal text-gray-400"><template v-if="itemIdx">· {{ shown.length }}건 · </template>출고할 LOT 에 수량을 넣으세요</span></span>
                <div class="flex-1"></div>
                <KeywordField v-model="filter" v-model:field="filterField" :fields="LOT_FIELDS" size="sm" select-class="w-28 shrink-0" input-class="w-44" />
            </div>
            <LineTable :columns="columns" :empty="!shown.length" :empty-text="emptyText" min-width="min-w-[700px]" class="!border-0 !rounded-none h-[240px]">
                <tr v-for="b in shown" :key="b.stock_balance_idx" class="align-middle" :class="num(b.fill) > 0 ? 'bg-blue-50/60' : ''">
                    <td class="px-2 py-1 truncate" :title="b.lot_no">{{ b.lot_no || '( LOT 없음 )' }}</td>
                    <td class="px-2 py-1 truncate" :title="b.warehouse_name">{{ b.warehouse_name }}</td>
                    <td v-if="!isProduct" class="px-2 py-1 truncate" :title="b.external_lot_no">{{ b.external_lot_no || '-' }}</td>
                    <td class="px-2 py-1 text-center text-gray-500">{{ b.in_at || '-' }}</td>
                    <td class="px-2 py-1 text-right">{{ qtyText(b.qty, item?.spec_unit) }}</td>
                    <td class="px-1.5 py-1">
                        <div class="flex items-center gap-1">
                            <BaseInput v-model="b.fill" type="number" min="0" size="md" class="flex-1 min-w-0 text-right" :class="over(b) ? '!border-red-400 !text-red-600' : ''" :title="over(b) ? '재고보다 많습니다' : ''" />
                            <button type="button" class="shrink-0 text-[11px] text-blue-600 hover:underline" title="이 LOT 의 재고 전부" @click="b.fill = String(b.qty)">전량</button>
                        </div>
                    </td>
                </tr>
            </LineTable>
            <div class="px-2.5 py-1.5 border-t border-gray-200 bg-gray-50 text-right text-xs text-gray-500">
                <span v-if="overCount" class="mr-2 text-red-600">재고보다 많은 LOT {{ overCount }}개</span>
                이번 출고 <b class="text-gray-800">{{ fills.length }}</b> LOT · 합계 <b class="text-gray-800">{{ qtyText(total, item?.spec_unit) }}</b>
            </div>
        </div>

        <div class="flex items-start gap-4">
            <FormField label="출고일시" required :error="errors.occurred_at" class="w-52 shrink-0">
                <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-full" />
            </FormField>
            <FormField label="사유" required :error="errors.remark" class="flex-1 min-w-0">
                <BaseInput v-model="form.remark" class="w-full" maxlength="200" :placeholder="isProduct ? '예: 고객 샘플 · 파손 폐기' : '예: 현장 보충 · 시험 사용 · 파손 폐기'" />
            </FormField>
        </div>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="saving || loading || !fills.length || overCount > 0" @click="save">{{ saving ? '처리 중…' : fills.length > 1 ? `출고 ( ${fills.length} )` : '출고' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { qtyText, STOCK_ROUTES } from '@core/Components/Stock/stockCodes';
import { matchKeyword } from '@core/Utils/keyword';

const props = defineProps({
    scope:  { type: String,   default: 'material' },   // material | product
    onDone: { type: Function, default: null },         // ( 전표 번호들, 경고 )
});
const emit = defineEmits(['close']);
const R         = STOCK_ROUTES[props.scope];
const isProduct = props.scope === 'product';

const { errors, clear: clearErrors, handle } = useFormErrors(['occurred_at', 'remark']);
const itemIdx  = ref('');
const item     = ref(null);
const balances = ref([]);   // LOT × 창고 재고 · fill = 이번 출고 수량
const loading  = ref(false);
const saving   = ref(false);
const form     = reactive({ occurred_at: '', remark: '' });

const filter      = ref('');
const filterField = ref('');
const LOT_FIELDS  = [{ value: 'lot_no', label: 'LOT' }, ...(isProduct ? [] : [{ value: 'external_lot_no', label: '공급처 LOT' }])];
const shown = computed(() => balances.value.filter(b => matchKeyword(b, filter.value, filterField.value, { lot_no: x => x.lot_no, external_lot_no: x => x.external_lot_no })));
const emptyText = computed(() => !itemIdx.value ? '품목을 고르면 재고가 남아있는 LOT만 조회됩니다.' : loading.value ? '불러오는 중…' : balances.value.length ? '찾는 LOT가 없습니다.' : '재고가 있는 LOT가 없습니다.');
// 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다 · 공급처 LOT 는 자재만
const columns = [
    { key: 'lot',       label: 'LOT',        align: 'left' },
    { key: 'warehouse', label: '창고',       width: 'w-32', align: 'left' },
    { key: 'external',  label: '공급처 LOT', width: 'w-32', align: 'left', show: !isProduct },
    { key: 'inAt',      label: '입고일',     width: 'w-24' },
    { key: 'qty',       label: '재고',       width: 'w-28', align: 'right' },
    { key: 'fill',      label: '출고 수량',  width: 'w-40', align: 'right' },
];

const num  = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v)) ? 0 : Number(v));
const over = (b) => num(b.fill) > Number(b.qty) + 1e-6;
const fills     = computed(() => balances.value.filter(b => num(b.fill) > 0));   // 찾기로 가려진 줄도 넣은 수량은 나간다 ( 아래 합계에 보인다 )
const overCount = computed(() => fills.value.filter(over).length);
const total     = computed(() => Math.round(fills.value.reduce((s, b) => s + num(b.fill), 0) * 1e6) / 1e6);

function onItem(it) {
    itemIdx.value = it?.item_idx ?? '';   // select 가 v-model 보다 먼저 온다
    item.value = it;
    filter.value = '';
    balances.value = [];
    clearErrors();
    if (it) loadLots(it.item_idx);
}
async function loadLots(idx, keep = {}) {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route(R.miscItemLots), { params: { item_idx: idx, _t: Date.now() } });
        if (idx !== itemIdx.value) return;   // 그 사이 다른 품목을 골랐다
        balances.value = (data.balances ?? []).filter(b => Number(b.qty) > 0).map(b => ({ ...b, fill: keep[b.stock_balance_idx] ?? '' }));
        if (!form.occurred_at) form.occurred_at = data.now;
    } catch (e) {
        handle(e, 'LOT 재고를 불러오지 못했습니다.', '출고 권한이 없습니다.');
    } finally {
        if (idx === itemIdx.value) loading.value = false;
    }
}

async function save() {
    saving.value = true; clearErrors();
    const lines = fills.value.map(b => ({ stock_balance_idx: b.stock_balance_idx, qty: b.fill }));
    try {
        const { data } = await window.axios.post(route(R.miscSaveMany), { lines, occurred_at: form.occurred_at, remark: form.remark || null });
        props.onDone?.(data.txn_nos ?? [], data.warnings ?? []);
        emit('close');
    } catch (e) {
        // 줄 오류( lines.N.qty — 그 사이 재고가 줄었다 등 ) : 어느 LOT 인지 붙여 알리고 재고를 새로 읽는다 ( 넣은 수량은 남긴다 )
        const er = e.response?.status === 422 ? e.response.data?.errors ?? {} : {};
        const lineKeys = Object.keys(er).filter(k => /^lines\.\d+\./.test(k));
        lineKeys.forEach(k => {
            const b = balances.value.find(x => x.stock_balance_idx === lines[k.split('.')[1]]?.stock_balance_idx);
            er[k] = er[k].map(m => `${b?.lot_no || 'LOT 없음'} : ${m}`);
        });
        handle(e, '출고하지 못했습니다.', '출고 권한이 없습니다.');
        if (lineKeys.length) loadLots(itemIdx.value, Object.fromEntries(fills.value.map(b => [b.stock_balance_idx, b.fill])));
    } finally {
        saving.value = false;
    }
}
</script>
