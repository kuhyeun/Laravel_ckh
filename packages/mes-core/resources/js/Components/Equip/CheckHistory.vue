<!-- 점검 이력 표 ( 12-01 · 계측기 관리 · 설비보전관리 공용 ) — 오른쪽 위 [+ 추가]를 누르면 맨 위에 입력 줄 → [저장] · [취소] · 잘못 넣은 줄은 ✕ ( 고치지 않음 )
     - 이력이 없으면 「점검 이력이 없습니다」만 ( 입력 줄은 [+ 추가] 를 눌렀을 때만 )
     - checks : [ { check_idx, check_date, check_type, check_type_label, result, result_label, checker, content, created_by, created_at } ] ( 최근 먼저 )
     - types · results : { 코드: 이름 } — 첫 값이 입력 줄 기본값 · resultClass : { 결과 코드: 글자 색 클래스 }
     - @add( row ) : 부모가 서버에 저장하고 checks 를 바꾼 뒤 resolve( true ) 하면 입력 줄을 비운다 ( 점검자는 남김 ) · errors : 입력 줄 오류 { check_date } -->
<template>
    <section>
        <div class="flex items-center gap-2 mb-1.5">
            <span class="text-xs font-semibold text-gray-500">점검 이력</span>
            <span class="text-xs text-gray-400">( {{ checks.length }} )</span>
            <span v-if="note" class="text-xs text-gray-400">— {{ note }}</span>
            <div class="flex-1"></div>
            <BaseButton v-if="canAdd && !editing" size="sm" variant="primary" @click="startAdd">+ 추가</BaseButton>
        </div>
        <LineTable :columns="columns" :empty="!checks.length && !editing" empty-text="점검 이력이 없습니다." class="max-h-[40vh]">
            <tr v-if="canAdd && editing" class="bg-blue-50/40">
                <td class="px-1.5 py-1"><BaseDatePicker v-model="row.check_date" class="w-full" /><p v-if="errors.check_date" class="text-[11px] text-red-500">{{ errors.check_date[0] }}</p></td>
                <td class="px-1.5 py-1"><BaseSelect v-model="row.check_type" :options="typeOptions" class="w-full" /></td>
                <td class="px-1.5 py-1"><BaseSelect v-model="row.result" :options="resultOptions" class="w-full" /></td>
                <td class="px-1.5 py-1"><BaseInput v-model="row.checker" class="w-full" maxlength="100" :placeholder="checkerPlaceholder" /></td>
                <td class="px-1.5 py-1"><BaseInput v-model="row.content" class="w-full" maxlength="500" @keyup.enter="add" /></td>
                <td colspan="2" class="px-1.5 py-1 text-right whitespace-nowrap">
                    <BaseButton size="sm" variant="primary" :disabled="adding" @click="add">저장</BaseButton>
                    <BaseButton size="sm" variant="secondary" class="ml-1" :disabled="adding" @click="editing = false">취소</BaseButton>
                </td>
            </tr>
            <tr v-for="c in checks" :key="c.check_idx" class="align-middle">
                <td class="px-2 py-1.5 tabular-nums">{{ c.check_date }}</td>
                <td class="px-2 py-1.5">{{ c.check_type_label }}</td>
                <td class="px-2 py-1.5 font-semibold" :class="resultClass[c.result]">{{ c.result_label }}</td>
                <td class="px-2 py-1.5 truncate" :title="c.checker">{{ c.checker }}</td>
                <td class="px-2 py-1.5 truncate" :title="c.content">{{ c.content }}</td>
                <td class="px-2 py-1.5 text-center text-gray-400 truncate" :title="c.created_at">{{ c.created_by }}</td>
                <td class="px-1 text-center">
                    <button v-if="canWrite" type="button" class="px-1.5 text-gray-400 hover:text-red-500" title="이 이력 지우기" @click="emit('remove', c)">✕</button>
                </td>
            </tr>
        </LineTable>
    </section>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import { todayYmd } from '@core/Utils/calendar';

const props = defineProps({
    checks:      { type: Array,   default: () => [] },
    types:       { type: Object,  default: () => ({}) },
    results:     { type: Object,  default: () => ({}) },
    resultClass: { type: Object,  default: () => ({}) },
    canWrite:    { type: Boolean, default: false },
    canAdd:      { type: Boolean, default: false },     // 입력 줄 ( 쓰기 권한 + 대상이 저장돼 있을 때 )
    errors:      { type: Object,  default: () => ({}) },
    note:        { type: String,  default: '' },
    checkerLabel:       { type: String, default: '점검자 · 기관' },
    checkerPlaceholder: { type: String, default: '' },
    onAdd:       { type: Function, default: null },     // ( row ) => Promise<boolean> — true 면 입력 줄을 비운다
});
const emit = defineEmits(['remove']);

// 점검 이력 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const columns = computed(() => [
    { key: 'date',    label: '점검일',           width: 'w-40', align: 'left', required: true },
    { key: 'type',    label: '구분',             width: 'w-28', align: 'left' },
    { key: 'result',  label: '결과',             width: 'w-32', align: 'left' },
    { key: 'checker', label: props.checkerLabel, width: 'w-40', align: 'left' },
    { key: 'content', label: '내용',             align: 'left' },
    { key: 'by',      label: '입력자',           width: 'w-24' },
    { key: 'del',     label: '',                 width: 'w-20' },
]);

const typeOptions   = computed(() => Object.entries(props.types).map(([value, label]) => ({ value, label })));
const resultOptions = computed(() => Object.entries(props.results).map(([value, label]) => ({ value, label })));
const blank = () => ({ check_date: todayYmd(), check_type: Object.keys(props.types)[0] ?? '', result: Object.keys(props.results)[0] ?? '', checker: '', content: '' });
const row     = reactive(blank());
const adding  = ref(false);
const editing = ref(false);   // 입력 줄 보이기 ( [+ 추가] )

function startAdd() {
    Object.assign(row, blank(), { checker: row.checker });
    editing.value = true;
}

async function add() {
    if (!props.onAdd) return;
    adding.value = true;
    try {
        if (!row.check_type) row.check_type = Object.keys(props.types)[0] ?? '';
        if (!row.result) row.result = Object.keys(props.results)[0] ?? '';
        const ok = await props.onAdd({ ...row, checker: row.checker || null, content: row.content || null });
        if (ok) editing.value = false;
    } finally {
        adding.value = false;
    }
}
</script>
