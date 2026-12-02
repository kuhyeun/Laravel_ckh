<!-- 입고 등록 ( PUR-03 ) — 모달 본체. docs/screens/40-구매자재.md §11
     - 구매처 → [발주 불러오기]( 확정 발주의 입고 덜 된 줄 ) 또는 [+ 직접 추가]( 발주 없이 — 결정 ① )
     - 줄마다 검사 여부를 정책으로 미리 보여 준다 ( 저장할 때 서버가 다시 정한다 )
       무검사 줄은 저장하면 바로 재고, 검사 줄은 검사대기 ( 재고 없음 — 결정 ② )
     - LOT : 자재 기준 규칙이 여럿이면 고른다 · 거래처 요소가 ASK 면 [LOT 번호에 거래처 넣기]
             공급처 LOT 을 그대로 쓰는 설정( EXTERNAL )이면 공급처 LOT 필수
     - 수정은 없다 ( 저장 후에는 줄 취소 → 다시 입고 )
     - preset { item_idx, warehouse_idx } : 재고관리의 [입고] — 그 품목 · 창고로 직접 추가 줄 하나를 채워 연다 ( 입고는 늘 새 LOT )
     - poPreset { partner_idx, line_idxs } ( 12-01 · 입고관리 「입고 대기」 탭 ) : 그 구매처를 고르고 그 발주 품목을 담아 연다
     - 공구 ( 12-01 ) : LOT · 수입검사가 없다 — 공급처 LOT · Heat No 칸은 막고 검사는 「—」 · 공구만 받으면 LOT 규칙이 없어도 된다
     - 다른 품목 ( 12-02 · 잘못 들어온 자재 ) : 발주 줄의 [다른 품목] → 바로 아래에 같은 발주에 딸린 줄 — 품목 · 수량 · 메모
         그 수량만큼 발주 줄 수량을 줄인다( 빼면 되돌린다 ) · 품목관리에 없으면 [+ 새 자재 등록]( 품목관리 쓰기 권한 ) · 서버 ReceiptService 다른 품목 입고 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
            <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>
            <p v-if="lotRuleMissing && !allTool" class="mb-3 px-3 py-2 rounded border border-amber-200 bg-amber-50 text-xs text-amber-800">
                자재 기준 LOT 규칙이 없습니다. LOT규칙관리에서 '자재' 기준 규칙을 등록해야 입고할 수 있습니다.
            </p>

            <!-- 머리 -->
            <div class="grid grid-cols-3 gap-x-4 gap-y-3">
                <FormField label="구매처" required :error="errors.partner_idx">
                    <PartnerSelect v-model="form.partner_idx" :options="partners" class="w-full" placeholder="구매처 선택" @update:model-value="onPartnerChange" />
                </FormField>
                <FormField label="입고일시" required :error="errors.occurred_at">
                    <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-full" />
                </FormField>
                <FormField v-if="lot.enabled && lot.source === 'INTERNAL' && lot.rules.length" label="LOT 규칙" :error="errors.lot_rule_idx">
                    <BaseSelect v-if="lot.rules.length > 1" v-model="form.lot_rule_idx" :options="ruleOptions" class="w-full" />
                    <p v-else class="h-[30px] flex items-center text-gray-700">{{ lot.rules[0].lot_rule_name }}</p>
                    <label v-if="selectedRule?.partner_mode === 'ASK'" class="inline-flex items-center gap-1.5 mt-1 text-xs cursor-pointer">
                        <input type="checkbox" class="accent-blue-600" v-model="form.with_partner" /> LOT 번호에 거래처 넣기
                    </label>
                </FormField>
                <FormField v-else-if="lot.enabled && lot.source === 'EXTERNAL'" label="LOT 번호">
                    <p class="h-[30px] flex items-center text-xs text-gray-500">공급처 LOT 을 그대로 씁니다 ( 품목마다 입력 )</p>
                </FormField>
            </div>

            <!-- 줄 -->
            <section class="mt-4">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">품목 <span class="text-red-500">*</span></span>
                    <span class="text-xs text-gray-400">( {{ form.lines.length }} )</span>
                    <div class="flex-1"></div>
                    <BaseButton size="sm" variant="secondary" :disabled="!form.partner_idx" @click="togglePicker">발주 불러오기</BaseButton>
                    <BaseButton size="sm" variant="secondary" :disabled="!form.partner_idx" @click="addDirect">+ 직접 추가</BaseButton>
                </div>
                <p v-if="errors.lines" class="text-xs text-red-500 mb-1">{{ errors.lines[0] }}</p>

                <!-- 발주 줄 고르기 -->
                <div v-if="picker.open" class="mb-2 border rounded border-blue-200 bg-blue-50/40 overflow-x-auto">
                    <p v-if="picker.loading" class="px-3 py-3 text-xs text-gray-400">발주를 불러오는 중…</p>
                    <p v-else-if="!picker.lines.length" class="px-3 py-3 text-xs text-gray-500">이 구매처에 입고할 확정 발주가 없습니다.</p>
                    <table v-else class="w-full table-fixed min-w-[736px] text-xs">
                        <colgroup>
                            <col class="w-8">
                            <col class="w-36">
                            <col>
                            <col class="w-24">
                            <col class="w-24">
                            <col class="w-24">
                            <col class="w-28">
                        </colgroup>
                        <thead class="text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5"><input type="checkbox" class="row-check" :checked="allPicked" @change="pickAll($event.target.checked)" /></th>
                                <th class="px-2 py-1.5 text-left">발주</th>
                                <th class="px-2 py-1.5 text-left">품목</th>
                                <th class="px-2 py-1.5 text-right">발주</th>
                                <th class="px-2 py-1.5 text-right">입고</th>
                                <th class="px-2 py-1.5 text-right">남은 수량</th>
                                <th class="px-2 py-1.5">입고 예정일</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="pl in picker.lines" :key="pl.purchase_order_line_idx" class="border-t border-blue-100" :class="alreadyAdded(pl) ? 'opacity-40' : ''">
                                <td class="px-2 py-1 text-center"><input type="checkbox" class="row-check" v-model="picker.checked" :value="pl.purchase_order_line_idx" :disabled="alreadyAdded(pl)" /></td>
                                <td class="px-2 py-1 whitespace-nowrap">{{ pl.order_no }}-{{ pl.line_no }}</td>
                                <td class="px-2 py-1 truncate" :title="`${pl.item_code} ${pl.item_name}`"><span v-if="pl.item_type === 'TOOL'" class="mr-1 px-1 rounded text-[10px] bg-amber-50 text-amber-700">공구</span>{{ pl.item_code }} {{ pl.item_name }}</td>
                                <td class="px-2 py-1 text-right">{{ fmt(pl.qty) }}</td>
                                <td class="px-2 py-1 text-right">{{ fmt(pl.received_qty) }}</td>
                                <td class="px-2 py-1 text-right font-semibold">{{ fmt(pl.remaining) }}</td>
                                <td class="px-2 py-1 text-center" :class="pl.due_date < today ? 'text-red-600' : ''">{{ pl.due_date }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <div class="flex justify-end gap-2 px-2 py-1.5 border-t border-blue-100">
                        <BaseButton size="sm" variant="secondary" @click="picker.open = false">닫기</BaseButton>
                        <BaseButton size="sm" variant="primary" :disabled="!picker.checked.length" @click="addPicked">담기</BaseButton>
                    </div>
                </div>

                <div class="border rounded overflow-x-auto">
                    <!-- 최소 폭 = 고정 칸 1088 + 품목 280 — 넓으면 가로 스크롤 ( 11-12 ) -->
                    <table class="w-full table-fixed min-w-[1256px] text-xs">
                        <colgroup>
                            <col class="w-10">
                            <col>
                            <col class="w-40">
                            <col class="w-24">
                            <col class="w-28">
                            <col class="w-40">
                            <col class="w-36">
                            <col class="w-36">
                            <col class="w-20">
                            <col class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5">#</th>
                                <th class="px-2 py-1.5 text-left">품목 *</th>
                                <th class="px-2 py-1.5 text-left">발주</th>
                                <th class="px-2 py-1.5 text-right">남은 수량</th>
                                <th class="px-2 py-1.5 text-right">입고 수량 *</th>
                                <th class="px-2 py-1.5 text-left">창고 *</th>
                                <th class="px-2 py-1.5 text-left">공급처 LOT{{ lot.source === 'EXTERNAL' ? ' *' : '' }}</th>
                                <th class="px-2 py-1.5 text-left">Heat No</th>
                                <th class="px-2 py-1.5">검사</th>
                                <th class="px-2 py-1.5"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.lines.length">
                                <td colspan="11" class="px-2 py-4 text-center text-gray-400">구매처를 고르고 발주를 불러오거나 직접 추가하세요.</td>
                            </tr>
                            <tr v-for="(l, i) in form.lines" :key="l._key" class="border-t align-middle">
                                <td class="px-2 py-1.5 text-center text-gray-400">{{ i + 1 }}</td>
                                <td class="px-1.5 py-1">
                                    <!-- 다른 품목 줄 ( 12-02 ) -->
                                    <template v-if="l.parent_key">
                                        <p class="mb-0.5 text-[11px] text-amber-700"><span class="px-1 rounded bg-amber-50 font-semibold">다른 품목</span> 발주 품목 : {{ l.other_of }}</p>
                                        <ItemPicker v-model="l.item_idx" :remote="RECEIPT_REMOTE" :exclude="[parentOf(l)?.item_idx]" :can-create="canCreateItem" create-procure="BUY" show-type placeholder="실제로 들어온 품목"
                                            @select="row => onItemPicked(l, row)" />
                                        <BaseInput v-model="l.remark" size="sm" class="w-full mt-1" maxlength="200" placeholder="메모 ( 예: 재질 SUS303 으로 들어옴 )" />
                                    </template>
                                    <div v-else-if="l.purchase_order_line_idx" class="flex items-center gap-1.5">
                                        <p class="py-1.5 truncate flex-1 min-w-0" :title="`${l.item_code} ${l.item_name}`"><span v-if="isTool(l)" class="mr-1 px-1 rounded text-[10px] bg-amber-50 text-amber-700">공구</span>{{ l.item_code }} {{ l.item_name }}</p>
                                        <button v-if="!isTool(l)" type="button" class="shrink-0 px-1.5 h-6 rounded border border-gray-300 text-[11px] text-gray-600 hover:bg-gray-50 hover:text-blue-700"
                                            title="발주 품목과 다른 품목이 섞여 들어왔을 때 — 그만큼 나눠 다른 품목으로 받습니다" @click="addOther(l)">다른 품목</button>
                                    </div>
                                    <ItemPicker v-else v-model="l.item_idx" :remote="RECEIPT_REMOTE" show-type @select="row => onItemPicked(l, row)" />
                                    <p v-if="lineError(i, 'item_idx')" class="text-[11px] text-red-500">{{ lineError(i, 'item_idx') }}</p>
                                </td>
                                <td class="px-2 py-1.5 text-gray-600 whitespace-nowrap">{{ l.order_label || '( 직접 )' }}
                                    <p v-if="lineError(i, 'purchase_order_line_idx')" class="text-[11px] text-red-500">{{ lineError(i, 'purchase_order_line_idx') }}</p>
                                </td>
                                <td class="px-2 py-1.5 text-right text-gray-500">{{ l.purchase_order_line_idx && !l.parent_key ? fmt(l.remaining) : '—' }}</td>
                                <td class="px-1.5 py-1">
                                    <BaseInput :model-value="l.qty" type="number" min="0" size="md" class="w-full text-right" @update:model-value="v => setQty(l, v)" />
                                    <p v-if="lineError(i, 'qty')" class="text-[11px] text-red-500">{{ lineError(i, 'qty') }}</p>
                                    <p v-else-if="l.purchase_order_line_idx && !l.parent_key && groupQty(l) > num(l.remaining)" class="text-[11px] text-amber-600">남은 수량 초과</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <WarehouseSelect v-model="l.warehouse_idx" :options="warehouses" size="md" class="w-full" @update:model-value="rememberWarehouse" />
                                    <p v-if="lineError(i, 'warehouse_idx')" class="text-[11px] text-red-500">{{ lineError(i, 'warehouse_idx') }}</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-if="isTool(l)" model-value="" size="md" class="w-full" placeholder="공구 — LOT 없음" disabled />
                                    <BaseInput v-else v-model="l.external_lot_no" size="md" class="w-full" maxlength="50" placeholder="공급처 LOT" />
                                    <p v-if="lineError(i, 'external_lot_no')" class="text-[11px] text-red-500">{{ lineError(i, 'external_lot_no') }}</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-if="isTool(l)" model-value="" size="md" class="w-full" disabled />
                                    <BaseInput v-else v-model="l.heat_no" size="md" class="w-full" maxlength="50" />
                                    <p v-if="lineError(i, 'heat_no')" class="text-[11px] text-red-500">{{ lineError(i, 'heat_no') }}</p>
                                </td>
                                <td v-if="isTool(l)" class="px-2 py-1.5 text-center text-gray-400" title="공구는 수입검사를 하지 않습니다">—</td>
                                <td v-else class="px-2 py-1.5 text-center" :class="l.insp_mode && l.insp_mode !== 'NONE' ? 'text-amber-700 font-semibold' : 'text-gray-500'">{{ l.insp_mode ? inspModeLabel(l.insp_mode) : '' }}</td>
                                <td class="px-1 py-1 text-center">
                                    <button type="button" class="px-1.5 py-1 text-gray-400 hover:text-red-500" title="품목 삭제" @click="removeLine(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-400 mt-1">무검사 품목은 저장하면 바로 재고에 잡힙니다. 검사 품목은 검사대기로 남고, 검사완료한 합격분만 재고에 잡힙니다. 저장하면 품목마다 LOT 번호가 매겨집니다. ( 공구는 LOT · 검사 없이 바로 재고 )</p>
            </section>

            <FormField label="비고" class="mt-3">
                <BaseInput v-model="form.remark" class="w-full" />
            </FormField>
        </template>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving || loading || !form.lines.length || (lotRuleMissing && !allTool)" @click="save">
                {{ saving ? '저장 중…' : '입고 등록' }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { inspModeLabel } from '@core/Components/Stock/stockCodes';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';

// 수동 입고할 수 있는 품목 = 자재 전부 + 구매품으로 지정한 제품 ( 품목관리의 조달 구분 · 11-13 )
const RECEIPT_REMOTE = { use: 'RECEIPT' };
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    onSaved: { type: Function, default: null },   // 저장 후 ( { stock_txn_idx, txn_no, status }, 경고 )
    preset:  { type: Object, default: null },     // { item_idx, warehouse_idx } — 직접 추가 줄 하나를 채워 연다
    poPreset: { type: Object, default: null },    // { partner_idx, line_idxs } — 그 구매처 · 그 발주 품목을 담아 연다 ( 입고 대기 탭 · 12-01 )
});
const emit = defineEmits(['close']);

