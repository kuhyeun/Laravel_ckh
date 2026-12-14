<!-- 현물 입고 ( 12-09 · 현물수정 재설계 2단계 ) — 모달 본체 · 규칙은 RepairStockService
     - 생산완료품 : 창고에 있는 제품 재고( LOT · 창고 )를 골라 → 그 수량만큼 빼고 현물품( 품번-RP )으로 넣는다 · 현물 LOT 은 원래 LOT 을 부모로
     - 출하품 : 돌아온 물건 — 품목 · 수량 · 받을 창고만 넣어 현물품으로 입고 ( 원래 출하와 잇지 않는다 )
       고객사 · 품목 · [출하품 보기]( 12-11 · 큰 창 RepairShippedPickModal ) : 출하 완료된 줄 참고 — 고르면 품목 · 고객사만 채운다
     - 공정 중 ( 5단계 ) : 진행 중 작업지시를 골라 → 남은 수량 중 일부 · 전부를 현물품으로 입고 · 이미 입고된 제품은 그대로 · 저장 전에 한 번 더 묻는다
       12-14 : 일부만 넘기면 지시는 계속 진행 ( 넣은 수량만 지시 · 수주 줄에서 빠짐 ) · 남은 수량을 다 넘기면 지시 완료
     - 현물품은 그 품목을 처음 현물로 넣을 때 자동으로 만든다
     - 재고 · 작업지시 표 = PickTable ( 12-11 ) -->
<template>
    <div class="mt-3 text-[13px] flex flex-col min-h-0"><!-- lg 창에 맞게 글자 · 표 줄임 ( 12-11 ) -->

        <div class="space-y-4">
            <div>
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

            <!-- 공정 중 : 진행 중 작업지시 고르기 -->
            <section v-if="form.mode === 'WIP'">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">진행 중 작업지시 <span class="text-red-500">*</span></span>
                    <div class="flex-1"></div>
                    <BaseInput v-model="woKw" class="w-48" placeholder="지시번호 · 품번 · 품명" @keydown.enter.prevent="loadWos" />
                    <BaseButton size="sm" variant="secondary" :disabled="woLoading" @click="loadWos">조회</BaseButton>
                </div>
                <FieldError :error="errors.work_order_idx" :mark="false" />
                <div class="border rounded max-h-64 overflow-auto">
                    <PickTable :columns="WO_COLUMNS" :rows="woLoading ? [] : wos" row-key="work_order_idx" :loading="woLoading" min-width="min-w-[800px]"
                        :active-key="form.work_order_idx ? Number(form.work_order_idx) : null" empty-text="진행 중인 제품 작업지시가 없습니다." @row-click="pickWo" />
                </div>
            </section>

            <!-- 생산완료품 · 공정 중 : 고른 것 | 수량 | 창고 | 입고일 한 줄 ( 12-11 ) -->
            <div class="grid gap-x-4 gap-y-3" :class="form.mode === 'SHIPPED' ? 'grid-cols-3' : 'grid-cols-[minmax(0,1fr)_6rem_9rem_9rem]'">
                <!-- 출하품 : 고객사 · 품목 · [출하품 보기]( 큰 창 · 12-11 ) -->
                <template v-if="form.mode === 'SHIPPED'">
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
                <FormField v-else label="고른 작업지시">
                    <p class="h-[30px] flex items-center truncate" :class="pickedWo ? 'text-gray-700' : 'text-gray-400'">{{ pickedWo ? `${pickedWo.wo_no} · ${pickedWo.item_code}` : '위 목록에서 고르세요' }}</p>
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

            <p class="text-xs text-blue-700">{{ resultText }}</p>

        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">입고</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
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
import { showAlert } from '@core/Utils/message';
import { fmtNum, fmtQty, withSpec } from '@core/Utils/format';
import { useModalStore } from '@core/Stores/modalStore';
import RepairShippedPickModal from '@core/Components/Order/RepairShippedPickModal.vue';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    onSaved: { type: Function, default: null },   // ( 전표 번호, 경고 )
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();

