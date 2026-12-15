<!-- 현물수정 등록 / 수정 ( 12-09 ) — 모달 본체
     - 재설계 3단계 ( 12-09 ) : 고객사를 고르고 [+ 품목]( 큰 찾기 창 바로 · 여러 개 체크 )으로 다시 만들 품목( A )을 넣는다
     - 4단계 : 자재 = 현물품( A-RP ) 1:1 ( 서버가 잡는다 ) — 작업지시가 복사해 가고 자재출고에서 현물 LOT 을 출고 — 원래 수주 · 출하와 잇지 않는다
       작업지시 · 출하가 생기면 고객사 잠김
     - 12-15 ( 2차 3단계 ) : 고객사 · 품목 · 수량만 넣는다 ( 현물 재고 표 · [크게 보기] · 재고 부족 경고 없앰 )
       줄마다 「현물 연결」 = 연결된 현물 / 수량 · 상태( 미입고 / 일부 / 입고 완료 ) — 현물은 나중에 현물 입고 탭 [연결] 또는 줄의 [연결]( RepairOrderLinkModal · 12-15 )로 붙는다
     - 12-15 : 기본 · 첨부 탭 ( 수주와 같게 — 첨부는 첨부 탭에서만 )
       연결이 있는 줄은 지울 수 없고 연결 수량 아래로 줄일 수 없다 ( 서버도 막는다 )
     - 공정 : 품목 공정에서 원자재출고를 뺀 것이 처음 값 · 작업지시가 생기면 잠김 / 자재는 없다
     - 단가 기본 0 ( 유상이면 고친다 ) · 완료 · 취소는 읽기 전용 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">

        <!-- 탭 ( 12-15 · 수주와 같게 기본 · 첨부 ) -->
        <div class="flex gap-1 border-b shrink-0">
            <button
                v-for="t in TABS"
                :key="t.key"
                type="button"
                class="px-3 py-1.5 -mb-px border-b-2 text-sm transition-colors"
                :class="tab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'"
                @click="tab = t.key"
            >
                {{ t.label }}
                <span v-if="t.key === 'files' && fileCount" class="text-xs text-gray-400">( {{ fileCount }} )</span>
                <span v-if="t.key === 'basic' && Object.keys(errors).length" class="ml-0.5 text-red-500">•</span>
            </button>
        </div>

        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
        <!-- 탭 1 · 기본 -->
        <div v-show="tab === 'basic'" class="pt-4 space-y-4">
            <div class="grid grid-cols-3 gap-x-4 gap-y-3">
                <FormField label="현물수정 번호">
                    <p class="h-[30px] flex items-center text-gray-700">
                        {{ form.order_no || '저장할 때 자동으로 매깁니다' }}
                        <span v-if="isEdit" class="ml-2 px-2 py-0.5 rounded text-xs text-white" :style="{ background: orderStatusColor(form.status) }">{{ orderStatusLabel(form.status) }}</span>
                    </p>
                </FormField>
                <FormField label="접수일" required :error="errors.order_date">
                    <BaseDatePicker v-model="form.order_date" class="w-full" :disabled="readonly" />
                </FormField>
                <FormField label="고객사" required :error="errors.partner_idx">
                    <BaseSelect v-model="form.partner_idx" :options="partnerOptions" class="w-full" :disabled="readonly || partnerLocked" />
                </FormField>
                <FormField label="프로젝트명" :error="errors.order_name">
                    <BaseInput v-model="form.order_name" class="w-full" maxlength="100" :disabled="readonly" />
                </FormField>
                <FormField label="담당자" :error="errors.manager_name">
                    <BaseInput v-model="form.manager_name" class="w-full" maxlength="50" :disabled="readonly" />
                </FormField>
                <FormField label="비고" :error="errors.remark">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="2000" :disabled="readonly" />
                </FormField>
            </div>

            <section>
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">수정할 품목 <span class="text-red-500">*</span></span>
                    <span class="text-xs text-gray-400">( {{ form.lines.length }} )</span>
                    <div class="flex-1"></div>
                    <template v-if="!readonly">
                        <span class="text-xs text-gray-500">납품일 일괄</span>
                        <DateApplyInput v-model="bulkDue" button-text="적용" @apply="applyBulkDue" />
                        <BaseButton size="sm" variant="secondary" @click="openItemSearch">+ 품목</BaseButton>
                    </template>
                </div>
                <FieldError :error="errors.lines" :mark="false" />

                <div class="border rounded overflow-x-auto">
                    <table class="w-full min-w-[1300px] table-fixed text-xs">
                        <colgroup>
                            <col class="w-10"><col><col class="w-52"><col class="w-24"><col class="w-36"><col class="w-40"><col class="w-24">
                            <col v-if="isEdit" class="w-32"><col v-if="!readonly" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5">#</th>
                                <th class="px-2 py-1.5 text-left">품목</th>
                                <th class="px-2 py-1.5 text-right" title="이 줄에 연결된 현물 수량 / 수정 수량 — [연결]( 저장된 줄 ) 또는 현물 입고 탭 [연결]로 붙인다">현물 연결</th>
                                <th class="px-2 py-1.5 text-right">수정 수량 *</th>
                                <!-- <th class="px-2 py-1.5 text-right">단가</th>
                                <th class="px-2 py-1.5 text-right">금액</th> -->
                                <th class="px-2 py-1.5">납품일 *</th>
                                <th class="px-2 py-1.5 text-left">사유</th>
                                <th class="px-2 py-1.5">공정 *</th>
                                <th v-if="isEdit" class="px-2 py-1.5">작업지시</th>
                                <th v-if="!readonly"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.lines.length"><td :colspan="9 + (isEdit ? 1 : 0) + (readonly ? 0 : 1)" class="px-2 py-4 text-center text-gray-400">[+ 품목] 으로 다시 만들 품목을 넣으세요.</td></tr>
                            <tr v-for="(l, i) in form.lines" :key="l._key" class="border-t align-top">
                                <td class="px-2 py-1 leading-[30px] text-center text-gray-400">{{ i + 1 }}</td>
                                <td class="px-2 py-1 leading-[30px] truncate" :title="itemLabel(l)">{{ itemLabel(l) }}</td>
                                <td class="px-2 py-1 leading-[30px] text-right truncate" :title="linkTip(l)">
                                    <span :style="{ color: linkColor(l) }" class="font-semibold">{{ linkLabel(l) }}</span>
                                    <span class="ml-1 text-gray-500">{{ fmtNum(l.linked_qty) }} / {{ fmtNum(l.qty) }}</span>
                                    <button v-if="l.sales_order_line_idx" type="button" class="ml-1.5 text-blue-700 hover:underline" title="이 줄에 현물 입고를 연결 · 해제" @click="openLink(l, i)">{{ canLink(l) ? '연결' : '보기' }}</button>
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.qty" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <FieldError :error="lineError(i, 'qty')" />
                                </td>
                                <!-- <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.unit_price" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <FieldError :error="lineError(i, 'unit_price')" />
                                </td>
                                <td class="px-2 py-1 leading-[30px] text-right text-gray-700">{{ fmtNum(amountOf(l)) }}</td> -->
                                <td class="px-1.5 py-1">
                                    <BaseDatePicker v-model="l.due_date" size="md" class="w-full" :disabled="readonly" />
                                    <FieldError :error="lineError(i, 'due_date')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.remark" size="md" class="w-full" maxlength="200" :disabled="readonly" />
                                    <FieldError :error="lineError(i, 'remark')" />
                                </td>
                                <td class="px-1.5 py-1 leading-[30px] text-center">
                                    <button type="button" class="text-blue-700 hover:underline" @click="openRouting(l, i)">공정 {{ l.routing_lines.length }}</button>
                                    <span v-if="l.directed_qty > 0" class="ml-1 text-[10px] px-1 rounded bg-gray-100 text-gray-500" title="작업지시가 생성되어 공정을 바꿀 수 없습니다">잠김</span>
                                    <FieldError :error="routingError(i)" />
                                </td>
                                <td v-if="isEdit" class="px-1.5 py-1 leading-[30px] text-center">
                                    <button v-for="w in l.work_orders" :key="w.work_order_idx" type="button" class="block w-full truncate text-blue-700 hover:underline"
                                        :title="`${w.wo_no} · ${woStatusLabel(w.status)} · 담은 수량 ${fmtNum(w.qty)} — 눌러서 열기`" @click="openDirected(w)">{{ w.wo_no }}</button>
                                    <button v-if="canDirect(l)" type="button" class="text-blue-700 hover:underline whitespace-nowrap" @click="openWorkOrder(l, i)">{{ l.work_orders.length ? '+ 지시' : '작업지시' }}</button>
                                    <span v-else-if="!l.work_orders.length" class="text-gray-300">—</span>
                                </td>
                                <td v-if="!readonly" class="px-1 py-1 leading-[30px] text-center">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500 disabled:opacity-30 disabled:hover:text-gray-400"
                                        :disabled="l.locked || num(l.linked_qty) > 0" :title="l.locked ? '작업지시 · 출하 기록이 있어 지울 수 없습니다' : num(l.linked_qty) > 0 ? '현물이 연결되어 있어 지울 수 없습니다 ( [연결]에서 해제 )' : '품목 삭제'" @click="removeLine(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-400 mt-1">자재는 현물품( 품번-RP ) 1:1 로 자동으로 잡힙니다. 현물이 들어오면 줄의 [연결]( 저장된 줄 ) 또는 [현물 입고] 탭에서 연결하세요 — 연결된 현물로만 생산합니다. 다른 자재는 출고관리 「BOM 외 자재」로.</p>
            </section>
        </div>

        <!-- 탭 2 · 첨부 ( 수정 : 올리기 · 삭제는 바로 저장 / 신규 : 골라 두면 저장할 때 올린다 ) -->
        <div v-show="tab === 'files'" class="pt-4">
            <AttachFiles ref="attachRef" deferred ref-type="sales_order" :ref-id="form.sales_order_idx" category="ETC" :readonly="!canWrite" @change="n => fileCount = n" />
            <p v-if="isEdit && canWrite" class="mt-2 text-xs text-gray-400">첨부는 올리거나 지우면 바로 반영됩니다. ( [저장]을 누르지 않아도 됩니다 )</p>
        </div>
        </template>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">{{ readonly ? '닫기' : '취소' }}</BaseButton>
            <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading" @click="save">{{ isEdit ? '저장' : '등록' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import DateApplyInput from '@core/Components/Common/DateApplyInput.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import OrderLineRoutingForm from '@core/Components/Order/OrderLineRoutingForm.vue';