const WH_KEY = 'mes.receipt.warehouse';   // 직전에 고른 창고 ( 이 브라우저만 )

const loading  = ref(true);
const saving   = ref(false);
const errorMsg = ref('');
const errors   = ref({});

const partners   = ref([]);
const warehouses = ref([]);
const lot        = reactive({ enabled: true, source: 'INTERNAL', rules: [] });
const canCreateItem = ref(false);   // 다른 품목 줄의 [+ 새 자재 등록] ( 품목관리 쓰기 권한 · 12-02 )
const today      = ref('');

let keySeq = 0;
const form = reactive({ partner_idx: '', occurred_at: '', lot_rule_idx: '', with_partner: false, remark: '', lines: [] });

const ruleOptions      = computed(() => lot.rules.map(r => ({ value: r.lot_rule_idx, label: r.lot_rule_name })));
const selectedRule     = computed(() => lot.rules.find(r => Number(r.lot_rule_idx) === Number(form.lot_rule_idx)) ?? lot.rules[0] ?? null);
const lotRuleMissing   = computed(() => lot.enabled && lot.source === 'INTERNAL' && !lot.rules.length);
// 공구 ( 12-01 ) — LOT · 검사 없음 · 모두 공구면 LOT 규칙이 없어도 입고
const isTool  = (l) => l.item_type === 'TOOL';
const allTool = computed(() => form.lines.length > 0 && form.lines.every(isTool));

