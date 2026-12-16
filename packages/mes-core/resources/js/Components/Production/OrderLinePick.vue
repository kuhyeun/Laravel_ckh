<!-- 생산계획 · 작업지시 · 출하에 담을 수주 품목 찾기 ( 큰 창 · 12-08 ) — 품목 찾기 창( ItemSearchModal multiple )과 같은 모양
     - kind = plan : 계획 안 잡힌 수량이 있는 확정 수주 줄 ( production.plan.orderLines · 검색은 서버 )
       kind = workOrder : 지시할 수량이 남은 확정 수주 줄 ( production.workOrder.soLines · 한 번에 받아 화면에서 거른다 )
       kind = shipment : 출하할 수량이 남은 확정 수주 줄 ( soRoute · 화면에서 거른다 · 12-09 ) — 한 출하는 한 고객사 : 고객사( partnerIdx )를 안 정했으면 먼저 체크한 줄의 고객사만
     - 이미 담은 줄( exclude )은 뺀다
     - 체크해 여러 개 → [선택한 n개 담기] = onPickMany( 줄 목록 · 고른 순서 ) · 검색어를 바꿔도 체크는 남는다 · 오른쪽 = 선택한 수주 품목
     - single ( 계획 수정 · 작업지시 품목의 수주 연결 ) : 기준 줄( 이미 담긴 첫 줄 firstIdx / baseLine · 없으면 먼저 체크한 줄 )과 품목 · 공정 · 자재가 다르면 흐리게 + 이유 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-2 mb-2">
            <KeywordField ref="searchInput" v-model="q" v-model:field="qField" :fields="FIELDS" class="flex-1 min-w-0" input-class="flex-1 min-w-0" />
            <span class="text-xs text-gray-400 whitespace-nowrap">{{ rows.length }}건</span>
        </div>

        <div class="flex gap-2">
            <div class="flex-1 min-w-0 border rounded overflow-auto h-[60vh]">
                <table class="w-full min-w-[820px] table-fixed text-xs">
                    <colgroup><col class="w-9"><col class="w-40"><col class="w-40"><col><col class="w-24"><col class="w-20"><col v-if="isShip" class="w-20"><col class="w-20"><col class="w-20"></colgroup>
                    <thead class="bg-gray-50 text-gray-500 sticky top-0">
                        <tr>
                            <th class="px-2 py-1.5"><input v-if="!single" type="checkbox" class="accent-blue-600 w-4 h-4 align-middle" :checked="allChecked" :indeterminate="checkedCount > 0 && !allChecked" :disabled="!selectable.length" title="보이는 줄 모두" @change="toggleAll" /></th>
                            <th class="px-2 py-1.5 text-left">수주</th><th class="px-2 py-1.5 text-left">고객</th><th class="px-2 py-1.5 text-left">품목</th>
                            <th class="px-2 py-1.5">납기</th><th class="px-2 py-1.5 text-right">수주 수량</th><th v-if="isShip" class="px-2 py-1.5 text-right">생산</th><th class="px-2 py-1.5 text-right">{{ isShip ? '출하' : isWo ? '지시됨' : '계획됨' }}</th><th class="px-2 py-1.5 text-right">남은</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length"><td :colspan="isShip ? 9 : 8" class="py-8 text-center text-gray-400">{{ loading ? '불러오는 중…' : '담을 수 있는 수주 품목이 없습니다.' }}</td></tr>
                        <tr v-for="l in rows" :key="l.sales_order_line_idx" class="border-t"
                            :class="why(l) ? 'text-gray-400' : ['cursor-pointer', picked.has(l.sales_order_line_idx) ? 'bg-blue-50' : 'hover:bg-blue-50']" :title="why(l)" @click="toggle(l)">
                            <td class="px-2 py-1.5 text-center" @click.stop>
                                <input type="checkbox" class="accent-blue-600 w-4 h-4 align-middle" :checked="picked.has(l.sales_order_line_idx)" :disabled="!!why(l)" @change="toggle(l)" />
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ l.order_no }} <span class="text-gray-400">#{{ l.line_no }}</span><span v-if="l.is_repair" class="ml-1 text-[10px] px-1 rounded bg-amber-50 text-amber-700">현물수정</span></td>
                            <td class="px-2 py-1.5 truncate" :title="l.partner_name">{{ l.partner_name }}</td>
                            <td class="px-2 py-1.5 truncate" :title="itemText(l)"><ItemName :item="l" /><span v-if="why(l)" class="ml-1 text-[11px] text-amber-600">( {{ why(l) }} )</span></td>
                            <td class="px-2 py-1.5 text-center">{{ l.due_date }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ fmtNum(l.order_qty) }}</td>
                            <td v-if="isShip" class="px-2 py-1.5 text-right tabular-nums text-gray-500">{{ fmtNum(l.produced_qty) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums text-gray-500">{{ fmtNum(isShip ? l.shipped_qty : isWo ? l.directed_qty : l.planned_qty) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums font-semibold" :class="why(l) ? '' : 'text-blue-700'">{{ fmtNum(l.remain_qty) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- 선택한 수주 품목 -->
            <div class="w-64 shrink-0 border rounded h-[60vh] flex flex-col">
                <div class="shrink-0 flex items-center gap-2 px-2.5 py-1.5 bg-gray-50 border-b text-xs">
                    <span class="font-semibold text-gray-600">선택한 수주 품목</span>
                    <span class="text-blue-700 font-semibold tabular-nums">{{ picked.size }}</span>
                    <div class="flex-1"></div>
                    <button v-if="picked.size" type="button" class="text-gray-400 hover:text-red-500" @click="picked = new Map()">모두 빼기</button>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto">
                    <p v-if="!picked.size" class="px-3 py-6 text-center text-xs text-gray-400 leading-relaxed">왼쪽에서 체크하면<br>여기에 모입니다.</p>
                    <div v-for="(l, k) in [...picked.values()]" :key="l.sales_order_line_idx" class="group flex items-start gap-2 px-2.5 py-1.5 border-b border-gray-100 text-xs hover:bg-gray-50">
                        <span class="w-4 shrink-0 text-right text-gray-400 tabular-nums">{{ k + 1 }}</span>
                        <div class="flex-1 min-w-0">
                            <div class="truncate font-medium text-gray-800" :title="itemText(l)">{{ itemLabel(l) }}</div>
                            <div class="truncate text-gray-500">{{ l.order_no }} #{{ l.line_no }} · 남은 {{ fmtNum(l.remain_qty) }}</div>
                        </div>
                        <button type="button" class="shrink-0 px-0.5 text-gray-300 group-hover:text-gray-500 hover:!text-red-500" title="빼기" @click="toggle(l)">✕</button>
                    </div>
                </div>
            </div>
        </div>

        <ModalFooter>
            <span class="flex-1 text-xs text-gray-400">{{ isShip ? '줄을 눌러 체크합니다. 같은 고객사의 수주 품목만 같이 담을 수 있습니다.' : single ? '품목 · 공정 · 자재가 같은 수주 품목만 같이 담을 수 있습니다.' : isWo ? '줄을 눌러 체크합니다. 품목 · 공정 · 자재가 같으면 한 품목으로 합칩니다.' : '줄을 눌러 체크합니다. 여러 품목을 담으면 품목별로 계획이 나뉩니다.' }}</span>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="!picked.size" @click="apply">선택한 {{ picked.size }}개 담기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemName from '@core/Components/Common/ItemName.vue';
import { matchKeyword } from '@core/Utils/keyword';
import { fmtNum, withSpec, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    kind:       { type: String,   default: 'plan' },  // plan · workOrder · shipment
    single:     { type: Boolean,  default: false },   // 품목 · 공정 · 자재가 같은 것만
    itemIdx:    { type: Number,   default: null },    // 이 품목만
    planIdx:    { type: Number,   default: null },    // 수정 중인 계획 ( 계획됨에서 뺀다 )
    firstIdx:   { type: Number,   default: null },    // 이미 담긴 첫 수주 줄 ( 공정 · 자재 기준 )
    workOrderIdx: { type: Number, default: null },    // 고치는 작업지시 ( 지시됨에서 뺀다 )
    partnerIdx: { type: Number,   default: null },    // 출하 : 이 고객사만
    shipmentIdx: { type: Number,  default: null },    // 고치는 출하 ( 출하대기에서 뺀다 )
    soRoute:    { type: String,   default: 'shipment.manage.soLines' },
    baseLine:   { type: Object,   default: null },    // 기준 줄을 바로 줄 때 { item_idx, routing_key, material_key }
    exclude:    { type: Array,    default: () => [] },
    onPickMany: { type: Function, default: null },
});
const emit = defineEmits(['close']);
const isWo   = props.kind === 'workOrder';
const isShip = props.kind === 'shipment';
const local  = isWo || isShip;   // 한 번에 받아 화면에서 거른다

const FIELDS = [{ value: 'order_no', label: '수주번호' }, { value: 'partner_name', label: '고객사' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }];
const q        = ref('');
const qField   = ref('');
const list     = ref([]);
const loading  = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const first    = ref(props.baseLine);   // 기준 줄 ( firstIdx 는 목록을 받으면 찾는다 )
const picked   = ref(new Map());   // 수주 줄 IDX → 줄 ( 고른 순서 )
const searchInput = ref(null);
let seq = 0, timer = null;

const itemText = (l) => withSpec(itemLabel(l), l.item_spec);
const KEYS = { order_no: l => l.order_no, partner_name: l => l.partner_name, item_code: l => l.item_code, item_name: l => l.item_name };
const rows = computed(() => list.value.filter(l => !props.exclude.includes(l.sales_order_line_idx)
    && (!local || matchKeyword(l, q.value, qField.value, KEYS))));

const base = computed(() => props.single || isShip ? (first.value ?? [...picked.value.values()][0] ?? null) : null);
const why  = (l) => {
    const b = base.value;
    if (!b || picked.value.has(l.sales_order_line_idx)) return '';
    if (isShip) return l.partner_idx !== b.partner_idx ? '고객사가 다름' : '';
    return l.item_idx !== b.item_idx ? '품목이 다름' : (l.routing_key ?? '') !== (b.routing_key ?? '') ? '공정이 다름' : (l.material_key ?? '') !== (b.material_key ?? '') ? '자재가 다름' : '';
};

function toggle(l) {
    if (why(l)) return;
    const m = new Map(picked.value), id = l.sales_order_line_idx;
    m.has(id) ? m.delete(id) : m.set(id, l);
    picked.value = m;
}
// [모두 체크] 대상 — 출하는 한 고객사만 ( 아직 안 골랐으면 첫 줄의 고객사 )
const selectable   = computed(() => {
    if (!isShip) return rows.value;
    const partner = (base.value ?? rows.value[0])?.partner_idx;
    return rows.value.filter(l => l.partner_idx === partner);
});
const checkedCount = computed(() => selectable.value.filter(l => picked.value.has(l.sales_order_line_idx)).length);
const allChecked   = computed(() => selectable.value.length > 0 && checkedCount.value === selectable.value.length);
function toggleAll() {
    const m = new Map(picked.value), off = allChecked.value;
    selectable.value.forEach(l => off ? m.delete(l.sales_order_line_idx) : m.set(l.sales_order_line_idx, l));
    picked.value = m;
}
function apply() {
    const out = [...picked.value.values()];
    emit('close');
    props.onPickMany?.(out);
}

async function load() {
    const my = ++seq;
    loading.value = true;
    errorMsg.value = '';
    const kw = q.value.trim();
    try {
        if (isShip) {
            const { data } = await window.axios.get(route(props.soRoute), { params: { partner_idx: props.partnerIdx || undefined, shipment_idx: props.shipmentIdx || undefined } });
            list.value = (data.lines ?? []).map(l => ({ ...l, order_qty: l.qty, remain_qty: l.remaining }));
            return;
        }
        if (isWo) {
            const { data } = await window.axios.get(route('production.workOrder.soLines'), { params: { item_idx: props.itemIdx || undefined, work_order_idx: props.workOrderIdx || undefined } });
            list.value = (data.lines ?? []).map(l => ({ ...l, order_qty: l.qty, remain_qty: l.remaining, directed_qty: Math.max(0, +(l.qty - l.remaining).toFixed(6)) }));
            return;
        }
        const { data } = await window.axios.get(route('production.plan.orderLines'), { params: {
            keyword: kw || undefined, search_field: kw ? (qField.value || undefined) : undefined,
            item_idx: props.itemIdx || undefined, exclude_plan_idx: props.planIdx || undefined,
        } });
        if (my !== seq) return;
        list.value = data.lines ?? [];
        if (props.firstIdx && !first.value) first.value = list.value.find(l => l.sales_order_line_idx === props.firstIdx) ?? null;
    } catch (e) {
        if (my === seq) errorMsg.value = '수주 품목을 불러오지 못했습니다.';
    } finally {
        if (my === seq) loading.value = false;
    }
}
watch([q, qField], () => { if (local) return; clearTimeout(timer); timer = setTimeout(load, 300); });
onMounted(() => { load(); nextTick(() => searchInput.value?.focus?.()); });
onBeforeUnmount(() => clearTimeout(timer));
</script>
