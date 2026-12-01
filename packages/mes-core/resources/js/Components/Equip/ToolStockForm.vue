<!-- 공구 입고 · 출고 ( 11-30 · 공구 관리 ) — 모달 본체 · 한 번에 공구 하나
     - mode IN  : 구매 외 입고 ( 사유 : 반납 · 기타 ) — 구매 입고는 입고관리에서 · 창고는 직전에 고른 창고( 이 브라우저 )
     - mode OUT : 출고 ( 사유 : 지급 · 폐기 · 기타 ) — 창고는 재고가 있는 창고만( 재고 수량 함께 ) · 그 창고 재고보다 많이 뺄 수 없다( 서버도 )
                  설비 기본값 = 공구의 주 사용 설비 · 작업자 기본값 = 나
     - 공구를 고르면 창고별 재고를 다시 읽는다 ( 서버 show ) -->
<template>
    <div class="mt-3 text-sm">
        <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>

        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            <FormField label="공구" required class="col-span-2" :error="errors.item_idx">
                <ItemPicker v-model="form.item_idx" :remote="TOOL_REMOTE" :current="current" placeholder="공구 선택" @select="onPick" />
            </FormField>

            <FormField label="사유" required class="col-span-2" :error="errors.reason">
                <div class="flex gap-1.5">
                    <button v-for="(label, key) in reasons" :key="key" type="button" class="h-8 px-4 rounded border text-sm"
                        :class="form.reason === key ? (isOut ? 'border-red-500 bg-red-50 text-red-700 font-semibold' : 'border-blue-500 bg-blue-50 text-blue-700 font-semibold') : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-50'"
                        @click="form.reason = key">{{ label }}</button>
                </div>
            </FormField>

            <FormField label="창고" required :error="errors.warehouse_idx">
                <BaseSelect v-if="isOut" v-model="form.warehouse_idx" :options="outWarehouseOptions" class="w-full" :placeholder="form.item_idx ? '재고가 없습니다' : '공구를 먼저 고르세요'" />
                <WarehouseSelect v-else v-model="form.warehouse_idx" :options="warehouses" class="w-full" @update:model-value="rememberWarehouse" />
            </FormField>
            <FormField label="수량" required :error="errors.qty">
                <div class="flex items-center gap-1.5">
                    <BaseInput v-model="form.qty" type="number" min="0" class="w-full text-right" placeholder="0" />
                    <span class="shrink-0 text-gray-500">{{ unit }}</span>
                </div>
                <p v-if="isOut && form.warehouse_idx !== ''" class="mt-0.5 text-[11px]" :class="overStock ? 'text-red-600' : 'text-gray-400'">
                    이 창고 재고 {{ fmtNum(haveQty) }} {{ unit }}{{ overStock ? ' — 재고보다 많습니다' : '' }}
                </p>
            </FormField>

            <FormField v-if="isOut" label="설비" :error="errors.equipment_idx">
                <BaseSelect v-model="form.equipment_idx" :options="equipmentOptions" class="w-full" />
            </FormField>
            <FormField :label="isOut ? '작업자' : '반납자'" :class="isOut ? '' : 'col-span-2'" :error="errors.worker_idx">
                <UserSelect v-model="form.worker_idx" :users="users" empty-label="( 없음 )" class="w-full" />
            </FormField>

            <FormField :label="isOut ? '출고일시' : '입고일시'" required :error="errors.occurred_at">
                <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-full" />
            </FormField>
            <FormField label="비고" :error="errors.remark">
                <BaseInput v-model="form.remark" class="w-full" maxlength="200" />
            </FormField>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton :variant="isOut ? 'danger' : 'primary'" size="sm" :disabled="saving" @click="save">{{ isOut ? '출고' : '입고' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { fmtNum } from '@core/Utils/format';
import { todayYmd } from '@core/Utils/calendar';

const props = defineProps({
    mode:       { type: String,   default: 'IN' },    // IN | OUT
    tool:       { type: Object,   default: null },    // 목록에서 고른 공구 ( 있으면 채워 연다 )
    opts:       { type: Object,   default: () => ({}) },   // 서버 formData ( warehouses · equipments · users · in_reasons · out_reasons · me )
    onSaved:    { type: Function, default: null },
});
const emit = defineEmits(['close']);

const isOut      = computed(() => props.mode === 'OUT');
const reasons    = computed(() => (isOut.value ? props.opts.out_reasons : props.opts.in_reasons) ?? {});
const warehouses = computed(() => props.opts.warehouses ?? []);
const users      = computed(() => props.opts.users ?? []);
const TOOL_REMOTE = { types: ['TOOL'] };
const WH_KEY = 'mes.tool.warehouse';   // 직전에 고른 입고 창고 ( 이 브라우저만 )

const nowLocal = () => { const d = new Date(); return `${todayYmd()}T${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`; };
const form = reactive({
    item_idx: props.tool?.item_idx ?? '', reason: isOut.value ? 'ISSUE' : 'RETURN', warehouse_idx: '', qty: '',
    equipment_idx: props.tool?.equipment_idx ?? '', worker_idx: props.opts.me ?? '', occurred_at: nowLocal(), remark: '',
});
const current  = ref(props.tool ? { item_code: props.tool.item_code, item_name: props.tool.item_name, spec: props.tool.spec } : null);
const unit     = ref(props.tool?.spec_unit ?? '');
const balances = ref([]);

// ---- 창고 ----
function savedWarehouse() {
    let saved = null;
    try { saved = Number(localStorage.getItem(WH_KEY)) || null; } catch (e) { saved = null; }
    return warehouses.value.some(w => w.warehouse_idx === saved) ? saved : (warehouses.value[0]?.warehouse_idx ?? '');
}
function rememberWarehouse(v) {
    try { localStorage.setItem(WH_KEY, String(v)); } catch (e) { /* 저장 못 해도 그만 */ }
}
const outWarehouseOptions = computed(() => balances.value.filter(b => b.qty > 0).map(b => ({ value: b.warehouse_idx, label: `${b.warehouse_name} ( ${fmtNum(b.qty)} ${unit.value} )` })));
const haveQty   = computed(() => balances.value.find(b => b.warehouse_idx === Number(form.warehouse_idx))?.qty ?? 0);
const overStock = computed(() => Number(form.qty) > haveQty.value + 1e-9);

const equipmentOptions = computed(() => [{ value: '', label: '( 없음 )' }, ...(props.opts.equipments ?? []).map(e => ({ value: e.equipment_idx, label: `${e.equipment_name} [${e.equipment_code}]` }))]);

// ---- 공구 고르기 → 창고별 재고 ----
async function loadTool(itemIdx) {
    balances.value = [];
    if (!itemIdx) return;
    try {
        const { data } = await window.axios.get(route('equip.tool.show', itemIdx));
        balances.value = data.balances ?? [];
        unit.value = data.tool.spec_unit ?? '';
        if (isOut.value) {
            const top = [...balances.value].filter(b => b.qty > 0).sort((a, b) => b.qty - a.qty)[0];
            form.warehouse_idx = top?.warehouse_idx ?? '';
            if (data.tool.equipment_idx) form.equipment_idx = data.tool.equipment_idx;
        }
    } catch (e) {
        errorMsg.value = '공구 재고를 불러오지 못했습니다.';
    }
}
function onPick(row) {
    current.value = row ? { item_code: row.item_code, item_name: row.item_name, spec: row.spec } : null;
    unit.value = row?.spec_unit ?? '';
    loadTool(row?.item_idx);
}

// ---- 저장 ----
const { errors, errorMsg, clear, handle } = useFormErrors(['item_idx', 'reason', 'warehouse_idx', 'qty', 'equipment_idx', 'worker_idx', 'occurred_at', 'remark']);
const saving = ref(false);

async function save() {
    saving.value = true;
    clear();
    try {
        const { data } = await window.axios.post(route(isOut.value ? 'equip.tool.out' : 'equip.tool.in'), {
            item_idx:      form.item_idx === '' ? null : Number(form.item_idx),
            warehouse_idx: form.warehouse_idx === '' ? null : Number(form.warehouse_idx),
            qty:           form.qty,
            reason:        form.reason,
            equipment_idx: isOut.value && form.equipment_idx !== '' ? Number(form.equipment_idx) : null,
            worker_idx:    form.worker_idx === '' || form.worker_idx === null ? null : Number(form.worker_idx),
            occurred_at:   form.occurred_at,
            remark:        form.remark || null,
        });
        props.onSaved?.(data);
        emit('close');
    } catch (e) {
        handle(e, isOut.value ? '출고하지 못했습니다.' : '입고하지 못했습니다.', '권한이 없습니다.');
    } finally {
        saving.value = false;
    }
}

onMounted(() => {
    if (!isOut.value) form.warehouse_idx = savedWarehouse();
    if (form.item_idx) loadTool(form.item_idx);
});
</script>
