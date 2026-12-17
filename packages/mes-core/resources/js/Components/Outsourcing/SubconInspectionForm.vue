<!-- 외주 품질검사 창 ( 14004 ) — 모달 본체. 외주 입고( 검사대기 ) 행에서 연다
     - 합격 + 불합격 = 입고 수량 → [검사완료] : 합격분만 외주 공정 실적 ( 20 중 2 불량 → 18 ) · 불합격분은 불량 기록 ( 유형 필수 )
     - 검사완료된 건은 결과만 보여 준다 ( 되돌리려면 외주 입고에서 입고 취소 )
     - 결과 옆 [수정] ( 11-25 · 쓰기 권한 ) : 검사일시만 고친다 — 완료 · 외주 공정 실적 시각도 같이 ( 제품 입고까지 했으면 원장 일시도 → 확인 창 ) -->
<template>
    <div class="mt-3 text-sm">
        <div class="grid grid-cols-3 gap-x-4 gap-y-1.5 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/70">
            <div><span class="text-xs text-gray-500">외주 입고</span><p>{{ receipt.receipt_no }} · {{ receipt.received_at }}</p></div>
            <div><span class="text-xs text-gray-500">외주처</span><p>{{ receipt.partner_name }}</p></div>
            <div><span class="text-xs text-gray-500">{{ receipt.wo_no ? '외주 공정' : '작업 내용' }}</span><p>{{ receipt.process_name || '—' }}</p></div>
            <div><span class="text-xs text-gray-500">작업지시</span><p :class="receipt.wo_no ? '' : 'text-violet-700'">{{ receipt.wo_no ?? '품목 외주' }}</p></div>
            <div class="col-span-2"><span class="text-xs text-gray-500">품목</span><p>{{ itemLabel(receipt) }}</p></div>
            <div><span class="text-xs text-gray-500">입고 수량</span><p class="font-semibold">{{ fmtQty(receipt.receipt_qty, receipt.spec_unit) }}</p></div>
        </div>


        <div v-if="receipt.status === 'WAIT'" class="mt-4 grid grid-cols-[repeat(3,minmax(0,1fr))_13rem] gap-x-4 gap-y-3">
            <div>
                <label class="lbl">합격 <span class="text-red-500">*</span></label>
                <BaseInput v-model="form.pass_qty" type="number" min="0" class="w-full text-right" :disabled="!canWrite"  />
                <FieldError :error="errors.pass_qty" />
            </div>
            <div>
                <label class="lbl">불합격</label>
                <BaseInput :model-value="form.fail_qty" class="w-full text-right" disabled title="아래 불량 내역 합계" />
                <p class="text-[11px] mt-0.5" :class="sumOk ? 'text-gray-400' : 'text-red-500'">합 {{ fmtNum(sum) }} / 입고 {{ fmtNum(receipt.receipt_qty) }}</p>
            </div>
            <div>
                <label class="lbl">검사자 <span class="text-red-500">*</span></label>
                <UserSelect v-model="form.inspector_idx" :users="inspectors" placeholder="검사자 선택" class="w-full" :disabled="!canWrite" />
            </div>
            <div>
                <label class="lbl">검사일시 <span class="text-red-500">*</span></label>
                <BaseDatePicker v-model="form.inspected_at" mode="datetime" class="w-full" :disabled="!canWrite" />
                <FieldError :error="errors.inspected_at" />
            </div>
            <InspectionTimeFields :form="form" :errors="errors" :disabled="!canWrite" />
            <!-- 불량 내역 ( 11-12 — 처음엔 줄 없이 · [+ 줄] 의 수량 합 = 불합격 ) -->
            <div class="col-span-4">
                <DefectRows v-model="form.defects" :type-options="options('DEFECT_TYPE')" :errors="errors" :disabled="!canWrite" placeholder="예: 도금 얼룩 2개" @total="onDefects" />
            </div>
            <div class="col-span-4">
                <label class="lbl">비고</label>
                <BaseInput v-model="form.remark" class="w-full" :disabled="!canWrite" />
            </div>
            <p class="col-span-4 text-xs text-gray-400">{{ receipt.wo_no ? '합격 수량만 외주 공정 실적( 재고 · 다음 공정 기준 )으로 들어갑니다.' : '합격 수량만 받을 품목의 새 LOT 로 재고에 들어갑니다. ( 품목 외주 )' }} 불합격분은 불량으로 기록됩니다.</p>
        </div>

        <div v-else-if="inspection" class="mt-4 px-3 py-2.5 rounded border" :class="inspection.fail_qty > 0 ? 'border-amber-200 bg-amber-50' : 'border-green-200 bg-green-50'">
            <p class="font-medium">합격 {{ fmtNum(inspection.pass_qty) }} · 불합격 {{ fmtNum(inspection.fail_qty) }}</p>
            <p class="text-xs text-gray-600 mt-0.5">검사자 {{ inspection.inspector_name }} · <InlineDateEdit :value="inspection.inspected_at" mode="datetime" field="inspected_at" label="검사일시" :url="route('outsourcing.inspection.editDate', receipt.subcon_receipt_idx)" :warning="dateWarning" :can-edit="canWrite && receipt.status === 'DONE' && !inspection.is_canceled" class="ml-0.5" @saved="loadInspection()" /><template v-if="inspection.defect_type || inspection.reason"> · 불량 : {{ [inspection.defect_type, inspection.reason].filter(Boolean).join(' — ') }}</template></p>
            <p class="text-xs text-gray-600 mt-0.5">검사 시간 <InspectionTimeText :insp="inspection" :base="inspection.inspected_at" route-name="outsourcing.inspection.time.editDate" :can-edit="canWrite" @saved="loadInspection()" /></p>
            <p v-if="inspection.remark" class="text-xs text-gray-500 mt-0.5">{{ inspection.remark }}</p>
        </div>
        <p v-else class="mt-4 text-gray-500">{{ receipt.status === 'CANCELED' ? '취소된 입고입니다.' : '검사 없이 입고 완료된 건입니다.' }}</p>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
            <BaseButton v-if="canWrite && receipt.status === 'WAIT'" size="sm" variant="primary" :disabled="saving || !sumOk" @click="save">{{ saving ? '처리 중…' : '검사완료' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import DefectRows from '@core/Components/Quality/DefectRows.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { fmtNum, fmtQty, itemLabel } from '@core/Utils/format';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import InspectionTimeFields from '@core/Components/Quality/InspectionTimeFields.vue';
import InspectionTimeText from '@core/Components/Quality/InspectionTimeText.vue';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    receipt:    { type: Object,   required: true },   // 외주 입고 행
    inspectors: { type: Array,    default: () => [] },
    me:         { type: [Number, String], default: '' },
    now:        { type: String,   default: '' },
    canWrite:   { type: Boolean,  default: false },
    showRoute:  { type: String,   default: 'outsourcing.inspection.show' },
    onDone:     { type: Function, default: null },
});
const emit = defineEmits(['close']);
const { options } = useCommonCode(['DEFECT_TYPE']);

