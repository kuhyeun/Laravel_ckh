<!-- 현물 입고 ( 12-09 · 현물수정 재설계 2단계 ) — 모달 본체 · 규칙은 RepairStockService
     - 생산완료품 : 창고에 있는 제품 재고( LOT · 창고 )를 골라 → 그 수량만큼 빼고 현물품( 품번-RP )으로 넣는다 · 현물 LOT 은 원래 LOT 을 부모로
     - 출하품 : 돌아온 물건 — 품목 · 수량 · 받을 창고만 넣어 현물품으로 입고 ( 원래 출하와 잇지 않는다 )
       고객사 · 품목 · [출하품 보기]( 12-11 · 큰 창 RepairShippedPickModal ) : 출하 완료된 줄 참고 — 고르면 품목 · 고객사만 채운다
     - 공정 중은 여기서 하지 않는다 ( 12-15 · 2차 — 공정실적 작업지시 창 [현물 전환]으로만 )
     - 현물수정 수주 연결 ( 선택 · 12-15 ) : 품목이 정해지면 그 품목의 열린 현물수정 수주 줄을 보여 준다 — 누르면 고름 · 다시 누르면 뺌
       연결 수량 = min( 입고 수량 , 수주 줄 남은 수량 ) · 고르지 않으면 미연결 입고 ( 나중에 목록의 [연결] )
     - orderLine 을 넘기면 ( 12-16 · 현물 입고 탭 「입고 대기」 ) 품목 · 고객사 · 수주 연결이 정해진 채로 연다 — 구분은 숨기고 늘 출하품 · 수량 = 남은 수량 · 창고 = 마지막으로 받은 창고 · 사유 = 수주 줄 사유
       창고에 있는 제품( 생산완료품 )은 [+ 현물 입고]로 — 그 품목 재고가 있으면 알려 준다 / 이미 받아 둔 미연결 현물이 있으면 알려 준다 ( 두 번 입고하지 않게 )
     - 현물품은 그 품목을 처음 현물로 넣을 때 자동으로 만든다
     - 재고 · 수주 줄 표 = PickTable ( 12-11 ) -->
