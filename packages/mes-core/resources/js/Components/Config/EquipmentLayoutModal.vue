<!-- 설비 위치 지정 ( 11-30 ) — 설비관리 [설비 위치 지정] · 배치도 한 장 ( equipment_layout )
     - 왼쪽 캔버스 : 1600 × 900 기준 좌표 · 창 크기에 맞춰 비율로 줄여 그린다 · 밝은 격자
         설비 박스( 설비명 · 코드 ) / 구역 박스( 통로 · 사무실 등 글자 — 점선 · 설비 뒤에 )
         끌기 = 위치 · 오른쪽 아래 모서리 끌기 = 크기 · 늘 10 단위로 맞춘다
     - 오른쪽 : 설비 목록( 줄 클릭 = 선택 · X · Y 직접 · [배치] 체크 = 캔버스에 놓기 / 빼기 ) · 구역 박스 목록( 글자 · 삭제 )
     - 위 단추 : 전체 배치 · 전체 빼기 · 자동 정렬( 설비만 왼쪽 위부터 · 구역은 그대로 ) · + 구역
     - [저장] = 화면 그대로 통째로 ( EquipmentController::saveLayout ) · 읽기 권한이면 보기만
     - 나중에 모니터링 「위치별 상태정보」 가 이 값으로 배치도를 그린다 -->
