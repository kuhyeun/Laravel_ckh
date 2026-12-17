<!-- 작업지시 하나의 자재 반납 패널 — docs/screens/50-생산.md §15-1
     - 반납 = 출고한 그대로( 같은 LOT · 같은 규격 )를 창고로. 품목 줄이 완료 · 취소여도 된다
     - LOT 마다 출고 · 사용 · 보유 · 반납 · 반납 가능 → 처리( 그대로 반납 — 잔재 재입고 · 폐기는 자리만 ) · 수량 · 창고 → [반납]
     - 아래 : 반납 이력 — 체크 → [반납 취소] ( 그 LOT · 창고에 재고가 남아 있을 때 )
     - 잔재 입고 ( 11-12 · 12-14 부터 머리줄 [잔재 입고] 창 — MaterialLeftoverModal ) : 쓰고 남은 토막을 다른 품목( 규격이 다른 자재 )으로 창고에 — 원 자재( 출고 LOT ) · 잔재 품목( 검색 · 새 자재 등록 ) · 수량 · 창고 → [잔재 입고]
       원 자재 수량은 그대로( 통째로 소모 ) · 잔재 수량은 사람이 넣는다( 견주지 않음 ) · 새 LOT 가 원 LOT 의 잔재로 이어진다( LOT 추적 ) · 이력 체크 → [잔재 입고 취소]
     - [남은 수량 계산] ( 11-18 ) : 지금까지의 실적 × 개당 소요로 쓴 수량을 어림해, 남은 수량을 반납 수량 칸에 넣는다 ( 제안값 — 고칠 수 있다 · 누를 때 실적을 다시 읽는다 )
       늦게 낸 LOT 부터 담는다 · 대체 자재는 주 자재 기준으로 합쳐 본다 · BOM 외 자재는 계산하지 않는다 · 아래에 계산 근거를 보여 준다
     - MaterialIssuePanel 의 [반납] 탭. routes : { returnPlan, returnSave, returnCancel, leftoverSave, leftoverCancel, editDate }
     - 반납 · 잔재 입고 이력의 일시 옆 [수정] ( 11-25 · routes.editDate · 칸에서 그 자리에서 — InlineDateEdit ) : 그 전표의 일시만 — 같은 전표의 다른 줄도 같이 · 잔재 LOT 의 입고일도 같이
     - 단추 배치 ( 11-24 ) : 영역마다 보조 단추( 계산 · + 잔재 ) → 목록 → 실행 단추( 반납 · 잔재 입고 · 취소 — 목록 아래 오른쪽 ) · 잔재 줄이 없으면 [잔재 입고] 숨김
       12-14 ( 출고 탭과 같게 ) : [반납] 은 목록 밑 파란 바 ( 스크롤 밖 · 「이번 반납 n 건」 · [반납 ( n )] ) · [반납 취소 ( n )] · [잔재 입고 취소 ( n )] 는 이력 제목줄 오른쪽 · 반납 이력은 제목줄을 눌러 접기 -->