const num = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const fmt = (v) => fmtNum(num(v));   // 빈 칸 · 글자는 0 ( 입력 칸용 ) — 모양은 공용 fmtNum
const lineError = (i, f) => errors.value[`lines.${i}.${f}`]?.[0] ?? '';

function defaultWarehouse() {
    let saved = null;
    try { saved = Number(localStorage.getItem(WH_KEY)); } catch (e) { saved = null; }
    return warehouses.value.some(w => w.warehouse_idx === saved) ? saved : (warehouses.value[0]?.warehouse_idx ?? '');
}
function rememberWarehouse(v) {
    try { localStorage.setItem(WH_KEY, String(v)); } catch (e) { /* 저장 못 해도 그만 */ }
}

const blankLine = (extra = {}) => ({
    _key: ++keySeq, item_idx: '', item_code: '', item_name: '', item_kind: '', item_type: '', spec_unit: '',
    purchase_order_line_idx: null, order_label: '', remaining: 0,
    parent_key: null, other_of: '',   // 다른 품목 줄 ( 12-02 ) : 딸린 발주 줄 · 그 발주 품목 글자
    qty: '', warehouse_idx: defaultWarehouse(), external_lot_no: '', heat_no: '', remark: '', insp_mode: '',
    ...extra,
});

// ---- 구매처 · 검사 미리 보기 ----
function onPartnerChange() {
    // 다른 구매처의 발주 줄은 빼고, 직접 추가 줄은 남긴다
    form.lines = form.lines.filter(l => !l.purchase_order_line_idx);
    picker.open = false;
    refreshModes();
}