<template>
    <div class="mt-3 text-[13px] flex flex-col min-h-0"><!-- lg 창에 맞게 글자 · 표 줄임 ( 12-11 ) -->

        <div class="space-y-4">
            <!-- 입고 대기에서 연 수주 줄 ( 12-16 ) -->
            <div v-if="preset" class="border rounded bg-gray-50 px-3 py-2">
                <p class="font-semibold text-gray-700 truncate">{{ preset.item_code }} <span class="font-normal">{{ withSpec(preset.item_name, preset.item_spec) }}</span></p>
                <p class="mt-0.5 text-xs text-gray-500">{{ preset.order_no }} · {{ preset.partner_name || '고객사 없음' }} · 납품일 {{ preset.due_date || '-' }} · 수주 {{ fmtNum(preset.qty) }} · 입고 {{ fmtNum(preset.linked_qty) }} · 남은 {{ fmtQty(preset.left_qty, preset.spec_unit) }}</p>
            </div>
            <p v-if="unlinkedQty > 0" class="text-xs text-amber-700">이미 받아 둔 미연결 현물이 {{ fmtNum(unlinkedQty) }} 있습니다. 그 물건이면 새로 입고하지 말고 현물 입고 목록에서 체크한 뒤 [연결]을 누르세요.</p>
            <p v-if="preset && lots.length" class="text-xs text-amber-700">이 품목은 창고 재고도 있습니다. 창고에 있는 제품을 수정하는 거면 [+ 현물 입고]의 「생산완료품」으로 입고하세요.</p>
            <div v-if="!preset">
                <div class="flex items-center gap-1">
                    <button v-for="m in MODES" :key="m.value" type="button" class="h-7 px-3 rounded border text-xs"
                        :class="form.mode === m.value ? 'bg-blue-600 border-blue-600 text-white font-semibold' : 'bg-white border-gray-300 text-gray-600 hover:bg-gray-50'"
                        @click="setMode(m.value)">{{ m.label }}</button>
                </div>
                <p class="mt-1.5 text-xs text-gray-400">{{ MODE_HINT[form.mode] }}</p><!-- 탭 아래로 ( 12-11 ) -->
            </div>

            <!-- 생산완료품 : 재고 고르기 -->
            <section v-if="form.mode === 'STOCK'">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">바꿀 재고 <span class="text-red-500">*</span></span>
                    <div class="flex-1"></div>
                    <BaseInput v-model="lotKw" class="w-48" placeholder="품번 · 품명 · LOT" @keydown.enter.prevent="loadLots" />
                    <BaseButton size="sm" variant="secondary" :disabled="lotLoading" @click="loadLots">조회</BaseButton>
                </div>
                <FieldError :error="errors.stock_balance_idx" :mark="false" />
                <div class="border rounded max-h-64 overflow-auto">
                    <PickTable :columns="LOT_COLUMNS" :rows="lotLoading ? [] : lots" row-key="stock_balance_idx" :loading="lotLoading" min-width="min-w-[760px]"
                        :active-key="form.stock_balance_idx ? Number(form.stock_balance_idx) : null" empty-text="바꿀 수 있는 제품 재고가 없습니다." @row-click="pickLot" />
                </div>
            </section>

            <!-- 생산완료품 : 고른 것 | 수량 | 창고 | 입고일 한 줄 ( 12-11 ) -->
            <div class="grid gap-x-4 gap-y-3" :class="form.mode === 'SHIPPED' ? 'grid-cols-3' : 'grid-cols-[minmax(0,1fr)_6rem_9rem_9rem]'">
                <!-- 출하품 : 고객사 · 품목 · [출하품 보기]( 큰 창 · 12-11 ) -->
                <template v-if="form.mode === 'SHIPPED' && !preset">
                    <FormField label="고객사" :error="errors.partner_idx">
                        <BaseSelect v-model="form.partner_idx" :options="partnerOptions" class="w-full" />
                    </FormField>
                    <FormField label="품목" required :error="errors.item_idx" class="col-span-2">
                        <div class="flex items-center gap-1.5">
                            <ItemPicker v-model="form.item_idx" :remote="ITEM_REMOTE" placeholder="돌아온 제품" class="flex-1 min-w-0" @select="it => pickedItem = it" />
                            <BaseButton size="sm" variant="secondary" class="shrink-0" title="출하 완료된 제품에서 골라 품목 · 고객사를 채웁니다" @click="openShipped">출하품 보기</BaseButton>
                        </div>
                    </FormField>
                </template>
                <FormField v-else-if="form.mode === 'STOCK'" label="고른 재고">
                    <p class="h-[30px] flex items-center truncate" :class="picked ? 'text-gray-700' : 'text-gray-400'" :title="pickedText">{{ pickedText || '위 목록에서 고르세요' }}</p>
                </FormField>

                <FormField label="수량" required :error="errors.qty">
                    <BaseInput v-model="form.qty" type="number" min="0" step="any" class="w-full text-right" />
                </FormField>
                <FormField label="받을 창고" :required="form.mode !== 'STOCK'" :error="errors.warehouse_idx">
                    <WarehouseSelect v-model="form.warehouse_idx" :options="warehouses" class="w-full" :placeholder="form.mode === 'STOCK' ? '같은 창고' : '창고 선택'" />
                </FormField>
                <FormField label="입고일" required :error="errors.occurred_at">
                    <BaseDatePicker v-model="form.date" class="w-full" />
                </FormField>
                <FormField label="사유" :error="errors.remark" :class="form.mode === 'SHIPPED' ? 'col-span-3' : 'col-span-4'">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="200" placeholder="예 : 고객 요청으로 현물 수정" />
                </FormField>
            </div>

            <!-- 현물수정 수주 연결 ( 선택 · 12-15 ) — 입고 대기에서 열면 이미 정해져 있다 -->
            <section v-if="!preset">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">현물수정 수주 연결 <span class="font-normal text-gray-400">( 선택 — 고르지 않으면 미연결로 입고 · 나중에 목록의 [연결] )</span></span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="orderLine" size="sm" variant="secondary" @click="form.sales_order_line_idx = null">연결 안 함</BaseButton>
                </div>
                <FieldError :error="errors.sales_order_line_idx" :mark="false" />
                <div class="border rounded max-h-40 overflow-auto">
                    <PickTable :columns="ORDER_COLUMNS" :rows="baseItemIdx && !olLoading ? orderLines : []" row-key="sales_order_line_idx" :loading="olLoading" min-width="min-w-[700px]"
                        :active-key="form.sales_order_line_idx" :empty-text="baseItemIdx ? '이 품목의 열린 현물수정 수주가 없습니다.' : '품목을 먼저 고르세요.'" @row-click="pickOrderLine" />
                </div>
            </section>

            <p class="text-xs text-blue-700">{{ resultText }}</p>
            <p v-if="partnerDiff" class="text-xs text-amber-700">⚠ 입고 고객사와 수주 고객사( {{ orderLine.partner_name }} )가 다릅니다. ( 저장은 됩니다 )</p>

        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">입고</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import { todayYmd } from '@core/Utils/calendar';
