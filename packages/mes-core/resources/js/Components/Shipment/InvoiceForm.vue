<!-- 거래명세서 발행 · 고치기 ( 11-30 ) — 거래명세서 메뉴의 [+ 명세서 발행] · 행 클릭
     - 직접 발행( MANUAL ) · 출하에서 만든 것( SHIPMENT ) 둘 다 고칠 수 있다 — 고쳐도 출하 · 재고는 그대로
     - 줄 : 수주 · 구매와 같은 방식 ( 11-30 ) — [+ 품목]( 빈 줄 → 줄 안에서 품목 고르기 ) · [+ 품목 여러 개] + [+ 수주 품목 가져오기]( 고객사의 열린 수주 품목 — 품목만 )
       품목을 꼭 고른다( 품목 없는 줄 X ) · 단위는 품목 따라 표시만 · 수량 · 단가 · 비고만 고친다 · 금액은 명세서라 공급가액 · 세액 두 칸
       같은 품목은 한 줄만 ( 11-30 ) — 고르기 칸 · 여러 개 창에서 이미 있는 품목은 빠지고 · 수주 품목 가져오기는 「이미 있음」 · 서버도 막는다
     - 공급가액 · 세액은 수량 × 단가 로 바로 계산 ( 과세 방식 · 원 미만 처리 — 서버와 같은 규칙 · 저장은 서버가 다시 계산 )
     - 출하 명세서 : [출하 기준으로 되돌리기] · 삭제 없음( 출하를 취소하면 함께 취소 ) / 직접 발행 : [삭제]
     - [미리보기 · 인쇄] 는 저장된 내용 -->