async function refreshModes() {
    const ids = [...new Set(form.lines.map(l => Number(l.item_idx)).filter(Boolean))];
    if (!form.partner_idx || !ids.length) return;
    try {
        const { data } = await window.axios.get(route('purchase.receipt.inspModes'), { params: { partner_idx: form.partner_idx, item_idxs: ids } });
        form.lines.forEach(l => { l.insp_mode = data.modes?.[l.item_idx] ?? ''; });
    } catch (e) { /* 미리 보기일 뿐 — 저장 때 서버가 정한다 */ }
}

// 품목을 고르면( 고른 줄 — 서버 모드 ItemPicker ) 단위 · 소분류를 채운다
function onItemPicked(line, it) {
    if (!it) return;
    Object.assign(line, { item_code: it.item_code, item_name: it.item_name, item_kind: it.item_kind, item_type: it.item_type, spec_unit: it.spec_unit });
    if (isTool(line)) { line.external_lot_no = ''; line.heat_no = ''; }
    refreshModes();
}

// ---- 발주 불러오기 ----
const picker = reactive({ open: false, loading: false, lines: [], checked: [] });
const alreadyAdded = (pl) => form.lines.some(l => Number(l.purchase_order_line_idx) === Number(pl.purchase_order_line_idx));
const allPicked = computed(() => {
    const free = picker.lines.filter(pl => !alreadyAdded(pl));
    return free.length > 0 && free.every(pl => picker.checked.includes(pl.purchase_order_line_idx));
});
function pickAll(on) {
    picker.checked = on ? picker.lines.filter(pl => !alreadyAdded(pl)).map(pl => pl.purchase_order_line_idx) : [];
}

