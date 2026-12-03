<!-- 공정 라우팅 공정 줄 편집기 — 라우팅 관리( ① 틀 ) · 품목( ② ) · 수주( ③ )가 같이 쓴다 ( docs/라우팅-3단계-설계.md )
     - lines 배열을 그 자리에서 고친다 ( 여는 쪽의 reactive 배열 ) · 배열 순서가 곧 순서
     - 줄은 ⋮⋮ 를 잡아 드래그로 순서 변경 ( 순서를 바꿔도 줄 IDX 는 유지 → BOM 투입 지점 참조 안전 )
     - 초 · 중 · 종 ( 11-18 ) : 생산 · 설비생산 공정 줄의 옵션 — 공정관리의 기본값을 받아 오고 줄마다 켜고 끈다 ( 검사 공정은 일반 검사 하나뿐 )
       종물 전 선행 진행( 승인 )은 없앴다 — 초중종이 생산을 막지 않는다
     - 오류 키 : `${errorPrefix}.${i}.process_idx` 등 ( 서버 RoutingService 와 같은 이름 )
     - 설비 ( 11-30 ) : 줄마다 설비 여러 개 + 우선순위( ① ② ③ ) — [설비 지정] → RoutingLineEquipModal · 후보 = 그 공정의 설비( 공정관리 )
       비우면 「( 공정 기본 : ○○ )」 — 작업지시는 1순위 설비( 없으면 공정 기본 )로 시작 · 공정을 바꾸면 지정은 비운다 -->