<template>
    <div class="flex flex-col h-full min-h-0 text-sm text-gray-800">
        <!-- 안내 · 단추 -->
        <div class="shrink-0 flex items-center flex-wrap gap-x-3 gap-y-2 pb-3">
            <p class="text-xs text-gray-500">
                ⓘ 오른쪽 목록 <b class="text-blue-700">줄을 누르면</b> 그 설비가 선택됩니다. 박스를 <b class="text-blue-700">끌어</b> 위치를, <b class="text-blue-700">오른쪽 아래 모서리</b>를 끌어 크기를 바꿉니다.
                <template v-if="canWrite"> <b>배치</b>를 끄면 캔버스에서 빠집니다.</template>
                <span v-else class="text-amber-700"> 보기만 할 수 있습니다 ( 쓰기 권한 없음 ).</span>
            </p>
            <div class="flex-1"></div>
            <template v-if="canWrite">
                <BaseButton size="sm" variant="secondary" :disabled="!unplaced.length" @click="placeAll">전체 배치</BaseButton>
                <BaseButton size="sm" variant="secondary" :disabled="!equipBoxes.length" @click="removeAll">전체 빼기</BaseButton>
                <BaseButton size="sm" variant="secondary" :disabled="!equipBoxes.length" @click="autoArrange">자동 정렬</BaseButton>
                <BaseButton size="sm" variant="secondary" @click="addZone">+ 구역</BaseButton>
            </template>
        </div>

        <div class="flex-1 min-h-0 flex gap-3">
            <!-- 캔버스 -->
            <div ref="wrapRef" class="flex-1 min-w-0 min-h-0 rounded border border-gray-200 bg-gray-50 p-2 flex items-start justify-center overflow-hidden">
                <div v-if="loading" class="self-center text-gray-400">불러오는 중…</div>
                <div v-else class="relative shrink-0" :style="{ width: `${W * scale}px`, height: `${H * scale}px` }">
                    <div class="canvas absolute left-0 top-0 origin-top-left" :style="{ width: `${W}px`, height: `${H}px`, transform: `scale(${scale})` }" @pointerdown.self="selected = null">
                        <div v-for="b in drawOrder" :key="b.id"
                            class="box absolute select-none"
                            :class="[b.kind === 'ZONE' ? 'zone' : 'equip', selected === b.id ? 'sel' : '', canWrite ? 'cursor-move' : 'cursor-pointer']"
                            :style="{ left: `${b.x}px`, top: `${b.y}px`, width: `${b.w}px`, height: `${b.h}px` }"
                            @pointerdown="startDrag($event, b, 'move')">
                            <template v-if="b.kind === 'EQUIP'">
                                <span class="eq-name">{{ eqOf(b)?.equipment_name ?? '?' }}</span>
                                <span class="eq-code">{{ eqOf(b)?.equipment_code }}</span>
                            </template>
                            <span v-else class="zone-label">{{ b.label || '구역' }}</span>
                            <span v-if="canWrite" class="handle" title="끌어서 크기" @pointerdown.stop="startDrag($event, b, 'size')"></span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 오른쪽 목록 -->
            <div class="w-[22rem] shrink-0 min-h-0 flex flex-col gap-3">
                <div class="flex-[3] min-h-0 flex flex-col border border-gray-200 rounded overflow-hidden">
                    <div class="shrink-0 px-3 py-2 bg-gray-50/70 flex items-center text-xs font-semibold text-gray-500">
                        설비 목록 <span class="ml-auto font-normal text-gray-400">배치 {{ equipBoxes.length }} / {{ equipments.length }}</span>
                    </div>
                    <div class="flex-1 min-h-0 overflow-y-auto">
                        <table class="w-full table-fixed text-xs">
                            <colgroup><col><col class="w-16"><col class="w-16"><col class="w-12"></colgroup>
                            <thead class="sticky top-0 bg-white text-gray-500 border-b"><tr><th class="px-2 py-1.5 text-left">설비명</th><th class="px-1 text-center">X</th><th class="px-1 text-center">Y</th><th class="px-1 text-center">배치</th></tr></thead>
                            <tbody>
                                <tr v-for="e in equipments" :key="e.equipment_idx" :ref="el => rowRefs[e.equipment_idx] = el"
                                    class="border-b border-gray-100 cursor-pointer" :class="selectedEq === e.equipment_idx ? 'bg-blue-50' : 'hover:bg-gray-50'"
                                    @click="pickEq(e)">
                                    <td class="px-2 py-1 truncate" :title="`${e.equipment_name} ( ${e.equipment_code} )`">{{ e.equipment_name }}</td>
                                    <template v-if="boxOfEq[e.equipment_idx]">
                                        <td class="px-1 py-1"><input type="number" class="num" :value="boxOfEq[e.equipment_idx].x" :disabled="!canWrite" @click.stop @change="setPos(boxOfEq[e.equipment_idx], 'x', $event.target.value)" /></td>
                                        <td class="px-1 py-1"><input type="number" class="num" :value="boxOfEq[e.equipment_idx].y" :disabled="!canWrite" @click.stop @change="setPos(boxOfEq[e.equipment_idx], 'y', $event.target.value)" /></td>
                                    </template>
                                    <td v-else colspan="2" class="px-1 text-center text-gray-300">—</td>
                                    <td class="px-1 text-center"><input type="checkbox" class="accent-blue-600 w-4 h-4 align-middle" :checked="!!boxOfEq[e.equipment_idx]" :disabled="!canWrite" @click.stop @change="togglePlace(e, $event.target.checked)" /></td>
                                </tr>
                                <tr v-if="!equipments.length && !loading"><td colspan="4" class="py-6 text-center text-gray-400">사용 중인 설비가 없습니다.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="flex-[2] min-h-0 flex flex-col border border-gray-200 rounded overflow-hidden">
                    <div class="shrink-0 px-3 py-2 bg-gray-50/70 flex items-center text-xs font-semibold text-gray-500">
                        구역 박스 <span class="ml-auto font-normal text-gray-400">{{ zoneBoxes.length }}개</span>
                    </div>
                    <div class="flex-1 min-h-0 overflow-y-auto p-2 space-y-1.5">
                        <div v-for="z in zoneBoxes" :key="z.id" class="flex items-center gap-2 rounded" :class="selected === z.id ? 'ring-2 ring-blue-200' : ''" @click="selected = z.id">
                            <BaseInput v-model="z.label" class="flex-1" maxlength="60" placeholder="글자 ( 예: 통로 )" :disabled="!canWrite" @update:model-value="dirty = true" />
                            <button v-if="canWrite" type="button" class="h-[30px] px-2 rounded border border-red-200 text-xs text-red-600 hover:bg-red-50" @click.stop="removeBox(z)">삭제</button>
                        </div>
                        <p v-if="!zoneBoxes.length" class="py-4 text-center text-xs text-gray-400">{{ canWrite ? '[+ 구역] 으로 통로 · 사무실 등을 넣습니다.' : '구역 박스가 없습니다.' }}</p>
                    </div>
                </div>
            </div>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" @click="close">닫기</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" :disabled="saving || loading" @click="save">저장</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';