<template>
    <div class="mt-3 text-sm flex flex-col">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중…</p>
        <template v-else>
            <p v-if="form.status === 'CANCELED'" class="mb-3 px-3 py-2 rounded border border-gray-200 bg-gray-50 text-xs text-gray-600">취소된 명세서입니다 ( 출하 취소 ). 고칠 수는 있지만 목록에서는 취소로 보입니다.</p>

            <div class="grid grid-cols-4 gap-x-4 gap-y-3">
                <FormField label="명세서번호">
                    <p class="h-[30px] flex items-center gap-2 text-gray-700">
                        {{ form.invoice_no || '저장할 때 매깁니다' }}
                        <span class="text-[11px] px-1.5 py-0.5 rounded" :class="form.source === 'SHIPMENT' ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-600'">
                            {{ form.source === 'SHIPMENT' ? `출하 ${form.shipment_no ?? ''}` : '직접 발행' }}
                        </span>
                    </p>
                </FormField>
                <FormField label="고객사" required :error="errors.partner_idx">
                    <PartnerSelect v-model="form.partner_idx" :options="ctx.partners" class="w-full" placeholder="고객사 선택" :current="{ partner_name: form.partner_name }" :disabled="!canWrite" />
                </FormField>
                <FormField label="거래일자" required :error="errors.trade_date">
                    <BaseDatePicker v-model="form.trade_date" class="w-full" :disabled="!canWrite" />
                </FormField>
                <FormField label="과세" required :error="errors.vat">
                    <BaseSelect v-model="form.vat" :options="ctx.vats" class="w-full" :disabled="!canWrite" />
                </FormField>
                <FormField label="받는 쪽 주소" class="col-span-2" :error="errors.receiver_address">
                    <BaseInput v-model="form.receiver_address" class="w-full" maxlength="200" placeholder="비우면 거래처 주소" :disabled="!canWrite" />
                </FormField>
                <FormField label="받는 쪽 전화" :error="errors.receiver_tel">
                    <BaseInput v-model="form.receiver_tel" class="w-full" maxlength="50" :disabled="!canWrite" />
                </FormField>
                <FormField label="비고" :error="errors.remark">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="1000" :disabled="!canWrite" />
                </FormField>
            </div>

            <!-- 품목 -->
            <section class="mt-4">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-sm font-semibold text-gray-600">품목 <span class="text-xs font-normal text-gray-400">{{ lines.length }}</span></span>
                    <div class="flex-1"></div>
                    <template v-if="canWrite">
                        <BaseButton size="sm" variant="secondary" :disabled="!form.partner_idx" :title="form.partner_idx ? '' : '고객사를 먼저 고르세요'" @click="openSoLines">+ 수주 품목 가져오기</BaseButton>
                        <BaseButton size="sm" variant="secondary" @click="addLine">+ 품목</BaseButton>
                        <BaseButton size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 품목 여러 개</BaseButton>
                    </template>
                </div>
                <FieldError :error="errors.lines" :mark="false" />
                <div class="border border-gray-200 rounded overflow-x-auto">
                    <table class="w-full min-w-[1000px] table-fixed text-sm">
                        <colgroup>
                            <col class="w-8"><col><col class="w-24"><col class="w-16"><col class="w-28"><col class="w-28"><col class="w-24"><col class="w-44"><col v-if="canWrite" class="w-8">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500 text-xs">
                            <tr>
                                <th class="px-2 py-2">#</th><th class="px-2 py-2 text-left">품목 <span class="text-red-400">*</span></th>
                                <th class="px-2 py-2 text-right">수량 <span class="text-red-400">*</span></th><th class="px-2 py-2">단위</th><th class="px-2 py-2 text-right">단가</th>
                                <th class="px-2 py-2 text-right">공급가액</th><th class="px-2 py-2 text-right">세액</th><th class="px-2 py-2 text-left">비고</th><th v-if="canWrite"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!lines.length"><td :colspan="canWrite ? 9 : 8" class="px-2 py-6 text-center text-gray-400">품목을 추가하세요.</td></tr>
                            <tr v-for="(l, i) in lines" :key="l._k" class="border-t border-gray-100 align-top">
                                <td class="px-2 py-1.5 text-center text-gray-400 leading-[30px]">{{ i + 1 }}</td>
                                <td class="px-1.5 py-1">
                                    <ItemPicker v-model="l.item_idx" :remote="SALE_REMOTE" show-type :disabled="!canWrite" :exclude="usedItems(l)" :current="{ item_code: l.item_code, item_name: l.item_name, spec: l.item_spec }" @select="it => onItemPicked(l, it)" />
                                    <FieldError :error="lineErr(i)" />
                                </td>
                                <td class="px-1.5 py-1"><BaseInput v-model="l.qty" type="number" size="md" min="0" class="w-full text-right" :class="errors[`lines.${i}.qty`] ? '!border-red-400' : ''" :disabled="!canWrite" />
                                    <p v-if="errors[`lines.${i}.qty`]" class="text-[11px] text-red-500">{{ errors[`lines.${i}.qty`][0] }}</p></td>
                                <td class="px-2 py-1 text-center text-gray-500 leading-[30px]">{{ l.unit }}</td>
                                <td class="px-1.5 py-1"><BaseInput v-model="l.unit_price" type="number" min="0" size="md" class="w-full text-right" :disabled="!canWrite" /></td>
                                <td class="px-2 py-1 text-right tabular-nums leading-[30px]">{{ fmtNum(amt(l)[0]) }}</td>
                                <td class="px-2 py-1 text-right tabular-nums leading-[30px]">{{ fmtNum(amt(l)[1]) }}</td>
                                <td class="px-1.5 py-1"><BaseInput v-model="l.remark" size="md" class="w-full" maxlength="200" :disabled="!canWrite" /></td>
                                <td v-if="canWrite" class="px-1 py-1 text-center"><button type="button" class="inline-flex items-center h-[30px] px-1 text-gray-400 hover:text-red-500" title="품목 삭제" @click="lines.splice(i, 1)">✕</button></td>
                            </tr>
                        </tbody>
                        <tfoot v-if="lines.length" class="bg-gray-50/70 border-t border-gray-200">
                            <tr class="font-semibold">
                                <td colspan="5" class="px-2 py-2 text-right text-gray-500">합계</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ fmtNum(sum.supply) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ fmtNum(sum.tax) }}</td>
                                <td :colspan="canWrite ? 2 : 1" class="px-2 py-2 text-blue-700 tabular-nums">{{ fmtNum(sum.supply + sum.tax) }} 원</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </template>

        <ModalFooter>
            <BaseButton v-if="form.invoice_idx && form.source === 'SHIPMENT' && canWrite" size="sm" variant="secondary" :disabled="busy" title="고친 내용을 버리고 출하 내용으로 다시 만듭니다" @click="reset">출하 기준으로 되돌리기</BaseButton>
            <BaseButton v-if="form.invoice_idx" size="sm" variant="secondary" :disabled="busy || dirty" :title="dirty ? '저장한 뒤 인쇄하세요' : ''" @click="openPrint">미리보기 · 인쇄</BaseButton>
            <BaseButton v-if="form.invoice_idx && form.source === 'MANUAL' && canDelete" size="sm" variant="danger" :disabled="busy" @click="remove">삭제</BaseButton>
            <div class="flex-1"></div>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
            <BaseButton v-if="canWrite" size="sm" variant="primary" :disabled="busy || loading" @click="save">{{ form.invoice_idx ? '저장' : '발행' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import InvoiceSoLinePick from '@core/Components/Shipment/InvoiceSoLinePick.vue';
import InvoicePreview from '@core/Components/Shipment/InvoicePreview.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { failMsg } from '@core/Composables/useFlash';
import { fmtNum } from '@core/Utils/format';
import { qtyErrors } from '@core/Utils/lineQty';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    invoiceIdx: { type: Number,   default: null },
    canWrite:   { type: Boolean,  default: false },
    canDelete:  { type: Boolean,  default: false },
    onSaved:    { type: Function, default: null },   // ( 글 ) — 목록 새로고침
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();
const { showFlash } = useToast();

const SALE_REMOTE = { use: 'SALE', extra: ['std_sale_price'] };
const loading  = ref(true);
const busy     = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const dirty    = ref(false);
const ctx  = reactive({ partners: [], vats: [], default_vat: 'EXCLUDED', rounding: 'FLOOR', today: '' });
const form = reactive({ invoice_idx: null, invoice_no: '', source: 'MANUAL', shipment_no: null, partner_idx: '', partner_name: '', trade_date: '', vat: 'EXCLUDED',
                        receiver_address: '', receiver_tel: '', remark: '', status: 'ACTIVE' });
const lines = ref([]);
let k = 0;
const toLine = (l) => ({ _k: ++k, item_idx: l.item_idx ?? null, sales_order_line_idx: l.sales_order_line_idx ?? null, item_code: l.item_code ?? '', item_name: l.item_name ?? '', item_spec: l.item_spec ?? '',
                         unit: l.unit ?? '', qty: l.qty === undefined || l.qty === null ? '' : String(l.qty), unit_price: l.unit_price === undefined || l.unit_price === null ? '' : String(l.unit_price), remark: l.remark ?? '' });

// ---- 금액 ( 서버 InvoiceService::amounts 와 같은 규칙 ) ----
const won = (v) => ctx.rounding === 'ROUND' ? Math.round(v) : Math.floor(v + 1e-9);
function amt(l) {
    const a = (Number(l.qty) || 0) * (Number(l.unit_price) || 0);
    if (form.vat === 'INCLUDED') { const t = won(a); const s = won(t / 1.1); return [s, t - s]; }
    if (form.vat === 'EXEMPT') return [won(a), 0];
    const s = won(a); return [s, won(s * 0.1)];
}
const sum = computed(() => lines.value.reduce((acc, l) => { const [s, t] = amt(l); acc.supply += s; acc.tax += t; return acc; }, { supply: 0, tax: 0 }));
// 품목 칸 아래 = 수량 말고 그 줄 오류 ( 수량 오류는 수량 칸 아래 · 11-30 )
const lineErr = (i) => Object.entries(errors.value).filter(([key]) => key.startsWith(`lines.${i}.`) && key !== `lines.${i}.qty`).flatMap(([, v]) => v).join(' / ');

function apply(inv) {
    Object.assign(form, {
        invoice_idx: inv.invoice_idx, invoice_no: inv.invoice_no, source: inv.source, shipment_no: inv.shipment_no, partner_idx: inv.partner_idx,
        partner_name: inv.partner_name ?? '', trade_date: inv.trade_date, vat: inv.vat, receiver_address: inv.receiver_address ?? '',
        receiver_tel: inv.receiver_tel ?? '', remark: inv.remark ?? '', status: inv.status,
    });
    lines.value = (inv.lines ?? []).map(toLine);
}

// ---- 품목 더하기 ( 수주 · 구매와 같은 방식 · 11-30 ) ----
// 이미 들어간 품목 ( 같은 품목은 한 줄만 ) — except = 그 줄은 빼고 ( 자기 품목은 다시 고를 수 있게 )
const usedItems = (except = null) => lines.value.filter(x => x !== except && x.item_idx !== '' && x.item_idx !== null).map(x => Number(x.item_idx));
function addLine() {
    lines.value.push(toLine({ item_idx: '' }));
}
function onItemPicked(l, it) {
    if (!it) return;
    Object.assign(l, { item_code: it.item_code, item_name: it.item_name, item_spec: it.spec, unit: it.spec_unit,
        unit_price: it.std_sale_price === null || it.std_sale_price === undefined ? l.unit_price : String(it.std_sale_price) });
}
// 여러 개 : 품목을 안 고른 빈 줄부터 채우고 모자라면 줄을 더한다 ( 수주 · 구매와 같다 )
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 여러 개 추가', remote: SALE_REMOTE, showType: true, multiple: true, exclude: usedItems(),
        onPickMany: (items) => {
            for (const it of items) {
                if (usedItems().includes(Number(it.item_idx))) continue;   // 이미 있는 품목
                let l = lines.value.find(x => x.item_idx === '' || x.item_idx === null);
                if (!l) { addLine(); l = lines.value[lines.value.length - 1]; }
                l.item_idx = it.item_idx;
                onItemPicked(l, it);
            }
            if (items.length) showFlash(`품목 ${items.length}개를 더했습니다. 수량 · 단가를 넣으세요.`);
        },
    }, { size: 'xl' });
}
function openSoLines() {
    if (!form.partner_idx) return;
    modalStore.open(InvoiceSoLinePick, {
        modalTitle: '수주 품목 가져오기', partnerIdx: Number(form.partner_idx), usedItemIdxs: usedItems(),
        onPick: (rows) => {
            let added = 0;
            for (const r of rows) {
                if (usedItems().includes(Number(r.item_idx))) continue;   // 이미 있는 품목 ( 같은 품목은 한 줄만 )
                lines.value.push(toLine({ item_idx: r.item_idx, sales_order_line_idx: r.sales_order_line_idx, item_code: r.item_code, item_name: r.item_name, item_spec: r.item_spec, unit: r.unit,
                    qty: r.remaining > 0 ? r.remaining : r.qty, unit_price: r.unit_price, remark: r.customer_po_no || '' }));
                added++;
            }
            if (added) showFlash(`수주 품목 ${added}개를 가져왔습니다.${rows.length > added ? ` ( 이미 있는 품목 ${rows.length - added}개는 건너뜀 )` : ''}`);
        },
    }, { size: 'xl' });
}

