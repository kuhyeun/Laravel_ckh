<!-- 현물 재고 크게 보기 ( 12-11 · 현물수정 등록 창의 [크게 보기] ) — 등록 창 위 표와 같은 표( RepairStockBoardTable )
     - 서버에서 거르고 최근 입고 순 10 개씩 [더 불러오기] ( order.repair.stockBoard ) — 검색어( 띄어 쓴 말이 모두 · 현물품 · 품번 · 품명 · 규격 · 고객사 ) · 「이 고객사에서 들어온 것만」
     - 줄 누르기 = 오른쪽 「선택한 것」에 담기 ( 체크 없음 · 담은 줄은 「선택함」 · 이미 넣은 줄은 「추가됨」 — 다시 못 누름 ) · ✕ 로 빼기 · [선택한 것 줄에 넣기] = 한 번에 넣고 닫힘 -->
<template>
    <div class="flex flex-col min-h-0 text-sm gap-2">
        <div class="flex items-center gap-2">
            <BaseInput v-model="kw" class="w-80" placeholder="현물품 · 품번 · 품명 · 고객사" @keydown.enter.prevent="load(true)" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load(true)">조회</BaseButton>
            <label class="flex items-center gap-1 text-xs cursor-pointer" :class="partnerIdx ? 'text-gray-600' : 'text-gray-300'" title="현물 입고 「출하품」으로 이 고객사에서 들어온 현물만 ( 생산완료품 · 공정 중 전환은 고객사가 없다 )">
                <input v-model="onlyPartner" type="checkbox" class="cursor-pointer" :disabled="!partnerIdx" @change="load(true)"> 이 고객사에서 들어온 것만
            </label>
            <span class="text-xs text-gray-400">줄을 누르면 오른쪽에 담깁니다 · 최근 입고 순 · 남음 = 재고 − 접수 중 − 이번 건</span>
        </div>
        <div class="flex gap-3 min-h-0">
            <div class="flex-1 min-w-0 border rounded h-[60vh] overflow-auto">
                <RepairStockBoardTable :rows="rows" :calc="calc" :picked="pickedKeys" :loading="loading" :empty-text="emptyText"
                    :has-more="hasMore" :loading-more="loadingMore" :total="total" @add="pick" @remove="unpick" @load-more="load(false)" />
            </div>
            <!-- 선택한 것 ( 12-11 · PickedList ) — 왼쪽 줄을 누르면 여기로 · ✕ 로 빼기 · [선택한 것 줄에 넣기] 로 한 번에 -->
            <PickedList class="w-72 shrink-0 h-[60vh]" :items="picked" item-key="repair_item_idx" @remove="unpick" @clear="picked = []">
                <template #item="{ item: r }">
                    <p class="truncate font-medium" :title="`${r.item_code} ${r.item_name}`">{{ r.item_code }} <span class="font-normal text-gray-600">{{ r.item_name }}</span></p>
                    <p class="truncate text-gray-400">{{ r.repair_code }} · 남음 <b :class="calc.leftOf(r) > 0 ? 'text-gray-700' : 'text-red-500'">{{ fmtQty(calc.leftOf(r), r.spec_unit) }}</b></p>
                </template>
            </PickedList>
        </div>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">닫기</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="!picked.length" @click="addPicked">선택한 것 줄에 넣기{{ picked.length ? ` ( ${picked.length} )` : '' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import RepairStockBoardTable from '@core/Components/Order/RepairStockBoardTable.vue';
import PickedList from '@core/Components/Common/PickedList.vue';
import { fmtQty } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    calc:        { type: Object,  required: true },               // { isAdded, thisNeed, leftOf, canPick }
    orderIdx:    { type: Number,  default: null },                // 수정 중인 현물수정
    partnerIdx:  { type: [Number, String], default: '' },         // 등록 창에서 고른 고객사
    onlyPartner: { type: Boolean, default: false },               // 등록 창의 체크 그대로 시작
    onAdd:       { type: Function, default: null },               // ( 고른 줄들 )
});
const emit = defineEmits(['close']);
const PAGE = 10;

const kw          = ref('');
const onlyPartner = ref(props.onlyPartner && !!props.partnerIdx);
const rows        = ref([]);
const total       = ref(0);
const hasMore     = ref(false);
const loading     = ref(false);
const loadingMore = ref(false);
const errorMsg    = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const picked      = ref([]);   // 오른쪽 「선택한 것」 ( 줄 그대로 — 검색 · 더 불러오기로 왼쪽이 바뀌어도 남는다 )
const pickedKeys  = computed(() => picked.value.map(r => r.repair_item_idx));

const emptyText  = computed(() => kw.value || onlyPartner.value ? '조건에 맞는 현물이 없습니다.' : '재고가 있는 현물이 없습니다. [현물 입고] 탭에서 먼저 넣으세요.');

// reset = 처음부터 ( 검색 · 거르기 ) / 아니면 다음 10 개
async function load(reset) {
    const flag = reset ? loading : loadingMore;
    flag.value = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.get(route('order.repair.stockBoard'), { params: {
            order_idx: props.orderIdx || undefined, keyword: kw.value || undefined,
            partner_idx: onlyPartner.value && props.partnerIdx ? props.partnerIdx : undefined,
            offset: reset ? 0 : rows.value.length, limit: PAGE,
        } });
        rows.value = reset ? (data.rows ?? []) : [...rows.value, ...(data.rows ?? [])];
        total.value = data.total ?? 0;
        hasMore.value = !!data.has_more;
    } catch (e) {
        errorMsg.value = '현물 재고를 불러오지 못했습니다.';
    } finally {
        flag.value = false;
    }
}
function pick(list) {
    list.filter(r => props.calc.canPick(r) && !pickedKeys.value.includes(r.repair_item_idx)).forEach(r => picked.value.push(r));
}
const unpick = (r) => { picked.value = picked.value.filter(x => x.repair_item_idx !== r.repair_item_idx); };
function addPicked() {
    props.onAdd?.(picked.value);
    emit('close');
}
onMounted(() => load(true));
</script>
