<!-- 생산계획 등록 / 수정 ( 모달 본체 ) — docs/생산계획-설계.md
     - 계획 하나 = 품목 하나 · 기간 · 수주 줄 여럿 ( 담을 수량은 줄마다 · 계획 수량 = 합 )
     - [+ 품목] ( 12-08 ) : 수주 없이 품목으로 — 품목마다 계획 한 건( 출처 없음 · 공정 · 자재는 품목 것 ) · [+ 품목] [+ 수주 품목] 모두 큰 찾기 창( ItemSearchModal · OrderLinePick )
     - [+ 수주 품목] : 확정 · 진행 중 · 계획 안 잡힌 수량이 있는 줄 — 수정 때는 첫 줄과 품목 · 공정 · 자재가 같은 줄만 ( 그대로 작업지시 줄 하나가 된다 )
     - 새 계획 ( 12-03 ) : 여러 품목을 섞어 담을 수 있다 → 저장하면 품목 · 공정 · 자재가 같은 줄끼리 계획 여러 건 ( 서버 ProductionPlanService::saveMany )
         표에 「계획」 칸( 1 · 2 … — 같은 품목끼리는 하나의 계획 ) · 표 위에 계획별 합계( 번호 · 품목 · 수량 합 ) · 공정 · 자재 고치기는 계획이 한 건일 때만 ( 여러 건이면 저장한 뒤 계획마다 )
     - [공정] · [자재] : 담긴 수주 줄 전부의 공정 · 자재를 같이 고친다 ( 수주 화면과 같은 창 — [적용] 하면 바로 저장 · 작업지시가 생기면 잠김 )
     - 작업지시가 생긴 계획은 담긴 수주 줄을 바꿀 수 없고( 수량만 ) 지시 수량 아래로 줄일 수 없다 ( 서버가 막음 )
     - [삭제] : 작업지시가 없으면 삭제 · 취소된 지시만 있으면 계획 취소 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
            <div class="grid grid-cols-4 gap-x-4 gap-y-3">
                <FormField label="계획번호">
                    <p class="h-[30px] flex items-center text-gray-700">{{ form.plan_no || '저장할 때 자동으로 매깁니다' }}</p>
                </FormField>
                <FormField label="품목">
                    <p v-if="groups.length > 1" class="h-[30px] flex items-center text-gray-700 truncate" :title="groups.map(g => g.label).join('\n')">{{ itemCount }}개 품목 · 계획 <b class="mx-0.5 text-blue-700">{{ groups.length }}</b>건으로 나눠 등록</p>
                    <p v-else class="h-[30px] flex items-center text-gray-700 truncate" :title="itemLabel">{{ itemLabel || '품목을 담으면 정해집니다' }}</p>
                </FormField>
                <FormField label="생산 시작일" required :error="errors.start_date">
                    <BaseDatePicker v-model="form.start_date" class="w-full" :disabled="readonly" @update:model-value="onStartChange" />
                </FormField>
                <FormField label="완료 예정일" required :error="errors.end_date">
                    <BaseDatePicker v-model="form.end_date" class="w-full" :disabled="readonly" />
                </FormField>
                <FormField label="비고" class="col-span-3">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="200" :disabled="readonly" />
                </FormField>
                <FormField label="일정">
                    <BaseButton variant="secondary" class="w-full" title="생산계획 달력 위에 이 계획을 올려 보고 생산 시작일 · 완료 예정일을 정합니다" @click="openCalendar">달력에서 {{ readonly ? '보기' : '배치' }}</BaseButton>
                </FormField>
            </div>

            <!-- 담긴 수주 품목 · 품목 -->
            <section class="mt-4">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">품목 리스트 <span class="text-red-500">*</span></span>
                    <span v-if="groups.length > 1" class="text-xs text-gray-400">( {{ form.sources.length }} ) · 계획 {{ groups.length }}건</span>
                    <span v-else class="text-xs text-gray-400">( {{ form.sources.length }} ) · 계획 수량 <b class="text-gray-700">{{ fmtNum(totalQty) }}</b> {{ unit }}</span>
                    <span v-if="isRework" class="text-xs px-1 rounded bg-amber-50 text-amber-700">부적합품 재생산</span>
                    <span v-if="directed > 0" class="text-xs text-gray-400">· 지시됨 {{ fmtNum(directed) }} ( 담긴 품목은 바꿀 수 없고 수량만 )</span>
                    <div class="flex-1"></div>
                    <template v-if="!readonly && canChangeLines">
                        <BaseButton v-if="canAddItem" size="sm" variant="secondary" title="수주 없이 품목으로 계획을 잡습니다" @click="openItems">+ 품목</BaseButton>
                        <BaseButton v-if="canAddOrder" size="sm" variant="secondary" title="확정 수주 품목 중 아직 계획을 안 잡은 것" @click="openOrderLines">+ 수주 품목</BaseButton>
                    </template>
                </div>
                <FieldError :error="errors.sources" :mark="false" />
                <!-- 계획별 합계 ( 12-03 · 저장하면 생길 계획 — 번호 · 품목 · 수량 합 ) -->
                <div v-if="multi" class="flex flex-wrap items-center gap-1.5 mb-1.5">
                    <span v-for="(g, k) in groupSums" :key="g.key" class="inline-flex items-center gap-1.5 h-6 pl-1 pr-2 rounded-full border border-gray-200 bg-white text-xs text-gray-700" :title="g.label">
                        <span class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full text-[11px] font-semibold" :class="GROUP_CLASS[k % GROUP_CLASS.length]">{{ k + 1 }}</span>
                        <span class="max-w-[16rem] truncate">{{ g.name }}</span>
                        <b class="tabular-nums text-gray-900">{{ fmtNum(g.qty) }}</b><span class="text-gray-400">{{ g.unit }}</span>
                        <span v-if="!g.order" class="text-gray-400">( 수주 없음 )</span>
                        <span v-else-if="g.count > 1" class="text-gray-400">( 수주 {{ g.count }} )</span>
                    </span>
                </div>

                <div class="border rounded overflow-x-auto">
                    <table class="w-full min-w-[848px] table-fixed text-xs">
                        <colgroup>
                            <!-- 품목은 늘 · 남는 폭 / 고객은 좁게 ( 12-03 ) · 계획 번호 칸은 여러 건일 때만 -->
                            <col v-if="multi" class="w-12"> <col class="w-36"> <col> <col class="w-32"> <col class="w-24"> <col class="w-24"> <col class="w-28"> <col class="w-20"> <col v-if="!readonly && canChangeLines" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th v-if="multi" class="px-2 py-1.5" title="같은 품목끼리는 하나의 계획이 됩니다 ( 공정 · 자재가 다르면 따로 )">계획</th>
                                <th class="px-2 py-1.5 text-left">수주</th><th class="px-2 py-1.5 text-left">품목</th><th class="px-2 py-1.5 text-left">고객</th>
                                <th class="px-2 py-1.5">납기</th><th class="px-2 py-1.5 text-right">수주 수량</th>
                                <th class="px-2 py-1.5 text-right">담을 수량 *</th><th class="px-2 py-1.5 text-right">지시됨</th>
                                <th v-if="!readonly && canChangeLines" class="px-2 py-1.5"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.sources.length"><td :colspan="(!readonly && canChangeLines ? 8 : 7) + (multi ? 1 : 0)" class="px-2 py-4 text-center text-gray-400">[+ 품목] 또는 [+ 수주 품목]으로 담으세요.</td></tr>
                            <!-- 글자 칸은 입력 칸( sm 30px )과 같은 줄 높이 · 세로 가운데 — 오류 문구가 붙어도 글자는 입력 칸 높이에 맞춰 위쪽 -->
                            <tr v-for="(s, i) in form.sources" :key="isItemRow(s) ? `i${s.item_idx}` : s.sales_order_line_idx" class="border-t align-top">
                                <td v-if="multi" class="px-2 text-center py-1 leading-[30px]"><span class="inline-flex items-center justify-center min-w-[20px] h-5 px-1 rounded-full text-[11px] font-semibold" :class="GROUP_CLASS[(groupNo(s) - 1) % GROUP_CLASS.length]">{{ groupNo(s) }}</span></td>
                                <td class="px-2 whitespace-nowrap py-1 leading-[30px]"><span v-if="isItemRow(s)" class="text-gray-400">수주 없음</span><template v-else>{{ s.order_no }} <span class="text-gray-400">#{{ s.line_no }}</span></template></td>
                                <td class="px-2 truncate py-1 leading-[30px]" :title="`${s.item_code} ${s.item_name}${s.item_spec ? ' · ' + s.item_spec : ''}`">{{ s.item_name }} <span class="text-gray-400">[{{ s.item_code }}]</span></td>
                                <td class="px-2 truncate py-1 leading-[30px]" :title="s.partner_name">{{ s.partner_name }}</td>
                                <td class="px-2 text-center py-1 leading-[30px]">{{ s.due_date }}</td>
                                <td class="px-2 text-right text-gray-500 py-1 leading-[30px]">{{ isItemRow(s) ? '' : fmtNum(s.order_qty) }}</td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="s.qty" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <FieldError :error="srcErr(i)" />
                                </td>
                                <td class="px-2 text-right text-gray-500 py-1 leading-[30px]">{{ fmtNum(s.directed_qty) }}</td>
                                <td v-if="!readonly && canChangeLines" class="px-1 text-center py-1 leading-[30px]">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="빼기" @click="removeSource(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            </section>

            <!-- 공정 · 자재 ( 담긴 수주 줄의 것 ) -->
            <p v-if="groups.length > 1" class="mt-4 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60 text-xs text-gray-500">계획이 {{ groups.length }}건으로 나뉩니다. 수주 품목의 공정 · 자재는 저장한 뒤 계획마다 열어 고치세요.</p>
            <p v-else-if="form.sources.length && isItemRow(form.sources[0])" class="mt-4 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60 text-xs text-gray-500">수주 없이 잡은 계획입니다. 작업지시를 만들 때 품목에 등록된 공정 · 자재를 불러옵니다.</p>
            <section v-else-if="form.sources.length" class="mt-4 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60 flex items-center gap-3">
                <span class="text-xs font-semibold text-gray-500">공정 · 자재</span>
                <span class="text-xs text-gray-400">담긴 수주 품목 {{ form.sources.length }}개의 공정 · 자재를 같이 고칩니다 ( [적용] 하면 바로 저장 )</span>
                <div class="flex-1"></div>
                <template v-if="setup">
                    <button type="button" class="text-blue-700 hover:underline" @click="openRouting">공정 {{ setup.routing.lines.length }}</button>
                    <span v-if="setup.routing.modified" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-amber-50 text-amber-700">수정됨</span>
                    <button type="button" class="text-blue-700 hover:underline" @click="openMaterial">자재 {{ setup.material.lines.length }}</button>
                    <span v-if="setup.material.modified" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-amber-50 text-amber-700">수정됨</span>
                    <span v-if="setup.routing.locked" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-gray-100 text-gray-500" title="작업지시가 생성되어 공정 · 자재를 바꿀 수 없습니다">잠김</span>
                </template>
                <span v-else class="text-xs text-gray-400">불러오는 중…</span>
            </section>
        </template>

        <ModalFooter>
            <template v-if="isEdit && canDelete && form.status !== 'CANCELED'" #left>
                <BaseButton size="sm" variant="danger" :disabled="saving" @click="remove">삭제</BaseButton>
            </template>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ readonly ? '닫기' : '취소' }}</BaseButton>
            <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading" @click="save">{{ isEdit ? '저장' : '등록' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import OrderLinePick from '@core/Components/Production/OrderLinePick.vue';
