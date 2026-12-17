<!-- 출하검사 창 ( 6003 · QUA-03 ) — 출하검사 · 출하 창( 7001 · 7002 ) 두 곳에서 연다. docs/screens/70-품질.md §2
     - 검사대기 : [합격] / [불합격] 판정. 불합격이면 불량 수량 · 유형 · 상세 → 불량 기록
       부분 합격 ( 12-03 ) : 불량 수량은 재고에서 폐기 · 출하 수량은 합격분으로 줄어 바로 출하 가능 ( 전부 불량이면 출하 창에서 그 품목을 지우거나 고친다 )
     - 판정 뒤 : 결과 + [검사 취소] ( 출하 전만 — 폐기를 되돌리고 출하 수량을 되살린다 )
     - 검사자 기본값 = 로그인 사용자 · 첨부( 성적서 )는 출하 품목에 붙는다
     - 판정 · 취소 권한은 서버가 출하검사 쓰기로 본다 ( can_write 를 서버가 같이 준다 )
     - [성적서] 탭 ( 11-23 · 설정 '출하검사 성적서 관리' 가 켜졌을 때 ) : 기준서 항목마다 측정값( 필수 ) → 판정과 같이 저장 · 판정 뒤 보기 · [인쇄]
     - 판정 뒤 [수정] ( 11-25 ) : 검사일시만 고친다 ( 판정 · 수량 · 검사자는 그대로 · 출하한 뒤에도 — 기록 일시라 재고와 무관 ) -->