const MODES = [
    { value: 'STOCK',   label: '생산완료품 ( 창고 재고 )' },
    { value: 'SHIPPED', label: '출하품 ( 돌아온 물건 )' },
    { value: 'WIP',     label: '공정 중 ( 진행 중 작업지시 )' },
];
const MODE_HINT = {
    STOCK:   '창고에 있는 제품을 현물품으로 바꿉니다. ( 제품 재고는 줄어듭니다 )',
    SHIPPED: '고객에게서 돌아온 물건을 현물품으로 받습니다. ( 원래 출하와 잇지 않습니다 )',
    WIP:     '진행 중인 작업지시의 남은 물건 중 넣은 수량만 현물품으로 받습니다. 남은 수량을 다 넘기면 지시가 완료되고, 아니면 계속 진행합니다.',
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
const WO_COLUMNS = [
    { key: 'wo_no', label: '작업지시', width: 'w-32' },
    { key: 'item_code', label: '품번' },
    { key: 'item_name', label: '품명', format: r => withSpec(r.item_name, r.item_spec) },
    { key: 'target_qty', label: '지시', width: 'w-24', align: 'right', format: r => fmtNum(r.target_qty) },
    { key: 'received_qty', label: '생산입고', width: 'w-24', align: 'right', format: r => fmtNum(r.received_qty), cellClass: 'text-gray-500' },
    { key: 'repair_qty', label: '현물 전환', width: 'w-20', align: 'right', format: r => (r.repair_qty > 0 ? fmtNum(r.repair_qty) : '-'), cellClass: 'text-gray-500' },   // 12-14 : 이미 넘긴 수량
    { key: 'left_qty', label: '남은 수량', width: 'w-24', align: 'right', format: r => fmtQty(r.left_qty, r.spec_unit), cellClass: 'font-medium' },
    { key: 'ops', label: '공정', width: 'w-14', align: 'center', format: r => `${r.ops_done} / ${r.ops_total}`, cellClass: 'text-gray-500' },
    { key: 'due_date', label: '기한', width: 'w-20', align: 'center', cellClass: 'text-gray-500' },
];

const saving   = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const warehouses = ref([]);
const partners   = ref([]);
const partnerOptions = computed(() => [{ value: '', label: '( 선택 안 함 )' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

const form = reactive({ mode: 'STOCK', stock_balance_idx: null, work_order_idx: null, item_idx: '', partner_idx: '', qty: '', warehouse_idx: '', date: todayYmd(), remark: '' });

// ---- 생산완료품 : 재고 ----
const lots       = ref([]);
const lotKw      = ref('');
const lotLoading = ref(false);
const picked     = computed(() => lots.value.find(r => r.stock_balance_idx === Number(form.stock_balance_idx)) ?? null);
const pickedText = computed(() => picked.value ? `${picked.value.item_code} · ${picked.value.lot_no || 'LOT 없음'} · ${picked.value.warehouse_name}` : '');

async function loadLots() {
    lotLoading.value = true;
    try {
        lots.value = (await window.axios.get(route('order.repair.stock.lots'), { params: { keyword: lotKw.value || undefined } })).data.rows ?? [];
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

// ---- 공정 중 : 진행 중 작업지시 ----
const wos       = ref([]);
const woKw      = ref('');
const woLoading = ref(false);
const pickedWo  = computed(() => wos.value.find(r => r.work_order_idx === Number(form.work_order_idx)) ?? null);
async function loadWos() {
    woLoading.value = true;
    try {
        wos.value = (await window.axios.get(route('order.repair.stock.workOrders'), { params: { keyword: woKw.value || undefined } })).data.rows ?? [];
    } catch (e) {
        wos.value = [];
        errorMsg.value = '작업지시를 불러오지 못했습니다.';
    } finally {
        woLoading.value = false;
    }
}
function pickWo(r) {
    form.work_order_idx = r.work_order_idx;
    form.qty = r.left_qty;
}

// ---- 출하품 : [출하품 보기] — 큰 창에서 고르면 품목 · 고객사만 채운다 ----
const pickedItem = ref(null);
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
    form.work_order_idx = null;
    if (m === 'WIP' && !wos.value.length) loadWos();
    errors.value = {};
    errorMsg.value = '';
}

// 공정 중 : 남은 수량을 다 넘기는가 ( 12-14 · 다 넘기면 지시 완료 · 아니면 계속 진행 )
const wipRest = computed(() => Math.max(0, Number(pickedWo.value?.left_qty ?? 0) - (Number(form.qty) || 0)));
const wipAll  = computed(() => (Number(form.qty) || 0) > 0 && wipRest.value <= 1e-9);

// 무엇이 되는지 한 줄
const resultText = computed(() => {
    const code = form.mode === 'STOCK' ? picked.value?.item_code : form.mode === 'WIP' ? pickedWo.value?.item_code : pickedItem.value?.item_code;
    if (!code) return '현물품( 품번-RP )으로 입고합니다. 그 품목을 처음 현물로 넣으면 현물품을 자동으로 만듭니다.';
    const qty = Number(form.qty) > 0 ? ` ${fmtNum(form.qty)}` : '';
    if (form.mode === 'WIP') return wipAll.value
        ? `${pickedWo.value.wo_no} 의 남은${qty} 을 모두 현물품 ${code}-RP 로 입고하고 지시를 완료합니다. ( 입고 취소하면 지시를 다시 엽니다 )`
        : `${pickedWo.value.wo_no} 에서${qty} 을 현물품 ${code}-RP 로 입고합니다. 지시는 계속 진행합니다. ( 남은 ${fmtNum(wipRest.value)} 생산 )`;
    return form.mode === 'STOCK'
        ? `${code}${qty} 을 재고에서 빼고 → 현물품 ${code}-RP 로 입고합니다. ( 현물 LOT 은 원래 LOT 에 이어집니다 )`
        : `→ 현물품 ${code}-RP${qty} 을 입고합니다.`;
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
    if (form.mode === 'WIP' && pickedWo.value) {
        const ok = await showAlert('공정 중 전환', wipAll.value
            ? `${pickedWo.value.wo_no} 의 남은 ${fmtNum(form.qty)} 을 모두 현물품으로 입고합니다.\n작업지시와 남은 공정은 완료로 바뀝니다. ( 입고 취소하면 다시 열립니다 )`
            : `${pickedWo.value.wo_no} 에서 ${fmtNum(form.qty)} 을 현물품으로 입고합니다.\n작업지시는 계속 진행합니다. ( 남은 ${fmtNum(wipRest.value)} 생산 )`, 'warning', 'confirm');
        if (!ok.isConfirmed) return;
    }
    saving.value   = true;
    try {
        const stock = form.mode === 'STOCK';
        const { data } = await window.axios.post(route('order.repair.stock.save'), {
            mode:              form.mode,
            stock_balance_idx: stock ? form.stock_balance_idx : null,
            work_order_idx:    form.mode === 'WIP' ? form.work_order_idx : null,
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
            const shown = ['stock_balance_idx', 'work_order_idx', 'item_idx', 'partner_idx', 'qty', 'warehouse_idx', 'occurred_at', 'remark'];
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
    } catch (e) {
        errorMsg.value = '창고 · 고객사를 불러오지 못했습니다.';
    }
    loadLots();
});
</script>