import WorkOrderCalendar from '@core/Components/Production/WorkOrderCalendar.vue';
import OrderLineRoutingForm from '@core/Components/Order/OrderLineRoutingForm.vue';
import OrderLineMaterialForm from '@core/Components/Order/OrderLineMaterialForm.vue';
import { linkRouting, toMaterialPayload } from '@core/Components/Order/orderMaterial';
import { toLinePayload } from '@core/Components/Config/routingLines';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { useToast } from '@core/Composables/useToast';
import { todayYmd } from '@core/Utils/calendar';
import { withSpec, fmtNum } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    plan:       { type: Object,   default: null },    // 목록 · 달력의 계획 ( 다시 조회 )
    rework:     { type: Object,   default: null },    // 부적합품 처리에서 ( 12-09 ) : { defect_idx, row } — 그 불량의 재생산 계획 · 담긴 품목은 바꿀 수 없다
    preset:     { type: Object,   default: null },    // 수주 목록에서 ( 12-16 ) : { start_date, end_date, lines } — 고른 수주 품목을 담은 채로 ( orderLineBoard planPreset )
    presetDate: { type: String,   default: '' },      // 달력 빈 칸을 눌러 열면 그 날짜
    canWrite:   { type: Boolean,  default: false },
    canDelete:  { type: Boolean,  default: false },
    onSaved:    { type: Function, default: null },    // ( 계획, 경고 ) — 지우면 ( null )
});
const emit = defineEmits(['close']);

