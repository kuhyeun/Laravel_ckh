<!-- 현물 전환 창 ( 12-09 · 공정실적관리 작업지시 창의 [현물 전환] ) — 진행 중 지시의 공정 재공을 현물품( 품번-RP )으로 입고
     - 12-15 ( 현물수정 2차 4단계 ) : 공정별로 넣는다 — 전환 가능 = 그 공정 실적 − 다음 공정 투입 − 이미 전환 ( line.repair.ops · OpResultService::repairOps )
       마지막 수량 공정( 실적이 바로 제품 ) · 원자재출고 · 검사 공정은 빠진다 · 아직 공정에 들어가지 않은 수량은 실물이 없어 전환하지 않는다
       전환한 수량은 다음 공정에 투입할 수 없다 ( 다음 공정 한도 = 앞 공정 실적 − 앞 공정 전환 )
     - 합계가 남은 수량( 지시 − 이미 전환 − 입고된 제품 ) 이상이면 지시 완료 · 아니면 계속 진행 ( 만들 수량 = 지시 − 전환 )
       수주에서 만든 지시면 그 수주 줄에서도 빠진다 ( 다시 만든 현물은 현물수정 수주로 출하 )
     - 공정마다 현물 입고 줄 하나 · 미연결로 생긴다 → 현물수정관리 [현물 입고] 탭 [연결]로 수주에 붙인다 · 취소도 그 탭에서 -->
<template>
    <div class="flex flex-col gap-3 text-sm">

        <div class="px-3 py-2 rounded bg-gray-50 border border-gray-200 flex items-center gap-x-4 gap-y-1 flex-wrap">
            <span class="font-semibold">{{ line.wo_no }}</span>
            <span class="text-gray-600">{{ line.item_label }}</span>
            <span class="text-xs text-gray-500">지시 <b>{{ fmtNum(line.target_qty) }}</b> · 생산입고 <b>{{ fmtNum(line.received_qty) }}</b><template v-if="line.repair_qty > 0"> · 이미 현물 전환 <b>{{ fmtNum(line.repair_qty) }}</b></template> · 남은 수량 <b class="text-blue-700">{{ fmtQty(leftQty, line.spec_unit) }}</b></span>
        </div>

        <section>
            <div class="flex items-center gap-2 mb-1.5">
                <span class="text-xs font-semibold text-gray-500">공정별 전환 수량 <span class="text-red-500">*</span></span>
                <span class="text-xs text-gray-400">( 전환 가능 = 실적 − 다음 공정 투입 − 이미 전환 )</span>
            </div>
            <div class="border rounded max-h-64 overflow-auto">
                <PickTable :columns="COLUMNS" :rows="ops" row-key="work_order_op_idx" :clickable="false" empty-text="전환할 수 있는 공정이 없습니다.">
                    <template #cell-input="{ row }">
                        <BaseInput v-model="qtys[row.work_order_op_idx]" type="number" min="0" step="any" class="w-full text-right" :disabled="row.available <= 0"
                            :class="over(row) ? 'border-red-400' : ''" />
                    </template>
                    <template #cell-act="{ row }">
                        <button v-if="row.available > 0" type="button" class="text-blue-700 hover:underline" @click="qtys[row.work_order_op_idx] = row.available">전부</button>
                    </template>
                </PickTable>
            </div>
            <p class="mt-1 text-xs text-gray-500">합계 <b :class="totalQty > leftQty + 1e-9 ? 'text-red-600' : 'text-gray-800'">{{ fmtNum(totalQty) }}</b> / 남은 수량 {{ fmtNum(leftQty) }}</p>
        </section>

        <div class="grid grid-cols-3 gap-x-4 gap-y-3">
            <FormField label="받을 창고" required :error="errors.warehouse_idx">
                <WarehouseSelect v-model="form.warehouse_idx" :options="warehouses" class="w-full" placeholder="창고 선택" />
            </FormField>
            <FormField label="입고일" required :error="errors.occurred_at">
                <BaseDatePicker v-model="form.date" class="w-full" />
            </FormField>
            <div></div>
            <FormField label="사유" :error="errors.remark" class="col-span-3">
                <BaseInput v-model="form.remark" class="w-full" maxlength="200" placeholder="예 : 고객 요청으로 현물 수정" />
            </FormField>
        </div>

        <p class="text-xs text-amber-700">
            <template v-if="isAll">남은 수량을 모두 넘기므로 이 작업지시는 <b>완료</b>되고 남은 공정도 완료로 바뀝니다.</template>
            <template v-else>넣은 수량만 작업지시에서 빠지고 작업지시는 <b>계속 진행</b>합니다. ( 남은 {{ fmtNum(restQty) }} 생산 · 전환한 수량은 다음 공정에 투입할 수 없습니다 )</template>
            수주에서 만든 지시면 그 수주의 남은 출하에서도 빠집니다.<br>
            현물은 <b>미연결</b>로 입고됩니다 — 현물수정관리 [현물 입고] 탭에서 수주에 [연결]하세요. 되돌리기( 입고 취소 )도 그 탭에서 합니다.</p>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving || totalQty <= 0" @click="save">현물 전환</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { todayYmd } from '@core/Utils/calendar';
