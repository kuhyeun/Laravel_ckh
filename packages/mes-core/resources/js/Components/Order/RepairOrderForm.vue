<!-- 현물수정 등록 / 수정 ( 12-09 ) — 모달 본체
     - 재설계 3단계 ( 12-09 ) : 고객사를 고르고 [+ 품목]( 큰 찾기 창 바로 · 여러 개 체크 )으로 다시 만들 품목( A )을 넣는다
     - 4단계 : 자재 = 현물품( A-RP ) 1:1 ( 서버가 잡는다 ) — 작업지시가 복사해 가고 자재출고에서 현물 LOT 을 출고 — 원래 수주 · 출하와 잇지 않는다
       줄마다 현물 재고( A-RP · 현물 입고 탭 ) 를 보여 준다 · 모자라거나 없으면 저장 때 경고만 · 작업지시 · 출하가 생기면 고객사 잠김
     - 현물 재고 표 ( 12-11 · 위 ) : 재고 있는 현물품 · 원래 품목 · 재고 · 접수 중( 다른 열린 현물수정 ) · 이번 건 · 남음 · 들어온 고객사 — 줄 누르기 = 바로 넣기 · 최근 입고 순 10 개씩 [더 불러오기] · [크게 보기]( RepairStockBoardModal · 검색 ) · 표는 RepairStockBoardTable
     - 공정 : 품목 공정에서 원자재출고를 뺀 것이 처음 값 · 작업지시가 생기면 잠김 / 자재는 없다
     - 단가 기본 0 ( 유상이면 고친다 ) · 완료 · 취소는 읽기 전용 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <div v-else class="space-y-4">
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

            <!-- 현물 재고 ( 12-11 ) — 재고가 있는 현물품 · 원래 품목( 수정해서 나갈 품목 )과 나란히 · 줄을 누르면 바로 아래 줄에 넣기 -->
            <section v-if="!readonly && board.enabled">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">현물 재고</span>
                    <span class="text-xs text-gray-400">( {{ board.total }} ) · 줄을 누르면 아래에 넣습니다 · 최근 입고 순 · 남음 = 재고 − 접수 중 − 이번 건</span>
                    <div class="flex-1"></div>
                    <label class="flex items-center gap-1 text-xs" :class="form.partner_idx ? 'text-gray-600' : 'text-gray-300'" title="현물 입고 「출하품」으로 이 고객사에서 들어온 현물만 ( 생산완료품 · 공정 중 전환은 고객사가 없다 )">
                        <input v-model="onlyPartner" type="checkbox" :disabled="!form.partner_idx"> 이 고객사에서 들어온 것만
                    </label>
                    <BaseButton size="sm" variant="secondary" :disabled="boardLoading" @click="loadBoard()">새로고침</BaseButton>
                    <BaseButton size="sm" variant="secondary" :disabled="boardLoading" title="현물 재고를 큰 창에서 검색해 고릅니다" @click="openBoard">크게 보기</BaseButton>
                </div>
                <div class="border rounded max-h-64 overflow-auto">
                    <RepairStockBoardTable :rows="board.rows" :calc="boardCalc" :loading="boardLoading"
                        :has-more="board.hasMore" :loading-more="boardMore" :total="board.total"
                        :empty-text="onlyPartner && form.partner_idx ? '이 고객사에서 들어온 현물이 없습니다. ( 체크를 풀면 전체 )' : '재고가 있는 현물이 없습니다. [현물 입고] 탭에서 먼저 넣으세요.'"
                        @add="addRows" @load-more="loadBoard(false)" />
                </div>
            </section>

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
                <p v-if="errors.lines" class="text-xs text-red-500 mb-1">{{ errors.lines[0] }}</p>

                <div class="border rounded overflow-x-auto">
                    <table class="w-full min-w-[1300px] table-fixed text-xs">
                        <colgroup>
                            <col class="w-10"><col><col class="w-44"><col class="w-24"><col class="w-36"><col class="w-40"><col class="w-24">
                            <col v-if="isEdit" class="w-32"><col v-if="!readonly" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5">#</th>
                                <th class="px-2 py-1.5 text-left">품목</th>
                                <th class="px-2 py-1.5 text-right" title="현물 입고 탭에서 넣은 현물품( 품번-RP ) 재고 — 모든 창고">현물 재고</th>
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
                            <tr v-if="!form.lines.length"><td :colspan="9 + (isEdit ? 1 : 0) + (readonly ? 0 : 1)" class="px-2 py-4 text-center text-gray-400">위 현물 재고에서 고르거나 [+ 품목] 으로 다시 만들 품목을 넣으세요.</td></tr>
                            <tr v-for="(l, i) in form.lines" :key="l._key" class="border-t align-top">
                                <td class="px-2 py-1 leading-[30px] text-center text-gray-400">{{ i + 1 }}</td>
                                <td class="px-2 py-1 leading-[30px] truncate" :title="itemLabel(l)">{{ itemLabel(l) }}</td>
                                <td class="px-2 py-1 leading-[30px] text-right truncate" :class="repairShort(l) ? 'text-red-500' : 'text-gray-500'"
                                    :title="l.repair ? `${l.repair.item_code} ${fmtQty(l.repair.qty, l.spec_unit)}` : '아직 현물 입고가 없습니다'">{{ l.repair ? fmtQty(l.repair.qty, l.spec_unit) : '없음' }}</td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.qty" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <p v-if="lineError(i, 'qty')" class="text-[11px] text-red-500">{{ lineError(i, 'qty') }}</p>
                                </td>
                                <!-- <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.unit_price" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <p v-if="lineError(i, 'unit_price')" class="text-[11px] text-red-500">{{ lineError(i, 'unit_price') }}</p>
                                </td>
                                <td class="px-2 py-1 leading-[30px] text-right text-gray-700">{{ fmtNum(amountOf(l)) }}</td> -->
                                <td class="px-1.5 py-1">
                                    <BaseDatePicker v-model="l.due_date" size="md" class="w-full" :disabled="readonly" />
                                    <p v-if="lineError(i, 'due_date')" class="text-[11px] text-red-500">{{ lineError(i, 'due_date') }}</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="l.remark" size="md" class="w-full" maxlength="200" :disabled="readonly" />
                                    <p v-if="lineError(i, 'remark')" class="text-[11px] text-red-500">{{ lineError(i, 'remark') }}</p>
                                </td>
                                <td class="px-1.5 py-1 leading-[30px] text-center">
                                    <button type="button" class="text-blue-700 hover:underline" @click="openRouting(l, i)">공정 {{ l.routing_lines.length }}</button>
                                    <span v-if="l.directed_qty > 0" class="ml-1 text-[10px] px-1 rounded bg-gray-100 text-gray-500" title="작업지시가 생성되어 공정을 바꿀 수 없습니다">잠김</span>
                                    <p v-if="routingError(i)" class="text-[11px] leading-4 text-red-500">{{ routingError(i) }}</p>
                                </td>
                                <td v-if="isEdit" class="px-1.5 py-1 leading-[30px] text-center">
                                    <button v-for="w in l.work_orders" :key="w.work_order_idx" type="button" class="block w-full truncate text-blue-700 hover:underline"
                                        :title="`${w.wo_no} · ${woStatusLabel(w.status)} · 담은 수량 ${fmtNum(w.qty)} — 눌러서 열기`" @click="openDirected(w)">{{ w.wo_no }}</button>
                                    <button v-if="canDirect(l)" type="button" class="text-blue-700 hover:underline whitespace-nowrap" @click="openWorkOrder(l, i)">{{ l.work_orders.length ? '+ 지시' : '작업지시' }}</button>
                                    <span v-else-if="!l.work_orders.length" class="text-gray-300">—</span>
                                </td>
                                <td v-if="!readonly" class="px-1 py-1 leading-[30px] text-center">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500 disabled:opacity-30 disabled:hover:text-gray-400"
                                        :disabled="l.locked" :title="l.locked ? '작업지시 · 출하 기록이 있어 지울 수 없습니다' : '품목 삭제'" @click="removeLine(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-400 mt-1">자재는 현물품( 품번-RP ) 1:1 로 자동으로 잡힙니다 — 작업지시 뒤 자재출고에서 현물을 출고하세요. 바꿀 물건은 [현물 입고] 탭에서 먼저 넣으세요. ( 모자라도 저장은 되고 경고만 ) 다른 자재는 출고관리 「BOM 외 자재」로.</p>
            </section>

            <section>
                <p class="mb-1.5 text-xs font-semibold text-gray-500">첨부</p>
                <AttachFiles ref="attachRef" deferred ref-type="sales_order" :ref-id="form.sales_order_idx" category="ETC" :readonly="!canWrite" />
            </section>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">{{ readonly ? '닫기' : '취소' }}</BaseButton>
            <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading" @click="save">{{ isEdit ? '저장' : '등록' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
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
import RepairStockBoardTable from '@core/Components/Order/RepairStockBoardTable.vue';
import RepairStockBoardModal from '@core/Components/Order/RepairStockBoardModal.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import { toLinePayload } from '@core/Components/Config/routingLines';
import { orderStatusLabel, orderStatusColor } from '@core/Components/Order/orderCodes';
import { woStatusLabel } from '@core/Components/Production/productionCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { qtyErrors } from '@core/Utils/lineQty';
import { fmtNum, fmtQty, itemLabel, withSpec } from '@core/Utils/format';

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
const processes = ref([]);
const bulkDue  = ref('');
const attachRef = ref(null);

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
        if (!readonly.value) loadBoard();   // 현물 재고 표 ( 12-11 )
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
        repair: null, qty: '', unit_price: 0, due_date: bulkDue.value || '', remark: '',
        locked: false, directed_qty: 0, shipped_qty: 0, work_orders: [], routing_lines: [], routing_dirty: true,
    });
    loadRouting(form.lines[form.lines.length - 1]);
}
// ---- 현물 재고 표 ( 12-11 ) — 최근 입고 순 10 개씩 [더 불러오기] · 고객사 거르기는 서버에서 ----
const BOARD_PAGE   = 10;
const board        = ref({ enabled: false, rows: [], total: 0, hasMore: false });
const boardLoading = ref(false);
const boardMore    = ref(false);
const onlyPartner  = ref(false);
// reset = 처음부터 / 아니면 다음 10 개
async function loadBoard(reset = true) {
    const flag = reset ? boardLoading : boardMore;
    flag.value = true;
    try {
        const { data } = await window.axios.get(route('order.repair.stockBoard'), { params: {
            order_idx: form.sales_order_idx || undefined,
            partner_idx: onlyPartner.value && form.partner_idx ? form.partner_idx : undefined,
            offset: reset ? 0 : board.value.rows.length, limit: BOARD_PAGE,
        } });
        board.value = { enabled: !!data.enabled, rows: reset ? (data.rows ?? []) : [...board.value.rows, ...(data.rows ?? [])], total: data.total ?? 0, hasMore: !!data.has_more };
    } catch (e) {
        if (reset) board.value = { enabled: false, rows: [], total: 0, hasMore: false };
    } finally {
        flag.value = false;
    }
}
watch(onlyPartner, () => loadBoard());
watch(() => form.partner_idx, () => { if (onlyPartner.value) loadBoard(); });
const isAdded  = (r) => form.lines.some(l => l.item_idx === r.item_idx);
const thisNeed = (r) => Math.max(0, form.lines.filter(l => l.item_idx === r.item_idx).reduce((t, l) => t + num(l.qty), 0) - num(r.self_issued));
const leftOf   = (r) => Math.round((num(r.qty) - num(r.reserved) - thisNeed(r)) * 1e6) / 1e6;
const canPick  = (r) => r.item_in_use && !isAdded(r);
const boardCalc = { isAdded, thisNeed, leftOf, canPick };   // 표( RepairStockBoardTable ) · 큰 창이 같이 쓴다
// [크게 보기] — 검색 · 10 개씩 · 줄에 넣기 ( 12-11 · 서버에서 따로 불러온다 )
function openBoard() {
    modalStore.open(RepairStockBoardModal, {
        modalTitle: '현물 재고',
        calc: boardCalc, orderIdx: form.sales_order_idx || null,
        partnerIdx: form.partner_idx, onlyPartner: onlyPartner.value,
        onAdd: addRows,
    }, { size: 'full' });   // 오른쪽 「선택한 것」 칸까지
}
// 줄에 넣기 — 품목 = 원래 품목 · 수량 = 남음( 0 이하면 비움 ) · 현물 재고는 바로 보이게
function addRows(rows) {
    rows.filter(canPick).forEach(r => {
        const left = leftOf(r);
        addLine({ item_idx: r.item_idx, item_code: r.item_code, item_name: r.item_name, spec: r.item_spec, spec_unit: r.spec_unit });
        Object.assign(form.lines[form.lines.length - 1], {
            qty: left > 0 ? left : '',
            repair: { item_idx: r.repair_item_idx, item_code: r.repair_code, qty: r.qty },
        });
    });
}

// 현물 재고가 이 현물수정의 같은 품목 수량 합보다 적다 ( 없으면 빨강 )
function repairShort(l) {
    const want = form.lines.filter(x => x.item_idx === l.item_idx).reduce((t, x) => t + num(x.qty), 0);
    return !l.repair || (want > 0 && want > num(l.repair.qty));
}
// 처음 값 = 품목 공정( 원자재출고 빼고 ) + 현물 재고 — 못 불러오면 공정은 비어 있고 저장할 때 막힌다
async function loadRouting(line) {
    try {
        const { data } = await window.axios.get(route('order.repair.itemRouting', line.item_idx));
        if (!line.routing_lines.length) line.routing_lines = data.lines ?? [];
        line.repair = data.repair ?? null;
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
    if (Object.keys(errors.value).length) return;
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
