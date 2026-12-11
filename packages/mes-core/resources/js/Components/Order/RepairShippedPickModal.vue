<!-- 출하된 품목 보기 ( 12-11 · 현물 입고 「출하품」의 [출하품 보기] — 큰 창 ) — 출하 완료된 제품 줄 ( 참고 )
     - 고객사 · 검색어로 거른다 ( order.repair.stock.shipped · 최근 200 )
     - 줄을 누르면 품목 · 고객사만 넘기고 닫는다 ( 원래 출하와 잇지 않는다 ) · 표 = PickTable -->
<template>
    <div class="flex flex-col min-h-0 text-sm gap-2">
        <div class="flex items-center gap-2">
            <BaseSelect v-model="partnerIdx" :options="partnerOptions" class="w-48" @update:model-value="load" />
            <BaseInput v-model="kw" class="w-72" placeholder="출하번호 · 고객사 · 품번 · 품명 · LOT" @keydown.enter.prevent="load" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load">조회</BaseButton>
            <span class="ml-auto text-xs text-gray-400">줄을 누르면 품목 · 고객사를 채웁니다. ( 최근 200 건 )</span>
        </div>
        <div class="border rounded h-[60vh] overflow-auto">
            <PickTable :columns="COLUMNS" :rows="loading ? [] : rows" row-key="shipment_line_idx" :loading="loading" min-width="min-w-[1000px]"
                empty-text="출하된 제품이 없습니다." @row-click="pick" />
        </div>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import { fmtQty, withSpec } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    partners:   { type: Array, default: () => [] },          // 현물 입고 창의 고객사 목록
    partnerIdx: { type: [Number, String], default: '' },     // 처음 거를 고객사 ( 창에서 고른 값 )
    onPick:     { type: Function, default: null },           // ( 출하 줄 )
});
const emit = defineEmits(['close']);

const rows       = ref([]);
const kw         = ref('');
const partnerIdx = ref(props.partnerIdx || '');
const loading    = ref(false);
const errorMsg   = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
// 표 ( PickTable · 12-11 )
const COLUMNS = [
    { key: 'shipment_no', label: '출하번호', width: 'w-36' },
    { key: 'shipped_at', label: '출하일', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
    { key: 'partner_name', label: '고객사', width: 'w-40' },
    { key: 'item_code', label: '품번', width: 'w-44' },
    { key: 'item_name', label: '품명', format: r => withSpec(r.item_name, r.item_spec) },
    { key: 'lot_nos', label: 'LOT', width: 'w-48' },
    { key: 'qty', label: '출하', width: 'w-24', align: 'right', format: r => fmtQty(r.qty, r.spec_unit) },
];
const partnerOptions = computed(() => [{ value: '', label: '고객사 전체' }, ...props.partners.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

async function load() {
    loading.value  = true;
    errorMsg.value = '';
    try {
        rows.value = (await window.axios.get(route('order.repair.stock.shipped'), {
            params: { keyword: kw.value || undefined, partner_idx: partnerIdx.value || undefined },
        })).data.rows ?? [];
    } catch (e) {
        rows.value = [];
        errorMsg.value = '출하된 품목을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}
function pick(r) {
    props.onPick?.(r);
    emit('close');
}

onMounted(load);
</script>
