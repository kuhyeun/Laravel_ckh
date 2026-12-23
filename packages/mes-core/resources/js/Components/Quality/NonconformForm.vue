<!-- 부적합품 처리 창 ( 12-09 ) — 불량 하나를 폐기 · 새로 생산 · 재작업으로 나눠 처리 ( 현물수정은 12-09 재설계로 뺐다 — 현물수정관리 )
     - 수량 · 이을 수주( 불량이 나온 수주 )를 정하고 처리를 고른다 · 폐기는 바로 / 새로 생산 · 재작업은 작업지시 · 생산계획 등록 창을 연다 ( 저장해야 처리된다 )
     - 재작업 ( 12-21 ) : 공정 · 외주 불량만 — 원래 작업지시의 공정 중 시작 공정을 고르면 그 공정 ~ 끝을 자재 없이 작업지시 ( 기본 = 불량 공정 · 검사 공정이면 그 앞 공정 )
     - 처리 이력 : 폐기 · 기존 처리는 [취소] · 재생산은 그 작업지시 · 생산계획을 취소하면 저절로 처리 대기로 -->
<template>
    <div class="mt-3 text-sm">
        <p v-if="!d" class="py-8 text-center text-gray-400">{{ errorMsg ? '' : '불러오는 중...' }}</p>

        <template v-else>
            <div class="grid grid-cols-4 gap-x-4 gap-y-3">
                <FormField label="품목" class="col-span-2"><p class="val">{{ label }}</p></FormField>
                <FormField label="LOT"><p class="val">{{ d.lot_no || '—' }}</p></FormField>
                <FormField label="발생일시"><p class="val">{{ d.occurred_at }}</p></FormField>
                <FormField label="작업지시 · 출하"><p class="val">{{ d.ref_no || '—' }}</p></FormField>
                <FormField label="공정"><p class="val">{{ d.op_name || '—' }}</p></FormField>
                <FormField label="불량 유형"><p class="val">{{ d.defect_type }}<span v-if="d.reason" class="ml-1 text-gray-500 truncate" :title="d.reason">( {{ d.reason }} )</span></p></FormField>
                <FormField label="불량 수량 / 남은 수량"><p class="val">{{ fmtNum(d.qty) }} / <b class="ml-1" :class="d.remaining > 0 ? 'text-red-600' : 'text-gray-500'">{{ fmtNum(d.remaining) }}</b><span class="ml-1 text-gray-500">{{ d.spec_unit }}</span></p></FormField>
            </div>

            <section v-if="canWrite && d.remaining > 0" class="mt-4 p-3 rounded border border-gray-200 bg-gray-50/60">
                <div class="grid grid-cols-4 gap-x-4">
                    <FormField label="처리 수량" required :error="errors.qty"><BaseInput v-model="qty" type="number" min="0" class="w-full text-right" /></FormField>
                    <FormField label="재생산을 이을 수주"><BaseSelect v-model="orderIdx" :options="orderOptions" class="w-full" /></FormField>
                    <FormField label="폐기 사유" class="col-span-2" :error="errors.remark"><BaseInput v-model="remark" maxlength="200" class="w-full" /></FormField>
                </div>
                <div class="flex flex-wrap items-center gap-2 mt-3">
                    <BaseButton size="sm" variant="danger" :disabled="busy" @click="scrap">폐기</BaseButton>
                    <template v-if="info.can_wo">
                        <BaseButton size="sm" variant="secondary" title="자재를 넣어 처음부터 만듭니다 ( 불량품은 폐기 )" @click="openWorkOrder">새로 생산 · 작업지시</BaseButton>
                    </template>
                    <BaseButton v-if="info.can_plan" size="sm" variant="secondary" title="자재를 넣어 처음부터 만듭니다 ( 불량품은 폐기 )" @click="openPlan">새로 생산 · 생산계획</BaseButton>
                    <template v-if="info.can_wo && startOptions.length">
                        <span class="mx-1 h-5 border-l border-gray-300"></span>
                        <span class="text-xs text-gray-600">재작업 시작</span>
                        <BaseSelect v-model="startOp" :options="startOptions" class="w-44" />
                        <BaseButton size="sm" variant="secondary" title="불량품을 고른 공정부터 다시 작업합니다 ( 자재 없이 · 원래 작업지시의 공정 )" @click="openRework">재작업 · 작업지시</BaseButton>
                    </template>
                    <span class="text-xs text-gray-400">새로 생산 · 재작업은 열리는 창에서 등록해야 처리됩니다.</span>
                </div>
            </section>

            <section class="mt-4">
                <p class="mb-1.5 text-xs font-semibold text-gray-500">처리 이력</p>
                <div class="border rounded overflow-x-auto">
                    <table class="line-table-cols w-full min-w-[640px] table-fixed text-xs">
                        <colgroup><col class="w-20"><col class="w-24"><col><col><col class="w-52"><col class="w-20"></colgroup>
                        <thead class="bg-gray-50 text-gray-500"><tr><th class="px-2 py-1.5 text-center">처리</th><th class="px-2 py-1.5 text-right">수량</th><th class="px-2 py-1.5 text-left">작업지시 · 생산계획</th><th class="px-2 py-1.5 text-left">사유</th><th class="px-2 py-1.5 text-left">처리한 사람</th><th></th></tr></thead>
                        <tbody>
                            <tr v-if="!info.actions.length"><td colspan="6" class="px-2 py-4 text-center text-gray-400">아직 처리하지 않았습니다.</td></tr>
                            <tr v-for="a in info.actions" :key="a.action_idx" class="border-t" :class="a.live ? '' : 'text-gray-400 line-through'">
                                <td class="px-2 py-1.5 text-center">{{ a.label }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ fmtNum(a.qty) }}</td>
                                <td class="px-2 py-1.5">
                                    <button v-if="a.live && a.wo_no && info.can_wo" type="button" class="text-blue-700 hover:underline" @click="openSheet(a)">{{ a.wo_no }}</button>
                                    <button v-else-if="a.live && a.plan_no && info.can_plan" type="button" class="text-blue-700 hover:underline" @click="openSavedPlan(a)">{{ a.plan_no }}</button>
                                    <template v-else>{{ a.wo_no || a.plan_no }}</template>
                                </td>
                                <td class="px-2 py-1.5 truncate" :title="a.remark">{{ a.remark }}</td>
                                <td class="px-2 py-1.5">{{ a.by }} · {{ a.at }}</td>
                                <td class="px-2 py-1.5 text-center">
                                    <button v-if="canDelete && a.live && ['SCRAP', 'CLOSED'].includes(a.action)" type="button" class="text-red-600 hover:underline" :disabled="busy" @click="cancelAction(a)">취소</button>
                                    <span v-else-if="!a.live" class="inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline">취소됨</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <ModalFooter><BaseButton variant="secondary" size="sm" @click="$emit('close')">닫기</BaseButton></ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import ProductionPlanForm from '@core/Components/Production/ProductionPlanForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { withSpec, fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    defectIdx: { type: Number,   required: true },
    canWrite:  { type: Boolean,  default: false },
    canDelete: { type: Boolean,  default: false },
    onChanged: { type: Function, default: null },
});
defineEmits(['close']);