<template>
    <div>
        <div class="flex items-center justify-between mb-2">
            <div>
                <span class="text-sm font-semibold text-gray-600">공정 순서</span>
                <span v-if="!readonly" class="ml-1 text-xs text-gray-400">⋮⋮ 를 잡아 끌면 순서가 바뀝니다. 같은 공정을 여러 번 넣을 수 있습니다.</span>
            </div>
            <div class="flex items-center gap-2">
                <slot name="actions" />
                <BaseButton v-if="!readonly" size="sm" variant="secondary" :disabled="!processOptions.length" @click="addLine">+ 공정 추가</BaseButton>
            </div>
        </div>
        <p v-if="errors[errorPrefix]" class="mb-2 text-xs text-red-500">{{ errors[errorPrefix][0] }}</p>

        <div class="border rounded overflow-x-auto">
            <table class="w-full min-w-[960px] table-fixed text-sm">
                <colgroup>
                    <col class="w-8">
                    <col class="w-14">
                    <col>
                    <col class="w-32">
                    <col class="w-72">
                    <col class="w-72">
                    <col v-if="!readonly" class="w-10">
                </colgroup>
                <thead class="bg-gray-50 text-gray-500">
                    <tr>
                        <th class="px-2 py-1.5"></th>
                        <th class="px-2 py-1.5 font-medium">순서</th>
                        <th class="px-2 py-1.5 font-medium">공정 <span class="text-red-400">*</span></th>
                        <th class="px-2 py-1.5 font-medium" title="공정 1개를 만드는 데 걸리는 시간 ( 분 · 소수 가능 — 1.5 = 1분 30초 )">개당 예상시간(분)</th>
                        <th class="px-2 py-1.5 font-medium" title="이 공정에서 쓸 설비와 우선순위 ( 1 이 먼저 ) — 비우면 공정의 기본 설비">설비 ( 우선순위 )</th>
                        <th class="px-2 py-1.5 font-medium">초 · 중 · 종 검사</th>
                        <th v-if="!readonly" class="px-2 py-1.5"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!lines.length">
                        <td :colspan="readonly ? 6 : 7" class="px-2 py-6 text-center text-gray-400">{{ emptyText }}</td>
                    </tr>
                    <tr
                        v-for="(l, i) in lines"
                        :key="keyOf(l)"
                        class="border-t align-top"
                        :class="dragIndex === i ? 'opacity-40' : ''"
                        :draggable="!readonly"
                        @dragstart="dragIndex = i"
                        @dragover.prevent
                        @drop="dropLine(i)"
                        @dragend="dragIndex = null"
                    >
                        <!-- 행은 align-top( 오류 문구가 아래로 늘어나므로 )이라, 핸들·순서 칸만 세로 중앙 -->
                        <td class="px-2 py-2 text-center text-gray-300 align-middle select-none" :class="readonly ? '' : 'cursor-grab'">⋮⋮</td>
                        <td class="px-2 py-2 text-center text-gray-500 align-middle">{{ i + 1 }}</td>
                        <td class="px-1.5 py-1">
                            <!-- 11-25 : 찾기 · 큰 창이 되는 공정 고르기 ( 품목 · 거래처와 같은 모양 ) · 미사용 공정이면 ( 미사용 ) -->
                            <ProcessPicker :model-value="l.process_idx" :processes="processes" :current="{ process_name: l.process_name ?? `#${l.process_idx}` }" placeholder="공정 선택" :disabled="readonly" @update:model-value="v => onProcessChange(l, v)" />
                            <span v-if="l.bom_ref_count" class="inline-block mt-0.5 text-[11px] px-1 rounded bg-amber-50 text-amber-700" :title="'이 줄을 투입 지점으로 쓰는 BOM 라인이 ' + l.bom_ref_count + '건 있습니다. 줄을 지우면 그 투입 지점이 비워집니다.'">
                                BOM {{ l.bom_ref_count }}건 참조
                            </span>
                            <p v-if="rowError(i, 'process_idx')" class="text-[11px] text-red-500">{{ rowError(i, 'process_idx') }}</p>
                        </td>
                        <td class="px-1.5 py-1">
                            <!-- 분으로 넣고 초로 저장 ( 11-25 ) — 입력 중 글자( '1.' 등 )는 _cycle_min 에 두고 cycle_time_sec 만 계산해 넣는다 -->
                            <BaseInput :model-value="cycleMinOf(l)" type="number" min="0" step="0.01" :empty-value="0" size="md" class="w-full text-right" :disabled="readonly || isSystemProcess(l)" @update:model-value="v => setCycleMin(l, v)" />
                            <p v-if="rowError(i, 'cycle_time_sec')" class="text-[11px] text-red-500">{{ rowError(i, 'cycle_time_sec') }}</p>
                        </td>
                        <!-- 설비 ( 우선순위 ) · 11-30 -->
                        <td class="px-1.5 py-1">
                            <div class="flex items-start gap-1.5 min-h-[30px]">
                                <div class="flex-1 min-w-0 flex flex-wrap items-center gap-1 py-1">
                                    <!-- 기본 설비( 1순위 ) 하나만 · 나머지 순서는 마우스를 올리면 ( 12-03 · 개수는 [설비 지정] 배지 ) -->
                                    <span v-if="(l.equipment_idxs ?? []).length" class="inline-flex items-center gap-1 h-[22px] px-1.5 rounded text-xs bg-blue-50 text-blue-800 border border-blue-200 max-w-full"
                                        :title="equipList(l).map((e, k) => `${k + 1}순위 ${e.equipment_name}`).join('\n')">
                                        <b class="text-[11px] text-blue-700 shrink-0">기본</b><span class="truncate">{{ equipList(l)[0]?.equipment_name }}</span>
                                    </span>
                                    <span v-else-if="defaultEquipName(l)" class="text-xs text-gray-400">( 공정 기본 : {{ defaultEquipName(l) }} )</span>
                                    <span v-else-if="!(processOf(l)?.equipments ?? []).length" class="text-xs text-gray-300">설비 없음</span>
                                    <span v-else class="text-xs text-gray-400">( 미지정 )</span>
                                </div>
                                <button v-if="!readonly && (processOf(l)?.equipments ?? []).length" type="button"
                                    class="shrink-0 inline-flex items-center gap-1 h-[30px] px-2 rounded border border-gray-300 bg-white text-xs text-gray-600 hover:border-blue-400 hover:text-blue-700"
                                    :title="(l.equipment_idxs ?? []).length ? `지정한 설비 ${(l.equipment_idxs ?? []).length}대 — 눌러서 순서 · 추가 · 빼기` : '설비 지정'"
                                    @click="openEquip(l)">설비 지정<span v-if="(l.equipment_idxs ?? []).length" class="min-w-[18px] h-[18px] px-1 inline-flex items-center justify-center rounded-full bg-blue-600 text-white text-[11px] font-semibold leading-none">{{ (l.equipment_idxs ?? []).length }}</span></button>
                            </div>
                            <p v-if="rowError(i, 'equipment_idxs')" class="text-[11px] text-red-500">{{ rowError(i, 'equipment_idxs') }}</p>
                        </td>
                        <td class="px-1.5 py-1">
                            <template v-if="iflOk(l)">
                                <!-- 높이 = 옆 입력칸( h-[30px] ) — 행이 align-top 이라 이 칸만 세로 중앙 ( 11-19 ) -->
                                <div class="flex items-center gap-5 h-[30px] text-sm">
                                    <label v-for="k in INSP_KEYS" :key="k.key" class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                                        <input type="checkbox" class="base-checkbox w-4 h-4" :checked="l[k.key] === 'Y'" :disabled="readonly" @change="e => setInsp(l, k.key, e.target.checked)" />
                                        {{ k.label }}
                                    </label>
                                </div>
                                <p v-if="rowError(i, 'insp')" class="text-[11px] text-red-500">{{ rowError(i, 'insp') }}</p>

                                <!-- 선행 진행 : 쓰지 않는다 ( 11-18 ) -->
                                <div v-if="false" class="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-gray-600">
                                    <span class="text-gray-400">선행 진행</span>
                                    <label class="inline-flex items-center gap-1 cursor-pointer">
                                        <input type="radio" class="accent-blue-600" :checked="preMode(l) === 'none'" :disabled="readonly" @change="setPreMode(l, 'none')" /> 불가
                                    </label>
                                    <label class="inline-flex items-center gap-1 cursor-pointer">
                                        <input type="radio" class="accent-blue-600" :checked="preMode(l) === 'count'" :disabled="readonly" @change="setPreMode(l, 'count')" /> 승인
                                    </label>
                                    <BaseInput
                                        v-if="preMode(l) === 'count'"
                                        v-model="l.pre_approve_min" type="number" min="1" :empty-value="1"
                                        size="md" class="w-14 text-right" :disabled="readonly"
                                    />
                                    <span v-if="preMode(l) === 'count'">명</span>
                                    <label class="inline-flex items-center gap-1 cursor-pointer">
                                        <input type="radio" class="accent-blue-600" :checked="preMode(l) === 'design'" :disabled="readonly" @change="setPreMode(l, 'design')" /> 설계 승인
                                    </label>
                                    <span v-if="l.pre_approved_at" class="text-gray-400">({{ l.pre_approved_at }})</span>
                                </div>
                                <p v-if="rowError(i, 'pre_approve')" class="text-[11px] text-red-500">{{ rowError(i, 'pre_approve') }}</p>
                            </template>
                            <span v-else class="flex items-center h-[30px] text-xs text-gray-300">—</span>
                        </td>
                        <td v-if="!readonly" class="px-1.5 py-1 text-center">
                            <button type="button" class="px-1.5 py-1 text-gray-400 hover:text-red-500" title="줄 삭제" @click="removeLine(i)">✕</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import ProcessPicker from '@core/Components/Common/ProcessPicker.vue';
