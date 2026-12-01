<!-- 점검 기준 · 점검 기준날짜 입력 ( 공통 · 12-01 — 설비관리 · 계측기 관리가 같이 쓴다 · 처음은 11-19 설비관리 )
     - v-model:cycle  : NONE 미지정 · WEEKLY 주간 · MONTHLY 월간 · YEARLY 연간
     - v-model:base   : 주간 = 요일 '1' ~ '7' · 월간 = 날 '1' ~ '31' · 연간 = 날짜 YYYY-MM-DD — 점검 기준을 바꾸면 비운다
     - 두 칸을 한 상자로 묶고 아래 한 줄에 안내 + 다음 점검일 미리 보기 ( 서버 Support/CheckSchedule::next 와 같은 규칙 — 월간 없는 날은 말일 )
     - errors : { cycle, base } ( 서버 422 의 그 칸 ) -->
<template>
    <div class="grid grid-cols-2 gap-x-4 gap-y-2 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60">
        <FormField label="점검 기준" :error="errors.cycle">
            <BaseSelect :model-value="cycle" :options="CHECK_CYCLES" class="w-full" :disabled="disabled" @update:model-value="onCycle" />
        </FormField>
        <FormField label="점검 기준날짜" :error="errors.base">
            <BaseSelect v-if="cycle === 'WEEKLY'" :model-value="base" :options="WEEKDAYS" placeholder="요일 선택" class="w-full" :disabled="disabled" @update:model-value="v => emit('update:base', v)" />
            <!-- 31줄이 한 번에 펼쳐지면 길어서 15줄 높이로 -->
            <ListSelect v-else-if="cycle === 'MONTHLY'" :model-value="base" :options="MONTH_DAYS" :visible="15" placeholder="날 선택" :disabled="disabled" @update:model-value="v => emit('update:base', v)" />
            <BaseDatePicker v-else-if="cycle === 'YEARLY'" :model-value="base" class="w-full" :disabled="disabled" @update:model-value="v => emit('update:base', v)" />
            <BaseInput v-else model-value="" class="w-full" placeholder="점검 기준을 먼저 고르세요" disabled />
        </FormField>
        <p v-if="!errors.base && hint" class="col-span-2 flex items-center gap-1.5 text-[11px] text-gray-500">
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="w-3.5 h-3.5 shrink-0 text-gray-400"><circle cx="10" cy="10" r="7.5" /><path d="M10 9v5" stroke-linecap="round" /><circle cx="10" cy="6.3" r="0.9" fill="currentColor" stroke="none" /></svg>
            <span>{{ hint }}</span>
            <span v-if="next" class="text-blue-600">· 다음 점검일 {{ next }}</span>
        </p>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ListSelect from '@core/Components/Common/ListSelect.vue';

const props = defineProps({
    cycle:    { type: String,  default: 'NONE' },
    base:     { type: [String, Number], default: '' },
    disabled: { type: Boolean, default: false },
    errors:   { type: Object,  default: () => ({}) },
});
const emit = defineEmits(['update:cycle', 'update:base']);

const CHECK_CYCLES = [{ value: 'NONE', label: '미지정' }, { value: 'WEEKLY', label: '주간' }, { value: 'MONTHLY', label: '월간' }, { value: 'YEARLY', label: '연간' }];
const WEEKDAYS     = ['월', '화', '수', '목', '금', '토', '일'].map((d, i) => ({ value: String(i + 1), label: `${d}요일` }));
const MONTH_DAYS   = Array.from({ length: 31 }, (_, i) => ({ value: String(i + 1), label: `${String(i + 1).padStart(2, '0')}일` }));

// 점검 기준을 바꾸면 기준날짜를 비운다 ( 뜻이 달라진다 )
function onCycle(v) {
    emit('update:cycle', v);
    emit('update:base', '');
}

const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const lastDay = (y, m) => new Date(y, m + 1, 0).getDate();
const next = computed(() => {
    const b = String(props.base ?? '');
    if (!b) return '';
    const now = new Date(); const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    if (props.cycle === 'WEEKLY') {
        const dow = Number(b), cur = today.getDay() || 7;
        const d = new Date(today); d.setDate(d.getDate() + (dow - cur + 7) % 7);
        return ymd(d);
    }
    if (props.cycle === 'MONTHLY') {
        const at = (y, m) => new Date(y, m, Math.min(Number(b), lastDay(y, m)));
        let d = at(today.getFullYear(), today.getMonth());
        if (d < today) d = at(today.getFullYear(), today.getMonth() + 1);
        return ymd(d);
    }
    if (props.cycle === 'YEARLY') {
        const m = /^\d{4}-(\d{2})-(\d{2})$/.exec(b);
        if (!m) return '';
        const at = (y) => new Date(y, Number(m[1]) - 1, Math.min(Number(m[2]), lastDay(y, Number(m[1]) - 1)));
        let d = at(today.getFullYear());
        if (d < today) d = at(today.getFullYear() + 1);
        return ymd(d);
    }
    return '';
});
const hint = computed(() => {
    const b = props.base;
    if (props.cycle === 'NONE') return '';
    if (props.cycle === 'YEARLY') return b ? '매년 이 날짜( 월 · 일 )에 점검합니다' : '점검할 날짜를 고르세요';
    if (props.cycle === 'MONTHLY') return !b ? '점검할 날을 고르세요' : (Number(b) >= 29 ? '그 날이 없는 달은 말일에 점검합니다' : `매달 ${b}일에 점검합니다`);
    if (props.cycle === 'WEEKLY') return b ? `매주 ${WEEKDAYS.find(w => w.value === String(b))?.label ?? ''}에 점검합니다` : '점검할 요일을 고르세요';
    return '';
});
</script>
