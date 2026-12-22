<!-- 실적 등록 단순 화면 ( 11-30 · 키오스크 느낌 ) — 시스템 설정 production.op_run_simple 을 켜면 OpRunFormModal 대신
     - 창 제목 = 「품목 - 공정」 ( 부르는 쪽 OpResultWoModal ) · 큰 글씨 · 큰 칸 · 큰 단추
     - 양품 수량 : 숫자 패드 · −10 −1 +1 +10 · [남은 수량 전부] · 키보드로도
     - 작업자 · 설비 = 작업지시에서 정한 묶음( opCrew · 12-02 — 없으면 로그인 계정 · 공정 기본 설비 ) · 종료 = 지금 · 시작 = 자동( 종료 − 수량 × 개당 시간 · 없으면 2시간 ) — 시간은 큰 달력으로 바로 ( 11-30 )
     - 숨김 : 비고 · 투입 LOT ( 저장 때 auto_inputs — 서버가 먼저 들어온 LOT 부터 자동 연결 · LOT 투입 방식이 수동이어도 )
     - 불량 = 지금 창( DefectInputModal ) 그대로 · 오류 = 그 칸 빨간 테두리 + 커서 ( OpRunFormModal 과 같다 ) -->
<template>
    <div class="kiosk flex flex-col">
        <!-- 남은 수량 -->
        <div class="rounded-xl border-2 px-5 py-4" :class="over > 0 ? 'border-red-300 bg-red-50' : left === 0 ? 'border-green-300 bg-green-50' : 'border-blue-200 bg-blue-50/50'">
            <div class="flex items-end justify-between gap-4">
                <div>
                    <p class="text-base text-gray-500">남은 수량</p>
                    <p class="leading-none tabular-nums"><b class="text-4xl text-gray-900">{{ fmtNum(Math.max(0, base - done)) }}</b><span class="ml-2 text-xl text-gray-400">/ {{ fmtNum(base) }} {{ unit }}</span></p>
                </div>
                <p class="text-lg font-semibold text-right" :class="over > 0 ? 'text-red-600' : left === 0 ? 'text-green-700' : 'text-blue-700'">
                    <template v-if="thisQty <= 0">양품 수량을 넣으세요</template>
                    <template v-else-if="over > 0">저장하면 {{ fmtNum(over) }} 초과</template>
                    <template v-else-if="left === 0">저장하면 완료</template>
                    <template v-else>저장하면 {{ fmtNum(left) }} 남음</template>
                </p>
            </div>
            <div class="mt-3 h-4 rounded-full bg-white/80 border border-gray-200 overflow-hidden flex">
                <div class="h-full bg-green-500 transition-all" :style="{ width: `${pctDone}%` }"></div>
                <div class="h-full transition-all" :class="over > 0 ? 'bg-red-500' : 'bg-blue-500'" :style="{ width: `${pctThis}%` }"></div>
            </div>
        </div>

        <div class="mt-5 grid grid-cols-[1fr_auto] gap-6">
            <!-- 왼쪽 : 양품 · 불량 · 작업자 · 설비 · 창고 · 시간 -->
            <div class="min-w-0 space-y-4">
                <div data-field="qty" :class="err('qty')" :title="errors.qty || null">
                    <label class="lbl">양품 수량 <span class="text-red-500">*</span></label>
                    <input ref="qtyRef" :value="form.qty" type="text" inputmode="decimal" autocomplete="off" placeholder="0"
                        class="qty-input w-full" @input="onQtyType($event.target.value)" @keydown.enter.prevent="save" />
                    <div class="mt-2 grid grid-cols-4 gap-2">
                        <button v-for="d in [-10, -1, 1, 10]" :key="d" type="button" class="kbtn" @click="bump(d)">{{ d > 0 ? `+${d}` : d }}</button>
                    </div>
                    <button type="button" class="kbtn w-full mt-2 !text-blue-700 !border-blue-300 !bg-blue-50" :disabled="remain <= 0" @click="setQty(remain)">
                        남은 수량 전부 ( {{ fmtNum(remain) }} )
                    </button>
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div data-field="operator_idx" :class="err('operator_idx')" :title="errors.operator_idx || null">
                        <label class="lbl">작업자 <span class="text-red-500">*</span></label>
                        <UserSelect v-model="form.operator_idx" :users="ctx.users ?? []" placeholder="작업자 선택" class="w-full" />
                    </div>
                    <div data-field="equipment_idx" :class="err('equipment_idx')" :title="errors.equipment_idx || null">
                        <label class="lbl">설비</label>
                        <BaseSelect v-model="form.equipment_idx" :options="equipOptions" class="w-full" />
                    </div>
                    <div v-if="op.receives_on_run" class="col-span-2" data-field="warehouse_idx" :class="err('warehouse_idx')" :title="errors.warehouse_idx || null">
                        <label class="lbl">입고 창고 <span class="text-red-500">*</span></label>
                        <WarehouseSelect v-model="form.warehouse_idx" :options="ctx.warehouses ?? []" class="w-full" placeholder="창고" />
                    </div>
                </div>

                <!-- 작업 시간 ( 11-30 ) : 큰 달력( BaseDatePicker lg )으로 시작 · 종료를 바로 고른다 · 시작은 비우면 자동 -->
                <div class="grid grid-cols-2 gap-4">
                    <div data-field="started_at" :class="err('started_at')" :title="errors.started_at || null">
                        <label class="lbl">시작 시간 <span class="text-sm font-normal text-gray-400">{{ startAuto ? '( 자동 )' : '' }}</span></label>
                        <BaseDatePicker :model-value="form.started_at" mode="datetime" size="lg" class="w-full" @update:model-value="onStartInput" />
                    </div>
                    <div data-field="worked_at" :class="err('worked_at')" :title="errors.worked_at || null">
                        <label class="lbl">종료 시간 <span class="text-red-500">*</span></label>
                        <BaseDatePicker v-model="form.worked_at" mode="datetime" size="lg" class="w-full" />
                    </div>
                </div>
            </div>

            <!-- 오른쪽 : 숫자 패드 · 불량 -->
            <!--   불량 칸은 맨 아래로 ( mt-auto ) — 왼쪽 종료 시간 칸과 아래 끝 · 높이( 52px )가 같다 ( 12-04 ) -->
            <div class="w-[264px] flex flex-col gap-4">
                <div class="grid grid-cols-3 gap-2">
                    <button v-for="k in KEYS" :key="k" type="button" class="pad" :class="k === 'C' ? '!text-red-600' : k === '←' ? '!text-gray-600' : ''" @click="press(k)">{{ k }}</button>
                </div>
                <div class="mt-auto" data-field="defects" :class="err('defects')" :title="errors.defects || defectText || null">
                    <label class="lbl">불량</label>
                    <button type="button" class="kbtn w-full px-4 flex items-center justify-between gap-3" @click="openDefects">
                        불량 입력
                        <span class="min-w-[2rem] h-8 px-2 inline-flex items-center justify-center rounded-full text-base font-bold"
                            :class="defectTotal > 0 ? 'bg-red-100 text-red-700' : 'bg-gray-200 text-gray-600'">{{ fmtNum(defectTotal) }}</span>
                    </button>
                </div>
            </div>
        </div>

        <p v-if="op.ifl_fail > 0" class="mt-4 px-4 py-2 rounded-lg border border-amber-200 bg-amber-50 text-base text-amber-800">
            ⚠ 이 공정에 초 · 중 · 종 검사 불량 <b>{{ fmtNum(op.ifl_fail) }}</b>개가 기록돼 있습니다.
        </p>
        <p v-if="op.receives_on_run" class="mt-3 text-base text-blue-700">마지막 공정이라 저장하면 이 수량만큼 바로 제품을 입고합니다.</p>

        <!-- 단추 줄은 창 아래에 붙임 ( 내용이 길어도 늘 보인다 · ModalFooter 와 같은 방식 ) -->
        <div class="modal-foot sticky -bottom-3 z-10 -mb-3 pb-3 bg-white mt-5 pt-4 border-t grid grid-cols-[1fr_2fr] gap-3">
            <button type="button" class="big-btn bg-gray-100 text-gray-700 hover:bg-gray-200" @click="emit('close')">취소</button>
            <button type="button" class="big-btn bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-60" :disabled="busy" @click="save">{{ busy ? '저장 중…' : '저장' }}</button>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import DefectInputModal from '@core/Components/Production/DefectInputModal.vue';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { fmtNum } from '@core/Utils/format';
