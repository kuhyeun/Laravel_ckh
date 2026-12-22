<!-- 수주 자재 고르기 — 발주 등록의 [+ 수주 자재에서] ( 모달 본체 )
     - 확정 수주의 진행 중 품목 · 수주 자재의 주 자재 줄 ( 대체 자재는 빼고 ) — 서버 purchase.order.orderMaterials
     - 반제품은 그 BOM 의 자재로 펼쳐서 보인다 ( 단계 제한 없음 · BOM 없는 반제품은 그대로 ) — 거쳐 온 반제품 = '경유'
     - 소요 = 개당 × 수주 수량 / 발주됨 = 그 수주 줄 · 자재로 이미 연결된 발주( 지금 고치는 발주는 빼고 — 화면에 있는 줄은 "담음" )
     - 남은 소요가 있는 줄만 ( [남은 소요 없는 줄도] 로 전부 ) · 현재고는 참고로만
     - [담기] : 고른 줄을 onPick 으로 넘긴다 ( 발주 줄은 수주 줄마다 따로 — 합치기는 나중 )
     - [합쳐서 담기] ( 11-24 ) : 자재마다 한 줄 · 수량 = 필요 발주 · 출처 = 묶은 수주 줄 여럿 — onPick( 줄들, true )
     - 고른 자재 합계 ( 11-24 · 참고용 ) : 고른 줄을 자재로 묶어 남은 소요 합 · 현재고 · 필요 발주 수량( = 남은 소요 합 · 12-15 부터 현재고는 빼지 않는다 )
     - [ⓘ 담기 · 합쳐서 담기 차이] ( 12-22 ) : 아래 단추 줄 왼쪽 — 누르면 단추 위에 작은 팝업( body 로 띄움 · 창 자리를 차지하지 않음 )
       다시 누르기 · 바깥 누르기 · Esc · [✕] 로 닫는다 · 창 크기가 바뀌면 자리를 다시 잡는다
     - 표 = PickTable ( 12-11 · 고른 자재 합계 표는 그대로 )
     · 고르기 = 줄 누르기 → 오른쪽 선택 목록 ( 12-11 · PickedList · 담은 줄을 다시 누르면 빼기 ( 12-14 ) · 다시 찾아도 남는다 · 보내는 순서 = 고른 순서 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-2 mb-2">
            <KeywordField v-model="keyword" v-model:field="keywordField" :fields="DEMAND_FIELDS" @enter="load" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load">찾기</BaseButton>
            <label class="ml-2 inline-flex items-center gap-1 text-xs text-gray-600 cursor-pointer">
                <input v-model="includeDone" type="checkbox" class="accent-blue-600" @change="load" />남은 수량 0 포함
            </label>
            <span class="flex-1"></span>
            <span class="text-xs text-gray-400">고른 자재 {{ picked.length }}</span>
        </div>

        <div class="flex gap-3 min-h-0">
            <div class="flex-1 min-w-0 overflow-auto border rounded" :class="boxH">
                <PickTable :columns="columns" :rows="rows" :row-key="keyOf" :picked="pickedKeys" :row-disabled="inForm" :loading="loading"
                    loading-text="불러오는 중…" min-width="min-w-[1116px]"
                    empty-text="발주할 수주 자재가 없습니다. ( 확정 수주 · 진행 중 품목 · 수주 자재 기준 )" @row-click="pick" @unpick="unpick">
                    <template #cell-order_no="{ row: r }">{{ r.order_no }} <span class="text-gray-400">#{{ r.line_no }}</span></template>
                    <template #cell-product="{ row: r }"><ItemName :item="{ item_code: r.product_code, item_name: r.product_name }" /> · {{ fmtNum(r.order_qty) }}</template>
                    <template #cell-item="{ row: r }">
                        <ItemName :item="r" />
                        <span v-if="r.item_spec" class="shrink-0 whitespace-nowrap ml-1 px-1 rounded bg-gray-100 text-gray-600">{{ r.item_spec }}</span>
                        <span v-if="inForm(r)" class="ml-1 text-[11px]">( 담음 )</span>
                        <span v-if="r.via" class="block text-[11px] text-gray-400 truncate" :title="`경유 · ${r.via}`">경유 · {{ r.via }}</span>
                    </template>
                    <template #cell-need_qty="{ row: r }">{{ fmtNum(r.need_qty) }} <span class="text-gray-400">{{ r.spec_unit }}</span></template>
                </PickTable>
            </div>
            <PickedList class="w-72 shrink-0" :class="boxH" :items="picked" :item-key="keyOf" @remove="unpick" @clear="picked = []">
                <template #item="{ item: r }">
                    <p class="truncate font-medium" :title="itemLabel(r)"><ItemName :item="r" /></p>
                    <p class="truncate text-gray-400" :title="`${r.order_no} #${r.line_no} · ${r.partner_name ?? ''}`">{{ r.order_no }} #{{ r.line_no }} · 남은 <b class="text-gray-700">{{ fmtNum(r.remain_qty) }}</b> {{ r.spec_unit }}</p>
                </template>
            </PickedList>
        </div>
        <p class="mt-1 text-xs text-gray-400">수량은 남은 소요로 채웁니다( 고칠 수 있음 ). 현재고는 참고용입니다 — 같은 재고를 여러 수주가 나눠 쓰므로 빼지 않습니다. 대체 자재는 대상이 아닙니다. 반제품은 그 BOM 의 자재로 펼쳐 보여 줍니다.</p>

        <!-- 고른 자재 합계 ( 참고 · 11-24 ) -->
        <div v-if="pickedSum.length" class="mt-2 shrink-0">
            <div class="flex items-center gap-2 mb-1">
                <span class="text-xs font-semibold text-gray-600">고른 자재 합계</span>
                <span class="text-[11px] text-gray-400">필요 발주 = 남은 소요 합 ( 현재고는 참고 — 이 수주 몫으로 받은 재고도 섞여 있어 빼지 않는다 ) · [합쳐서 담기] 하면 이 수량으로 자재마다 한 줄</span>
            </div>
            <div class="max-h-[18vh] overflow-auto border rounded">
                <table class="w-full table-fixed text-xs">
                    <colgroup><col><col class="w-24"><col class="w-28"><col class="w-28"><col class="w-32"></colgroup>
                    <thead class="bg-gray-50 text-gray-500 sticky top-0">
                        <tr>
                            <th class="px-2 py-1.5 text-left">자재</th>
                            <th class="px-2 py-1.5 text-right">고른 수주</th>
                            <th class="px-2 py-1.5 text-right">남은 소요 합</th>
                            <th class="px-2 py-1.5 text-right">현재고</th>
                            <th class="px-2 py-1.5 text-right">필요 발주 수량</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="g in pickedSum" :key="g.item_idx" class="border-t">
                            <td class="px-2 py-1 truncate" :title="itemLabel(g)">
                                <ItemName :item="g" />
                                <span v-if="g.item_spec" class="ml-1 px-1 rounded bg-gray-100 text-gray-600">{{ g.item_spec }}</span>
                            </td>
                            <td class="px-2 py-1 text-right" :title="g.orders.join(', ')">{{ g.lines }}건</td>
                            <td class="px-2 py-1 text-right">{{ fmtNum(g.remain) }} <span class="text-gray-400">{{ g.spec_unit }}</span></td>
                            <td class="px-2 py-1 text-right text-gray-500">{{ fmtNum(g.stock) }}</td>
                            <td class="px-2 py-1 text-right font-semibold" :class="g.need > 0 ? 'text-blue-700' : 'text-gray-400'">{{ fmtNum(g.need) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 담기 · 합쳐서 담기 차이 ( 12-22 · 팝업 ) -->
        <Teleport to="body">
        <div v-if="showHelp" ref="helpEl" class="fixed z-[5000] w-[600px] max-w-[calc(100vw-16px)] rounded-lg border border-gray-200 bg-white p-3 text-xs text-gray-700 shadow-xl" :style="helpStyle">
            <div class="flex items-center mb-2">
                <span class="text-sm font-semibold text-gray-800">담기 · 합쳐서 담기 차이</span>
                <span class="flex-1"></span>
                <button type="button" class="p-0.5 rounded text-gray-400 hover:text-gray-700 hover:bg-gray-100" aria-label="닫기" @click="showHelp = false"><XMarkIcon class="w-4 h-4" /></button>
            </div>
            <table class="w-full table-fixed border-collapse">
                <colgroup><col class="w-28"><col><col></colgroup>
                <thead>
                    <tr class="text-left text-gray-500">
                        <th class="pb-1.5"></th>
                        <th class="pb-1.5 font-semibold text-gray-800">[담기]</th>
                        <th class="pb-1.5 font-semibold text-blue-700">[합쳐서 담기]</th>
                    </tr>
                </thead>
                <tbody class="align-top">
                    <tr class="border-t border-blue-100">
                        <td class="py-1.5 text-gray-500">발주 줄</td>
                        <td class="py-1.5 pr-3">고른 <b>수주 품목마다 한 줄</b> — 같은 자재도 수주가 다르면 여러 줄</td>
                        <td class="py-1.5"><b>자재마다 한 줄</b> — 여러 수주의 같은 자재를 묶음</td>
                    </tr>
                    <tr class="border-t border-blue-100">
                        <td class="py-1.5 text-gray-500">수량</td>
                        <td class="py-1.5 pr-3">그 수주의 남은 소요</td>
                        <td class="py-1.5">묶은 수주들의 남은 소요 합 ( 아래 「필요 발주 수량」 )</td>
                    </tr>
                    <tr class="border-t border-blue-100">
                        <td class="py-1.5 text-gray-500">수주 연결</td>
                        <td class="py-1.5 pr-3">줄마다 수주 하나</td>
                        <td class="py-1.5">한 줄에 수주 여러 건 ( 「수주 n건」 — 펼쳐서 하나씩 끊을 수 있음 )</td>
                    </tr>
                    <tr class="border-t border-blue-100">
                        <td class="py-1.5 text-gray-500">수량을 줄이면</td>
                        <td class="py-1.5 pr-3">줄인 만큼 그 수주의 소요가 <b>남아</b> 다음에 이 목록에 다시 뜹니다</td>
                        <td class="py-1.5">묶은 수주는 <b>모두 발주한 것</b>으로 봅니다 — 재고로 메운 몫이라 보고 다시 뜨지 않습니다</td>
                    </tr>
                    <tr class="border-t border-blue-100">
                        <td class="py-1.5 text-gray-500">이럴 때</td>
                        <td class="py-1.5 pr-3">수주마다 입고 예정일 · 단가를 따로 두거나, 수주별로 나눠 보고 싶을 때</td>
                        <td class="py-1.5">구매처에 한 번에 주문할 때 — 발주서에도 자재가 한 줄로 나옵니다</td>
                    </tr>
                </tbody>
            </table>
            <p class="mt-2 pt-2 border-t border-blue-100 text-gray-600">
                예 ) 볼트 M6 — 수주 A 남은 100 · 수주 B 남은 50 을 골랐을 때<br>
                <span class="inline-block w-24 font-semibold">[담기]</span>볼트 M6 · 100 ( 수주 A ) / 볼트 M6 · 50 ( 수주 B ) → <b>두 줄</b><br>
                <span class="inline-block w-24 font-semibold text-blue-700">[합쳐서 담기]</span>볼트 M6 · 150 ( 수주 A 100 · B 50 ) → <b>한 줄</b>
            </p>
            <p class="mt-1.5 text-gray-400">어느 쪽이든 발주 화면에서 수량 · 단가 · 입고 예정일을 고칠 수 있습니다. 합쳐서 담은 줄을 남은 소요 합보다 많이 발주하면 저장할 때 알려 줍니다.</p>
        </div>
        </Teleport>

        <ModalFooter>
            <template #left>
                <button ref="helpBtn" type="button" class="inline-flex items-center gap-1 text-xs" :class="showHelp ? 'text-blue-700' : 'text-gray-500 hover:text-gray-800'" @click="toggleHelp">
                    <InformationCircleIcon class="w-4 h-4" />담기 · 합쳐서 담기 차이<ChevronUpIcon v-if="showHelp" class="w-3.5 h-3.5" /><ChevronDownIcon v-else class="w-3.5 h-3.5" />
                </button>
            </template>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton variant="secondary" size="sm" :disabled="!picked.length" title="수주 품목마다 따로 ( 수량 = 그 수주의 남은 소요 )" @click="apply(false)">담기 ( {{ picked.length }} )</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="!picked.length" title="자재마다 하나 ( 수량 = 남은 소요 합 · 수주는 출처로 )" @click="apply(true)">합쳐서 담기 ( 자재 {{ pickedSum.length }} )</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { InformationCircleIcon, ChevronDownIcon, ChevronUpIcon, XMarkIcon } from '@heroicons/vue/24/outline';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import PickedList from '@core/Components/Common/PickedList.vue';
import ItemName from '@core/Components/Common/ItemName.vue';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    purchaseOrderIdx: { type: [Number, String], default: null },   // 고치는 발주 ( 발주됨에서 뺀다 )
    existing:         { type: Array,    default: () => [] },       // 화면에 이미 있는 ( 수주 줄 · 자재 ) 열쇠 [ '12:34' ]
    onPick:           { type: Function, default: null },           // ( 고른 줄들 )
});
const emit = defineEmits(['close']);