const modalStore = useModalStore();
const { showFlash } = useToast();
const isEdit = computed(() => !!props.plan?.production_plan_idx);

const form = reactive({
    production_plan_idx: props.plan?.production_plan_idx ?? null, plan_no: '', status: 'PLANNED',
    start_date: props.presetDate || '', end_date: props.presetDate || '', remark: '',
    sources: [],   // [{ sales_order_line_idx, order_no, line_no, partner_name, due_date, order_qty, qty, directed_qty, item_*, routing_key?, material_key? }] · 수주 없는 품목 줄( 12-08 )은 sales_order_line_idx 가 없다
});
const item     = ref(null);   // 품목 ( 첫 줄 )
const directed = ref(0);
const readonly = computed(() => !props.canWrite || form.status === 'CANCELED');
const isRework       = ref(!!props.rework);
const canChangeLines = computed(() => directed.value <= 0 && !isRework.value);
const itemLabel = computed(() => item.value ? withSpec(`${item.value.item_code} ${item.value.item_name}`, item.value.item_spec) : '');
const unit      = computed(() => item.value?.spec_unit ?? '');
const totalQty  = computed(() => form.sources.reduce((a, s) => a + (Number(s.qty) || 0), 0));
// 새 계획의 묶음 ( 12-03 ) : 품목 · 공정 · 자재가 같은 줄끼리 한 계획 — 서버 saveMany 와 같은 열쇠 · 처음 나온 순서
//   수주 없는 품목 줄은 품목마다 따로
const isItemRow = (s) => !s.sales_order_line_idx;
const groupKey  = (s) => isItemRow(s) ? `ITEM|${s.item_idx}` : `${s.item_idx}|${s.routing_key ?? ''}|${s.material_key ?? ''}`;
const groups    = computed(() => {
    if (isEdit.value) return [];
    const map = new Map();
    form.sources.forEach(s => {
        const k = groupKey(s);
        if (!map.has(k)) map.set(k, { key: k, label: withSpec(`${s.item_code} ${s.item_name}`, s.item_spec), item_idx: s.item_idx });
    });
    return [...map.values()];
});
const multi     = computed(() => groups.value.length > 1);
const itemCount = computed(() => new Set(groups.value.map(g => g.item_idx)).size);
const groupNo   = (s) => groups.value.findIndex(g => g.key === groupKey(s)) + 1;
// 계획별 합계 — 품목 이름 · 담을 수량 합 · 단위 · 수주 줄 수
const groupSums = computed(() => groups.value.map(g => {
    const rows = form.sources.filter(s => groupKey(s) === g.key);
    const f = rows[0] ?? {};
    return { key: g.key, label: g.label, name: f.item_name ?? '', unit: f.spec_unit ?? '', count: rows.length, order: !isItemRow(f), qty: rows.reduce((a, s) => a + (Number(s.qty) || 0), 0) };
}));
const GROUP_CLASS = ['bg-blue-100 text-blue-700', 'bg-amber-100 text-amber-800', 'bg-green-100 text-green-700', 'bg-purple-100 text-purple-700', 'bg-pink-100 text-pink-700', 'bg-teal-100 text-teal-700'];

