<!-- 수주 줄 현물 연결 ( 12-15 ) — 현물수정 수주 창 줄의 [연결] · RepairLinkModal 의 반대 방향 · 규칙은 RepairStockService::link / unlink
     - 위 : 수주 줄 요약 ( 수주번호 · 고객사 · 품목 · 수량 · 연결 · 남은 )
     - 연결할 현물 입고 줄 : 이 품목의 현물품( -RP ) 입고 중 미연결 > 0 ( 입고가 이른 순 ) — 누르면 고름 · 다시 누르면 뺌
       수량 기본 = min( 입고 미연결 , 수주 줄 남은 ) · 고객사가 다르면 경고만 ( 저장은 된다 )
     - 연결된 현물 ( 아래 ) : 줄마다 [해제] — 생산에 출고된 연결분이 있으면 막는다
     - 바뀔 때마다 onChanged ( 수주 창 「현물 연결」 · 목록 새로고침 ) -->
<template>
    <div class="mt-3 text-[13px] flex flex-col min-h-0 gap-4">
        <div v-if="line" class="grid grid-cols-[auto_1fr_auto_1fr] gap-x-4 gap-y-1 px-3 py-2 rounded bg-gray-50 border border-gray-200">
            <span class="text-gray-500">현물수정 수주</span><span class="font-medium">{{ line.order_no }}<span v-if="line.partner_name" class="ml-2 text-gray-500">{{ line.partner_name }}</span></span>
            <span class="text-gray-500">품목</span><span class="truncate" :title="itemText">{{ itemText }}</span>
            <span class="text-gray-500">납품일</span><span>{{ line.due_date || '-' }}</span>
            <span class="text-gray-500">수량 · 연결 · 남은</span>
            <span>{{ fmtQty(line.qty, line.spec_unit) }} · {{ fmtNum(line.linked_qty) }} · <b :class="line.left_qty > 0 ? 'text-blue-700' : 'text-gray-500'">{{ fmtNum(line.left_qty) }}</b></span>
        </div>

        <section v-if="canWrite && line && line.open">
            <div class="flex items-center gap-2 mb-1.5">
                <span class="text-xs font-semibold text-gray-500">연결할 현물 입고</span>
                <span class="text-xs text-gray-400">( 현물품 {{ line.item_code }}-RP · 미연결 수량이 있는 입고 · 입고가 이른 순 )</span>
            </div>
            <div class="border rounded max-h-52 overflow-auto">
                <PickTable :columns="RECEIPT_COLUMNS" :rows="rcLoading ? [] : receipts" row-key="stock_txn_line_idx" :loading="rcLoading" min-width="min-w-[640px]"
                    :active-key="pickedIdx" empty-text="연결할 수 있는 현물 입고가 없습니다. 현물 입고 탭에서 먼저 입고하세요." @row-click="pick" />
            </div>
            <div class="mt-2 flex items-center gap-2">
                <span class="text-xs text-gray-500">연결 수량</span>
                <BaseInput v-model="qty" type="number" min="0" step="any" class="w-28 text-right" :disabled="!picked" />
                <span v-if="picked" class="text-xs text-gray-400">최대 {{ fmtNum(maxQty) }}</span>
                <span v-if="partnerDiff" class="text-xs text-amber-700">⚠ 수주 고객사와 입고 고객사( {{ picked.partner_name }} )가 다릅니다.</span>
                <div class="flex-1"></div>
                <BaseButton size="sm" variant="primary" :disabled="!picked || busy || line.left_qty <= 0" @click="link">연결</BaseButton>
            </div>
        </section>

        <section>
            <div class="text-xs font-semibold text-gray-500 mb-1.5">연결된 현물</div>
            <div class="border rounded max-h-40 overflow-auto">
                <PickTable :columns="LINK_COLUMNS" :rows="links" row-key="repair_link_idx" :clickable="false" :loading="loading" empty-text="연결된 현물이 없습니다.">
                    <template #cell-act="{ row }">
                        <button v-if="canWrite" type="button" class="text-red-600 hover:underline disabled:text-gray-300 disabled:no-underline"
                            :disabled="busy || row.issued_qty > 0" :title="row.issued_qty > 0 ? '생산에 출고된 연결분이 있어 해제할 수 없습니다.' : null" @click="unlink(row)">해제</button>
                    </template>
                </PickTable>
            </div>
        </section>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import { fmtNum, fmtQty, withSpec } from '@core/Utils/format';
import { showAlert } from '@core/Utils/message';
import { useToast } from '@core/Composables/useToast';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    orderLineIdx: { type: Number, required: true },            // 현물수정 수주 줄
    canWrite:     { type: Boolean, default: false },
    onChanged:    { type: Function, default: null },
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();
const errorMsg = ref('');
toastErrors(errorMsg);