const keyword     = ref('');
const keywordField = ref('');   // 검색 조건 ( 12-02 · KeywordField )
const DEMAND_FIELDS = [{ value: 'order_no', label: '수주번호' }, { value: 'partner_name', label: '고객사' }, { value: 'product', label: '제품' }, { value: 'item_code', label: '자재 품번' }, { value: 'item_name', label: '자재 품명' }];
const includeDone = ref(false);
const rows        = ref([]);
const loading     = ref(false);
const errorMsg    = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const picked      = ref([]);   // 오른쪽 「선택한 것」 ( 줄 그대로 — 다시 찾아도 남는다 · 담은 줄은 고를 수 없음 )

const keyOf  = (r) => `${r.sales_order_line_idx}:${r.item_idx}`;
const inForm = (r) => props.existing.includes(keyOf(r));
const pickedKeys = computed(() => picked.value.map(keyOf));
// 담기 · 합쳐서 담기 차이 팝업 ( 12-22 ) — 단추 위에 띄운다( 위 자리가 모자라면 아래 ) · 화면 밖으로 나가지 않게
const showHelp  = ref(false);
const helpBtn   = ref(null);
const helpEl    = ref(null);
const helpStyle = ref({ visibility: 'hidden' });
function placeHelp() {
    const b = helpBtn.value?.getBoundingClientRect(), el = helpEl.value;
    if (!b || !el) return;
    const w = el.offsetWidth, h = el.offsetHeight, GAP = 8;
    const left = Math.max(8, Math.min(b.left, window.innerWidth - w - 8));
    const top  = b.top - h - GAP >= 8 ? b.top - h - GAP : Math.min(b.bottom + GAP, window.innerHeight - h - 8);
    helpStyle.value = { left: `${left}px`, top: `${Math.max(8, top)}px` };
}
function toggleHelp() { showHelp.value = !showHelp.value; }
watch(showHelp, (v) => {
    if (!v) return;
    helpStyle.value = { visibility: 'hidden' };   // 크기를 잰 뒤 자리 잡기 ( 깜빡이지 않게 )
    nextTick(placeHelp);
});
function onDocDown(e) {
    if (!showHelp.value || helpEl.value?.contains(e.target) || helpBtn.value?.contains(e.target)) return;
    showHelp.value = false;
}
function onKey(e) { if (e.key === 'Escape' && showHelp.value) { e.stopPropagation(); showHelp.value = false; } }
function onResize() { if (showHelp.value) placeHelp(); }
onMounted(() => {
    document.addEventListener('mousedown', onDocDown, true);
    document.addEventListener('keydown', onKey, true);   // 창( 모달 )의 Esc 보다 먼저 — 팝업만 닫는다
    window.addEventListener('resize', onResize);
});
onBeforeUnmount(() => {
    document.removeEventListener('mousedown', onDocDown, true);
    document.removeEventListener('keydown', onKey, true);
    window.removeEventListener('resize', onResize);
});
const boxH = computed(() => pickedSum.value.length ? 'h-[42vh]' : 'h-[60vh]');   // 합계 표가 보이면 위 칸을 줄인다