const props = defineProps({
    canWrite: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();

const GRID = 10;   // 위치 · 크기는 늘 10 단위 ( 11-30 )
const EQ_SIZE   = { w: 140, h: 64 };    // 새로 놓는 설비 박스
const ZONE_SIZE = { w: 220, h: 80 };
const MIN = { w: 40, h: 30 };

const W = ref(1600), H = ref(900);
const equipments = ref([]);
const boxes      = ref([]);   // { id, kind, equipment_idx, label, x, y, w, h }
const loading    = ref(true);
const saving     = ref(false);
const dirty      = ref(false);
const selected   = ref(null);
let seq = 0;
const newId = () => `b${++seq}`;

const eqMap      = computed(() => Object.fromEntries(equipments.value.map(e => [e.equipment_idx, e])));
const eqOf       = (b) => eqMap.value[b.equipment_idx];
const equipBoxes = computed(() => boxes.value.filter(b => b.kind === 'EQUIP'));
const zoneBoxes  = computed(() => boxes.value.filter(b => b.kind === 'ZONE'));
const drawOrder  = computed(() => [...zoneBoxes.value, ...equipBoxes.value]);   // 구역은 설비 뒤에
const boxOfEq    = computed(() => Object.fromEntries(equipBoxes.value.map(b => [b.equipment_idx, b])));
const unplaced   = computed(() => equipments.value.filter(e => !boxOfEq.value[e.equipment_idx]));
const selectedEq = computed(() => boxes.value.find(b => b.id === selected.value)?.equipment_idx ?? null);

// ---- 불러오기 ----
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.equipment.layout'));
        W.value = data.width; H.value = data.height;
        equipments.value = data.equipments ?? [];
        boxes.value = (data.boxes ?? []).map(b => ({ ...b, id: newId() }));
        dirty.value = false;
    } catch (e) {
        showFlash('배치도를 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
        nextTick(fit);
    }
}

// ---- 비율 ( 창 크기에 맞춰 ) ----
const wrapRef = ref(null);
const scale   = ref(0.5);
function fit() {
    const el = wrapRef.value;
    if (!el) return;
    const cw = el.clientWidth - 16, ch = el.clientHeight - 16;   // p-2
    scale.value = Math.max(0.2, Math.min(cw / W.value, ch / H.value));
}
let ro = null;
onMounted(() => { load(); ro = new ResizeObserver(fit); if (wrapRef.value) ro.observe(wrapRef.value); });
onBeforeUnmount(() => { ro?.disconnect(); stopDrag(); });

// ---- 끌기 ( 위치 · 크기 ) ----
const round = (v) => Math.round(v / GRID) * GRID;
const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));
let drag = null;
function startDrag(ev, b, mode) {
    selected.value = b.id;
    if (!props.canWrite || ev.button !== 0) return;
    ev.preventDefault();
    drag = { b, mode, px: ev.clientX, py: ev.clientY, x: b.x, y: b.y, w: b.w, h: b.h };
    window.addEventListener('pointermove', onDrag);
    window.addEventListener('pointerup', stopDrag);
}
function onDrag(ev) {
    if (!drag) return;
    const dx = (ev.clientX - drag.px) / scale.value, dy = (ev.clientY - drag.py) / scale.value;
    const b = drag.b;
    if (drag.mode === 'move') {
        b.x = clamp(round(drag.x + dx), 0, W.value - b.w);
        b.y = clamp(round(drag.y + dy), 0, H.value - b.h);
    } else {
        b.w = clamp(round(drag.w + dx), MIN.w, W.value - b.x);
        b.h = clamp(round(drag.h + dy), MIN.h, H.value - b.y);
    }
    dirty.value = true;
}
function stopDrag() {
    drag = null;
    window.removeEventListener('pointermove', onDrag);
    window.removeEventListener('pointerup', stopDrag);
}

// ---- 목록 ----
const rowRefs = {};
function pickEq(e) {
    const b = boxOfEq.value[e.equipment_idx];
    selected.value = b ? b.id : null;
    if (!b && props.canWrite) showFlash(`${e.equipment_name} 은( 는 ) 배치되지 않았습니다. [배치] 를 체크하세요.`);
}
function setPos(b, key, v) {
    const n = Number(v);
    if (!isFinite(n)) return;
    b[key] = key === 'x' ? clamp(round(n), 0, W.value - b.w) : clamp(round(n), 0, H.value - b.h);
    selected.value = b.id;
    dirty.value = true;
}

