<!-- 잔재 입고 창 ( 12-14 · 반납 탭 머리줄 [잔재 입고] — 전에는 반납 목록 아래 줄 ) — docs/screens/50-생산.md §15-1
     - 쓰고 남은 토막을 다른 품목( 규격이 다른 자재 )으로 창고에 넣는다 · 원 자재 수량은 그대로( 통째로 소모 )
     - 잔재 하나 = 두 줄 ( 12-14 ) : 위 원 자재( 이 지시가 출고한 LOT · 60% 폭 ) / 아래 잔재 품목( 검색 · 새 자재 등록 ) · 수량 · 창고 — [+ 잔재] 로 더하기
     - [입고] → 패널의 onSave( { occurred_at, remark, lines } ) — 성공하면 '' · 실패하면 오류 문구 ( 창은 그대로 ) -->
<template>
    <div class="flex flex-col gap-3 text-sm">
        <p class="text-xs text-gray-500">쓰고 남은 토막을 다른 품목( 규격이 다른 자재 )으로 창고에 넣습니다. 원 자재 수량은 그대로입니다. 새 LOT 은 원 LOT 의 잔재로 이어집니다.</p>

        <div>
            <div class="flex items-center mb-1.5">
                <span class="text-xs font-semibold text-gray-600">잔재 <span class="font-normal text-gray-400">{{ rows.length }}줄</span></span>
                <div class="flex-1"></div>
                <BaseButton size="sm" variant="secondary" :disabled="saving" @click="addRow">+ 잔재</BaseButton>
            </div>
            <!-- 12-14 : 잔재 하나 = 두 줄 — 위 원 자재( 넓게 · 60% ) / 아래 잔재 품목 · 수량 · 창고 ( 원 자재 이름 · LOT 이 길어 한 줄 표에선 잘렸다 ) -->
            <div class="border rounded divide-y divide-gray-200 text-xs">
                <p v-if="!rows.length" class="px-2 py-4 text-center text-gray-400">[+ 잔재] 로 줄을 더하세요.</p>
                <div v-for="(r, i) in rows" :key="r._key" class="px-2 py-2 space-y-1.5" :class="i % 2 ? 'bg-gray-50/60' : ''">
                    <div class="flex items-center gap-2">
                        <span class="w-16 shrink-0 text-gray-500">원 자재 <span class="text-red-500">*</span></span>
                        <BaseSelect v-model="r.source" :options="sourceOptions" size="md" class="w-[60%]" placeholder="출고한 LOT" />
                        <!-- 출고 수량 ( 12-14 · 보기만 — 고칠 수 없다 ) : 고른 원 자재 LOT 을 이 지시가 낸 수량 -->
                        <span class="shrink-0 text-gray-500 ml-2">출고</span>
                        <span class="w-28 shrink-0 h-[30px] px-2 inline-flex items-center justify-end rounded border border-gray-200 bg-gray-100 text-gray-700 tabular-nums select-none"
                            title="이 작업지시가 낸 수량 ( 고칠 수 없습니다 )">{{ sourceOf(r) ? `${fmtNum(sourceOf(r).issued)} ${sourceOf(r).spec_unit ?? ''}` : '—' }}</span>
                        <div class="flex-1"></div>
                        <button type="button" class="inline-flex items-center h-[30px] px-1.5 text-gray-400 hover:text-red-500" title="이 잔재 빼기" @click="rows.splice(i, 1)">✕</button>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="w-16 shrink-0 text-gray-500">잔재 품목 <span class="text-red-500">*</span></span>
                        <ItemPicker v-model="r.item_idx" :remote="{ types: ['MATERIAL'] }" :exclude="sourceItemOf(r) ? [sourceItemOf(r)] : []" :can-create="canCreateItem" class="flex-1 min-w-0" placeholder="찾거나 새 자재로 등록" />
                        <span class="shrink-0 text-gray-500 ml-2">수량 <span class="text-red-500">*</span></span>
                        <BaseInput v-model="r.qty" type="number" min="0" size="md" class="w-24 shrink-0 text-right" />
                        <span class="shrink-0 text-gray-500 ml-2">창고 <span class="text-red-500">*</span></span>
                        <WarehouseSelect v-model="r.warehouse_idx" :options="warehouses" size="md" class="w-36 shrink-0" />
                        <span class="w-[30px] shrink-0"></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- 12-14 : 일시 칸이 11rem 칸보다 넓어 메모와 겹쳤다 → 일시는 제 폭( shrink-0 ) · 메모가 나머지 -->
        <div class="flex items-start gap-4">
            <FormField label="입고일시" required class="shrink-0">
                <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-52" />
            </FormField>
            <FormField label="메모" class="flex-1 min-w-0">
                <BaseInput v-model="form.remark" class="w-full" maxlength="200" placeholder="예 : 절단 후 남은 토막" />
            </FormField>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving || !rows.length" @click="save">{{ saving ? '입고 중…' : `잔재 입고${rows.length ? ` ( ${rows.length} )` : ''}` }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { toastErrors } from '@core/Composables/useFormErrors';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    lots:          { type: Array, default: () => [] },     // 이 지시가 출고한 ( 품목 · LOT ) — 반납 목록의 lots
    warehouses:    { type: Array, default: () => [] },
    canCreateItem: { type: Boolean, default: false },
    now:           { type: String, default: '' },
    onSave:        { type: Function, required: true },     // async ( { occurred_at, remark, lines } ) → 오류 문구( 없으면 '' )
});
const emit = defineEmits(['close']);

const num    = (v) => { const n = Number(v); return Number.isFinite(n) && n > 0 ? n : 0; };
const form   = reactive({ occurred_at: props.now, remark: '' });
const saving = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);

const sourceOptions = computed(() => props.lots.map(l => ({ value: l.key, label: `${l.item_code} ${l.item_name}${l.lot_no ? ' · ' + l.lot_no : ''}` })));
const sourceOf      = (r) => props.lots.find(l => l.key === r.source) ?? null;
const sourceItemOf  = (r) => sourceOf(r)?.item_idx ?? null;

let seq = 0;
const rows = ref([]);
function addRow() {
    const first = props.lots[0];
    rows.value.push(reactive({ _key: ++seq, source: props.lots.length === 1 ? first.key : '', item_idx: '', qty: '', warehouse_idx: first?.warehouse_idx ?? props.warehouses[0]?.warehouse_idx ?? '' }));
}
addRow();   // 처음 한 줄

async function save() {
    if (saving.value) return;
    errorMsg.value = '';
    const bad = rows.value.findIndex(r => !sourceOf(r) || !r.item_idx || !(num(r.qty) > 0) || r.warehouse_idx === '');
    if (bad >= 0) { errorMsg.value = `${bad + 1}번째 잔재 : 원 자재 · 잔재 품목 · 수량 · 창고를 모두 넣으세요.`; return; }
    if (!form.occurred_at) { errorMsg.value = '입고일시를 넣으세요.'; return; }
    saving.value = true;
    try {
        const err = await props.onSave({
            occurred_at: form.occurred_at, remark: form.remark?.trim() || null,
            lines: rows.value.map(r => ({
                source_item_idx: sourceOf(r).item_idx, source_lot_idx: sourceOf(r).lot_idx,
                item_idx: Number(r.item_idx), qty: String(r.qty), warehouse_idx: Number(r.warehouse_idx),
            })),
        });
        if (err) { errorMsg.value = err; return; }
        emit('close');
    } finally {
        saving.value = false;
    }
}
</script>