import { showAlert } from '@core/Utils/message';
import { fmtNum, fmtQty } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    line:       { type: Object, required: true },            // opResult.show 의 line ( repair.ops 포함 )
    warehouses: { type: Array, default: () => [] },
    onSaved:    { type: Function, default: null },           // ( 전표 번호, 경고 )
});
const emit = defineEmits(['close']);

const COLUMNS = [
    { key: 'op_name', label: '공정' },
    { key: 'qty', label: '실적', width: 'w-20', align: 'right', format: r => fmtNum(r.qty) },
    { key: 'used', label: '다음 공정 투입', width: 'w-24', align: 'right', format: r => fmtNum(r.used), cellClass: 'text-gray-500' },
    { key: 'repair_qty', label: '이미 전환', width: 'w-20', align: 'right', format: r => (r.repair_qty > 0 ? fmtNum(r.repair_qty) : '-'), cellClass: 'text-gray-500' },
    { key: 'available', label: '전환 가능', width: 'w-20', align: 'right', format: r => fmtNum(r.available), cellClass: r => (r.available > 0 ? 'font-medium text-blue-700' : 'text-gray-400') },
    { key: 'input', label: '전환할 수량', width: 'w-28' },
    { key: 'act', label: '', width: 'w-12', align: 'center' },
];

const ops     = computed(() => props.line.repair?.ops ?? []);
const leftQty = computed(() => Number(props.line.repair?.left_qty ?? 0));
const qtys    = reactive({});
const num     = (v) => Number(v) || 0;
const over    = (r) => num(qtys[r.work_order_op_idx]) > r.available + 1e-9;
const totalQty = computed(() => ops.value.reduce((t, r) => t + num(qtys[r.work_order_op_idx]), 0));
// 남은 수량을 다 넘기는가 ( 다 넘기면 지시 완료 · 아니면 계속 진행 )
const restQty = computed(() => Math.max(0, leftQty.value - totalQty.value));
const isAll   = computed(() => totalQty.value > 0 && restQty.value <= 1e-9);

const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const form = reactive({ warehouse_idx: '', date: todayYmd(), remark: '' });

// 시각 = 고른 날 + 지금 시:분 ( 현물 입고 창과 같다 )
function occurredAt() {
    const d = new Date();
    return `${form.date} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

async function save() {
    errorMsg.value = '';
    errors.value   = {};
    const bad = ops.value.find(over);
    if (bad) {
        errorMsg.value = `${bad.op_name} : 전환할 수 있는 수량은 ${fmtNum(bad.available)} 입니다.`;
        return;
    }
    if (totalQty.value > leftQty.value + 1e-9) {
        errorMsg.value = `전환 합계( ${fmtNum(totalQty.value)} )가 남은 수량( ${fmtNum(leftQty.value)} )보다 많습니다.`;
        return;
    }
    const picked = ops.value.filter(r => num(qtys[r.work_order_op_idx]) > 0);
    const text   = picked.map(r => `${r.op_name} ${fmtNum(qtys[r.work_order_op_idx])}`).join(' · ');
    const ok = await showAlert('현물 전환', isAll.value
        ? `${props.line.wo_no} 의 남은 수량을 모두 현물품으로 입고합니다. ( ${text} )\n작업지시와 남은 공정은 완료로 바뀝니다. ( 입고 취소하면 다시 열립니다 )`
        : `${props.line.wo_no} 에서 ${fmtNum(totalQty.value)} 을 현물품으로 입고합니다. ( ${text} )\n작업지시는 계속 진행합니다. ( 남은 ${fmtNum(restQty.value)} 생산 )`, 'warning', 'confirm');
    if (!ok.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('production.opResult.repairWip'), {
            work_order_idx: props.line.work_order_idx,
            ops:            picked.map(r => ({ work_order_op_idx: r.work_order_op_idx, qty: qtys[r.work_order_op_idx] })),
            warehouse_idx:  form.warehouse_idx || null,
            occurred_at:    form.date ? occurredAt() : '',
            remark:         form.remark || null,
        });
        props.onSaved?.(data.txn_no, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors ?? {};
            const shown = ['warehouse_idx', 'occurred_at', 'remark'];
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !shown.includes(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errorMsg.value = status === 403 ? '권한이 없습니다.' : '현물 전환에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