import { showAlert } from '@core/Utils/message';
import { secToMin, minToSec } from '@core/Components/Config/routingLines';
import RoutingLineEquipModal from '@core/Components/Config/RoutingLineEquipModal.vue';
import { useModalStore } from '@core/Stores/modalStore';

// ---- 설비 ( 우선순위 · 11-30 ) ----
const modalStore = useModalStore();
// 줄의 지정 설비 → 이름 ( 공정 후보에서 · 없으면 서버가 준 목록에서 )
const equipList = (l) => (l.equipment_idxs ?? []).map(idx =>
    (processOf(l)?.equipments ?? []).find(e => Number(e.equipment_idx) === Number(idx))
    ?? (l.equipments ?? []).find(e => Number(e.equipment_idx) === Number(idx))
    ?? { equipment_idx: idx, equipment_name: `#${idx}` });
const defaultEquipName = (l) => (processOf(l)?.equipments ?? []).find(e => e.is_default === 'Y')?.equipment_name ?? '';
function openEquip(l) {
    const p = processOf(l);
    if (!p) return;
    modalStore.open(RoutingLineEquipModal, {
        modalTitle: `설비 지정 [ ${p.process_name} ]`,
        process: p,
        selected: l.equipment_idxs ?? [],
        onApply: (idxs) => { l.equipment_idxs = idxs; },
    }, { size: 'md' });
}

// 개당 시간 입력 ( 분 ) — 입력 중 글자가 있으면 그대로, 없으면 저장된 초를 분으로
const cycleMinOf  = (l) => l._cycle_min ?? String(secToMin(l.cycle_time_sec));
function setCycleMin(l, v) {
    l._cycle_min     = v;
    l.cycle_time_sec = v === '' || v === null ? 0 : minToSec(v);
}

const props = defineProps({
    lines:       { type: Array,   required: true },          // 고칠 줄 ( 그 자리에서 바뀐다 )
    processes:   { type: Array,   default: () => [] },       // 사용 중 공정 { process_idx, process_code, process_name, process_type, is_system }
    readonly:    { type: Boolean, default: false },
    errors:      { type: Object,  default: () => ({}) },     // 서버 422 오류
    errorPrefix: { type: String,  default: 'lines' },
    emptyText:   { type: String,  default: '공정을 추가하세요.' },
});

const INSP_KEYS = [
    { key: 'insp_first',  label: '초' },
    { key: 'insp_middle', label: '중' },
    { key: 'insp_last',   label: '종' },
];