const columns = [
    { key: 'order_no',     label: '수주', width: 'w-40', format: r => `${r.order_no} #${r.line_no}` },
    { key: 'partner_name', label: '고객', width: 'w-[120px]' },
    { key: 'product',      label: '제품', width: 'w-[300px]', tip: r => itemLabel({ item_code: r.product_code, item_name: r.product_name }) },
    { key: 'due_date',     label: '납기', width: 'w-24', align: 'center' },
    { key: 'item',         label: '자재', width: 'w-[300px]', wrap: true },
    { key: 'need_qty',     label: '필요 수량', width: 'w-20', align: 'right', tip: r => `${fmtNum(r.need_qty)} ${r.spec_unit ?? ''}`.trim() },
    { key: 'ordered_qty',  label: '발주됨',   width: 'w-20', align: 'right', format: r => fmtNum(r.ordered_qty) },
    // 불합격 ( 12-15 ) : 수입검사 불합격 — 다시 안 받으므로 남은 수량에 다시 더해진다
    { key: 'failed_qty',   label: '불합격',   width: 'w-16', align: 'right', format: r => (r.failed_qty > 0 ? fmtNum(r.failed_qty) : '-'),
      cellClass: r => (r.failed_qty > 0 ? 'text-red-600 font-semibold' : 'text-gray-400'), title: '수입검사 불합격 — 다시 받지 않아 남은 수량에 더해집니다' },
    { key: 'remain_qty',   label: '남은 수량', width: 'w-20', align: 'right', format: r => fmtNum(r.remain_qty),
      cellClass: r => ['font-semibold', r.remain_qty > 0 ? 'text-blue-700' : 'text-gray-400'] },
    { key: 'stock_qty',    label: '현재고',   width: 'w-20', align: 'right', format: r => fmtNum(r.stock_qty),
      cellClass: r => r.stock_qty < r.remain_qty ? 'text-amber-600' : 'text-gray-500' },
];