import { crewDefault, crewWorkerFor } from '@core/Components/Production/opCrew';
import { defaultRunQty } from '@core/Components/Production/opRunQty';

const props = defineProps({
    line:   { type: Object, required: true },        // 작업지시 줄 ( opResult.show )
    op:     { type: Object, required: true },        // 고른 공정
    ctx:    { type: Object, default: () => ({}) },   // formData { users, warehouses, equipments, me }
    onDone: { type: Function, default: null },
    session: { type: Object, default: null },   // [작업 종료] 로 열면 그 진행 중 작업 { session_idx, started_at, equipment_idx, operator_idx } ( 12-01 )
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();
const modalStore = useModalStore();

const runLot = computed(() => props.line.lot_mode === 'RUN');

// ---- 수량 요약 ( OpRunFormModal 과 같은 셈 ) ----
const unit    = computed(() => props.line.spec_unit ?? '');
const base    = computed(() => Number(props.op.base_qty ?? props.line.target_qty ?? 0));
const done    = computed(() => Number(props.op.qty ?? 0));
const remain  = computed(() => Math.max(0, +(base.value - done.value).toFixed(6)));
const thisQty = computed(() => { const n = Number(form.qty); return isFinite(n) && n > 0 ? n : 0; });
const rest    = computed(() => +(base.value - done.value - thisQty.value).toFixed(6));
const left    = computed(() => Math.max(0, rest.value));
const over    = computed(() => Math.max(0, -rest.value));
const pctOf   = (v) => base.value > 0 ? Math.min(100, Math.max(0, (v / base.value) * 100)) : 0;
const pctDone = computed(() => pctOf(done.value));
const pctThis = computed(() => Math.min(100 - pctDone.value, pctOf(thisQty.value)));

const pad2 = (n) => String(n).padStart(2, '0');
const fmtLocal = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}T${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
const parseLocal = (s) => { const m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(s || ''); return m ? new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) : null; };

// 입고 창고 = 지난번 ( 지금 화면과 같은 키 )
const WH_KEY = 'mes.opResult.warehouse';
const lastWh = () => { try { return localStorage.getItem(WH_KEY) ?? ''; } catch (e) { return ''; } };

const form = reactive({
    // 설비 · 작업자 : [작업 종료]면 그 진행 중 작업 · 아니면 작업지시에서 정한 묶음( opCrew · 12-02 )
    qty: defaultRunQty(props.line.run_qty_mode, base.value - done.value), ...(props.session ? { equipment_idx: props.session.equipment_idx ?? '', operator_idx: props.session.operator_idx } : crewDefault(props.op, props.ctx.me)),
    started_at: '', worked_at: fmtLocal(new Date()),
    warehouse_idx: lastWh() ? Number(lastWh()) : (props.ctx.warehouses?.[0]?.warehouse_idx ?? ''),
    defects: [],
});

// ---- 양품 수량 : 숫자 패드 · ± · 남은 전부 · 키보드 ----
const KEYS   = ['7', '8', '9', '4', '5', '6', '1', '2', '3', 'C', '0', '←'];
const qtyRef = ref(null);
const clean  = (v) => {
    let s = String(v ?? '').replace(/[^\d.]/g, '');
    const i = s.indexOf('.');
    if (i >= 0) s = s.slice(0, i + 1) + s.slice(i + 1).replace(/\./g, '');
    return s.replace(/^0+(?=\d)/, '').slice(0, 12);
};
// 미리 채운 값( 12-08 )이 그대로면 숫자 패드 첫 숫자가 이어 붙지 않고 새로 시작한다
let prefilled = form.qty !== '';
function onQtyType(v) { prefilled = false; form.qty = clean(v); if (qtyRef.value && qtyRef.value.value !== form.qty) qtyRef.value.value = form.qty; }
function setQty(n) { prefilled = false; form.qty = n > 0 ? String(+n.toFixed(6)) : ''; }
function bump(d) { setQty(Math.max(0, (Number(form.qty) || 0) + d)); }
function press(k) {
    if (k === 'C') form.qty = '';
    else if (k === '←') form.qty = form.qty.slice(0, -1);
    else form.qty = clean(prefilled ? k : form.qty + k);
    prefilled = false;
}

// ---- 시작 시간 자동 ( OpRunFormModal 과 같다 ) ----
const startAuto = ref(!props.session);   // [작업 종료] : 시작 시각 = 누른 시각 ( 자동 계산 안 함 · 12-01 )
if (props.session) form.started_at = String(props.session.started_at).replace(' ', 'T');
function calcStart() {
    if (!startAuto.value) return;
    const end = parseLocal(form.worked_at);
    if (!end) return;
    const q = Number(form.qty), c = Number(props.op.cycle_time_sec) || 0;
    const sec = c > 0 && q > 0 ? q * c : 2 * 3600;
    form.started_at = fmtLocal(new Date(end.getTime() - sec * 1000));
}
watch(() => [form.qty, form.worked_at], calcStart, { immediate: true });
function onStartInput(v) { form.started_at = v; startAuto.value = !v; if (!v) calcStart(); }
// ---- 선택지 ----
const equipOptions = computed(() => {
    const cand = props.op.equipments ?? [];
    const ids  = new Set(cand.map(e => Number(e.equipment_idx)));
    return [{ value: '', label: '( 미지정 )' },
        ...cand.map(e => ({ value: e.equipment_idx, label: e.equipment_name })),
        ...(props.ctx.equipments ?? []).filter(e => !ids.has(Number(e.equipment_idx))).map(e => ({ value: e.equipment_idx, label: cand.length ? `${e.equipment_name} ( 다른 공정 )` : e.equipment_name }))];
});

// ---- 불량 ----
const { nameOf } = useCommonCode(['DEFECT_TYPE']);
const defectTotal = computed(() => form.defects.reduce((s, r) => s + (Number(r.qty) || 0), 0));
const defectText  = computed(() => form.defects.map(r => `${nameOf('DEFECT_TYPE', r.defect_type_code)} ${fmtNum(r.qty)}`).join(' · '));
function openDefects() {
    modalStore.open(DefectInputModal, {
        modalTitle: `불량 입력 [ ${props.op.name} ]`,
        value: form.defects, big: true,   // 불량 창도 크게 ( 이 화면에서 열 때만 )
        onApply: (rows) => { form.defects = rows; clearErr('defects'); },
    }, { size: 'lg', closeOnClickOutside: false });
}

// ---- 오류 : 빨간 테두리 + 커서 ( 칸이 없는 오류만 토스트 ) ----
const errors = ref({});
const ORDER  = ['qty', 'operator_idx', 'equipment_idx', 'warehouse_idx', 'defects', 'worked_at', 'started_at'];
const err      = (f) => errors.value[f] ? 'fld-err' : '';
const clearErr = (f) => { if (errors.value[f]) { const e = { ...errors.value }; delete e[f]; errors.value = e; } };
watch(() => form.qty, () => clearErr('qty'));
watch(() => form.worked_at, () => clearErr('worked_at'));
watch(() => form.started_at, () => clearErr('started_at'));
watch(() => form.operator_idx, () => clearErr('operator_idx'));
watch(() => form.equipment_idx, (v) => {
    clearErr('equipment_idx');
    // 설비를 바꾸면 : 지금 작업자가 그 설비 묶음( 작업지시 )에 없으면 그 묶음의 첫 작업자로 ( 12-02 )
    const w = crewWorkerFor(props.op, v, form.operator_idx);
    if (w !== null) form.operator_idx = w;
});
watch(() => form.warehouse_idx, () => clearErr('warehouse_idx'));

function showErrors(map) {
    errors.value = map;
    nextTick(() => {
        const loose = Object.entries(map).filter(([f]) => !document.querySelector(`[data-field="${f}"]`)).map(([, m]) => m);
        if (loose.length) showFlash(loose.join('\n'), true);
        const first = ORDER.find(f => map[f]) ?? Object.keys(map)[0];
        const box = first ? [...document.querySelectorAll(`[data-field="${first}"]`)].pop() : null;
        box?.querySelector('input:not([type=hidden]), select, button')?.focus();
        if (map.qty && !box) showFlash(map.qty, true);
    });
}
function validate() {
    const e = {};
    if (!form.worked_at) e.worked_at = '종료 시간을 넣으세요.';
    if (form.started_at && form.worked_at && form.started_at > form.worked_at) e.started_at = '시작 시간이 종료 시간보다 늦습니다.';
    if (!(Number(form.qty) > 0)) e.qty = '양품 수량을 넣으세요. ( 0보다 커야 합니다 )';
    if (form.operator_idx === '' || form.operator_idx === null) e.operator_idx = '작업자를 고르세요.';
    if (props.op.receives_on_run && (form.warehouse_idx === '' || form.warehouse_idx === null)) e.warehouse_idx = '입고 창고를 고르세요.';
    return e;
}

const busy = ref(false);
async function save() {
    if (busy.value) return;
    const e = validate();
    if (Object.keys(e).length) { showErrors(e); return; }
    busy.value = true;
    errors.value = {};
    try {
        const { data } = await window.axios.post(route('production.opResult.addRun'), {
            work_order_op_idx: props.op.work_order_op_idx,
            qty: form.qty,
            equipment_idx: form.equipment_idx === '' ? null : Number(form.equipment_idx),
            operator_idx: Number(form.operator_idx),
            started_at: form.started_at || null,
            worked_at: form.worked_at,
            session_idx: props.session?.session_idx ?? null,   // 진행 중 작업 종료 ( 12-01 )
            warehouse_idx: props.op.receives_on_run ? Number(form.warehouse_idx) : null,
            ...(runLot.value ? { inputs: [], auto_inputs: true } : {}),   // 투입 LOT = 서버가 선입선출로 자동
            defects: form.defects,
        });
        if (props.op.receives_on_run) { try { localStorage.setItem(WH_KEY, String(form.warehouse_idx)); } catch (x) { /* 무시 */ } }
        props.onDone?.(`${props.op.name} 실적 ${fmtNum(form.qty)} 을 넣었습니다.${defectTotal.value > 0 ? ` ( 불량 ${fmtNum(defectTotal.value)} )` : ''}${props.op.receives_on_run ? ' ( 제품 입고 )' : ''}${data.auto_done ? ` ${data.auto_done}` : ''}`, data.warnings ?? []);   // auto_done : 작업지시 자동 완료 ( 12-22 )
        emit('close');
    } catch (x) {
        const s = x.response?.status;
        if (s === 422) {
            const map = {};
            Object.entries(x.response.data.errors ?? {}).forEach(([k, v]) => { const f = k.split('.')[0]; map[f] = map[f] ? `${map[f]}\n${v[0]}` : v[0]; });
            showErrors(map);
        } else {
            showFlash(s === 403 ? '권한이 없습니다.' : '실적을 넣지 못했습니다.', true);
        }
    } finally {
        busy.value = false;
    }
}

onMounted(() => nextTick(() => { qtyRef.value?.focus(); qtyRef.value?.select(); }));   // 미리 채운 수량은 바로 덮어 쓸 수 있게
</script>

<style scoped>
.kiosk { font-size: 18px; color: theme('colors.gray.800'); }
.lbl   { display: block; margin-bottom: 6px; font-size: 16px; font-weight: 600; color: theme('colors.gray.600'); }

/* 양품 수량 칸 */
.qty-input {
    height: 72px; padding: 0 20px;
    border: 2px solid theme('colors.gray.300'); border-radius: 12px; background: theme('colors.white');
    font-size: 40px; font-weight: 700; text-align: right; font-variant-numeric: tabular-nums; color: theme('colors.gray.900');
    outline: none;
}
.qty-input:focus { border-color: theme('colors.blue.500'); box-shadow: 0 0 0 4px theme('colors.blue.500 / 15%'); }

/* 단추 */
.kbtn {
    height: 52px; padding: 0 12px;
    border: 1px solid theme('colors.gray.300'); border-radius: 10px; background: theme('colors.white');
    font-size: 18px; font-weight: 600; color: theme('colors.gray.700');
    user-select: none; touch-action: manipulation;
}
.kbtn:active:not(:disabled), .pad:active { transform: scale(0.97); }
.kbtn:hover:not(:disabled) { background: theme('colors.gray.50'); }
.kbtn:disabled { opacity: 0.45; }
.pad {
    height: 72px;
    border: 1px solid theme('colors.gray.300'); border-radius: 12px; background: theme('colors.gray.50');
    font-size: 28px; font-weight: 700; color: theme('colors.gray.800');
    user-select: none; touch-action: manipulation;
}
.pad:hover { background: theme('colors.gray.100'); }
.big-btn { height: 64px; border-radius: 12px; font-size: 22px; font-weight: 700; user-select: none; touch-action: manipulation; }

/* 고르기 · 날짜 칸을 크게 */
.kiosk :deep(.base-select) { height: 52px; font-size: 18px; border-radius: 10px; padding-left: 14px; }

/* 오류 칸 : 빨간 테두리 */
.fld-err .qty-input,
.fld-err :deep(.base-select),
.fld-err :deep(.dp__input),
.fld-err .kbtn {
    border-color: theme('colors.red.400') !important;
    box-shadow: 0 0 0 3px theme('colors.red.400 / 15%');
}
.fld-err .lbl { color: theme('colors.red.600'); }
</style>