const modalStore = useModalStore();
const { showFlash } = useToast();

const info     = ref({ actions: [], orders: [], rework_ops: [] });
const d        = computed(() => info.value.defect ?? null);
const label    = computed(() => withSpec(itemLabel(d.value), d.value.item_spec));
const qty      = ref('');
const remark   = ref('');
const orderIdx = ref('');
const busy     = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const orderOptions = computed(() => [...info.value.orders.map(o => ({ value: o.sales_order_line_idx, label: `${o.order_no} #${o.line_no} · ${o.partner_name ?? ''}` })), { value: '', label: '수주 없이 ( 재고 )' }]);
const order = computed(() => info.value.orders.find(o => Number(o.sales_order_line_idx) === Number(orderIdx.value)));
// 재작업 시작 공정 ( 12-21 ) — 원래 작업지시의 불량 공정까지 ( 원자재출고 제외 )
const startOp      = ref('');
const startOptions = computed(() => info.value.rework_ops.filter(o => o.can_start).map(o => ({ value: o.work_order_op_idx, label: o.name })));

async function load() {
    try {
        const { data } = await window.axios.get(route('quality.nonconform.show', props.defectIdx));
        info.value     = data;
        qty.value      = String(data.defect.remaining);
        remark.value   = '';
        orderIdx.value = data.orders[0]?.sales_order_line_idx ?? '';
        startOp.value  = data.rework_default ?? '';
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '불량을 찾을 수 없습니다. 새로고침하세요.' : '부적합품 정보를 불러오지 못했습니다.';
    }
}
function changed(msg, warnings = []) {
    if (msg) showFlash(warnings.length ? `${msg} ⚠ ${warnings.join(' / ')}` : msg);
    load();
    props.onChanged?.();
}
async function post(name, body, msg) {
    busy.value = true; errors.value = {}; errorMsg.value = '';
    try {
        await window.axios.post(route(name), body);
        changed(msg);
    } catch (e) {
        const s = e.response?.status;
        if (s === 422) {
            errors.value = e.response.data.errors ?? {};
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !['qty', 'remark'].includes(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errorMsg.value = s === 403 ? '권한이 없습니다.' : '처리하지 못했습니다.';
        }
    } finally {
        busy.value = false;
    }
}

// 수량 확인 — 재생산 창을 열기 전 ( 저장할 때 서버가 다시 본다 )
function qtyOk() {
    const n = Number(qty.value);
    errors.value = n > 0 && n <= d.value.remaining ? {} : { qty: [`0보다 크고 남은 수량( ${fmtNum(d.value.remaining)} ) 이하로 넣으세요.`] };
    return !errors.value.qty;
}
async function scrap() {
    if (!qtyOk()) return;
    const r = await showAlert('폐기', `${label.value}\n${fmtNum(qty.value)} ${d.value.spec_unit ?? ''}을 폐기로 처리합니다.`, 'warning', 'confirm');
    if (r.isConfirmed) post('quality.nonconform.scrap', { defect_idx: props.defectIdx, qty: qty.value, remark: remark.value || null }, '폐기로 처리했습니다.');
}
async function cancelAction(a) {
    const r = await showAlert('처리 취소', `${a.label} ${fmtNum(a.qty)} 을 취소하고 처리 대기로 되돌립니다.`, 'warning', 'confirm');
    if (r.isConfirmed) post('quality.nonconform.cancel', { action_idx: a.action_idx }, '처리를 취소했습니다.');
}

// ---- 재생산 ----
function openWorkOrder() {
    if (!qtyOk()) return;
    const n = Number(qty.value), o = order.value;
    modalStore.open(WorkOrderForm, {
        prefill: {
            item_idx: d.value.item_idx, item_label: label.value, target_qty: n,
            sources: o ? [{ ...o, remaining: n, qty: n }] : [],
            rework: { type: 'REMAKE', defect_idx: props.defectIdx },
        },
        canWrite: true,
        onSaved: (sheet, warnings = []) => changed(`작업지시서 ${sheet.sheet_no} 를 만들었습니다.`, warnings),
        modalTitle: '작업지시서 등록 [ 부적합품 새로 생산 ]',
    }, { size: 'xl', closeOnClickOutside: false });
}
// 재작업 ( 12-21 ) : 고른 공정 ~ 끝을 자재 없이 — 공정 행은 원래 지시 것( 설비 · 검사 설정 ), 작업자 · 기간은 창에서
function openRework() {
    if (!qtyOk()) return;
    const n = Number(qty.value), o = order.value;
    const all  = info.value.rework_ops;
    const from = all.findIndex(x => Number(x.work_order_op_idx) === Number(startOp.value));
    if (from < 0) { errorMsg.value = '재작업 시작 공정을 고르세요.'; return; }
    const ops  = all.slice(from).map(({ work_order_op_idx, name, can_start, ...op }) => op);
    modalStore.open(WorkOrderForm, {
        prefill: {
            item_idx: d.value.item_idx, item_label: label.value, target_qty: n,
            sources: o ? [{ ...o, remaining: n, qty: n }] : [],
            ops,
            rework: { type: 'REWORK', defect_idx: props.defectIdx, start_op_idx: Number(startOp.value) },
        },
        canWrite: true,
        onSaved: (sheet, warnings = []) => changed(`작업지시서 ${sheet.sheet_no} 를 만들었습니다.`, warnings),
        modalTitle: `작업지시서 등록 [ 부적합품 재작업 · ${all[from].name}부터 ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}
function openPlan() {
    if (!qtyOk()) return;
    const it = { item_idx: d.value.item_idx, item_code: d.value.item_code, item_name: d.value.item_name, item_spec: d.value.item_spec, spec_unit: d.value.spec_unit, qty: qty.value };
    modalStore.open(ProductionPlanForm, {
        rework: { defect_idx: props.defectIdx, row: { ...it, ...(order.value ?? {}) } },
        canWrite: true,
        onSaved: (plan, warnings = []) => changed(`생산계획 ${plan.plan_no} 를 만들었습니다.`, warnings),
        modalTitle: '생산계획 등록 [ 부적합품 새로 생산 ]',
    }, { size: 'xl', closeOnClickOutside: false });
}
function openSheet(a) {
    modalStore.open(WorkOrderForm, {
        order: { sheet_idx: a.sheet_idx, work_order_idx: a.work_order_idx }, canWrite: true, onSaved: () => changed(),
        modalTitle: `작업지시서 [ ${String(a.wo_no).replace(/-\d+$/, '')} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}
function openSavedPlan(a) {
    modalStore.open(ProductionPlanForm, {
        plan: { production_plan_idx: a.production_plan_idx }, canWrite: true, onSaved: () => changed(), modalTitle: `생산계획 [ ${a.plan_no} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

onMounted(load);
</script>

<style scoped>
.val { height: 30px; display: flex; align-items: center; color: theme('colors.gray.700'); overflow: hidden; white-space: nowrap; }
</style>
