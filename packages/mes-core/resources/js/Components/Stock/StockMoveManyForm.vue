<!-- 여러 LOT 창고이동 창 ( 11-27 ) — 재고관리 · 제품재고 품목 LOT 탭에서 체크한 LOT 들 ( StockItemLotTab [창고이동] )
     - 받는 창고 · 이동일시 · 비고는 공통 · LOT 마다 이동 수량( 기본 = 현재고 전량 · [전량] )
     - 받는 창고와 지금 창고가 같은 줄 · 수량이 비었거나 0 인 줄은 옮기지 않는다 ( 줄에 표시 )
     - 저장 = stock.move.saveMany — LOT 마다 이동 전표 하나( 창고이동 이력 · 취소는 그대로 ) · 한 줄이라도 실패하면 전부 되돌림
     - LOT 번호는 그대로 ( 같은 LOT 이 창고 둘에 나뉠 수 있다 — 출고 화면에는 창고별로 따로 보인다 ) -->
<template>
    <div class="mt-3 text-sm">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>
        <template v-else-if="lines.length">
            <div class="grid grid-cols-3 gap-x-4 gap-y-3">
                <FormField label="받는 창고" required :error="errors.to_warehouse_idx">
                    <BaseSelect v-model="form.to_warehouse_idx" :options="toOptions" class="w-full" placeholder="창고 선택" />
                </FormField>
                <FormField label="이동일시" required :error="errors.occurred_at">
                    <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-full" />
                </FormField>
                <FormField label="비고">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="200" />
                </FormField>
            </div>

            <p v-if="errorMsg" class="mt-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</p>

            <div class="mt-4 border border-gray-200 rounded overflow-hidden">
                <div class="max-h-[50vh] overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-gray-600 sticky top-0 z-[1]">
                            <tr>
                                <th class="px-3 py-2 text-left font-semibold">LOT</th>
                                <th class="px-3 py-2 text-left font-semibold w-36">지금 창고</th>
                                <th class="px-3 py-2 text-right font-semibold w-32">현재고</th>
                                <th class="px-3 py-2 text-left font-semibold w-56">이동 수량</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in lines" :key="l.stock_balance_idx" class="border-t border-gray-100" :class="skipWhy(l) ? 'bg-gray-50/60 text-gray-400' : ''">
                                <td class="px-3 py-1.5">
                                    <div class="font-medium" :class="skipWhy(l) ? '' : 'text-gray-800'">{{ l.lot_no || '( LOT 없음 )' }}</div>
                                    <div v-if="multiItem || l.external_lot_no" class="text-[11px] text-gray-400">
                                        <span v-if="multiItem">{{ l.item_code }} {{ l.item_name }}</span>
                                        <span v-if="l.external_lot_no"> · 공급처 LOT {{ l.external_lot_no }}</span>
                                    </div>
                                </td>
                                <td class="px-3 py-1.5">{{ l.warehouse_name }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums">{{ qtyText(l.qty, l.spec_unit, l.spec_value) }}</td>
                                <td class="px-3 py-1.5">
                                    <div v-if="sameWh(l)" class="text-xs">받는 창고와 같음 ( 제외 )</div>
                                    <template v-else>
                                        <div class="flex items-center gap-1.5">
                                            <BaseInput v-model="l.move_qty" type="number" min="0" size="sm" class="w-28 text-right" />
                                            <button type="button" class="text-[11px] text-blue-700 hover:underline shrink-0" @click="l.move_qty = String(l.qty)">전량</button>
                                        </div>
                                        <p v-if="lineError(i)" class="text-[11px] text-red-500 mt-0.5">{{ lineError(i) }}</p>
                                        <p v-else-if="over(l)" class="text-[11px] text-red-500 mt-0.5">현재고보다 많습니다.</p>
                                        <p v-else-if="skipWhy(l)" class="text-[11px] mt-0.5">{{ skipWhy(l) }}</p>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <p class="mt-2 text-xs text-gray-400">LOT 번호는 그대로 옮깁니다. 일부만 옮기면 같은 LOT 이 두 창고에 나뉘고, 출고 화면에는 창고별로 따로 보입니다.</p>
        </template>
        <p v-else class="py-8 text-center text-red-500">{{ errorMsg || '옮길 LOT 재고가 없습니다.' }}</p>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">취소</BaseButton>
            <BaseButton v-if="lines.length" size="sm" variant="primary" :disabled="saving || !sendLines.length || hasOver" @click="save">
                {{ saving ? '처리 중…' : `이동 ( ${sendLines.length}건 )` }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { qtyText } from '@core/Components/Stock/stockCodes';

const props = defineProps({
    balanceIdxs: { type: Array,    required: true },   // 체크한 잔고 행 ( 품목 × LOT × 창고 )
    onDone:      { type: Function, default: null },    // ( 건수, 이동번호들, 경고 )
});
const emit = defineEmits(['close']);

const EPS = 1e-9;
const loading = ref(true);
const saving  = ref(false);
const { errors, errorMsg, clear: clearErrors, handle } = useFormErrors(['to_warehouse_idx', 'occurred_at', 'lines']);   // lines.N.qty 는 줄 아래에
const lineErrors = ref({});   // { 'lines.N.qty': [메시지] } — N = 보낸 줄 순번
const lines      = ref([]);
const warehouses = ref([]);
const form = reactive({ to_warehouse_idx: '', occurred_at: '', remark: '' });

const toOptions = computed(() => warehouses.value.map(w => ({ value: w.warehouse_idx, label: w.label })));
const multiItem = computed(() => new Set(lines.value.map(l => l.item_idx)).size > 1);
const num       = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const sameWh    = (l) => form.to_warehouse_idx !== '' && Number(form.to_warehouse_idx) === l.warehouse_idx;
const over      = (l) => num(l.move_qty) > l.qty + EPS;
const skipWhy   = (l) => sameWh(l) ? '받는 창고와 같음' : (num(l.move_qty) <= 0 ? '수량이 없어 옮기지 않음' : '');
const sendLines = computed(() => lines.value.filter(l => !skipWhy(l)));
const hasOver   = computed(() => sendLines.value.some(over));
// 서버 오류( lines.N.qty )는 보낸 줄 순번 → 화면 줄로
function lineError(i) {
    const n = sendLines.value.indexOf(lines.value[i]);
    return n >= 0 ? (lineErrors.value[`lines.${n}.qty`]?.[0] ?? '') : '';
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('stock.balances'), { params: { idxs: props.balanceIdxs } });
        lines.value      = (data.balances ?? []).filter(b => b.qty > EPS).map(b => ({ ...b, move_qty: String(b.qty) }));
        warehouses.value = data.warehouses ?? [];
        form.occurred_at = data.now;
    } catch (e) {
        errorMsg.value = e.response?.status === 403 ? '권한이 없습니다.' : '재고를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

async function save() {
    if (form.to_warehouse_idx === '') { errors.value = { to_warehouse_idx: ['받는 창고를 고르세요.'] }; return; }
    saving.value = true; clearErrors(); lineErrors.value = {};
    const send = sendLines.value;
    try {
        const { data } = await window.axios.post(route('stock.move.saveMany'), {
            to_warehouse_idx: Number(form.to_warehouse_idx),
            occurred_at:      form.occurred_at,
            remark:           form.remark || null,
            lines:            send.map(l => ({ stock_balance_idx: l.stock_balance_idx, qty: l.move_qty })),
        });
        props.onDone?.(data.count ?? send.length, data.txn_nos ?? [], data.warnings ?? []);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            const errs = e.response.data?.errors ?? {};
            lineErrors.value = Object.fromEntries(Object.entries(errs).filter(([k]) => k.startsWith('lines.')));
        }
        handle(e, '이동하지 못했습니다.', '창고이동 권한이 없습니다.');
    } finally {
        saving.value = false;
    }
}
</script>
