<!-- 거래명세서 [+ 수주 품목 가져오기] ( 11-30 ) — 그 고객사의 확정 수주 · 열린 줄을 체크해 명세서 줄로
     - 수량 기본 = 남은 수량( 수주 − 출하 ) · 단가 = 수주 단가 — 가져온 뒤에는 그냥 품목 줄 ( 수주 연결은 남기지 않는다 )
     - onPick( 줄들 )
     - 같은 품목은 한 줄만 ( 11-30 ) : 명세서에 이미 있는 품목( usedItemIdxs )은 「이미 있음」 · 같은 품목을 다른 수주 줄로 또 고를 수 없다 -->
<template>
    <div class="mt-3 text-sm">
        <div class="flex items-center gap-2 mb-2">
            <BaseInput v-model="keyword" size="md" class="w-64" placeholder="검색어를 입력하세요" @keyup.enter="load" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load">조회</BaseButton>
            <span class="text-xs text-gray-400">수주번호 · 고객 발주번호 · 품번 · 품명으로 찾습니다 · 확정 수주의 열린 품목</span>
        </div>
        <div class="border border-gray-200 rounded overflow-hidden">
            <div class="max-h-[55vh] overflow-y-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-xs sticky top-0">
                        <tr>
                            <th class="px-2 py-2 w-8"><input type="checkbox" class="accent-blue-600" :checked="allOn" @change="e => setAll(e.target.checked)" /></th>
                            <th class="px-2 py-2 text-left font-semibold">수주</th>
                            <th class="px-2 py-2 text-left font-semibold">품목</th>
                            <th class="px-2 py-2 text-center font-semibold">납기</th>
                            <th class="px-2 py-2 text-right font-semibold">수주 수량</th>
                            <th class="px-2 py-2 text-right font-semibold">남은 수량</th>
                            <th class="px-2 py-2 text-right font-semibold">단가</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="loading"><td colspan="7" class="px-2 py-8 text-center text-gray-400">불러오는 중…</td></tr>
                        <tr v-else-if="!rows.length"><td colspan="7" class="px-2 py-8 text-center text-gray-400">이 고객사의 열린 수주 품목이 없습니다.</td></tr>
                        <tr v-for="r in rows" :key="r.sales_order_line_idx" class="border-t border-gray-100"
                            :class="blocked(r) ? 'bg-gray-50/70 text-gray-400' : 'cursor-pointer hover:bg-blue-50/40'" :title="blockText(r)" @click="toggle(r)">
                            <td class="px-2 py-1.5 text-center">
                                <input v-if="!blocked(r)" type="checkbox" class="accent-blue-600" :checked="picked.has(r.sales_order_line_idx)" @click.stop @change="toggle(r)" />
                                <span v-else class="text-[10px] whitespace-nowrap">{{ isUsed(r) ? '이미 있음' : '같은 품목' }}</span>
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ r.order_no }} <span class="text-gray-400">#{{ r.line_no }}</span><span v-if="r.customer_po_no" class="ml-1 text-xs text-gray-400">{{ r.customer_po_no }}</span></td>
                            <td class="px-2 py-1.5">{{ r.item_code }} {{ r.item_name }}<span v-if="r.item_spec" class="text-xs text-gray-400"> · {{ r.item_spec }}</span></td>
                            <td class="px-2 py-1.5 text-center tabular-nums">{{ r.due_date ?? '' }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ fmtNum(r.qty) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums font-semibold" :class="r.remaining > 0 ? 'text-blue-700' : 'text-gray-400'">{{ fmtNum(r.remaining) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ fmtNum(r.unit_price) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <p class="mt-2 text-[11px] text-gray-400">가져온 품목의 수량은 남은 수량( 없으면 수주 수량 )으로 들어오고, 명세서에서 고칠 수 있습니다. 수주와의 연결은 남기지 않습니다.</p>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">취소</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="!picked.size" @click="apply">가져오기 ( {{ picked.size }} )</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    partnerIdx: { type: Number,   required: true },
    usedItemIdxs: { type: Array,  default: () => [] },   // 명세서에 이미 있는 품목 ( 11-30 )
    onPick:     { type: Function, default: null },
});
const emit = defineEmits(['close']);

const rows    = ref([]);
const loading = ref(false);
const keyword = ref('');
const picked  = ref(new Map());
// 같은 품목은 한 줄만 — 명세서에 이미 있거나 · 같은 품목의 다른 줄을 이미 골랐으면 못 고른다
const isUsed    = (r) => props.usedItemIdxs.map(Number).includes(Number(r.item_idx));
const takenBy   = (r) => [...picked.value.values()].find(x => x.sales_order_line_idx !== r.sales_order_line_idx && Number(x.item_idx) === Number(r.item_idx));
const blocked   = (r) => isUsed(r) || !!takenBy(r);
const blockText = (r) => isUsed(r) ? '명세서에 이미 있는 품목입니다' : takenBy(r) ? `같은 품목을 이미 골랐습니다 ( ${takenBy(r).order_no} #${takenBy(r).line_no} )` : '';
const allOn   = computed(() => rows.value.some(r => !blocked(r) || picked.value.has(r.sales_order_line_idx)) && rows.value.every(r => picked.value.has(r.sales_order_line_idx) || blocked(r)));

function toggle(r) {
    if (blocked(r)) return;
    const m = new Map(picked.value);
    m.has(r.sales_order_line_idx) ? m.delete(r.sales_order_line_idx) : m.set(r.sales_order_line_idx, r);
    picked.value = m;
}
function setAll(on) {
    if (!on) { picked.value = new Map(); return; }
    // 전체 : 품목마다 첫 줄만 ( 이미 있는 품목 · 이미 고른 품목은 빼고 )
    const m = new Map(picked.value);
    const items = new Set([...m.values()].map(x => Number(x.item_idx)));
    for (const r of rows.value) {
        if (isUsed(r) || items.has(Number(r.item_idx))) continue;
        m.set(r.sales_order_line_idx, r);
        items.add(Number(r.item_idx));
    }
    picked.value = m;
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('shipment.invoice.soLines'), { params: { partner_idx: props.partnerIdx, keyword: keyword.value || undefined } });
        rows.value = data.lines ?? [];
    } finally {
        loading.value = false;
    }
}
function apply() {
    props.onPick?.([...picked.value.values()]);
    emit('close');
}
onMounted(load);
</script>