<template>
    <div class="mt-3 text-sm">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중…</p>

        <template v-else-if="line">
            <!-- 대상 -->
            <div class="grid grid-cols-3 gap-x-4 gap-y-1.5 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/70">
                <div><span class="text-xs text-gray-500">출하</span><p>{{ line.line_label }} · 예정 {{ line.plan_date }}</p></div>
                <div><span class="text-xs text-gray-500">고객사</span><p>{{ line.partner_name }}</p></div>
                <div><span class="text-xs text-gray-500">수주</span><p>{{ line.order_label || '( 품목 출하 )' }}</p></div>
                <div class="col-span-2"><span class="text-xs text-gray-500">품목</span><p>{{ itemLabel(line) }}</p></div>
                <div><span class="text-xs text-gray-500">출하 수량</span><p class="font-semibold">{{ fmtQty(line.qty, line.spec_unit) }}</p></div>
                <div class="col-span-3">
                    <span class="text-xs text-gray-500">LOT</span>
                    <p>
                        <template v-if="line.lots.length">
                            <span v-for="(l, i) in line.lots" :key="i" class="mr-3">{{ l.lot_no || '( LOT 미사용 )' }} <span class="text-xs text-gray-400">{{ l.warehouse_name }}</span></span>
                        </template>
                        <span v-else class="text-gray-400">지정한 LOT 가 없습니다</span>
                    </p>
                </div>
            </div>

            <p v-if="blocked" class="mt-3 text-xs text-amber-700">⚠ {{ blocked }}</p>

            <!-- 탭 : 검사( 판정 · 불량 내역 ) · 첨부 ( 11-12 — 스크롤 없이 나눠서 ) -->
            <InspectionTabs v-model="tab" :tabs="tabs" class="mt-4" />

            <div v-show="tab === 'insp'">
            <!-- 검사대기 → 판정 -->
            <div v-if="waiting && !blocked" class="mt-3 grid grid-cols-[repeat(3,minmax(0,1fr))_13rem] gap-x-4 gap-y-3">
                <FormField label="판정" required class="col-span-2">
                    <div class="flex gap-2">
                        <button v-for="r in RESULTS" :key="r.value" type="button" :disabled="!canWrite"
                            class="flex-1 h-[30px] rounded border text-sm font-semibold disabled:opacity-50"
                            :class="form.result === r.value ? r.on : 'border-gray-300 bg-white text-gray-500 hover:bg-gray-50'"
                            @click="form.result = r.value">{{ r.label }}</button>
                    </div>
                </FormField>
                <FormField label="검사자" required>
                    <UserSelect v-model="form.inspector_idx" :users="inspectors" placeholder="검사자 선택" class="w-full" :disabled="!canWrite" />
                </FormField>
                <FormField label="검사일시" required :error="errors.inspected_at">
                    <BaseDatePicker v-model="form.inspected_at" mode="datetime" class="w-full" :disabled="!canWrite" />
                </FormField>
                <InspectionTimeFields :form="form" :errors="errors" :disabled="!canWrite" />
                <FormField v-if="form.result === 'FAIL'" label="불량 수량" required :error="errors.fail_qty">
                    <BaseInput :model-value="form.fail_qty" class="w-full text-right" disabled title="아래 불량 내역 합계" />
                    <template #help><p v-if="!errors.fail_qty" class="text-[11px] text-gray-400 mt-0.5">출하 {{ fmtNum(line.qty) }} 중 · 아래 불량 내역 합계</p></template>
                </FormField>
                <!-- 불량 내역 ( 11-12 — 불합격일 때 · 처음엔 줄 없이 · [+ 줄] 의 수량 합 = 불량 수량 ) -->
                <div v-if="form.result === 'FAIL'" class="col-span-4">
                    <DefectRows v-model="form.defects" :type-options="options('DEFECT_TYPE')" :errors="errors" :disabled="!canWrite" placeholder="예: 포장 파손 3박스" @total="t => form.fail_qty = String(t)" />
                </div>
                <FormField label="비고" class="col-span-4">
                    <BaseInput v-model="form.remark" class="w-full" :disabled="!canWrite" />
                </FormField>
                <p class="col-span-4 text-xs" :class="form.result === 'FAIL' && num(form.fail_qty) > 0 ? 'text-red-600' : 'text-gray-400'">
                    <template v-if="form.result === 'FAIL' && num(form.fail_qty) > 0 && num(form.fail_qty) < num(line.qty)">
                        불량 {{ fmtNum(form.fail_qty) }} 은 재고에서 <b>폐기</b>되고, 출하 수량은 합격 {{ fmtNum(num(line.qty) - num(form.fail_qty)) }} 으로 줄어 남은 수량만 출하할 수 있습니다. ( 검사를 취소하면 되돌립니다 )
                    </template>
                    <template v-else-if="form.result === 'FAIL' && num(form.fail_qty) >= num(line.qty) && num(line.qty) > 0">
                        전부 불량 — {{ fmtNum(form.fail_qty) }} 모두 재고에서 <b>폐기</b>되고 이 품목은 출하할 수 없습니다. 출하 창에서 품목을 지우거나 고치세요. ( 검사를 취소하면 되돌립니다 )
                    </template>
                    <template v-else>불합격 수량은 재고에서 폐기되고, 출하 수량은 합격분으로 줄어듭니다.</template>
                </p>
            </div>

            <!-- 판정 뒤 → 결과 -->
            <div v-else-if="inspection" class="mt-3 px-3 py-2.5 rounded border" :class="inspection.result === 'FAIL' ? 'border-red-200 bg-red-50' : inspection.result === 'PARTIAL' ? 'border-amber-200 bg-amber-50' : 'border-green-200 bg-green-50'">
                <p class="font-medium">{{ inspection.result === 'FAIL' ? '불합격' : inspection.result === 'PARTIAL' ? '부분 합격' : '합격' }}<template v-if="inspection.fail_qty > 0"> — 불량 {{ fmtNum(inspection.fail_qty) }} 폐기<template v-if="inspection.result === 'PARTIAL'"> · 합격 {{ fmtNum(inspection.pass_qty) }} 출하</template></template></p>
                <!-- 한 줄 가운데 맞춤 ( 12-03 · 날짜 칸만 아래로 내려가 보이던 것 — flex · items-center ) -->
                <p class="text-xs text-gray-600 mt-0.5 flex flex-wrap items-center gap-x-1">
                    <span>검사자 {{ inspection.inspector_name }}</span><span>·</span>
                    <InlineDateEdit :value="inspection.inspected_at" mode="datetime" field="inspected_at" label="검사일시" :url="route('quality.shipping.editDate', lineIdx)" :can-edit="canWrite" @saved="load()" />
                    <template v-if="inspection.defect_type || inspection.reason"><span>·</span><span>불량 : {{ [inspection.defect_type, inspection.reason].filter(Boolean).join(' — ') }}</span></template>
                </p>
                <p class="text-xs text-gray-600 mt-0.5">검사 시간 <InspectionTimeText :insp="inspection" :base="inspection.inspected_at" :can-edit="canWrite" @saved="load()" /></p>
                <p v-if="inspection.remark" class="text-xs text-gray-500 mt-0.5">{{ inspection.remark }}</p>
            </div>

            </div>

            <!-- 성적서 ( 11-23 ) : 검사대기 = 입력 / 판정 뒤 = 저장된 측정값 · 인쇄 -->
            <div v-if="hasReport" v-show="tab === 'report'" class="mt-3">
                <InspectionReportSheet v-if="waiting" :specs="specs" :state="rep" :editable="canWrite && !blocked" />
                <InspectionReportSheet v-else :saved="inspection?.measures ?? []" :saved-spec-name="inspection?.spec_name ?? ''" :inspection-idx="inspection?.mode === 'SHEET' ? inspection.inspection_idx : null" />
            </div>

            <!-- 첨부 ( 성적서 — 출하 품목 ) -->
            <div v-show="tab === 'files'" class="mt-3">
                <p class="mb-1.5 text-xs text-gray-500">성적서 — 출하 품목에 붙습니다</p>
                <AttachFiles ref-type="shipment_line" :ref-id="line.shipment_line_idx" category="CERT" :readonly="!canWrite || line.shipment_status !== 'WAIT'" @change="n => fileCount = n" />
            </div>
        </template>

        <p v-else class="py-8 text-center text-red-500">{{ errorMsg || '출하 품목을 찾을 수 없습니다.' }}</p>

        <!-- 액션 -->
        <ModalFooter>
            <template v-if="canWrite && inspection && line?.shipment_status === 'WAIT'" #left>
                <BaseButton size="sm" variant="danger" :disabled="saving" @click="cancelInspection">검사 취소</BaseButton>
            </template>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
            <BaseButton v-if="canWrite && waiting && !blocked" size="sm" variant="primary" :disabled="saving || !form.result" @click="complete">
                {{ saving ? '처리 중…' : '검사완료' }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import DefectRows from '@core/Components/Quality/DefectRows.vue';
import InspectionTabs from '@core/Components/Quality/InspectionTabs.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import InspectionReportSheet from '@core/Components/Quality/InspectionReportSheet.vue';
import { measurePayload, blankValues } from '@core/Components/Quality/reportCodes';
import { showAlert } from '@core/Utils/message';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { fmtNum, fmtQty, itemLabel } from '@core/Utils/format';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import InspectionTimeFields from '@core/Components/Quality/InspectionTimeFields.vue';
import InspectionTimeText from '@core/Components/Quality/InspectionTimeText.vue';

const props = defineProps({
    lineIdx: { type: Number,   required: true },
    readonly: { type: Boolean, default: false },   // 조회만 ( 12-03 · 수주진행관리에서 열 때 — 판정 · 취소 · 날짜 수정 · 첨부 올리기 없음 )
    onDone:  { type: Function, default: null },   // 판정 · 취소 후 ( 목록 · 출하 창 새로고침 ) — ( '완료' | '취소', 결과 )
});
const emit = defineEmits(['close']);

const RESULTS = [
    { value: 'PASS', label: '합격',   on: 'border-green-500 bg-green-50 text-green-700' },
    { value: 'FAIL', label: '불합격', on: 'border-red-500 bg-red-50 text-red-700' },
];

const loading    = ref(true);
const saving     = ref(false);
// 저장 실패 : 칸 아래에 보이는 칸( 불량 수량 · 검사일시 · 불량 내역 )의 오류는 칸에서, 나머지는 위에 모아서
const { errors, errorMsg, clear: clearErrors, handle } = useFormErrors(['fail_qty', 'inspected_at', 'started_at', 'ended_at', 'defect_type_code', 'reason', 'defects']);
const line       = ref(null);
const inspection = ref(null);
// 성적서 ( 11-23 ) — report : 설정이 켜졌나 · specs : 고를 기준서( 출하 기본 먼저 ) · rep : 넣는 값
const report = ref(false);
const specs  = ref([]);
const rep    = reactive({ spec_idx: '', values: {} });
const blocked    = ref(null);
const canWrite   = ref(false);
const inspectors = ref([]);

const num = (v) => (v === "" || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const form = reactive({ result: '', fail_qty: '', defects: [], inspector_idx: '', inspected_at: '', started_at: '', ended_at: '', remark: '' });
const { options } = useCommonCode(['DEFECT_TYPE']);

const waiting = computed(() => line.value?.inspect_status === 'WAIT' && line.value?.shipment_status === 'WAIT');
const hasReport = computed(() => (report.value && waiting.value) || (inspection.value?.measures?.length ?? 0) > 0);

// 탭 : 검사( 판정 · 불량 내역 ) · 첨부 — 첨부 개수 · 오류 점
const tab       = ref('insp');
const fileCount = ref(0);
const tabs = computed(() => [
    { key: 'insp', label: '검사', error: Object.keys(errors.value).some(k => k !== 'measure') },
    ...(hasReport.value ? [{ key: 'report', label: '성적서', error: !!errors.value.measure }] : []),
    { key: 'files', label: '첨부', count: fileCount.value || '' },
]);

async function load() {
    loading.value  = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.get(route('quality.shipping.show', props.lineIdx));
        line.value       = data.line;
        inspection.value = data.inspection;
        report.value     = data.report === true;
        specs.value      = data.specs ?? [];
        rep.spec_idx     = specs.value[0]?.inspection_spec_idx ?? '';
        rep.values       = blankValues(specs.value[0]);
        blocked.value    = data.blocked;
        canWrite.value   = !props.readonly && data.can_write === true;
        inspectors.value = data.inspectors ?? [];
        Object.assign(form, {
            result: '', fail_qty: '0', defects: [], remark: '',
            inspector_idx: data.me ?? '', inspected_at: data.now, started_at: data.now, ended_at: '',
        });
    } catch (e) {
        line.value     = null;
        errorMsg.value = e.response?.status === 403 ? '권한이 없습니다.' : (e.response?.data?.message || '불러오지 못했습니다.');
    } finally {
        loading.value = false;
    }
}

async function complete() {
    saving.value = true;
    clearErrors();
    try {
        const { data } = await window.axios.post(route('quality.shipping.complete', props.lineIdx), {
            result:           form.result,
            fail_qty:         form.result === 'FAIL' ? (form.fail_qty === '' ? null : form.fail_qty) : null,
            defects: form.result === 'FAIL' ? form.defects.map(r => ({ defect_type_code: r.defect_type_code || null, qty: r.qty === '' ? null : r.qty, reason: r.reason || null })) : [],
            inspector_idx:    Number(form.inspector_idx),
            inspected_at:     form.inspected_at,
            started_at:       form.started_at,
            ended_at:         form.ended_at,
            remark:           form.remark || null,
            measure:          report.value ? measurePayload(rep) : null,
        });
        props.onDone?.('완료', data.result);
        emit('close');
    } catch (e) {
        handleError(e, '검사완료하지 못했습니다.');
    } finally {
        saving.value = false;
    }
}

async function cancelInspection() {
    const r = await showAlert('검사 취소', '판정을 취소하고 다시 검사대기로 돌립니다.\n불량 기록은 취소로 남습니다.', 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value   = true;
    errorMsg.value = '';
    try {
        await window.axios.post(route('quality.shipping.cancel', props.lineIdx));
        props.onDone?.('취소');
        await load();
    } catch (e) {
        handleError(e, '검사를 취소하지 못했습니다.');
    } finally {
        saving.value = false;
    }
}

// 검사일시 수정 ( 11-25 ) — 결과 칸에서 그 자리에서 ( InlineDateEdit ) · 출하 품목의 검사일시 · 불량 발생일시도 같이 ( 서버 )
//   저장되면 다시 불러온다 ( 알림은 InlineDateEdit 가 띄운다 )

function handleError(e, fallback) {
    if (handle(e, fallback) === 422) {
        tab.value = errors.value.measure && Object.keys(errors.value).length === 1 ? 'report' : 'insp';   // 틀린 칸이 있는 탭으로
    }
}

onMounted(load);
</script>