async function togglePicker() {
    if (picker.open) { picker.open = false; return; }
    picker.open = true; picker.loading = true; picker.checked = [];
    try {
        const { data } = await window.axios.get(route('purchase.receipt.poLines'), { params: { partner_idx: form.partner_idx } });
        picker.lines = data.lines ?? [];
    } catch (e) {
        picker.lines = [];
        errorMsg.value = '발주를 불러오지 못했습니다.';
    } finally {
        picker.loading = false;
    }
}

function addPicked() {
    picker.lines.filter(pl => picker.checked.includes(pl.purchase_order_line_idx)).forEach(pl => {
        form.lines.push(blankLine({
            item_idx: pl.item_idx, item_code: pl.item_code, item_name: pl.item_name, item_kind: pl.item_kind, item_type: pl.item_type, spec_unit: pl.spec_unit,
            purchase_order_line_idx: pl.purchase_order_line_idx, order_label: `${pl.order_no}-${pl.line_no}`,
            remaining: pl.remaining, qty: String(pl.remaining),
        }));
    });
    picker.open = false; picker.checked = [];
    refreshModes();
}

function addDirect() { form.lines.push(blankLine()); }
function removeLine(i) {
    const l = form.lines[i];
    if (l.parent_key) {
        const parent = parentOf(l);
        if (parent) parent.qty = String(num(parent.qty) + num(l.qty));   // 나눴던 수량을 발주 줄로 되돌린다
        form.lines.splice(i, 1);
    } else {
        form.lines = form.lines.filter(x => x !== l && x.parent_key !== l._key);   // 발주 줄을 빼면 딸린 다른 품목 줄도
    }
    errors.value = {};
}

