<!-- 현물 전환 창 ( 12-09 · 공정실적관리 작업지시 창의 [현물 전환] ) — 진행 중 지시의 남은 수량 중 일부 · 전부를 현물품( 품번-RP )으로 입고
     - 12-14 : 일부만 넘기면 지시는 그대로 진행 ( 만들 수량 = 지시 − 현물 전환 ) · 남은 수량을 다 넘기면 지시 완료
               수주에서 만든 지시면 그 수주 줄에서도 빠진다 ( 다시 만든 현물은 현물수정 수주로 출하 )
     - 처리는 현물수정관리 [현물 입고] 의 「공정 중」과 같다 ( RepairStockService · production.opResult.repairWip )
     - 취소는 현물수정관리 [현물 입고] 탭에서만 -->
<template>
    <div class="flex flex-col gap-3 text-sm">

        <div class="px-3 py-2 rounded bg-gray-50 border border-gray-200 flex items-center gap-x-4 gap-y-1 flex-wrap">
            <span class="font-semibold">{{ line.wo_no }}</span>
            <span class="text-gray-600">{{ line.item_label }}</span>
            <span class="text-xs text-gray-500">지시 <b>{{ fmtNum(line.target_qty) }}</b> · 생산입고 <b>{{ fmtNum(line.received_qty) }}</b><template v-if="line.repair_qty > 0"> · 이미 현물 전환 <b>{{ fmtNum(line.repair_qty) }}</b></template> · 남은 수량 <b class="text-blue-700">{{ fmtQty(line.repair.left_qty, line.spec_unit) }}</b></span>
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

        <!-- 12-14 : 일부만 넘기면 지시는 계속 · 다 넘기면 완료 -->
        <p class="text-xs text-amber-700">
            <template v-if="isAll">남은 수량을 모두 넘기므로 이 작업지시는 <b>완료</b>되고 남은 공정도 완료로 바뀝니다.</template>
            <template v-else>넣은 수량만 작업지시에서 빠지고 작업지시는 <b>계속 진행</b>합니다. ( 남은 {{ fmtNum(restQty) }} 은 그대로 생산 )</template>
            이미 생산입고 된 제품은 그대로입니다. 수주에서 만든 지시면 그 수주의 남은 출하에서도 빠집니다.<br>
            되돌리려면 현물수정관리 [현물 입고] 탭에서 입고 취소하세요.</p>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">현물 전환</BaseButton>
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
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { todayYmd } from '@core/Utils/calendar';
import { showAlert } from '@core/Utils/message';
import { fmtNum, fmtQty } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    line:       { type: Object, required: true },            // opResult.show 의 line ( repair 포함 )
    warehouses: { type: Array, default: () => [] },
    onSaved:    { type: Function, default: null },           // ( 전표 번호, 경고 )
});
const emit = defineEmits(['close']);

const saving   = ref(false);
// 12-14 : 남은 수량을 다 넘기는가 ( 다 넘기면 지시 완료 · 아니면 계속 진행 )
const restQty = computed(() => Math.max(0, Number(props.line.repair?.left_qty ?? 0) - (Number(form.qty) || 0)));
const isAll   = computed(() => (Number(form.qty) || 0) > 0 && restQty.value <= 1e-9);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const form = reactive({ qty: props.line.repair?.left_qty ?? '', warehouse_idx: '', date: todayYmd(), remark: '' });

// 시각 = 고른 날 + 지금 시:분 ( 현물 입고 창과 같다 )
function occurredAt() {
    const d = new Date();
    return `${form.date} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

async function save() {
    errorMsg.value = '';
    errors.value   = {};
    const ok = await showAlert('현물 전환', isAll.value
        ? `${props.line.wo_no} 의 남은 ${fmtNum(form.qty)} 을 모두 현물품으로 입고합니다.\n작업지시와 남은 공정은 완료로 바뀝니다. ( 입고 취소하면 다시 열립니다 )`
        : `${props.line.wo_no} 에서 ${fmtNum(form.qty)} 을 현물품으로 입고합니다.\n작업지시는 계속 진행합니다. ( 남은 ${fmtNum(restQty.value)} 생산 )`, 'warning', 'confirm');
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