// ---- 저장 · 되돌리기 · 삭제 · 인쇄 ----
async function save() {
    // 수량 0 · 빈칸은 보내지 않고 그 줄에 바로 ( 11-30 )
    const qErr = qtyErrors(lines.value);
    if (Object.keys(qErr).length) { errors.value = qErr; errorMsg.value = ''; return; }
    busy.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('shipment.invoice.save'), {
            invoice_idx: form.invoice_idx, partner_idx: form.partner_idx === '' ? null : Number(form.partner_idx), trade_date: form.trade_date, vat: form.vat,
            receiver_address: form.receiver_address || null, receiver_tel: form.receiver_tel || null, remark: form.remark || null,
            lines: lines.value.map(l => ({ item_idx: l.item_idx === '' ? null : Number(l.item_idx), sales_order_line_idx: l.sales_order_line_idx || null,
                qty: l.qty === '' ? null : l.qty, unit_price: l.unit_price === '' ? 0 : l.unit_price, remark: l.remark || null })),
        });
        const isNew = !form.invoice_idx;
        apply(data.invoice);
        await nextTick(); dirty.value = false;
        props.onSaved?.(`${data.invoice.invoice_no} ${isNew ? '발행' : '저장'}했습니다.`);
        if (isNew) emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data.errors ?? {};
            errorMsg.value = Object.entries(errors.value).filter(([key]) => !key.startsWith('lines.') && !['partner_idx', 'trade_date', 'vat', 'lines'].includes(key)).flatMap(([, v]) => v).join('\n');
        } else errorMsg.value = failMsg(e);
    } finally {
        busy.value = false;
    }
}
async function reset() {
    const r = await showAlert('출하 기준으로 되돌리기', '명세서에서 고친 내용을 버리고 출하 내용으로 다시 만듭니다.', 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('shipment.invoice.reset'), { invoice_idx: form.invoice_idx });
        apply(data.invoice);
        await nextTick(); dirty.value = false;
        props.onSaved?.(`${data.invoice.invoice_no} 을( 를 ) 출하 기준으로 되돌렸습니다.`);
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        busy.value = false;
    }
}
async function remove() {
    const r = await showAlert('삭제', `${form.invoice_no} 을( 를 ) 지웁니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        await window.axios.post(route('shipment.invoice.delete'), { invoice_idxs: [form.invoice_idx] });
        props.onSaved?.(`${form.invoice_no} 을( 를 ) 지웠습니다.`);
        emit('close');
    } catch (e) {
        errorMsg.value = failMsg(e);
    }
}
function openPrint() {
    modalStore.open(InvoicePreview, { modalTitle: `거래명세서 [ ${form.invoice_no} ]`, ids: [form.invoice_idx] }, { size: 'xl' });
}

watch([() => ({ ...form }), lines], () => { if (!loading.value) dirty.value = true; }, { deep: true });

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('shipment.invoice.formData'));
        Object.assign(ctx, data);
        if (props.invoiceIdx) {
            const { data: d } = await window.axios.get(route('shipment.invoice.show', props.invoiceIdx));
            apply(d.invoice);
        } else {
            Object.assign(form, { trade_date: ctx.today, vat: ctx.default_vat });
        }
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        loading.value = false;
        await nextTick(); dirty.value = false;
    }
});
</script>