const dragIndex = ref(null);

// 화면용 줄 열쇠 ( 저장 전 새 줄은 IDX 가 없다 )
let rowSeq = 0;
const keys = new WeakMap();
function keyOf(line) {
    if (!keys.has(line)) keys.set(line, `l${++rowSeq}`);
    return keys.get(line);
}

// ---- 공정 선택지 ----
const processOptions = computed(() =>
    props.processes.map(p => ({ value: p.process_idx, label: `${p.process_name} [${p.process_code}]` }))
);

const processOf       = (line) => props.processes.find(p => Number(p.process_idx) === Number(line.process_idx));
const isInspection    = (line) => (processOf(line)?.process_type ?? line.process_type) === 'INSPECTION';
const isSystemProcess = (line) => (processOf(line)?.is_system ?? line.process_is_system) === 'Y';
// 초 · 중 · 종을 붙일 수 있는 줄 : 생산 · 설비생산 공정 ( 시스템 공정 제외 — 서버 Process::isIfl )
const iflOk = (line) => ['PRODUCTION', 'EQUIPMENT'].includes(processOf(line)?.process_type ?? line.process_type) && !isSystemProcess(line);

// ---- 줄 조작 ----
function addLine() {
    const line = {
        routing_line_idx: null, source_routing_line_idx: null,
        process_idx: processOptions.value[0]?.value ?? '',
        cycle_time_sec: 0,
        insp_first: 'N', insp_middle: 'N', insp_last: 'N',
        pre_approve_min: 0, pre_approved_by_design: 'N', pre_approved_at: null,
        remark: '', equipment_idxs: [],
    };
    props.lines.push(line);
    // 그 공정의 초 · 중 · 종 기본값을 받는다
    onProcessChange(props.lines[props.lines.length - 1], line.process_idx);
}

// 공정이 바뀌면 초 · 중 · 종을 그 공정의 기본값( 공정관리 )으로 — 붙일 수 없는 공정( 검사 · 외주 · 시스템 )은 전부 끈다
function onProcessChange(line, value) {
    if (Number(line.process_idx) !== Number(value)) line.equipment_idxs = [];   // 공정마다 설비 후보가 다르다 ( 11-30 )
    line.process_idx = value;
    const p  = processOf(line);
    const ok = iflOk(line);
    Object.assign(line, {
        insp_first: ok && p?.insp_first === 'Y' ? 'Y' : 'N', insp_middle: ok && p?.insp_middle === 'Y' ? 'Y' : 'N', insp_last: ok && p?.insp_last === 'Y' ? 'Y' : 'N',
        pre_approve_min: 0, pre_approved_by_design: 'N',
    });
}

function setInsp(line, key, checked) {
    line[key] = checked ? 'Y' : 'N';
    // 종물을 끄면 선행 진행도 끈다 ( 건너뛸 것이 없음 )
    if (key === 'insp_last' && !checked) {
        line.pre_approve_min = 0;
        line.pre_approved_by_design = 'N';
    }
}

const preMode = (line) =>
    line.pre_approved_by_design === 'Y' ? 'design' : (Number(line.pre_approve_min) > 0 ? 'count' : 'none');

function setPreMode(line, mode) {
    line.pre_approve_min        = mode === 'count' ? Math.max(1, Number(line.pre_approve_min) || 1) : 0;
    line.pre_approved_by_design = mode === 'design' ? 'Y' : 'N';
}

// 드래그로 순서 변경 ( 줄 IDX 는 유지 → BOM 투입 지점 참조 안전 )
function dropLine(targetIndex) {
    const from = dragIndex.value;
    if (from === null || from === targetIndex) return;
    const [moved] = props.lines.splice(from, 1);
    props.lines.splice(targetIndex, 0, moved);
    dragIndex.value = null;
}

const rowError = (i, field) => props.errors[`${props.errorPrefix}.${i}.${field}`]?.[0] ?? '';

// 줄 삭제 : BOM 이 투입 지점으로 쓰고 있으면 먼저 알린다 ( 막지는 않음 )
async function removeLine(i) {
    const line = props.lines[i];
    if (line.bom_ref_count) {
        const result = await showAlert(
            '공정 줄 삭제',
            `이 줄을 투입 지점으로 쓰는 BOM 라인이 ${line.bom_ref_count}건 있습니다.
삭제하고 저장하면 그 투입 지점이 비워집니다. 계속할까요?`,
            'warning',
            'confirm'
        );
        if (!result.isConfirmed) return;
    }
    props.lines.splice(i, 1);
}
</script>