<template>
    <div class="flex flex-col min-h-0">
        <div class="px-3 py-2 bg-gray-50/70 shrink-0 flex items-center gap-3 flex-wrap">
            <span class="text-xs text-gray-500">쓰고 남은 자재를 그대로 창고로 돌려놓습니다.</span>
            <div class="flex-1"></div>
            <BaseButton v-if="canWrite" variant="secondary" :disabled="saving || loading || !lots.length" title="쓰고 남은 토막을 다른 품목( 규격이 다른 자재 )으로 창고에 넣습니다. 원 자재 수량은 그대로입니다." @click="openLeft">잔재 입고</BaseButton>
            <BaseButton v-if="canWrite" variant="secondary" :disabled="saving || loading || !lots.length" title="지금까지의 실적 수량 × 제품당 소요로 쓴 자재를 계산해, 남은 수량을 반납 수량 칸에 넣습니다. 넣은 뒤 고칠 수 있습니다." @click="fillSuggest">남은 수량 계산</BaseButton>
        </div>

        <div class="flex-1 min-h-0 overflow-auto px-3 py-2">
            <p v-if="loading" class="py-6 text-center text-sm text-gray-400">불러오는 중…</p>
            <p v-else-if="!lots.length" class="py-6 text-center text-sm text-gray-400">이 지시가 출고한 자재가 없습니다.</p>
            <LineTable v-else :columns="lotColumns" min-width="min-w-[1024px]">
                <tr v-for="l in lots" :key="l.key" class="align-middle">
                    <td class="truncate px-2 py-1.5" :title="[itemLabel(l), l.item_material, l.item_spec].filter(Boolean).join(' · ')"><ItemName :item="l" />
                        <span v-if="l.item_material || l.item_spec" class="block truncate text-[11px] text-gray-500">{{ [l.item_material, l.item_spec].filter(Boolean).join(' · ') }}</span>
                    </td>
                    <td class="truncate px-2 py-1.5" :title="l.lot_no">{{ l.lot_no || '( LOT 미사용 )' }}</td>
                    <td class="text-right px-2 py-1.5">{{ fmtNum(l.issued) }}</td>
                    <td class="text-right text-gray-500 px-2 py-1.5">{{ fmtNum(l.consumed) }}</td>
                    <td class="text-right text-gray-500 px-2 py-1.5">{{ fmtNum(l.held) }}</td>
                    <td class="text-right text-gray-500 px-2 py-1.5">{{ fmtNum(l.returned) }}</td>
                    <td class="text-right font-semibold px-2 py-1.5" :class="l.returnable > 0 ? 'text-blue-700' : 'text-gray-400'">{{ fmtNum(l.returnable) }}</td>
                    <td class="px-1.5 py-1">
                        <BaseSelect v-model="l.mode" :options="MODES" size="md" class="w-full" :disabled="!canWrite || l.returnable <= 0" />
                    </td>
                    <td class="px-1.5 py-1">
                        <BaseInput v-model="l.fill" type="number" min="0" size="md" class="w-full text-right"
                            :class="over(l) ? '!border-red-400 !text-red-600' : ''" :disabled="!canWrite || l.returnable <= 0" />
                    </td>
                    <td class="px-1.5 py-1">
                        <WarehouseSelect v-model="l.warehouse_idx" :options="warehouses" size="md" class="w-full" :disabled="!canWrite || l.returnable <= 0" />
                    </td>
                </tr>
            </LineTable>

            <!-- 계산 근거 ( [남은 수량 계산] 을 누른 뒤 ) -->
            <div v-if="calcShown && calcNotes.length" class="mt-2 px-3 py-2 rounded border border-blue-100 bg-blue-50/50 text-xs text-gray-700 space-y-0.5">
                <p class="font-semibold text-blue-800">계산 근거 <span class="font-normal text-gray-500">— 실적 수량 × 제품당 소요로 본 값입니다. 실제로 쓴 양과 다르면 수량을 고쳐서 반납하세요.</span></p>
                <p v-for="n in calcNotes" :key="n.item_idx">
                    <b>{{ itemLabel(n) }}</b>
                    <template v-if="n.calc"> : {{ n.calc.op || '공정' }} 실적 {{ fmtNum(n.calc.done) }} → 쓴 수량 {{ fmtNum(n.calc.used) }} · 출고 {{ fmtNum(n.calc.net) }} → 남음 <b :class="n.suggest > 0 ? 'text-blue-700' : ''">{{ fmtNum(n.suggest) }}</b>
                        <span v-if="n.calc.substitute" class="text-gray-500"> ( 대체 자재 — 주 자재와 합쳐 계산 )</span>
                        <span v-if="n.calc.approx" class="text-amber-700"> ⚠ 계산식을 쓰는 자재라 제품당 소요로만 어림했습니다</span>
                    </template>
                    <template v-else> : BOM 에 없는 자재라 계산하지 않았습니다 ( 직접 넣으세요 )</template>
                </p>
            </div>

            <!-- 잔재 입고 이력 ( 다른 품목으로 · 11-12 ) — 12-14 : 입력은 머리줄 [잔재 입고] 창( MaterialLeftoverModal ) -->
            <div v-if="!loading && leftovers.length" class="mt-4">
                <div v-if="leftovers.length">
                    <div class="flex items-center gap-2 mb-1">
                        <span class="text-xs font-semibold text-gray-500">잔재 입고 이력 <span class="font-normal text-gray-400">{{ leftovers.length }}건</span></span>
                        <span v-if="canCancel" class="text-xs text-gray-400">· 취소할 줄을 체크하세요</span>
                        <div class="flex-1"></div>
                        <BaseButton v-if="canCancel" size="sm" variant="danger" :disabled="!leftChecked.length || saving" @click="cancelLeft">잔재 입고 취소{{ leftChecked.length ? ` ( ${leftChecked.length} )` : '' }}</BaseButton>
                    </div>
                    <table class="line-table-cols w-full min-w-[1072px] table-fixed text-xs">
                        <colgroup><col class="w-8"><col class="w-32"><col class="w-48"><col><col class="w-56"><col class="w-56"><col class="w-28"><col class="w-24"><col class="w-14"><col class="w-24"></colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5"></th><th class="text-left px-2 py-1.5">전표</th><th class="text-left px-2 py-1.5">입고일시</th>
                                <th class="text-left px-2 py-1.5">잔재 품목</th><th class="text-left px-2 py-1.5">잔재 LOT</th><th class="text-left px-2 py-1.5">원 자재</th>
                                <th class="text-left px-2 py-1.5">창고</th><th class="text-right px-2 py-1.5">수량</th><th class="text-center px-2 py-1.5">상태</th><th class="text-left px-2 py-1.5">등록자</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="h in leftovers" :key="h.stock_txn_line_idx" class="border-t border-gray-100" :class="h.status === 'CANCELED' ? 'text-gray-400 line-through' : ''">
                                <td class="text-center px-2 py-1.5"><input v-if="canCancel && h.status === 'DONE'" type="checkbox" class="row-check" :value="h.stock_txn_line_idx" v-model="leftChecked" /></td>
                                <td class="px-2 py-1.5">{{ h.txn_no }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap">
                                    <InlineDateEdit :value="h.occurred_at.replace('T', ' ')" mode="datetime" field="occurred_at" label="입고일시"
                                                    :url="dateUrl" :payload="{ stock_txn_idx: h.stock_txn_idx, work_order_idx: woIdx }"
                                                    :warning="dateWarning(h, 'leftover')" :can-edit="canEditDate && h.status === 'DONE'" @saved="onDateSaved" />
                                </td>
                                <td class="truncate px-2 py-1.5" :title="`${itemLabel(h)} ${h.item_spec ?? ''}`">{{ itemLabel(h) }}<span v-if="h.item_spec" class="text-gray-400"> · {{ h.item_spec }}</span></td>
                                <td class="truncate px-2 py-1.5" :title="h.lot_no">{{ h.lot_no }}</td>
                                <td class="truncate px-2 py-1.5 text-gray-500" :title="h.source">{{ (h.source ?? '').replace('원 자재 ', '') }}</td>
                                <td class="truncate px-2 py-1.5" :title="h.warehouse_name">{{ h.warehouse_name }}</td>
                                <td class="text-right px-2 py-1.5">{{ fmtQty(h.qty, h.spec_unit) }}</td>
                                <td class="text-center px-2 py-1.5"><span v-if="h.status === 'CANCELED'" class="inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline">취소</span><template v-else>입고</template></td>
                                <td class="px-2 py-1.5">{{ h.user_name }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- 반납 실행 : 목록 아래 파란 바 ( 12-14 · 출고 탭과 같게 — 스크롤 밖이라 늘 보인다 ) -->
        <div v-if="canWrite && !loading && lots.length" class="shrink-0 flex items-center justify-end gap-2 px-3 py-2.5 border-t-2 border-blue-200 bg-blue-50">
            <span class="mr-auto text-sm" :class="fillTotal ? 'text-blue-800 font-semibold' : 'text-gray-500'">
                {{ fillTotal ? `이번 반납 ${fillCount} 건` : '위 [수량] 칸에 반납할 수량을 넣거나 [남은 수량 계산] 을 누르세요' }}
                <span v-if="lots.some(over)" class="ml-1 text-xs font-normal text-red-500">· 반납 가능보다 많은 칸이 있습니다</span>
            </span>
            <label class="text-xs text-black font-medium">반납일시</label>
            <BaseDatePicker v-model="form.occurred_at" mode="datetime" size="md" class="w-44" />
            <BaseInput v-model="form.remark" size="md" class="w-48" placeholder="반납 사유( 메모 )" maxlength="200" />
            <BaseButton variant="primary" class="min-w-[6rem]" :disabled="saving || loading || !fillTotal" @click="save">{{ fillTotal ? `반납 ( ${fillCount} )` : '반납' }}</BaseButton>
        </div>

        <!-- 반납 이력 ( 12-14 : 제목줄을 눌러 접기 · [반납 취소] 는 제목줄 오른쪽 ) -->
        <div class="shrink-0 mt-3 border-t border-gray-200 max-h-72 flex flex-col">
            <div class="flex items-center gap-2 px-3 py-1.5 bg-gray-50/70 cursor-pointer select-none" @click="historyOpen = !historyOpen">
                <span class="text-gray-400 text-xs w-3">{{ historyOpen ? '▾' : '▸' }}</span>
                <span class="text-sm font-semibold text-gray-600">반납 이력 <span class="text-xs text-gray-400">{{ history.length }}건</span></span>
                <span v-if="canCancel && historyOpen && history.length" class="text-xs text-gray-400">· 취소할 줄을 체크하세요</span>
                <div class="flex-1"></div>
                <BaseButton v-if="canCancel && history.length" size="sm" variant="danger" :disabled="!checked.length || saving" @click.stop="cancelChecked">
                    반납 취소{{ checked.length ? ` ( ${checked.length} )` : '' }}
                </BaseButton>
            </div>
            <div v-show="historyOpen" class="overflow-auto">
                <table class="line-table-cols w-full min-w-[1240px] table-fixed text-xs">
                    <colgroup>
                        <col class="w-8"><col class="w-32"><col class="w-48">
                        <col><col class="w-24"><col class="w-32"><col class="w-32"><col class="w-28">
                        <col class="w-28"><col class="w-14"><col class="w-24">
                    </colgroup>
                    <thead class="bg-gray-50 text-gray-500 sticky top-0">
                        <tr>
                            <th class="px-2 py-1.5"></th><th class="text-left px-2 py-1.5">전표</th><th class="text-left px-2 py-1.5">반납일시</th>
                            <th class="text-left px-2 py-1.5">자재</th><th class="text-left px-2 py-1.5">재질</th><th class="text-left px-2 py-1.5">규격</th><th class="text-left px-2 py-1.5">LOT</th><th class="text-left px-2 py-1.5">창고</th>
                            <th class="text-right px-2 py-1.5">수량</th><th class="text-center px-2 py-1.5">상태</th><th class="text-left px-2 py-1.5">등록자</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!history.length"><td colspan="11" class="px-2 py-2 text-center text-gray-400">반납 이력이 없습니다.</td></tr>
                        <tr v-for="h in history" :key="h.stock_txn_line_idx" class="border-t border-gray-100" :class="h.status === 'CANCELED' ? 'text-gray-400 line-through' : ''">
                            <td class="text-center px-2 py-1.5"><input v-if="canCancel && h.status === 'DONE'" type="checkbox" class="row-check" :value="h.stock_txn_line_idx" v-model="checked" /></td>
                            <td class="px-2 py-1.5">{{ h.txn_no }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap">
                                <InlineDateEdit :value="h.occurred_at.replace('T', ' ')" mode="datetime" field="occurred_at" label="반납일시"
                                                :url="dateUrl" :payload="{ stock_txn_idx: h.stock_txn_idx, work_order_idx: woIdx }"
                                                :warning="dateWarning(h, 'return')" :can-edit="canEditDate && h.status === 'DONE'" @saved="onDateSaved" />
                            </td>
                            <td class="truncate px-2 py-1.5" :title="itemLabel(h)">{{ itemLabel(h) }}</td>
                            <td class="truncate px-2 py-1.5" :title="h.item_material">{{ h.item_material }}</td>
                            <td class="truncate px-2 py-1.5" :title="h.item_spec">{{ h.item_spec }}</td>
                            <td class="truncate px-2 py-1.5" :title="h.lot_no">{{ h.lot_no }}</td>
                            <td class="truncate px-2 py-1.5" :title="h.warehouse_name">{{ h.warehouse_name }}</td>
                            <td class="text-right px-2 py-1.5">{{ fmtQty(h.qty, h.spec_unit) }}</td>
                            <td class="text-center px-2 py-1.5"><span v-if="h.status === 'CANCELED'" class="inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline">취소</span><template v-else>반납</template></td>
                            <td class="px-2 py-1.5">{{ h.user_name }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { showAlert } from '@core/Utils/message';
import { failMsg } from '@core/Composables/useFlash';
import { fmtNum, fmtQty, itemLabel } from '@core/Utils/format';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import MaterialLeftoverModal from '@core/Components/Production/MaterialLeftoverModal.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useLatest } from '@core/Composables/useLatest';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import { stockTxnDateWarning } from '@core/Components/Stock/stockTxnDateEdit';
import LineTable from '@core/Components/Common/LineTable.vue';
import ItemName from '@core/Components/Common/ItemName.vue';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    woIdx:     { type: Number, required: true },
    canWrite:  { type: Boolean, default: false },
    canCancel: { type: Boolean, default: false },
    routes:    { type: Object, required: true },   // { returnPlan, returnSave, returnCancel, leftoverSave, leftoverCancel }
});
const emit = defineEmits(['changed', 'flash']);

// 반납 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const lotColumns = [
    { key: 'item',       label: '자재',      align: 'left' },
    { key: 'lot',        label: 'LOT',       width: 'w-40', align: 'left' },
    { key: 'issued',     label: '출고',      width: 'w-20', align: 'right' },
    { key: 'used',       label: '사용',      width: 'w-20', align: 'right' },
    { key: 'held',       label: '보유',      width: 'w-20', align: 'right' },
    { key: 'returned',   label: '반납',      width: 'w-20', align: 'right' },
    { key: 'returnable', label: '반납 가능', width: 'w-20', align: 'right' },
    { key: 'mode',       label: '처리',      width: 'w-32', align: 'left' },
    { key: 'qty',        label: '수량',      width: 'w-28', align: 'right' },
    { key: 'warehouse',  label: '창고',      width: 'w-36', align: 'left' },
];

// 처리 : 그대로 반납 — 잔재( 다른 품목으로 )는 아래 [잔재 입고] · 폐기는 재고-수불 §8 ( 자리만 )
const MODES = [
    { value: 'RETURN',   label: '반납' },
    // { value: 'SCRAP',    label: '폐기 ( 준비 중 )', disabled: true },
];

const lots       = ref([]);
const history    = ref([]);
const warehouses = ref([]);
const checked    = ref([]);
const loading    = ref(false);
const saving     = ref(false);
const errorText  = ref('');
toastErrors(errorText);   // 오류 문구는 Toast ( 12-11 )
const form       = reactive({ occurred_at: '', remark: '' });

const num  = (v) => { const n = Number(v); return Number.isFinite(n) && n > 0 ? n : 0; };
const over = (l) => num(l.fill) > l.returnable + 1e-9;
const fillTotal = computed(() => lots.value.reduce((s, l) => s + num(l.fill), 0));
const fillCount = computed(() => lots.value.filter(l => num(l.fill) > 0).length);   // 이번 반납 줄( LOT ) 수 ( 12-14 · 반납 바 · 단추 )
const historyOpen = ref(true);   // 반납 이력 펼침 ( 12-14 )

// ---- 남은 수량 계산 ( 11-18 ) — 서버가 낸 제안값( suggest )을 반납 수량 칸에 · 근거는 품목마다 한 줄 ----
const calcShown = ref(false);
const calcNotes = computed(() => {
    const by = new Map();
    lots.value.forEach(l => {
        const n = by.get(l.item_idx) ?? { item_idx: l.item_idx, item_code: l.item_code, item_name: l.item_name, calc: l.calc, suggest: 0 };
        n.suggest += Number(l.suggest) || 0;
        by.set(l.item_idx, n);
    });
    return [...by.values()];
});
async function fillSuggest() {
    await load();   // 실적이 그 사이 달라졌을 수 있다
    if (loadedWo.value !== props.woIdx) return;
    lots.value.forEach(l => { l.fill = Number(l.suggest) > 0 ? String(l.suggest) : ''; });
    calcShown.value = true;
    if (!lots.value.some(l => Number(l.suggest) > 0)) emit('flash', '계산해 보니 남은 자재가 없습니다. ( 아래 계산 근거 )', false);
}

// ---- 잔재 입고 ( 다른 품목으로 · 11-12 ) ----
//   12-14 : 입력은 머리줄 [잔재 입고] 창( MaterialLeftoverModal ) — 창의 [잔재 입고] 가 saveLeft 를 부른다
const modalStore    = useModalStore();
const leftovers     = ref([]);
const leftChecked   = ref([]);
const canCreateItem = ref(false);
function openLeft() {
    if (loading.value || loadedWo.value !== props.woIdx) return;
    modalStore.open(MaterialLeftoverModal, {
        modalTitle: '잔재 입고', lots: lots.value, warehouses: warehouses.value, canCreateItem: canCreateItem.value, now: form.occurred_at,
        onSave: saveLeft,
    }, { size: 'lg', closeOnClickOutside: false });
}
// 창의 [잔재 입고] — 성공하면 '' · 실패하면 오류 문구 ( 창이 Toast 로 보이고 열린 채 )
async function saveLeft({ occurred_at, remark, lines }) {
    const woIdx = props.woIdx;
    if (loadedWo.value !== woIdx) return '작업지시가 바뀌었습니다. 다시 열어 주세요.';
    saving.value = true;
    try {
        const { data } = await window.axios.post(route(props.routes.leftoverSave), { work_order_idx: woIdx, occurred_at, remark, lines });
        const base = `${data.txn_no} 잔재 ${lines.length}건을 입고했습니다.`;
        emit('flash', data.warnings?.length ? `${base} ⚠ ${data.warnings.join(' / ')}` : base, false);
        await load();
        emit('changed');
        return '';
    } catch (e) {
        return failMsg(e);
    } finally {
        saving.value = false;
    }
}
async function cancelLeft() {
    const target = leftovers.value.filter(x => leftChecked.value.includes(x.stock_txn_line_idx));
    if (!target.length) return;
    const r = await showAlert('잔재 입고 취소', `${target.length}건( ${target.slice(0, 3).map(x => x.lot_no || x.item_code).join(', ')}${target.length > 3 ? ' …' : ''} )의 잔재 입고를 취소합니다.\n창고 재고에서 빠집니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route(props.routes.leftoverCancel), {
            work_order_idx: props.woIdx, stock_txn_line_idxs: target.map(x => x.stock_txn_line_idx),
        });
        emit('flash', `${data.canceled}건의 잔재 입고를 취소했습니다.`, false);
        await load();
        emit('changed');
    } catch (e) {
        emit('flash', failMsg(e), true);
    } finally {
        saving.value = false;
    }
}

// 반납 · 잔재 입고 일시 수정 ( 11-25 · 이력 표의 일시 칸에서 그 자리에서 — InlineDateEdit ) — 전표 단위 ( 같은 전표의 다른 줄도 같이 옮겨진다 )
const canEditDate = computed(() => props.canWrite && !!props.routes.editDate && route().has(props.routes.editDate));
const dateUrl     = computed(() => canEditDate.value ? route(props.routes.editDate) : '');
function dateWarning(h, kind) {
    const left = kind === 'leftover';
    return stockTxnDateWarning({
        row: h, rows: left ? leftovers.value : history.value,
        note: left ? '이 잔재 입고로 만든 LOT 의 입고일( 선입선출 기준 )도 함께 바뀝니다.' : '',
    });
}
async function onDateSaved() { await load(); emit('changed'); }

const latest   = useLatest();   // 지시를 빠르게 바꿀 때 앞 지시의 늦은 응답이 반납 목록을 덮지 않게
const loadedWo = ref(null);     // 지금 목록이 어느 지시 것인지 — 고른 지시와 같을 때만 반납
async function load() {
    const isLatest = latest.begin();
    loading.value = true;
    errorText.value = '';
    loadedWo.value = null;
    try {
        const { data } = await window.axios.get(route(props.routes.returnPlan, props.woIdx));
        if (!isLatest()) return;
        loadedWo.value = props.woIdx;
        warehouses.value = data.warehouses ?? [];
        const firstWh = warehouses.value[0]?.warehouse_idx ?? '';
        lots.value = (data.lots ?? []).map(l => reactive({ ...l, mode: 'RETURN', fill: '', warehouse_idx: l.warehouse_idx ?? firstWh }));
        history.value = data.history ?? [];
        leftovers.value = data.leftovers ?? [];
        leftChecked.value = [];
        canCreateItem.value = data.can_create_item === true;
        checked.value = [];
        form.occurred_at = data.now;
    } catch (e) {
        if (isLatest()) errorText.value = failMsg(e);
    } finally {
        if (isLatest()) loading.value = false;
    }
}

async function save() {
    const lines = lots.value.filter(l => num(l.fill) > 0).map(l => ({
        item_idx: l.item_idx, lot_idx: l.lot_idx, qty: String(l.fill), warehouse_idx: l.warehouse_idx === '' ? null : Number(l.warehouse_idx), mode: l.mode,
    }));
    if (!lines.length || loading.value || loadedWo.value !== props.woIdx) return;
    if (lots.value.some(over)) {
        errorText.value = '반납 가능 수량보다 많이 반납할 수 없습니다. ( 빨간 칸 )';
        return;
    }
    saving.value = true;
    errorText.value = '';
    try {
        const { data } = await window.axios.post(route(props.routes.returnSave), {
            work_order_idx: props.woIdx, occurred_at: form.occurred_at, remark: form.remark || null, lines,
        });
        const base = `${data.txn_no} 반납했습니다.`;
        emit('flash', data.warnings?.length ? `${base} ⚠ ${data.warnings.join(' / ')}` : base, false);
        form.remark = '';
        await load();
        emit('changed');
    } catch (e) {
        errorText.value = failMsg(e);
    } finally {
        saving.value = false;
    }
}

async function cancelChecked() {
    const target = history.value.filter(x => checked.value.includes(x.stock_txn_line_idx));
    if (!target.length) return;
    const names = target.slice(0, 3).map(x => `${x.item_code} ${x.lot_no ?? ''}`).join(', ') + (target.length > 3 ? ` 외 ${target.length - 3}건` : '');
    const r = await showAlert('반납 취소', `${target.length}건( ${names} )의 반납을 취소합니다.\n창고 재고에서 빠지고 이 지시가 다시 들고 있는 것으로 돌아갑니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route(props.routes.returnCancel), {
            work_order_idx: props.woIdx, stock_txn_line_idxs: target.map(x => x.stock_txn_line_idx),
        });
        emit('flash', `${data.canceled}건의 반납을 취소했습니다.`, false);
        await load();
        emit('changed');
    } catch (e) {
        emit('flash', failMsg(e), true);
    } finally {
        saving.value = false;
    }
}

watch(() => props.woIdx, () => { form.remark = ''; calcShown.value = false; load(); }, { immediate: true });

defineExpose({ reload: load });
</script>
