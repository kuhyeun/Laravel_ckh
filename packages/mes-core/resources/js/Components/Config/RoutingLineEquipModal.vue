<!-- 공정 줄 설비 지정 ( 11-30 · 품목 공정별 설비 여러 개 + 우선순위 ) — RoutingLinesEditor 의 [설비 지정]
     - 위 : 지정한 설비 = 우선순위 순 ( ⋮⋮ 로 끌거나 ↑ ↓ 로 순서 — 1 이 가장 먼저 ) · ✕ 로 빼기
     - 아래 : 그 공정의 설비 후보( 공정관리 ) 중 아직 고르지 않은 것 — 누르면 맨 뒤 순위로 더한다
     - 아무것도 고르지 않으면 공정의 기본 설비를 쓴다 ( 작업지시 기본값 )
     - [적용] → onApply( 설비 IDX 배열 · 우선순위 순 ) — 저장은 여는 쪽 화면의 [저장] 때 -->
<template>
    <div class="mt-3 text-sm">
        <p class="mb-2 text-xs text-gray-500">
            <b class="text-gray-700">{{ process.process_name }}</b> 공정에서 쓸 설비를 고르고 순서를 정하세요. 1순위가 작업지시의 기본 설비가 됩니다.
        </p>

        <p class="mb-1 text-[13px] font-medium text-gray-600">지정한 설비 <span class="text-xs font-normal text-gray-400">{{ picked.length }}개 · ⋮⋮ 를 끌거나 ↑ ↓ 로 순서</span></p>
        <div class="border rounded">
            <p v-if="!picked.length" class="px-3 py-4 text-center text-xs text-gray-400">
                지정한 설비가 없습니다 — 공정 기본 설비<template v-if="defaultName"> ( {{ defaultName }} )</template>를 씁니다.
            </p>
            <div v-for="(e, i) in picked" :key="e.equipment_idx" class="flex items-center gap-2 px-2 py-1.5 border-t first:border-t-0"
                :class="dragIndex === i ? 'opacity-40' : ''" draggable="true"
                @dragstart="dragIndex = i" @dragover.prevent @drop="drop(i)" @dragend="dragIndex = null">
                <span class="text-gray-300 cursor-grab select-none">⋮⋮</span>
                <span class="w-6 h-6 shrink-0 inline-flex items-center justify-center rounded-full text-xs font-bold"
                    :class="i === 0 ? 'bg-blue-600 text-white' : 'bg-blue-100 text-blue-700'">{{ i + 1 }}</span>
                <span class="flex-1 min-w-0 truncate">{{ e.equipment_name }} <span class="text-xs text-gray-400">{{ e.equipment_code }}</span>
                    <span v-if="e.is_default === 'Y'" class="ml-1 text-[11px] text-gray-400">( 공정 기본 )</span>
                    <span v-if="e.is_use === 'N'" class="ml-1 text-[11px] text-red-500">( 미사용 )</span>
                </span>
                <button type="button" class="px-1.5 text-gray-400 hover:text-blue-600 disabled:opacity-30" :disabled="i === 0" title="위로" @click="move(i, -1)">↑</button>
                <button type="button" class="px-1.5 text-gray-400 hover:text-blue-600 disabled:opacity-30" :disabled="i === picked.length - 1" title="아래로" @click="move(i, 1)">↓</button>
                <button type="button" class="px-1.5 text-gray-400 hover:text-red-500" title="빼기" @click="picked.splice(i, 1)">✕</button>
            </div>
        </div>

        <p class="mt-3 mb-1 text-[13px] font-medium text-gray-600">공정 설비 후보 <span class="text-xs font-normal text-gray-400">누르면 맨 뒤 순위로 더합니다 · 후보는 공정관리에서 정합니다</span></p>
        <div class="flex flex-wrap gap-1.5">
            <button v-for="e in rest" :key="e.equipment_idx" type="button"
                class="h-[30px] px-2.5 rounded border border-gray-300 bg-white text-sm hover:border-blue-400 hover:text-blue-700"
                :class="e.is_use === 'N' ? 'opacity-50' : ''" @click="picked.push(e)">
                + {{ e.equipment_name }}<span v-if="e.is_default === 'Y'" class="ml-1 text-[11px] text-gray-400">기본</span>
            </button>
            <span v-if="!rest.length" class="text-xs text-gray-400">{{ candidates.length ? '모두 지정했습니다.' : '이 공정에 등록된 설비가 없습니다. 공정관리에서 먼저 등록하세요.' }}</span>
        </div>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">취소</BaseButton>
            <BaseButton size="sm" variant="primary" @click="apply">적용</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';

const props = defineProps({
    process:  { type: Object,   required: true },   // { process_idx, process_name, equipments: [{ equipment_idx, equipment_code, equipment_name, is_default, is_use }] }
    selected: { type: Array,    default: () => [] }, // 지금 지정 ( 설비 IDX · 우선순위 순 )
    onApply:  { type: Function, default: null },
});
const emit = defineEmits(['close']);

const candidates  = computed(() => props.process.equipments ?? []);
const defaultName = computed(() => candidates.value.find(e => e.is_default === 'Y')?.equipment_name ?? '');
const picked = ref(props.selected.map(idx => candidates.value.find(e => Number(e.equipment_idx) === Number(idx))).filter(Boolean));
const rest   = computed(() => candidates.value.filter(e => !picked.value.some(p => Number(p.equipment_idx) === Number(e.equipment_idx))));

const dragIndex = ref(null);
function drop(target) {
    const from = dragIndex.value;
    if (from === null || from === target) return;
    const [m] = picked.value.splice(from, 1);
    picked.value.splice(target, 0, m);
    dragIndex.value = null;
}
function move(i, d) {
    const j = i + d;
    if (j < 0 || j >= picked.value.length) return;
    const [m] = picked.value.splice(i, 1);
    picked.value.splice(j, 0, m);
}
function apply() {
    props.onApply?.(picked.value.map(e => Number(e.equipment_idx)));
    emit('close');
}
</script>