const form = reactive({ pass_qty: String(props.receipt.receipt_qty), fail_qty: '0', defects: [], inspector_idx: props.me ?? '', inspected_at: props.now, started_at: props.now, ended_at: '', remark: '' });
const num   = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const sum   = computed(() => num(form.pass_qty) + num(form.fail_qty));
const sumOk = computed(() => Math.abs(sum.value - num(props.receipt.receipt_qty)) < 0.000001);
// 불합격 = 불량 내역 합계 → 합격 = 입고 − 불합격 ( 11-12 )
function onDefects(t) {
    form.fail_qty = String(t);
    const r = +(num(props.receipt.receipt_qty) - t).toFixed(6);
    if (r >= 0) form.pass_qty = String(r);
}

const inspection = ref(null);
const saving   = ref(false);
const { errors, errorMsg, clear, handle } = useFormErrors(['pass_qty', 'inspected_at', 'started_at', 'ended_at', 'defect_type_code', 'reason', 'defects']);

async function loadInspection() {
    try {
        const { data } = await window.axios.get(route(props.showRoute, props.receipt.subcon_receipt_idx));
        inspection.value = data.inspection;
    } catch (e) {
        errorMsg.value = '검사 결과를 불러오지 못했습니다.';
    }
}
onMounted(() => { if (props.receipt.status !== 'WAIT') loadInspection(); });

// 검사일시 수정 ( 11-25 · 결과 칸에서 그 자리에서 — InlineDateEdit ) — 입고 완료 · 외주 공정 실적 시각도 같이 ( 서버 )
//   저장되면 검사 결과를 다시 불러온다 ( 목록은 다음 조회 때 · 알림은 InlineDateEdit 가 띄운다 )
const dateWarning = computed(() => inspection.value?.run_received
    ? '합격분 외주 공정 실적 · 재공 이력 시각과 제품을 입고한 일시( 재고 원장 )도 같이 바뀝니다.\n그 날짜 기준 재고 · 수불 결과가 달라질 수 있습니다.'
    : (inspection.value?.has_run ? '합격분 외주 공정 실적 · 재공 이력 시각도 같이 바뀝니다.' : ''));

async function save() {
    saving.value = true; clear();
    try {
        await window.axios.post(route('outsourcing.inspection.save', props.receipt.subcon_receipt_idx), {
            pass_qty: form.pass_qty === '' ? null : form.pass_qty,
            fail_qty: form.fail_qty === '' ? 0 : form.fail_qty,
            defects: num(form.fail_qty) > 0 ? form.defects.map(r => ({ defect_type_code: r.defect_type_code || null, qty: r.qty === '' ? null : r.qty, reason: r.reason || null })) : [],
            inspector_idx: form.inspector_idx === '' ? null : Number(form.inspector_idx),
            inspected_at: form.inspected_at,
            started_at: form.started_at,
            ended_at: form.ended_at,
            remark: form.remark || null,
        });
        props.onDone?.(`${props.receipt.receipt_no} 검사완료 — 합격 ${fmtNum(form.pass_qty)} 입고했습니다.`);
        emit('close');
    } catch (e) {
        handle(e, '검사완료하지 못했습니다.');
    } finally {
        saving.value = false;
    }
}
</script>

<style scoped>
.lbl { display: block; margin-bottom: 0.25rem; font-size: 13px; font-weight: 500; color: #000; }
</style>
