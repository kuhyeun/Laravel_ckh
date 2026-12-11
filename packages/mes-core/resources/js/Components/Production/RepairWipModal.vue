<!-- 현물 전환 창 ( 12-09 · 공정실적관리 작업지시 창의 [현물 전환] ) — 진행 중 지시를 멈추고( 완료 ) 남은 수량을 현물품( 품번-RP )으로 입고
     - 처리는 현물수정관리 [현물 입고] 의 「공정 중」과 같다 ( RepairStockService · production.opResult.repairWip )
     - 취소는 현물수정관리 [현물 입고] 탭에서만 -->
<template>
    <div class="flex flex-col gap-3 text-sm">
        <p v-if="errorMsg" class="px-3 py-2 rounded bg-red-50 text-red-600 text-xs whitespace-pre-line">{{ errorMsg }}</p>

        <div class="px-3 py-2 rounded bg-gray-50 border border-gray-200 flex items-center gap-x-4 gap-y-1 flex-wrap">
            <span class="font-semibold">{{ line.wo_no }}</span>
            <span class="text-gray-600">{{ line.item_label }}</span>
            <span class="text-xs text-gray-500">지시 <b>{{ fmtNum(line.target_qty) }}</b> · 생산입고 <b>{{ fmtNum(line.received_qty) }}</b> · 남은 수량 <b class="text-blue-700">{{ fmtQty(line.repair.left_qty, line.spec_unit) }}</b></span>
        </div>

        <div class="grid grid-cols-3 gap-x-4 gap-y-3">
            <FormField label="수량" required :error="errors.qty">
                <BaseInput v-model="form.qty" type="number" min="0" step="any" class="w-full text-right" />
            </FormField>
            <FormField label="받을 창고" required :error="errors.warehouse_idx">
                <WarehouseSelect v-model="form.warehouse_idx" :options="warehouses" class="w-full" placeholder="창고 선택" />
            </FormField>
            <FormField label="입고일" required :error="errors.occurred_at">
                <BaseDatePicker v-model="form.date" class="w-full" />
            </FormField>
            <FormField label="사유" :error="errors.remark" class="col-span-3">
                <BaseInput v-model="form.remark" class="w-full" maxlength="200" placeholder="예 : 고객 요청으로 현물 수정" />
            </FormField>
        </div>

        <p class="text-xs text-amber-700">저장하면 이 작업지시는 <b>완료</b>되고 남은 공정도 완료로 바뀝니다. 이미 생산입고 된 제품은 그대로입니다.<br>
            되돌리려면 현물수정관리 [현물 입고] 탭에서 입고 취소하세요. ( 지시가 다시 열립니다 )</p>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">현물 전환</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { todayYmd } from '@core/Utils/calendar';
import { showAlert } from '@core/Utils/message';
import { fmtNum, fmtQty } from '@core/Utils/format';

const props = defineProps({
    line:       { type: Object, required: true },            // opResult.show 의 line ( repair 포함 )
    warehouses: { type: Array, default: () => [] },
    onSaved:    { type: Function, default: null },           // ( 전표 번호, 경고 )
});
const emit = defineEmits(['close']);

const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
const form = reactive({ qty: props.line.repair?.left_qty ?? '', warehouse_idx: '', date: todayYmd(), remark: '' });

// 시각 = 고른 날 + 지금 시:분 ( 현물 입고 창과 같다 )
function occurredAt() {
    const d = new Date();
    return `${form.date} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

async function save() {
    errorMsg.value = '';
    errors.value   = {};
    const ok = await showAlert('현물 전환', `${props.line.wo_no} 를 멈추고( 완료 ) ${fmtNum(form.qty)} 을 현물품으로 입고합니다.\n남은 공정은 완료로 바뀝니다. ( 입고 취소하면 다시 열립니다 )`, 'warning', 'confirm');
    if (!ok.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('production.opResult.repairWip'), {
            work_order_idx: props.line.work_order_idx,
            qty:            form.qty,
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
            const shown = ['qty', 'warehouse_idx', 'occurred_at', 'remark'];
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !shown.includes(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errorMsg.value = status === 403 ? '권한이 없습니다.' : '현물 전환에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