const loading  = ref(true);
const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const srcErr   = (i) => errors.value[`sources.${i}.qty`]?.[0] ?? '';


// 시작일을 바꾸면 완료 예정일이 앞이면 같이 ( 기간 유지는 달력 끌기에서 )
function onStartChange(v) {
    if (v && (!form.end_date || form.end_date < v)) form.end_date = v;
}

// ---- 담기 ( 큰 찾기 창 ) ----
//   새 계획 : 품목 · 수주 품목을 섞어 여러 개 / 수정 : 계획 하나 = 수주 품목 여럿( 같은 품목 ) 또는 품목 하나
const canAddItem  = computed(() => !isEdit.value || !form.sources.length);
const canAddOrder = computed(() => !isEdit.value || !form.sources.some(isItemRow));
function openItems() {
    const add = (list) => addRows(list.map(m => ({ item_idx: m.item_idx, item_code: m.item_code, item_name: m.item_name, item_spec: m.spec, spec_unit: m.spec_unit, qty: '', directed_qty: 0 })));
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 찾기',
        remote: { types: ['PRODUCT'] }, showType: true,
        exclude: form.sources.filter(isItemRow).map(s => s.item_idx),
        ...(isEdit.value ? { onPick: (m) => add([m]) } : { multiple: true, onPickMany: add }),
    }, { size: 'xl' });
}
function openOrderLines() {
    const lines = form.sources.filter(s => !isItemRow(s));
    modalStore.open(OrderLinePick, {
        modalTitle: '수주 품목 찾기',
        single: isEdit.value,
        itemIdx: isEdit.value && lines.length ? lines[0].item_idx : null,
        planIdx: form.production_plan_idx,
        firstIdx: isEdit.value ? (lines[0]?.sales_order_line_idx ?? null) : null,
        exclude: lines.map(s => s.sales_order_line_idx),
        onPickMany: (list) => addRows(list.map(l => ({ ...l, qty: l.remain_qty > 0 ? String(l.remain_qty) : '', directed_qty: 0 }))),
    }, { size: 'xl' });
}
function addRows(rows) {
    form.sources.push(...rows);
    errors.value = {};
    syncFirst();
}
function removeSource(i) {
    form.sources.splice(i, 1);
    errors.value = {};   // 줄 번호가 밀리므로 줄 오류는 비운다
    syncFirst();
}
// 품목 이름 · 공정 · 자재는 첫 줄 기준
function syncFirst() {
    const f = form.sources[0];
    item.value = f ? { item_idx: f.item_idx, item_code: f.item_code, item_name: f.item_name, item_spec: f.item_spec, spec_unit: f.spec_unit } : null;
    loadSetup();
}