// 빈자리 : 왼쪽 위부터 격자로 훑어 다른 박스와 겹치지 않는 곳 ( 없으면 왼쪽 위 )
const overlap = (a, b) => a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
function freeSpot(size, others = boxes.value) {
    const gap = 10;
    for (let y = 20; y + size.h <= H.value; y += 20) {
        for (let x = 20; x + size.w <= W.value; x += 20) {
            const r = { x: x - gap, y: y - gap, w: size.w + gap * 2, h: size.h + gap * 2 };
            if (!others.some(o => overlap(r, o))) return { x, y };
        }
    }
    return { x: 20, y: 20 };
}
function place(e) {
    const p = freeSpot(EQ_SIZE);
    const b = { id: newId(), kind: 'EQUIP', equipment_idx: e.equipment_idx, label: null, ...p, ...EQ_SIZE };
    boxes.value.push(b);
    return b;
}
function togglePlace(e, on) {
    if (on) { selected.value = place(e).id; }
    else { const b = boxOfEq.value[e.equipment_idx]; if (b) removeBox(b); }
    dirty.value = true;
}
function removeBox(b) {
    boxes.value = boxes.value.filter(x => x !== b);
    if (selected.value === b.id) selected.value = null;
    dirty.value = true;
}
function placeAll() {
    unplaced.value.forEach(place);
    dirty.value = true;
}
async function removeAll() {
    const r = await showAlert('전체 빼기', `배치된 설비 ${equipBoxes.value.length}대를 캔버스에서 뺍니다. ( 구역 박스는 그대로 · [저장] 전까지는 반영되지 않습니다 )`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    boxes.value = zoneBoxes.value.slice();
    selected.value = null;
    dirty.value = true;
}
// 자동 정렬 : 설비만 이름순으로 왼쪽 위부터 ( 구역 박스는 피해서 · 크기는 그대로 )
async function autoArrange() {
    const r = await showAlert('자동 정렬', '배치된 설비를 이름순으로 왼쪽 위부터 다시 놓습니다. ( 구역 박스는 그대로 )', 'question', 'confirm');
    if (!r.isConfirmed) return;
    const list = equipBoxes.value.slice().sort((a, b) => (eqOf(a)?.equipment_name ?? '').localeCompare(eqOf(b)?.equipment_name ?? ''));
    const placed = zoneBoxes.value.slice();
    for (const b of list) {
        const p = freeSpot({ w: b.w, h: b.h }, placed);
        b.x = p.x; b.y = p.y;
        placed.push(b);
    }
    dirty.value = true;
}
function addZone() {
    const b = { id: newId(), kind: 'ZONE', equipment_idx: null, label: '구역', ...freeSpot(ZONE_SIZE), ...ZONE_SIZE };
    boxes.value.push(b);
    selected.value = b.id;
    dirty.value = true;
}

// ---- 저장 · 닫기 ----
async function save() {
    saving.value = true;
    try {
        await window.axios.post(route('config.equipment.layout.save'), {
            boxes: [...zoneBoxes.value, ...equipBoxes.value].map(b => ({ kind: b.kind, equipment_idx: b.equipment_idx, label: b.label, x: b.x, y: b.y, w: b.w, h: b.h })),
        });
        dirty.value = false;
        showFlash('설비 위치를 저장했습니다.');
    } catch (e) {
        const s = e.response?.status;
        showFlash(s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n') : s === 403 ? '권한이 없습니다.' : '저장하지 못했습니다.', true);
    } finally {
        saving.value = false;
    }
}
async function close() {
    if (dirty.value && props.canWrite) {
        const r = await showAlert('닫기', '저장하지 않은 변경이 있습니다. 그래도 닫을까요?', 'warning', 'confirm');
        if (!r.isConfirmed) return;
    }
    emit('close');
}
</script>

<style scoped>
.canvas {
    background-color: theme('colors.white');
    background-image:
        linear-gradient(to right, theme('colors.gray.100') 1px, transparent 1px),
        linear-gradient(to bottom, theme('colors.gray.100') 1px, transparent 1px),
        linear-gradient(to right, theme('colors.gray.200') 1px, transparent 1px),
        linear-gradient(to bottom, theme('colors.gray.200') 1px, transparent 1px);
    background-size: 20px 20px, 20px 20px, 100px 100px, 100px 100px;
    border: 1px solid theme('colors.gray.300');
    touch-action: none;
}
.box { display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; overflow: hidden; border-radius: 8px; touch-action: none; }
.equip { background: theme('colors.blue.50'); border: 2px solid theme('colors.blue.400'); color: theme('colors.blue.900'); box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08); }
.equip:hover { border-color: theme('colors.blue.600'); }
.eq-name { font-size: 24px; font-weight: 700; line-height: 1.2; padding: 4px 6px; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.eq-code { font-size: 16px; color: theme('colors.blue.700'); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.zone { background: theme('colors.gray.100 / 70%'); border: 2px dashed theme('colors.gray.400'); color: theme('colors.gray.500'); }
.zone-label { font-size: 20px; font-weight: 600; padding: 0 6px; }
.sel { outline: 3px solid theme('colors.amber.400'); outline-offset: 2px; z-index: 5; }
.handle { position: absolute; right: 0; bottom: 0; width: 16px; height: 16px; cursor: nwse-resize; background: linear-gradient(135deg, transparent 50%, theme('colors.gray.500') 50%); border-bottom-right-radius: 6px; }
.num { width: 100%; height: 26px; padding: 0 4px; border: 1px solid theme('colors.gray.300'); border-radius: 4px; text-align: right; font-size: 12px; }
.num:disabled { background: theme('colors.gray.50'); color: theme('colors.gray.400'); }
</style>