import { fmtNum, fmtQty, withSpec } from '@core/Utils/format';
import { useModalStore } from '@core/Stores/modalStore';
import RepairShippedPickModal from '@core/Components/Order/RepairShippedPickModal.vue';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    orderLine: { type: Object, default: null },   // 입고 대기의 수주 줄 ( RepairStockController::orderLines 행 )
    onSaved: { type: Function, default: null },   // ( 전표 번호, 경고 )
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();
const preset = props.orderLine;   // 여는 동안 바뀌지 않는다

const MODES = [
    { value: 'STOCK',   label: '생산완료품 ( 창고 재고 )' },
    { value: 'SHIPPED', label: '출하품 ( 돌아온 물건 )' },
];
const MODE_HINT = {
    STOCK:   '창고에 있는 제품을 현물품으로 바꿉니다. ( 제품 재고는 줄어듭니다 )',
    SHIPPED: '고객에게서 돌아온 물건을 현물품으로 받습니다. ( 원래 출하와 잇지 않습니다 )',
};
const ITEM_REMOTE = { types: ['PRODUCT'], use: 'SALE' };

// 고르는 표 ( PickTable · 12-11 )
const LOT_COLUMNS = [
    { key: 'item_code', label: '품번' },
    { key: 'item_name', label: '품명', format: r => withSpec(r.item_name, r.item_spec) },
    { key: 'lot_no', label: 'LOT', width: 'w-36', format: r => r.lot_no || '-' },
    { key: 'warehouse_name', label: '창고', width: 'w-24' },
    { key: 'qty', label: '재고', width: 'w-20', align: 'right', format: r => fmtQty(r.qty, r.spec_unit) },
    { key: 'in_at', label: '입고일', width: 'w-20', align: 'center', cellClass: 'text-gray-500' },
];
const ORDER_COLUMNS = [
    { key: 'order_no', label: '수주번호', width: 'w-32' },
    { key: 'partner_name', label: '고객사', cellClass: r => (form.mode === 'SHIPPED' && form.partner_idx && r.partner_idx !== Number(form.partner_idx) ? 'text-amber-700' : '') },
    { key: 'due_date', label: '납기', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
    { key: 'qty', label: '수주', width: 'w-20', align: 'right', format: r => fmtNum(r.qty) },
    { key: 'linked_qty', label: '연결', width: 'w-20', align: 'right', format: r => (r.linked_qty > 0 ? fmtNum(r.linked_qty) : '-'), cellClass: 'text-gray-500' },
    { key: 'left_qty', label: '남은', width: 'w-24', align: 'right', format: r => fmtQty(r.left_qty, r.spec_unit), cellClass: 'font-medium' },
];

const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const warehouses = ref([]);
const partners   = ref([]);
const partnerOptions = computed(() => [{ value: '', label: '( 선택 안 함 )' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

const form = reactive({
    mode: preset ? 'SHIPPED' : 'STOCK', stock_balance_idx: null, sales_order_line_idx: preset?.sales_order_line_idx ?? null,
    item_idx: preset?.item_idx ?? '', partner_idx: preset?.partner_idx ?? '', qty: preset?.left_qty ?? '', warehouse_idx: '', date: todayYmd(), remark: preset?.remark ?? '',
});
const unlinkedQty = ref(0);    // 이 수주 줄에 바로 연결할 수 있는 이미 받은 현물

// ---- 생산완료품 : 재고 ----
const lots       = ref([]);
const lotKw      = ref('');
const lotLoading = ref(false);
const picked     = computed(() => lots.value.find(r => r.stock_balance_idx === Number(form.stock_balance_idx)) ?? null);
const pickedText = computed(() => picked.value ? `${picked.value.item_code} · ${picked.value.lot_no || 'LOT 없음'} · ${picked.value.warehouse_name}` : '');

async function loadLots() {
    lotLoading.value = true;
    try {
        lots.value = (await window.axios.get(route('order.repair.stock.lots'), { params: { keyword: lotKw.value || undefined, item_idx: preset?.item_idx } })).data.rows ?? [];
    } catch (e) {
        lots.value = [];
        errorMsg.value = '재고를 불러오지 못했습니다.';
    } finally {
        lotLoading.value = false;
    }
}
function pickLot(r) {
    form.stock_balance_idx = r.stock_balance_idx;
    form.qty = r.qty;
}

// ---- 현물수정 수주 연결 ( 선택 · 12-15 ) — 품목( 원래 품목 )이 정해지면 그 품목의 열린 수주 줄 ----
const orderLines = ref([]);
const olLoading  = ref(false);
const baseItemIdx = computed(() => Number(form.mode === 'STOCK' ? picked.value?.item_idx : form.item_idx) || null);
const orderLine   = computed(() => preset ?? orderLines.value.find(r => r.sales_order_line_idx === form.sales_order_line_idx) ?? null);
const partnerDiff = computed(() => form.mode === 'SHIPPED' && !!orderLine.value && !!form.partner_idx && orderLine.value.partner_idx !== Number(form.partner_idx));
let olSeq = 0;
async function loadOrderLines() {
    const itemIdx = baseItemIdx.value;
    const seq = ++olSeq;
    if (!itemIdx) { orderLines.value = []; return; }
    olLoading.value = true;
    try {
        const rows = (await window.axios.get(route('order.repair.stock.orderLines'), { params: { item_idx: itemIdx } })).data.rows ?? [];
        if (seq === olSeq) orderLines.value = rows;
    } catch (e) {
        if (seq === olSeq) orderLines.value = [];
        errorMsg.value = '현물수정 수주를 불러오지 못했습니다.';
    } finally {
        if (seq === olSeq) olLoading.value = false;
    }
}
watch(baseItemIdx, () => { if (preset) return; form.sales_order_line_idx = null; loadOrderLines(); });
function pickOrderLine(r) {
    // 담은 줄 다시 누르면 뺀다
    form.sales_order_line_idx = form.sales_order_line_idx === r.sales_order_line_idx ? null : r.sales_order_line_idx;
    if (form.sales_order_line_idx && form.mode === 'SHIPPED' && !form.partner_idx) form.partner_idx = r.partner_idx;   // 고객사가 비어 있으면 수주 고객사로
}
const linkQty = computed(() => orderLine.value ? Math.min(Number(form.qty) || 0, orderLine.value.left_qty) : 0);

// ---- 출하품 : [출하품 보기] — 큰 창에서 고르면 품목 · 고객사만 채운다 ----
const pickedItem = ref(preset ? { item_code: preset.item_code, item_name: preset.item_name } : null);
function openShipped() {
    modalStore.open(RepairShippedPickModal, {
        modalTitle: '출하된 품목 보기',
        partners: partners.value, partnerIdx: form.partner_idx,
        onPick: (r) => {
            form.item_idx    = r.item_idx;
            form.partner_idx = r.partner_idx;
            pickedItem.value = { item_code: r.item_code, item_name: r.item_name };
        },
    }, { size: 'xl' });
}

function setMode(m) {
    if (form.mode === m) return;
    form.mode = m;
    form.qty = '';             // 앞 구분에서 넣은 수량 · 창고는 넘기지 않는다
    form.warehouse_idx = '';
    form.stock_balance_idx = null;
    form.sales_order_line_idx = null;
    errors.value = {};
    errorMsg.value = '';
}

// 무엇이 되는지 한 줄
const resultText = computed(() => {
    const code = form.mode === 'STOCK' ? picked.value?.item_code : pickedItem.value?.item_code;
    if (!code) return '현물품( 품번-RP )으로 입고합니다. 그 품목을 처음 현물로 넣으면 현물품을 자동으로 만듭니다.';
    const qty = Number(form.qty) > 0 ? ` ${fmtNum(form.qty)}` : '';
    const base = form.mode === 'STOCK'
        ? `${code}${qty} 을 재고에서 빼고 → 현물품 ${code}-RP 로 입고합니다. ( 현물 LOT 은 원래 LOT 에 이어집니다 )`
        : `→ 현물품 ${code}-RP${qty} 을 입고합니다.`;
    if (!orderLine.value) return base;
    const rest = (Number(form.qty) || 0) - linkQty.value;
    return `${base} ${orderLine.value.order_no} 에 ${fmtNum(linkQty.value)} 연결${rest > 1e-9 ? ` · 남은 ${fmtNum(rest)} 은 미연결` : ''}.`;
});

// 시각 = 고른 날 + 지금 시:분 ( 같은 날 다른 입고와 순서가 뒤집히지 않게 )
function occurredAt() {
    const d = new Date();
    const hm = `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
    return `${form.date} ${hm}`;
}

async function save() {
    errorMsg.value = '';
    errors.value   = {};
    saving.value   = true;
    try {
        const stock = form.mode === 'STOCK';
        const { data } = await window.axios.post(route('order.repair.stock.save'), {
            mode:              form.mode,
            stock_balance_idx: stock ? form.stock_balance_idx : null,
            sales_order_line_idx: form.sales_order_line_idx || null,
            item_idx:          form.mode === 'SHIPPED' ? (form.item_idx || null) : null,
            partner_idx:       form.mode === 'SHIPPED' ? (form.partner_idx || null) : null,
            qty:               form.qty,
            warehouse_idx:     form.warehouse_idx || null,
            occurred_at:       form.date ? occurredAt() : '',
            remark:            form.remark || null,
        });
        props.onSaved?.(data.txn_no, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors ?? {};
            const shown = ['stock_balance_idx', 'qty', 'warehouse_idx', 'occurred_at', 'remark', ...(preset ? [] : ['sales_order_line_idx', 'item_idx', 'partner_idx'])];   // 입고 대기에서 열면 품목 · 수주 칸이 없다 → 따로 알린다
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !shown.includes(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errorMsg.value = status === 403 ? '권한이 없습니다.' : '입고에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('order.repair.stock.formData'));
        warehouses.value = data.warehouses ?? [];
        partners.value   = data.partners ?? [];
        // 입고 대기에서 열면 마지막으로 현물을 받은 창고로
        if (preset && !form.warehouse_idx && warehouses.value.some(w => w.warehouse_idx === data.last_warehouse_idx)) form.warehouse_idx = data.last_warehouse_idx;
    } catch (e) {
        errorMsg.value = '창고 · 고객사를 불러오지 못했습니다.';
    }
    loadLots();
    if (!preset) return;
    try {
        const { data } = await window.axios.get(route('order.repair.stock.receiptLines'), { params: { sales_order_line_idx: preset.sales_order_line_idx } });
        unlinkedQty.value = (data.rows ?? []).reduce((s, r) => s + r.unlinked_qty, 0);
    } catch (e) {
        // 안내용 — 못 불러와도 입고는 된다
    }
});
</script>