// ---- 달력에서 배치 ( 12-07 · 작업지시 등록과 같은 창 ) — 날짜만 채우고 저장은 이 창의 [저장] ----
function openCalendar() {
    modalStore.open(WorkOrderCalendar, {
        modalTitle: `생산계획 일정 배치${form.plan_no ? ` [ ${form.plan_no} ]` : ''}`,
        kind: 'plan',
        startDate: form.start_date || '', dueDate: form.end_date || '',
        sheetNo: form.plan_no || '', planIdx: form.production_plan_idx ?? null,
        title: groupSums.value.length ? groupSums.value.map(g => `${g.name} ${fmtNum(g.qty)}`).join(' · ')
            : (item.value ? `${item.value.item_name} ${fmtNum(totalQty.value)}` : '품목 없음'),   // 수정은 품목 하나 ( groups 가 비어 있다 )
        editable: !readonly.value,
        onApply: (start, due) => { form.start_date = start; form.end_date = due; },
    }, { size: 'full' });
}

// ---- 공정 · 자재 ( 담긴 수주 줄 것 — 첫 줄을 보여 주고 저장은 전부 ) ----
const setup = ref(null);
let setupSeq = 0;   // 늦게 온 앞 요청은 버린다
const sourceIdxs = () => form.sources.map(s => s.sales_order_line_idx);
async function loadSetup() {
    const my = ++setupSeq;
    setup.value = null;
    if (!form.sources.length || groups.value.length > 1 || isItemRow(form.sources[0])) return;
    const [first, ...rest] = sourceIdxs();
    try {
        const { data } = await window.axios.get(route('production.plan.lineSetup', first), { params: { with: rest } });
        if (my !== setupSeq) return;
        setup.value = { ...data, material: { ...data.material, lines: linkRouting(data.material.lines ?? [], data.routing.lines ?? []) } };
    } catch (e) {
        if (my === setupSeq) errorMsg.value = '수주 품목의 공정 · 자재를 불러오지 못했습니다.';
    }
}
async function saveSetup(payload, what) {
    try {
        const { data } = await window.axios.post(route('production.plan.saveLineSetup'), { sales_order_line_idxs: sourceIdxs(), ...payload });
        showFlash(`${what}을 저장했습니다. ( 수주 품목 ${form.sources.length}개 )` + (data.warnings?.length ? ` ⚠ ${data.warnings.join(' / ')}` : ''));
        await loadSetup();
    } catch (e) {
        const s = e.response?.status;
        const msg = s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n') : (s === 403 ? '권한이 없습니다.' : `${what}을 저장하지 못했습니다.`);
        showAlert(`${what} 저장`, msg, 'error');
    }
}
const setupTitle = () => `${itemLabel.value} · 수주 품목 ${form.sources.length}개`;
function openRouting() {
    modalStore.open(OrderLineRoutingForm, {
        initial: setup.value.routing.lines,
        processes: setup.value.processes,
        itemIdx: item.value?.item_idx,
        readonly: readonly.value,
        locked: setup.value.routing.locked,
        errors: {},
        errorPrefix: 'routing_lines',
        onApply: (rows) => saveSetup({ routing_lines: rows.map(toLinePayload) }, '공정'),
        modalTitle: `공정 [ ${setupTitle()} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}
function openMaterial() {
    modalStore.open(OrderLineMaterialForm, {
        initial: setup.value.material.lines,
        routingRows: setup.value.routing.lines,
        processes: setup.value.processes,
        canCreate: setup.value.can_create_item === true,
        itemIdx: item.value?.item_idx,
        readonly: readonly.value,
        locked: setup.value.material.locked,
        errors: {},
        errorPrefix: 'material_lines',
        onApply: (rows) => saveSetup({ material_lines: toMaterialPayload(rows, setup.value.routing.lines) }, '자재'),
        modalTitle: `자재 [ ${setupTitle()} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

// ---- 불러오기 ----
onMounted(async () => {
    try {
        if (isEdit.value) {
            const { data } = await window.axios.get(route('production.plan.show', form.production_plan_idx));
            const p = data.plan;
            Object.assign(form, {
                plan_no: p.plan_no, status: p.status, start_date: p.start_date, end_date: p.end_date, remark: p.remark ?? '',
                sources: p.sources?.length ? p.sources.map(s => ({ ...s, qty: String(s.qty) }))
                    : [{ item_idx: p.item_idx, item_code: p.item_code, item_name: p.item_name, item_spec: p.item_spec, spec_unit: p.spec_unit, qty: String(p.qty), directed_qty: p.directed_qty ?? 0 }],   // 수주 없는 계획
            });
            item.value     = { item_idx: p.item_idx, item_code: p.item_code, item_name: p.item_name, item_spec: p.item_spec, spec_unit: p.spec_unit };
            directed.value = p.directed_qty ?? 0;
            isRework.value = !!p.is_rework;
            loadSetup();
        } else if (props.rework) {
            form.start_date ||= todayYmd();
            form.end_date   ||= form.start_date;
            addRows([{ ...props.rework.row, directed_qty: 0 }]);
        } else if (props.preset) {
            form.start_date = props.preset.start_date;
            form.end_date   = props.preset.end_date;
            addRows(props.preset.lines);
        }
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '계획을 찾을 수 없습니다. 새로고침하세요.' : '계획을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

// ---- 저장 · 삭제 ----
async function save() {
    saving.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('production.plan.save'), {
            production_plan_idx: form.production_plan_idx,
            sources: form.sources.map(s => ({ ...(isItemRow(s) ? { item_idx: s.item_idx } : { sales_order_line_idx: s.sales_order_line_idx }), qty: s.qty === '' ? null : String(s.qty) })),
            start_date: form.start_date || null,
            end_date: form.end_date || null,
            remark: form.remark || null,
            ...(props.rework && !isEdit.value ? { rework: { defect_idx: props.rework.defect_idx, action: 'REMAKE' } } : {}),
        });
        props.onSaved?.(data.plan, data.warnings ?? [], data.plans ?? []);
        emit('close');
    } catch (e) {
        handleError(e, '저장하지 못했습니다.');
    } finally {
        saving.value = false;
    }
}
async function remove() {
    const r = await showAlert('계획 삭제', `${form.plan_no} 를 지웁니다.\n( 취소된 작업지시가 있었으면 계획 취소로 남습니다 )`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true; errorMsg.value = '';
    try {
        await window.axios.post(route('production.plan.del'), { production_plan_idxs: [form.production_plan_idx] });
        props.onSaved?.(null, []);
        emit('close');
    } catch (e) {
        handleError(e, '지우지 못했습니다.');
    } finally {
        saving.value = false;
    }
}
function handleError(e, fallback) {
    const s = e.response?.status;
    if (s === 422) {
        errors.value = e.response.data.errors ?? {};
        const shown = /^(sources(\.\d+\.qty)?|start_date|end_date)$/;
        const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
        if (other.length) errorMsg.value = other.join('\n');
    } else {
        errorMsg.value = s === 403 ? '권한이 없습니다.' : (s === 404 ? '계획을 찾을 수 없습니다.' : fallback);
    }
}
</script>