// 고른 줄 → 자재별 ( 남은 소요 합 · 현재고 · 필요 발주 ) — 참고용 ( 11-24 )
//   12-15 : 필요 발주 = 남은 소요 합 ( 전에는 − 현재고 — 이 수주 몫으로 받은 재고까지 두 번 빼 불합격 1 이 「재고로 충분」으로 나왔다 )
const pickedSum = computed(() => {
    const by = new Map();
    for (const r of picked.value) {
        let g = by.get(r.item_idx);
        if (!g) by.set(r.item_idx, g = { item_idx: r.item_idx, item_code: r.item_code, item_name: r.item_name, item_spec: r.item_spec, spec_unit: r.spec_unit,
            lines: 0, orders: [], remain: 0, stock: Number(r.stock_qty) || 0 });
        g.lines++;
        g.orders.push(`${r.order_no} #${r.line_no}`);
        g.remain += Math.max(0, Number(r.remain_qty) || 0);
    }
    return [...by.values()].map(g => ({ ...g, remain: Math.round(g.remain * 1e6) / 1e6, need: Math.round(g.remain * 1e6) / 1e6 }))
        .sort((a, b) => String(a.item_code).localeCompare(String(b.item_code)));
});

async function load() {
    loading.value  = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.get(route('purchase.order.orderMaterials'), { params: {
            keyword: keyword.value.trim() || undefined,
            search_field: keyword.value.trim() ? (keywordField.value || undefined) : undefined,
            purchase_order_idx: props.purchaseOrderIdx || undefined,
            include_done: includeDone.value ? 1 : undefined,
        } });
        rows.value = data.rows ?? [];
    } catch (e) {
        errorMsg.value = '수주 자재를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}
onMounted(load);

function pick(r) {
    if (!inForm(r) && !pickedKeys.value.includes(keyOf(r))) picked.value.push(r);
}
const unpick = (r) => { picked.value = picked.value.filter(x => keyOf(x) !== keyOf(r)); };
function apply(merged = false) {
    props.onPick?.([...picked.value], merged);
    emit('close');
}
</script>