// ---- 다른 품목 ( 12-02 · 발주 품목과 다른 것이 섞여 들어왔을 때 ) ----
const parentOf = (l) => form.lines.find(x => x._key === l.parent_key) ?? null;
// 같은 발주 줄로 받는 수량 합 ( 발주 줄 + 딸린 다른 품목 줄 ) — 남은 수량 초과 알림
const groupQty = (l) => form.lines.filter(x => x === l || x.parent_key === l._key).reduce((a, x) => a + num(x.qty), 0);
function addOther(parent) {
    const kids = form.lines.filter(x => x.parent_key === parent._key);
    const at   = form.lines.indexOf(kids.length ? kids[kids.length - 1] : parent) + 1;
    form.lines.splice(at, 0, blankLine({
        purchase_order_line_idx: parent.purchase_order_line_idx, order_label: parent.order_label, remaining: parent.remaining,
        parent_key: parent._key, other_of: `${parent.item_code} ${parent.item_name}`, warehouse_idx: parent.warehouse_idx,
    }));
}
// 수량 : 다른 품목 줄을 늘리면 그만큼 발주 줄을 줄인다 ( 0 아래로는 안 ) — 발주 줄은 그대로 고친다
function setQty(l, v) {
    if (l.parent_key) {
        const parent = parentOf(l);
        if (parent) parent.qty = String(Math.max(0, num(parent.qty) - (num(v) - num(l.qty))));
    }
    l.qty = v;
}

// ---- 불러오기 · 저장 ----
onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('purchase.receipt.formData'));
        partners.value   = data.partners ?? [];
        warehouses.value = data.warehouses ?? [];
        Object.assign(lot, data.lot ?? {});
        canCreateItem.value = data.can_create_item === true;
        form.occurred_at  = data.now;
        today.value       = (data.now ?? '').slice(0, 10);
        form.lot_rule_idx = lot.rules[0]?.lot_rule_idx ?? '';
        if (props.preset?.item_idx) {
            const line = blankLine({ item_idx: props.preset.item_idx });
            if (props.preset.warehouse_idx && warehouses.value.some(w => w.warehouse_idx === props.preset.warehouse_idx)) line.warehouse_idx = props.preset.warehouse_idx;
            form.lines.push(line);
            // 정해 온 품목 : 고르기 목록을 받아 두지 않으므로 그 품목 줄을 한 번 불러와 채운다
            const { data: found } = await window.axios.get(route('common.items.search'), { params: { ids: [props.preset.item_idx] } });
            onItemPicked(form.lines[0], found.rows?.[0]);
        }
        // 입고 대기 탭에서 고른 발주 품목 ( 12-01 )
        if (props.poPreset?.partner_idx) {
            form.partner_idx = props.poPreset.partner_idx;
            const { data: po } = await window.axios.get(route('purchase.receipt.poLines'), { params: { partner_idx: form.partner_idx } });
            picker.lines   = po.lines ?? [];
            picker.checked = picker.lines.filter(pl => (props.poPreset.line_idxs ?? []).includes(pl.purchase_order_line_idx)).map(pl => pl.purchase_order_line_idx);
            if (picker.checked.length) addPicked();
            else errorMsg.value = '고른 발주 품목을 찾지 못했습니다. ( 그 사이 입고됐거나 발주가 바뀌었습니다 )';
        }
    } catch (e) {
        errorMsg.value = '입고 정보를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

async function save() {
    saving.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const payload = {
            partner_idx:  form.partner_idx === '' ? null : Number(form.partner_idx),
            occurred_at:  form.occurred_at,
            lot_rule_idx: form.lot_rule_idx === '' ? null : Number(form.lot_rule_idx),
            with_partner: !!form.with_partner,
            remark:       form.remark || null,
            lines: form.lines.map(l => ({
                item_idx:                l.item_idx === '' ? null : Number(l.item_idx),
                qty:                     l.qty === '' ? null : l.qty,
                warehouse_idx:           l.warehouse_idx === '' ? null : Number(l.warehouse_idx),
                external_lot_no:         l.external_lot_no || null,
                heat_no:                 l.heat_no || null,
                purchase_order_line_idx: l.purchase_order_line_idx,
                remark:                  l.remark || null,
            })),
        };
        const { data } = await window.axios.post(route('purchase.receipt.save'), payload);
        props.onSaved?.(data.receipt, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors || {};
            const shown = /^(partner_idx|occurred_at|lot_rule_idx|lines(\.\d+\.\w+)?)$/;
            const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
        } else if (status === 403) {
            errorMsg.value = '입고 권한이 없습니다.';
        } else {
            errorMsg.value = '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
