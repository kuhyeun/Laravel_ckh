<!-- 검사 결과 카드 ( 12-18 · 입고검사 · 출하검사 · 외주 수입검사 공통 ) — 검사완료 뒤 보이는 결과
     - 머리 : 판정 배지( 합격 초록 · 부분 합격 주황 · 불합격 빨강 ) + note( 예 : 출하 — 불량 폐기 · 합격 출하 )
     - 본문 : 「라벨 | 값」 두 묶음을 표처럼 세로로 맞춤 — 왼쪽 검사자 · 일시 · 시간 / 오른쪽 수량( 합격 · 불합격 크게 )
     - 불량 · 비고는 있을 때만 한 줄 전체
     - insp : { result?, pass_qty, fail_qty, inspector_name, inspected_at, started_at, ended_at, inspection_idx, defect_type, reason, remark }
       result 가 없으면( 외주 ) 수량으로 정한다 -->
<template>
    <div class="rounded border overflow-hidden" :class="tone.border">
        <div class="flex items-center gap-2 px-3 py-1.5 border-b" :class="[tone.border, tone.head]">
            <span class="px-2 py-0.5 rounded text-xs font-semibold" :class="tone.badge">{{ RESULT_LABEL[result] }}</span>
            <span v-if="note" class="text-xs text-gray-600">{{ note }}</span>
        </div>
        <dl class="grid grid-cols-[4.5rem_minmax(0,1.6fr)_4.5rem_minmax(0,1fr)] items-center gap-x-3 gap-y-2 px-3 py-2.5 bg-white">
            <dt class="text-xs text-gray-500">검사자</dt>
            <dd class="font-medium">{{ insp.inspector_name || '—' }}</dd>
            <dt class="text-xs text-gray-500">합격</dt>
            <dd class="text-base font-semibold tabular-nums text-green-700">{{ fmtNum(insp.pass_qty) }}<span v-if="unit" class="ml-1 text-xs font-normal text-gray-400">{{ unit }}</span></dd>

            <dt class="text-xs text-gray-500">검사일시</dt>
            <dd class="tabular-nums"><InlineDateEdit :value="insp.inspected_at" mode="datetime" field="inspected_at" label="검사일시" :url="dateUrl" :warning="dateWarning" :can-edit="canEditDate" @saved="emit('saved')" /></dd>
            <dt class="text-xs text-gray-500">불합격</dt>
            <dd class="text-base font-semibold tabular-nums" :class="insp.fail_qty > 0 ? 'text-red-600' : 'text-gray-400'">{{ fmtNum(insp.fail_qty) }}<span v-if="unit" class="ml-1 text-xs font-normal text-gray-400">{{ unit }}</span></dd>

            <dt class="text-xs text-gray-500">검사 시간</dt>
            <dd class="tabular-nums"><InspectionTimeText :insp="insp" :base="insp.inspected_at" :route-name="timeRoute" :can-edit="canEditTime" @saved="emit('saved')" /></dd>

            <template v-if="defectText">
                <dt class="col-start-1 text-xs text-gray-500">불량</dt>
                <dd class="col-span-3 text-red-700">{{ defectText }}</dd>
            </template>
            <template v-if="insp.remark">
                <dt class="col-start-1 text-xs text-gray-500">비고</dt>
                <dd class="col-span-3 text-gray-700">{{ insp.remark }}</dd>
            </template>
        </dl>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import InspectionTimeText from '@core/Components/Quality/InspectionTimeText.vue';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    insp:        { type: Object,  required: true },
    dateUrl:     { type: String,  required: true },                     // 검사일시 [수정] 주소
    dateWarning: { type: String,  default: '' },
    canEditDate: { type: Boolean, default: false },
    canEditTime: { type: Boolean, default: false },
    timeRoute:   { type: String,  default: 'quality.time.editDate' },   // 외주 = outsourcing.inspection.time.editDate
    note:        { type: String,  default: '' },
    unit:        { type: String,  default: '' },                        // 수량 뒤 단위 ( EA · KG … )
});
const emit = defineEmits(['saved']);

const RESULT_LABEL = { PASS: '합격', PARTIAL: '부분 합격', FAIL: '불합격' };
const TONES = {
    PASS:    { border: 'border-green-200', head: 'bg-green-50', badge: 'bg-green-600 text-white' },
    PARTIAL: { border: 'border-amber-200', head: 'bg-amber-50', badge: 'bg-amber-500 text-white' },
    FAIL:    { border: 'border-red-200',   head: 'bg-red-50',   badge: 'bg-red-600 text-white' },
};
const result = computed(() => props.insp.result in RESULT_LABEL ? props.insp.result
    : props.insp.fail_qty > 0 ? (props.insp.pass_qty > 0 ? 'PARTIAL' : 'FAIL') : 'PASS');
const tone = computed(() => TONES[result.value]);
const defectText = computed(() => [props.insp.defect_type, props.insp.reason].filter(Boolean).join(' — '));
</script>