import RepairOrderLinkModal from '@core/Components/Order/RepairOrderLinkModal.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import { toLinePayload } from '@core/Components/Config/routingLines';
import { orderStatusLabel, orderStatusColor } from '@core/Components/Order/orderCodes';
import { woStatusLabel } from '@core/Components/Production/productionCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { qtyErrors } from '@core/Utils/lineQty';
import { fmtNum, itemLabel, withSpec } from '@core/Utils/format';
import { COLORS } from '@core/Utils/colors';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    orderIdx: { type: Number,   default: null },   // 있으면 수정
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },   // ( 저장된 현물수정, 경고 ) · 작업지시 변경도
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();

const isEdit   = computed(() => !!props.orderIdx);
const loading  = ref(true);
const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const processes = ref([]);
const bulkDue  = ref('');
const attachRef = ref(null);
const TABS = [
    { key: 'basic', label: '기본' },
    { key: 'files', label: '첨부' },
];
const tab       = ref('basic');
const fileCount = ref(0);

const form = reactive({ sales_order_idx: props.orderIdx, order_no: '', order_date: '', partner_idx: '', order_name: '', manager_name: '', remark: '', status: 'CONFIRMED', lines: [] });

const readonly = computed(() => !props.canWrite || form.status !== 'CONFIRMED');
const partners = ref([]);
const partnerOptions = computed(() => [{ value: '', label: '고객사 선택' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);
const partner  = computed(() => partners.value.find(p => p.partner_idx === Number(form.partner_idx)) ?? null);
// 작업지시 · 출하가 생기면 고객사를 바꿀 수 없다 ( 서버도 막는다 )
const partnerLocked = computed(() => form.lines.some(l => num(l.directed_qty) > 0 || num(l.shipped_qty) > 0));
const ITEM_REMOTE = { types: ['PRODUCT'], use: 'SALE' };   // 판매 제품 — 현물품( 판매 안 함 )은 빠진다
let keySeq = 0;

const num       = (v) => Number(v) || 0;
const amountOf  = (l) => Math.round(num(l.qty) * num(l.unit_price));
const lineError = (i, f) => errors.value[`lines.${i}.${f}`]?.[0] ?? '';
const routingError = (i) => Object.entries(errors.value).find(([k]) => k.startsWith(`lines.${i}.routing_lines`))?.[1]?.[0] ?? '';

function fill(o) {
    // 지금은 안 쓰는 고객사도 이름은 보이게
    if (o.partner_idx && !partners.value.some(p => p.partner_idx === o.partner_idx)) partners.value.push({ partner_idx: o.partner_idx, partner_name: o.partner_name });
    Object.assign(form, {
        sales_order_idx: o.sales_order_idx, order_no: o.order_no, order_date: o.order_date, status: o.status, partner_idx: o.partner_idx ?? '',
        order_name: o.order_name ?? '', manager_name: o.manager_name ?? '', remark: o.remark ?? '',
        lines: o.lines.map(l => ({ ...l, _key: ++keySeq, remark: l.remark ?? '', routing_dirty: false })),
    });
}

onMounted(async () => {
    try {
        const [fd, show] = await Promise.all([
            window.axios.get(route('order.repair.formData')),
            isEdit.value ? window.axios.get(route('order.repair.show', props.orderIdx)) : null,
        ]);
        processes.value = fd.data.processes ?? [];
        partners.value  = fd.data.partners ?? [];
        if (show) fill(show.data.order);
        else form.order_date = fd.data.today;
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '현물수정을 찾을 수 없습니다. 목록을 새로고침하세요.' : '현물수정 정보를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

// ---- 품목 ----
// [+ 품목] : 큰 찾기 창을 바로 연다 ( 12-09 · 체크해서 여러 개 · 줄 하나 눌러도 됨 )
function openItemSearch() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 찾기 ( 다시 만들 제품 )',
        remote: ITEM_REMOTE, showType: true, multiple: true,
        onPick: (m) => m && addLine(m),
        onPickMany: (list) => list.forEach(addLine),
    }, { size: 'xl' });
}
function addLine(it) {
    form.lines.push({
        _key: ++keySeq, sales_order_line_idx: null,
        item_idx: it.item_idx, item_code: it.item_code, item_name: it.item_name, item_spec: it.spec, spec_unit: it.spec_unit,
        linked_qty: 0, issued_qty: 0, qty: '', unit_price: 0, due_date: bulkDue.value || '', remark: '',
        locked: false, directed_qty: 0, shipped_qty: 0, work_orders: [], routing_lines: [], routing_dirty: true,
    });
    loadRouting(form.lines[form.lines.length - 1]);
}
// ---- 현물 연결 ( 12-15 ) — 미입고 / 일부 / 입고 완료 ( 수량은 입력 중인 값 기준 ) ----
function linkState(l) {
    const linked = num(l.linked_qty);
    if (linked <= 1e-9) return 'NONE';
    return linked < num(l.qty) - 1e-9 ? 'PART' : 'FULL';
}
const LINK_LABEL = { NONE: '미입고', PART: '일부', FULL: '입고 완료' };
const linkLabel  = (l) => LINK_LABEL[linkState(l)];
const linkColor  = (l) => ({ NONE: COLORS.red600, PART: COLORS.amber600, FULL: COLORS.blue600 })[linkState(l)];
const linkTip    = (l) => num(l.issued_qty) > 0 ? `연결 ${fmtNum(l.linked_qty)} 중 생산 출고 ${fmtNum(l.issued_qty)}` : '이 줄에 연결된 현물';

// 줄 [연결] ( 12-15 · 수주 쪽에서 현물 입고 연결 ) — 저장된 줄 · 확정 · 열린 줄 · 쓰기 권한이면 연결 / 아니면 보기만
const canLink = (l) => props.canWrite && form.status === 'CONFIRMED' && l.line_status === 'OPEN';
function openLink(l, i) {
    modalStore.open(RepairOrderLinkModal, {
        orderLineIdx: l.sales_order_line_idx,
        canWrite: canLink(l),
        // 입력 중인 값은 두고 연결 수량만 바꾼다 · 목록도 새로고침
        onChanged: async (fresh) => {
            if (fresh) l.linked_qty = fresh.linked_qty;
            try {
                const { data } = await window.axios.get(route('order.repair.show', form.sales_order_idx));
                const f = data.order.lines.find(x => x.sales_order_line_idx === l.sales_order_line_idx);
                if (f) Object.assign(l, { linked_qty: f.linked_qty, issued_qty: f.issued_qty });
                props.onSaved?.(data.order, []);
            } catch (e) { /* 창 안 표시는 이미 바뀌었다 */ }
        },
        modalTitle: `현물 연결 [ ${form.order_no} #${i + 1} ${l.item_code} ]`,
    }, { size: 'lg', closeOnClickOutside: false });
}

// 처음 값 = 품목 공정( 원자재출고 빼고 ) — 못 불러오면 공정은 비어 있고 저장할 때 막힌다
async function loadRouting(line) {
    try {
        const { data } = await window.axios.get(route('order.repair.itemRouting', line.item_idx));
        if (!line.routing_lines.length) line.routing_lines = data.lines ?? [];
    } catch (e) {
        errorMsg.value = `${line.item_code} : 품목 공정을 불러오지 못했습니다. [공정]에서 다시 불러오세요.`;
    }
}
function removeLine(i) {
    form.lines.splice(i, 1);
    errors.value = {};   // 줄 번호가 밀린다
}
function applyBulkDue() {
    form.lines.forEach(l => { if (!l.due_date) l.due_date = bulkDue.value; });
}

function openRouting(l, i) {
    modalStore.open(OrderLineRoutingForm, {
        initial: l.routing_lines,
        processes: processes.value,
        itemIdx: l.item_idx,
        reloadRoute: 'order.repair.itemRouting',
        readonly: readonly.value,
        locked: l.directed_qty > 0,
        errors: errors.value,
        errorPrefix: `lines.${i}.routing_lines`,
        onApply: (rows) => Object.assign(l, { routing_lines: rows, routing_dirty: true }),
        modalTitle: `공정 [ #${i + 1} ${l.item_code} ${l.item_name} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

// ---- 작업지시 ( 저장된 줄 · 확정 · 남은 지시 수량 ) ----
const canDirect = (l) => props.canWrite && form.status === 'CONFIRMED' && l.sales_order_line_idx && l.line_status === 'OPEN' && num(l.qty) - num(l.directed_qty) > 0;

// 저장하지 않은 입력은 두고 지시 정보만 새로 읽는다
async function refreshDirected(warnings = []) {
    const { data } = await window.axios.get(route('order.repair.show', form.sales_order_idx));
    for (const fresh of data.order.lines) {
        const l = form.lines.find(x => x.sales_order_line_idx === fresh.sales_order_line_idx);
        if (l) Object.assign(l, { locked: fresh.locked, directed_qty: fresh.directed_qty, work_orders: fresh.work_orders });
    }
    props.onSaved?.(data.order, warnings);
}
function openDirected(w) {
    modalStore.open(WorkOrderForm, {
        order: { sheet_idx: w.sheet_idx, work_order_idx: w.work_order_idx },
        canWrite: true,
        onSaved: () => refreshDirected(),
        modalTitle: `작업지시서 [ ${String(w.wo_no).replace(/-\d+$/, '')} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}
function openWorkOrder(l, i) {
    const remaining = num(l.qty) - num(l.directed_qty);
    modalStore.open(WorkOrderForm, {
        prefill: {
            item_idx: l.item_idx,
            item_label: withSpec(`${l.item_code} ${l.item_name}`, l.item_spec),
            target_qty: remaining,
            sources: [{ sales_order_line_idx: l.sales_order_line_idx, order_no: form.order_no, line_no: i + 1,
                        partner_name: partner.value?.partner_name, due_date: l.due_date, remaining, qty: remaining }],
        },
        canWrite: true,
        onSaved: (sheet) => refreshDirected([`작업지시서 ${sheet.sheet_no} 를 만들었습니다.`]),
        modalTitle: `작업지시서 등록 [ ${form.order_no} #${i + 1} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

// ---- 저장 ----
async function save() {
    errorMsg.value = '';
    errors.value   = qtyErrors(form.lines);
    if (Object.keys(errors.value).length) { tab.value = 'basic'; return; }
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('order.repair.save'), {
            sales_order_idx: form.sales_order_idx,
            order_date:   form.order_date,
            partner_idx:  form.partner_idx || null,
            order_name:   form.order_name || null,
            manager_name: form.manager_name || null,
            remark:       form.remark || null,
            lines: form.lines.map(l => ({
                sales_order_line_idx: l.sales_order_line_idx,
                item_idx: l.item_idx,
                qty: l.qty,
                unit_price: l.unit_price === '' ? 0 : l.unit_price,
                due_date: l.due_date || null,
                remark: l.remark || null,
                routing_lines: l.routing_dirty && !(l.directed_qty > 0) ? l.routing_lines.map(toLinePayload) : null,
            })),
        });
        const failed = (await attachRef.value?.flush(data.order.sales_order_idx)) ?? [];
        if (failed.length) await showAlert('첨부 일부 실패', `저장은 되었고, 아래 파일은 올리지 못했습니다. 수정 화면에서 다시 올리세요.\n${failed.join('\n')}`, 'warning');
        props.onSaved?.(data.order, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors ?? {};
            tab.value    = 'basic';
            const shown = /^(order_date|partner_idx|order_name|manager_name|remark|lines|lines\.\d+\.(qty|unit_price|due_date|remark|routing_lines.*))$/;
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errorMsg.value = status === 403 ? '권한이 없습니다.' : status === 404 ? '현물수정을 찾을 수 없습니다. 목록을 새로고침하세요.' : '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
