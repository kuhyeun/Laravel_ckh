<!-- 절단 등록 ( 12-02 · 절단관리 [+ 절단 등록] ) — 모달 본체 · 서버 StockCutService
     ① 자를 LOT : 재고 있는 자재 LOT 목록에서 고른다 ( 검색 : LOT · 품번 · 품명 · Heat No · 규격 ) → 자를 수량
     ② 절단 결과 : 줄마다 품목 · 수량 · 절단 치수( 표기용 — 예: Φ10 × 1000 ) · 메모 — 여럿
        품목관리에 없는 품목은 [+ 새 자재 등록] ( 위 단추 · 품목 칸 검색 아래 — 품목관리 쓰기 권한 ) → 만든 자재가 결과 줄로 바로 들어간다
        남은 토막( 잔재 )도 결과 줄 하나 — 길이가 다르면 다른 규격 품목 ( 12-02 · 같은 품목 구분은 뺐다 )
     ③ 결과를 넣을 창고 ( 기본 = 원 LOT 창고 ) · 절단 일시 · 메모
     저장하면 결과 줄마다 새 LOT ( 그 품목 LOT 규칙 · 원 LOT 연결 ) — 라벨은 물품표 메뉴에서 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>
        <template v-else>
            <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>

            <!-- ① 자를 LOT -->
            <section>
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">① 자를 LOT <span class="text-red-500">*</span></span>
                    <span v-if="errors.stock_balance_idx" class="text-xs text-red-500">{{ errors.stock_balance_idx[0] }}</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="src" size="sm" variant="secondary" @click="src = null">다시 고르기</BaseButton>
                </div>

                <!-- 고른 LOT -->
                <div v-if="src" class="flex items-center gap-4 px-3 py-2.5 rounded border border-blue-200 bg-blue-50/40">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold text-gray-800 truncate">{{ src.item_code }} {{ src.item_name }} <span class="ml-1 text-xs font-normal text-gray-500">{{ src.item_spec || '' }}</span></p>
                        <p class="text-xs text-gray-500">LOT {{ src.lot_no }}{{ src.heat_no ? ` · Heat ${src.heat_no}` : '' }}{{ src.spec_value ? ` · 길이 ${fmtNum(src.spec_value)}` : '' }} · {{ src.warehouse_name }} · 재고 <b class="text-gray-700">{{ fmtNum(src.qty) }} {{ src.spec_unit }}</b></p>
                    </div>
                    <FormField label="자를 수량" required :error="errors.qty" class="w-36 shrink-0">
                        <BaseInput v-model="form.qty" type="number" min="0" class="w-full text-right" />
                    </FormField>
                </div>

                <!-- LOT 고르기 -->
                <div v-else class="border rounded">
                    <div class="flex items-center gap-2 px-2 py-1.5 border-b bg-gray-50">
                        <BaseInput v-model="lotQ" size="sm" class="w-72" placeholder="검색어를 입력하세요" @keyup.enter="loadLots" />
                        <BaseButton size="sm" variant="secondary" @click="loadLots">찾기</BaseButton>
                        <span class="text-xs text-gray-400">LOT · 품번 · 품명 · 규격 · Heat No ( 띄어 쓰면 모두 포함 ) · 재고 있는 자재 LOT 만</span>
                    </div>
                    <div class="max-h-56 overflow-auto">
                        <table class="w-full table-fixed text-xs">
                            <colgroup><col class="w-40"><col><col class="w-28"><col class="w-24"><col class="w-20"><col class="w-24"><col class="w-24"></colgroup>
                            <thead class="bg-white text-gray-500 sticky top-0">
                                <tr class="border-b"><th class="px-2 py-1.5 text-left">LOT</th><th class="px-2 py-1.5 text-left">품목</th><th class="px-2 py-1.5 text-left">규격</th>
                                    <th class="px-2 py-1.5 text-left">Heat No</th><th class="px-2 py-1.5 text-right">길이</th><th class="px-2 py-1.5 text-left">창고</th><th class="px-2 py-1.5 text-right">재고</th></tr>
                            </thead>
                            <tbody>
                                <tr v-if="lotLoading"><td colspan="7" class="px-2 py-4 text-center text-gray-400">불러오는 중…</td></tr>
                                <tr v-else-if="!lots.length"><td colspan="7" class="px-2 py-4 text-center text-gray-400">재고 있는 자재 LOT 이 없습니다.</td></tr>
                                <tr v-for="r in lots" v-else :key="r.stock_balance_idx" class="border-t cursor-pointer hover:bg-blue-50" @click="pickSrc(r)">
                                    <td class="px-2 py-1.5 truncate" :title="r.lot_no">{{ r.lot_no }}</td>
                                    <td class="px-2 py-1.5 truncate" :title="`${r.item_code} ${r.item_name}`">{{ r.item_code }} {{ r.item_name }}</td>
                                    <td class="px-2 py-1.5 truncate">{{ r.item_spec || '-' }}</td>
                                    <td class="px-2 py-1.5 truncate">{{ r.heat_no || '-' }}</td>
                                    <td class="px-2 py-1.5 text-right">{{ r.spec_value ? fmtNum(r.spec_value) : '-' }}</td>
                                    <td class="px-2 py-1.5 truncate">{{ r.warehouse_name }}</td>
                                    <td class="px-2 py-1.5 text-right font-semibold">{{ fmtNum(r.qty) }} {{ r.spec_unit }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ② 절단 결과 -->
            <section class="mt-4">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">② 절단 결과 <span class="text-red-500">*</span></span>
                    <!-- <span class="text-xs text-gray-400">품목마다 새 LOT 이 만들어집니다</span> -->
                    <span v-if="errors.outputs" class="text-xs text-red-500">{{ errors.outputs[0] }}</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canCreateItem" size="sm" variant="secondary" title="품목관리에 없는 자재를 여기서 바로 등록 — 만든 자재가 결과 줄로 들어갑니다" @click="createItem">+ 새 자재 등록</BaseButton>
                    <BaseButton size="sm" variant="secondary" @click="addOutput">+ 결과 추가</BaseButton>
                </div>
                <div class="border rounded overflow-x-auto">
                    <table class="w-full table-fixed min-w-[860px] text-xs">
                        <colgroup><col class="w-10"><col><col class="w-28"><col class="w-52"><col class="w-48"><col class="w-10"></colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr><th class="px-2 py-1.5">#</th><th class="px-2 py-1.5 text-left">품목 *</th><th class="px-2 py-1.5 text-right">수량 *</th>
                                <th class="px-2 py-1.5 text-left" title="표기용 — 계산에는 쓰지 않습니다">절단 치수 <SymbolCopy /></th><th class="px-2 py-1.5 text-left">메모</th><th></th></tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.outputs.length"><td colspan="6" class="px-2 py-4 text-center text-gray-400">[+ 결과 추가] 로 잘라서 나온 품목을 넣으세요.</td></tr>
                            <tr v-for="(o, i) in form.outputs" :key="o._key" class="border-t align-top">
                                <td class="px-2 py-2.5 text-center text-gray-400">{{ i + 1 }}</td>
                                <td class="px-1.5 py-1">
                                    <ItemPicker v-model="o.item_idx" :remote="MATERIAL_ONLY" :can-create="canCreateItem" placeholder="절단해서 나온 품목" @select="row => onPicked(o, row)" />
                                    <p v-if="lineErr(i, 'item_idx')" class="text-[11px] text-red-500">{{ lineErr(i, 'item_idx') }}</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <div class="flex items-center gap-1">
                                        <BaseInput v-model="o.qty" type="number" min="0" class="w-full text-right" />
                                        <span class="shrink-0 text-gray-400">{{ o.spec_unit }}</span>
                                    </div>
                                    <p v-if="lineErr(i, 'qty')" class="text-[11px] text-red-500">{{ lineErr(i, 'qty') }}</p>
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="o.cut_spec" class="w-full" maxlength="100" />
                                    <p v-if="lineErr(i, 'cut_spec')" class="text-[11px] text-red-500">{{ lineErr(i, 'cut_spec') }}</p>
                                </td>
                                <td class="px-1.5 py-1"><BaseInput v-model="o.remark" class="w-full" maxlength="200" /></td>
                                <td class="px-1 py-2 text-center"><button type="button" class="px-1.5 py-0.5 text-gray-400 hover:text-red-500" title="빼기" @click="form.outputs.splice(i, 1)">✕</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-1 text-xs text-gray-400">절단 치수는 기록 · 표시용입니다 ( 재고 계산에는 쓰지 않습니다 ). {{ canCreateItem ? '품목관리에 없는 품목은 [+ 새 자재 등록] 으로 바로 만드세요. 남은 토막도 결과 줄로 넣습니다.' : '남은 토막도 결과 줄로 넣습니다. 품목관리에 없는 품목은 품목관리 쓰기 권한이 있어야 등록할 수 있습니다.' }}</p>
            </section>

            <!-- ③ 창고 · 일시 · 메모 -->
            <div class="mt-4 grid grid-cols-3 gap-x-4 gap-y-3">
                <FormField label="결과를 넣을 창고" :error="errors.warehouse_idx">
                    <WarehouseSelect v-model="form.warehouse_idx" :options="warehouses" class="w-full" />
                </FormField>
                <FormField label="절단 일시" required :error="errors.occurred_at">
                    <BaseDatePicker v-model="form.occurred_at" mode="datetime" class="w-full" />
                </FormField>
                <FormField label="메모" :error="errors.remark">
                    <BaseInput v-model="form.remark" class="w-full" maxlength="2000" />
                </FormField>
            </div>
        </template>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving || loading || !src || !form.outputs.length" @click="save">{{ saving ? '저장 중…' : '절단 등록' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import SymbolCopy from '@core/Components/Common/SymbolCopy.vue';
import { fmtNum } from '@core/Utils/format';
import QuickMaterialForm from '@core/Components/Config/QuickMaterialForm.vue';
import { useModalStore } from '@core/Stores/modalStore';

const modalStore = useModalStore();

const MATERIAL_ONLY = { types: ['MATERIAL'] };   // 결과 품목 = 자재 ( 서버에서 30개씩 )

const props = defineProps({
    onSaved: { type: Function, default: null },   // ( { txn_no, stock_txn_idx, lot_idxs }, 경고 )
});
const emit = defineEmits(['close']);

const loading  = ref(true);
const saving   = ref(false);
const errorMsg = ref('');
const errors   = ref({});
const warehouses    = ref([]);
const canCreateItem = ref(false);

// ① 자를 LOT
const lotQ       = ref('');
const lots       = ref([]);
const lotLoading = ref(false);
const src        = ref(null);
async function loadLots() {
    lotLoading.value = true;
    try {
        const { data } = await window.axios.get(route('stock.cut.lots'), { params: { keyword: lotQ.value.trim() || undefined } });
        lots.value = data.rows ?? [];
    } catch (e) {
        lots.value = [];
        errorMsg.value = '자를 LOT 을 불러오지 못했습니다.';
    } finally {
        lotLoading.value = false;
    }
}
function pickSrc(r) {
    src.value = r;
    form.qty = String(Math.min(1, r.qty) || r.qty);   // 보통 한 본 — 재고가 1 보다 적으면 그만큼
    form.warehouse_idx = r.warehouse_idx;
    delete errors.value.stock_balance_idx;
}

// ② 절단 결과
let keySeq = 0;
const blank = (extra = {}) => ({ _key: ++keySeq, item_idx: '', spec_unit: '', qty: '', cut_spec: '', remark: '', ...extra });
const form = reactive({ qty: '', warehouse_idx: '', occurred_at: '', remark: '', outputs: [blank()] });
const addOutput = () => form.outputs.push(blank());
// 품목관리에 없는 자재 → 작은 등록 창( QuickMaterialForm ) → 만든 자재로 결과 줄 ( 빈 줄이 있으면 거기에 )
function createItem() {
    modalStore.open(QuickMaterialForm, {
        initial: {},
        modalTitle: '새 자재 등록',
        onDone: (item) => {
            const empty = form.outputs.find(o => o.item_idx === '' || o.item_idx === null);
            if (empty) Object.assign(empty, { item_idx: item.item_idx, spec_unit: item.spec_unit ?? '' });
            else form.outputs.push(blank({ item_idx: item.item_idx, spec_unit: item.spec_unit ?? '' }));
        },
    }, { size: 'md', closeOnClickOutside: false });
}
const onPicked = (o, row) => { if (row) o.spec_unit = row.spec_unit ?? ''; };
const lineErr = (i, f) => errors.value[`outputs.${i}.${f}`]?.[0] ?? '';

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('stock.cut.formData'));
        warehouses.value    = data.warehouses ?? [];
        canCreateItem.value = data.can_create_item === true;
        form.occurred_at    = data.now;
        if (data.lot_enabled === false) errorMsg.value = 'LOT 기능이 꺼져 있어 절단을 등록할 수 없습니다. ( 시스템설정 )';
    } catch (e) {
        errorMsg.value = '절단 정보를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
    loadLots();
});

async function save() {
    saving.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const payload = {
            stock_balance_idx: src.value?.stock_balance_idx ?? null,
            qty:               form.qty === '' ? null : form.qty,
            occurred_at:       form.occurred_at,
            warehouse_idx:     form.warehouse_idx === '' ? null : Number(form.warehouse_idx),
            remark:            form.remark || null,
            outputs: form.outputs.map(o => ({
                item_idx: o.item_idx === '' ? null : Number(o.item_idx),
                qty:      o.qty === '' ? null : o.qty,
                cut_spec: o.cut_spec || null,
                remark:   o.remark || null,
            })),
        };
        const { data } = await window.axios.post(route('stock.cut.save'), payload);
        props.onSaved?.(data, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors || {};
            const shown = /^(stock_balance_idx|qty|occurred_at|warehouse_idx|remark|outputs(\.\d+\.\w+)?)$/;
            const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
        } else if (status === 403) {
            errorMsg.value = '절단 등록 권한이 없습니다.';
        } else {
            errorMsg.value = '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
