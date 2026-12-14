<!-- 외주 발주에 넣을 외주 공정 고르기 ( 14001 · 11-23 · docs/외주발주-설계.md )
     - 목록 = 외주 출고 대상과 같다 ( 대기 · 진행 중 지시의 끝나지 않은 외주 공정 — SubconController::candidates )
     - 이미 이 발주에 있는 공정은 뺀다 · 다른 발주에 이미 있으면 [ 발주 n ] 으로 알려 준다 ( 그래도 고를 수 있다 )
     - [담기] : onPick( 고른 행들 · 고른 순서 ) 후 닫는다 · 표 = PickTable ( 12-11 )
     · 고르기 = 줄 누르기 → 오른쪽 선택 목록 ( 12-11 · PickedList · ✕ 빼기 · 다시 조회해도 남는다 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-2 mb-2">
            <KeywordField v-model="keyword" v-model:field="keywordField" :fields="LINE_FIELDS" @enter="load" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load">조회</BaseButton>
            <span class="text-xs text-gray-400">{{ rows.length }} 건</span>
        </div>
        <div class="flex gap-3 min-h-0">
            <div class="flex-1 min-w-0 border rounded h-[60vh] overflow-auto">
                <PickTable :columns="columns" :rows="rows" row-key="work_order_op_idx" :picked="pickedKeys" :loading="loading"
                    empty-text="발주할 외주 공정이 없습니다. ( 대기 · 진행 중 지시의 외주 공정 )" @row-click="pick" @unpick="unpick" />
            </div>
            <PickedList class="w-72 shrink-0 h-[60vh]" :items="picked" item-key="work_order_op_idx" @remove="unpick" @clear="picked = []">
                <template #item="{ item: r }">
                    <p class="truncate font-medium" :title="`${r.wo_no} · ${r.process_name}`">{{ r.wo_no }} <span class="font-normal text-gray-600">{{ r.process_name }}</span></p>
                    <p class="truncate text-gray-400" :title="itemLabel(r)">{{ itemLabel(r) }} · {{ fmtQty(r.target_qty, r.spec_unit) }}</p>
                </template>
            </PickedList>
        </div>
        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="!picked.length" @click="done">담기 ( {{ picked.length }} )</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import PickedList from '@core/Components/Common/PickedList.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtNum, fmtQty, itemLabel } from '@core/Utils/format';

const props = defineProps({
    existing: { type: Array,    default: () => [] },   // 이미 이 발주에 있는 work_order_op_idx
    onPick:   { type: Function, default: null },
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();

const keyword = ref('');
const keywordField = ref('');   // 검색 조건 ( 12-02 · KeywordField )
const LINE_FIELDS  = [{ value: 'wo_no', label: '지시번호' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }];
const rows    = ref([]);
const loading = ref(false);
const picked  = ref([]);   // 오른쪽 「선택한 것」 ( 줄 그대로 — 다시 조회해도 남는다 )
const pickedKeys = computed(() => picked.value.map(r => r.work_order_op_idx));

const columns = [
    { key: 'wo_no',        label: '지시번호',    width: 'w-32' },
    { key: 'item',         label: '품목',        format: r => itemLabel(r) },
    { key: 'process_name', label: '외주 공정',   width: 'w-32', cellClass: 'font-medium' },
    { key: 'target_qty',   label: '지시 수량',   width: 'w-24', align: 'right', format: r => fmtQty(r.target_qty, r.spec_unit) },
    { key: 'base_qty',     label: '앞 공정 생산', width: 'w-24', align: 'right', format: r => r.prev_label === '지시 수량' ? '—' : fmtNum(r.base_qty) },
    { key: 'issued_qty',   label: '이미 출고',   width: 'w-24', align: 'right', format: r => fmtNum(r.issued_qty) },
    { key: 'ordered_qty',  label: '발주',        width: 'w-20', align: 'right', format: r => r.ordered_qty > 0 ? fmtNum(r.ordered_qty) : '—',
      cellClass: r => r.ordered_qty > 0 ? 'text-amber-700' : 'text-gray-400' },
];

async function load() {
    loading.value = true;
    try {
        const params = keyword.value ? { keyword: keyword.value, search_field: keywordField.value || undefined } : {};
        const { data } = await window.axios.get(route('outsourcing.order.candidates'), { params: { ...params, _t: Date.now() } });
        const skip = new Set(props.existing.map(Number));
        rows.value = (data.rows ?? []).filter(r => !skip.has(Number(r.work_order_op_idx)));
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}
function pick(r) {
    if (!pickedKeys.value.includes(r.work_order_op_idx)) picked.value.push(r);
}
const unpick = (r) => { picked.value = picked.value.filter(x => x.work_order_op_idx !== r.work_order_op_idx); };
function done() {
    emit('close');
    props.onPick?.([...picked.value]);
}
onMounted(load);
</script>