const RECEIPT_COLUMNS = [
    { key: 'txn_no', label: '입고번호', width: 'w-32' },
    { key: 'occurred_at', label: '입고일', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
    { key: 'partner_name', label: '고객사', cellClass: r => (diffPartner(r) ? 'text-amber-700' : '') },
    { key: 'lot_no', label: 'LOT', width: 'w-36' },
    { key: 'qty', label: '입고', width: 'w-20', align: 'right', format: r => fmtNum(r.qty) },
    { key: 'unlinked_qty', label: '미연결', width: 'w-24', align: 'right', format: r => fmtQty(r.unlinked_qty, r.spec_unit), cellClass: 'font-medium' },
];
const LINK_COLUMNS = [
    { key: 'txn_no', label: '입고번호', width: 'w-32' },
    { key: 'occurred_at', label: '입고일', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
    { key: 'lot_no', label: 'LOT' },
    { key: 'qty', label: '연결', width: 'w-20', align: 'right', format: r => fmtNum(r.qty), cellClass: 'font-medium' },
    { key: 'issued_qty', label: '생산 출고', width: 'w-20', align: 'right', format: r => (r.issued_qty > 0 ? fmtNum(r.issued_qty) : '-'), cellClass: 'text-gray-500' },
    { key: 'act', label: '', width: 'w-14', align: 'center' },
];

const line      = ref(null);
const links     = ref([]);
const loading   = ref(false);
const receipts  = ref([]);
const rcLoading = ref(false);
const pickedIdx = ref(null);
const qty       = ref('');
const busy      = ref(false);

const itemText    = computed(() => line.value ? `${line.value.item_code} ${withSpec(line.value.item_name, line.value.item_spec)}` : '');
const picked      = computed(() => receipts.value.find(r => r.stock_txn_line_idx === pickedIdx.value) ?? null);
const maxQty      = computed(() => picked.value ? Math.min(line.value?.left_qty ?? 0, picked.value.unlinked_qty) : 0);
const diffPartner = (r) => !!line.value?.partner_idx && !!r.partner_idx && r.partner_idx !== line.value.partner_idx;
const partnerDiff = computed(() => !!picked.value && diffPartner(picked.value));

async function loadLinks() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.repair.stock.orderLinks'), { params: { sales_order_line_idx: props.orderLineIdx } });
        line.value  = data.line;
        links.value = data.links ?? [];
    } catch (e) {
        errorMsg.value = e.response?.data?.message || '연결을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}
async function loadReceipts() {
    if (!line.value?.open) return;
    rcLoading.value = true;
    try {
        receipts.value = (await window.axios.get(route('order.repair.stock.receiptLines'), { params: { sales_order_line_idx: props.orderLineIdx } })).data.rows ?? [];
        if (!picked.value) pickedIdx.value = null;
    } catch (e) {
        receipts.value = [];
        errorMsg.value = '현물 입고를 불러오지 못했습니다.';
    } finally {
        rcLoading.value = false;
    }
}
async function reload() {
    await loadLinks();
    await loadReceipts();
}

function pick(r) {
    // 담은 줄 다시 누르면 뺀다
    if (pickedIdx.value === r.stock_txn_line_idx) {
        pickedIdx.value = null;
        qty.value = '';
        return;
    }
    pickedIdx.value = r.stock_txn_line_idx;
    qty.value = maxQty.value;
}

function failMsg(e, fallback) {
    const status = e.response?.status;
    if (status === 422) return Object.values(e.response.data.errors ?? {}).flat().join('\n');
    return status === 403 ? '권한이 없습니다.' : fallback;
}

async function link() {
    errorMsg.value = '';
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('order.repair.stock.link'), {
            stock_txn_line_idx: pickedIdx.value, sales_order_line_idx: props.orderLineIdx, qty: qty.value,
        });
        const warn = (data.warnings ?? []).join(' / ');
        showFlash(warn ? `${picked.value?.txn_no} 를 연결했습니다. ⚠ ${warn}` : `${picked.value?.txn_no} 를 연결했습니다.`);
        pickedIdx.value = null;
        qty.value = '';
        await reload();
        props.onChanged?.(line.value);
    } catch (e) {
        errorMsg.value = failMsg(e, '연결에 실패했습니다.');
    } finally {
        busy.value = false;
    }
}

async function unlink(row) {
    const ok = await showAlert('연결 해제', `${row.txn_no} 와의 연결( ${fmtNum(row.qty)} )을 해제합니다.`, 'warning', 'confirm');
    if (!ok.isConfirmed) return;
    errorMsg.value = '';
    busy.value = true;
    try {
        await window.axios.post(route('order.repair.stock.unlink'), { repair_link_idx: row.repair_link_idx });
        showFlash(`${row.txn_no} 와의 연결을 해제했습니다.`);
        await reload();
        props.onChanged?.(line.value);
    } catch (e) {
        errorMsg.value = failMsg(e, '연결 해제에 실패했습니다.');
    } finally {
        busy.value = false;
    }
}

onMounted(reload);
</script>
