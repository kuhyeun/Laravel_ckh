<!-- 입고 상세 ( PUR-03 ) — 수정 없음. 줄마다 상태 · [검사]( 같은 검사완료 창 — C안 ) · 선택 품목 취소
     - 검사대기 줄 취소 : 그냥 취소 ( 재고에 없음 ) / 입고완료 줄 취소 : 역분개 + 발주 입고 수량 되돌림
       그 LOT 가 이미 출고 · 이동됐으면 서버가 막는다 ( 하나라도 막히면 전부 되돌림 )
     - LOT 번호는 취소해도 남는다 ( 번호 재사용 없음 )
     - [라벨 발행] : 체크 없이 이 입고의 LOT 품목( 취소 제외 )을 모두 라벨 발행 창으로 — 거기서 고르고 장수를 넣는다 ( 12-21 · 체크를 두 번 하던 것 )
       자재식별표 ( 바코드 = LOT 번호 · feature.barcode · 발행 권한 ) · 여기 체크는 품목 취소에만
     - 줄 취소 → 그 LOT 의 라벨도 폐기( 사유 '입고 취소' ) — 폐기한 장수를 알리고 붙어 있는 라벨을 떼게 한다
     - 입고일시 [수정] ( 11-25 ) : 그 자리에서 일시만 고친다 ( InlineDateEdit ) — 이 입고가 만든 LOT 의 입고일( 선입선출 기준 )도 같이. 취소된 입고는 못 고침 -->
<template>
    <div class="mt-3 text-sm">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else-if="rc">
            <div class="grid grid-cols-4 gap-x-4 gap-y-1.5 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/70">
                <!-- 12-15 : 입고번호는 창 제목에 있어 발주번호로 ( 줄마다 있던 발주번호 칸은 뺌 · 여러 발주면 모두 ) -->
                <div><span class="text-xs text-gray-500">발주번호</span><p class="font-semibold truncate" :title="poNos">{{ poNos }}</p></div>
                <div><span class="text-xs text-gray-500">구매처</span><p>{{ rc.partner_name }}</p></div>
                <div>
                    <span class="text-xs text-gray-500">입고일시</span>
                    <p>
                        <InlineDateEdit :value="rc.occurred_at" mode="datetime" field="occurred_at" label="입고일시"
                                        :url="route('purchase.receipt.editDate')" :payload="{ stock_txn_idx: rc.stock_txn_idx }"
                                        :warning="DATE_WARNING" :can-edit="canWrite && rc.status !== 'CANCELED'" @saved="onDateSaved" />
                    </p>
                </div>
                <div><span class="text-xs text-gray-500">등록</span><p class="text-gray-500">{{ rc.recorded_at }}</p></div>
                <div class="col-span-4" v-if="rc.remark"><span class="text-xs text-gray-500">비고</span><p>{{ rc.remark }}</p></div>
            </div>


            <div class="mt-3 border rounded overflow-x-auto">
                <!-- 최소 폭 = 고정 칸 908 + 품목 160 — xl 모달 안쪽( 약 1080 )에 들어가게
                     12-15 : 수량 → 발주 · 불량 · 입고 세 칸 ( 입고 목록과 같게 — 불량이 보이게 ) · LOT 폭을 줄임 · 발주번호 칸은 머리로 -->
                <table class="line-table-cols w-full table-fixed min-w-[1068px] text-xs">
                    <colgroup>
                        <col v-if="canCheck" class="w-8">
                        <col class="w-7">
                        <col>
                        <col class="w-36">
                        <col class="w-32">
                        <col class="w-32">
                        <col class="w-20">
                        <col class="w-20">
                        <col class="w-24">
                        <col class="w-20">
                        <col class="w-20">
                        <!-- <col class="w-20"> -->
                        <col class="w-20">
                        <col class="w-20">
                    </colgroup>
                    <thead class="bg-gray-50 text-gray-500">
                        <tr>
                            <th v-if="canCheck" class="px-2 py-1.5"></th>
                            <th class="px-2 py-1.5">#</th>
                            <th class="px-2 py-1.5 text-left">품목</th>
                            <th class="px-2 py-1.5 text-left">LOT</th>
                            <th class="px-2 py-1.5 text-left">공급처 LOT</th>
                            <th class="px-2 py-1.5 text-left">Heat No</th>
                            <th class="px-2 py-1.5 text-right">발주 수량</th>
                            <th class="px-2 py-1.5 text-right">불량 수량</th>
                            <th class="px-2 py-1.5 text-right">입고 수량</th>
                            <th class="px-2 py-1.5">창고</th>
                            <th class="px-2 py-1.5">검사</th>
                            <!-- <th class="px-2 py-1.5 text-right">재고 반영</th> -->
                            <th class="px-2 py-1.5">상태</th>
                            <th class="px-2 py-1.5"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="l in rc._children" :key="l.stock_txn_line_idx" class="border-t" :class="l.line_status === 'CANCELED' ? 'text-gray-400' : ''">
                            <td v-if="canCheck" class="px-2 py-1.5 text-center">
                                <input v-if="l.line_status !== 'CANCELED'" type="checkbox" class="row-check" v-model="checked" :value="l.stock_txn_line_idx" />
                            </td>
                            <td class="px-2 py-1.5 text-center text-gray-400">{{ l.line_no }}</td>
                            <td class="px-2 py-1.5 truncate" :title="itemLabel(l)">{{ itemLabel(l) }}</td>
                            <td class="px-2 py-1.5 truncate" :title="l.lot_no">{{ l.lot_no || '—' }}</td>
                            <td class="px-2 py-1.5 truncate" :title="l.external_lot_no">{{ l.external_lot_no || '' }}</td>
                            <td class="px-2 py-1.5 truncate" :title="l.heat_no">{{ l.heat_no || '' }}</td>
                            <!-- 발주 = 발주 줄 수량( 직접 입고면 「( 직접 )」 ) · 불량 = 검사 불합격( 입고완료 줄만 ) · 입고 = 재고에 잡힌 수량( 검사대기는 회색 · 아직 재고 아님 ) -->
                            <td class="px-2 py-1.5 text-right truncate">
                                <span v-if="l.po_qty === null || l.po_qty === undefined" class="text-gray-400">( 직접 )</span>
                                <template v-else>{{ qtyText(l.po_qty, l.spec_unit) }}</template>
                            </td>
                            <td class="px-2 py-1.5 text-right truncate">
                                <template v-if="l.line_status === 'DONE'">
                                    <span v-if="l.fail_qty > 0" class="text-red-600 font-semibold">{{ qtyText(l.fail_qty, l.spec_unit) }}</span>
                                    <template v-else>0</template>
                                </template>
                            </td>
                            <td class="px-2 py-1.5 text-right truncate">
                                <span v-if="l.line_status === 'WAIT'" class="text-gray-400" title="검사대기 — 아직 재고에 잡히지 않았습니다">검사대기 {{ qtyText(l.qty, l.spec_unit, l.spec_value) }}</span>
                                <span v-else-if="l.line_status === 'CANCELED'" class="text-gray-400">-</span>
                                <template v-else>{{ qtyText(l.pass_qty, l.spec_unit, l.spec_value) }}</template>
                            </td>
                            <td class="px-2 py-1.5 text-center truncate" :title="l.warehouse_name">{{ l.warehouse_name }}</td>
                            <!-- 검사 ( 12-15 ) : 무검사 / 검사 대기( 아직 안 함 ) / 검사 완료 — 「검사」만으로는 했는지 할 건지 몰랐다 -->
                            <td class="px-2 py-1.5 text-center" :class="inspClass(l)">{{ inspText(l) }}</td>
                            <!-- <td class="px-2 py-1.5 text-right">
                                <template v-if="l.line_status === 'DONE'">{{ fmtNum(l.pass_qty) }}<span v-if="l.fail_qty > 0" class="text-red-500 font-semibold"> ( {{ fmtNum(l.fail_qty) }} )</span></template>
                            </td> -->
                            <td class="px-2 py-1.5 text-center font-semibold" :style="{ color: receiptStatusColor(l.line_status) }">{{ receiptStatusLabel(l.line_status) }}</td>
                            <td class="px-2 py-1.5 text-center">
                                <button v-if="l.has_inspection && l.line_status !== 'CANCELED'" type="button" class="text-blue-700 hover:underline" @click="openInspection(l)">
                                    {{ l.line_status === 'WAIT' ? '검사' : '검사 보기' }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-gray-400 mt-1">입고는 고치지 않습니다( 입고일시만 [수정] ). 잘못 넣었으면 품목을 취소하고 다시 입고하세요. 이미 출고 · 이동된 LOT 는 취소할 수 없습니다.</p>
        </template>

        <ModalFooter>
            <template #left>
                <BaseButton v-if="canWrite && rc" size="sm" variant="danger" :disabled="!checked.length || saving" @click="cancelChecked">
                    선택 품목 취소{{ checked.length ? ` ( ${checked.length} )` : '' }}
                </BaseButton>
                <BaseButton v-if="label.can_lot && rc" size="sm" variant="secondary" :disabled="!labelLots.length" @click="openLabel">
                    라벨 발행
                </BaseButton>
            </template>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import IncomingInspectionForm from '@core/Components/Quality/IncomingInspectionForm.vue';
import LabelIssueForm from '@core/Components/Label/LabelIssueForm.vue';
import { useLabelAccess } from '@core/Composables/useLabelAccess';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { receiptStatusLabel, receiptStatusColor, qtyText } from '@core/Components/Stock/stockCodes';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    txnIdx:   { type: Number,   required: true },
    canWrite: { type: Boolean,  default: false },
    onChange: { type: Function, default: null },   // 취소 · 검사 후 ( 목록 새로고침 )
});
defineEmits(['close']);

const modalStore = useModalStore();
const loading  = ref(true);
const saving   = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const rc       = ref(null);
const checked  = ref([]);
const label    = useLabelAccess();
const canCheck = computed(() => props.canWrite);   // 줄 선택 = 품목 취소 ( 라벨 발행은 체크 없이 · 12-21 )
// 발주번호 ( 머리 ) — 줄들의 발주 · 하나도 없으면 직접 입고
const poNos = computed(() => [...new Set((rc.value?._children ?? []).map(l => l.order_no).filter(Boolean))].join(' · ') || '( 직접 )');
// 검사 칸 — 무검사 / 검사 대기 / 검사 완료 ( 취소 줄은 - )
const inspText  = (l) => l.insp_mode === 'NONE' ? '무검사' : l.line_status === 'CANCELED' ? '-' : l.line_status === 'WAIT' ? '검사 대기' : '검사 완료';
const inspClass = (l) => l.insp_mode === 'NONE' || l.line_status === 'CANCELED' ? 'text-gray-400' : l.line_status === 'WAIT' ? 'text-amber-600 font-semibold' : 'text-green-700';
// 라벨 발행할 줄 = 이 입고의 LOT 가 있는 줄 전부 ( 취소 제외 · 수량 = 입고 수량 ) — 고르기 · 장수는 라벨 발행 창에서
const labelLots = computed(() => (rc.value?._children ?? [])
    .filter(l => l.line_status !== 'CANCELED' && l.lot_idx)
    .map(l => ({ id: l.lot_idx, qty: Number(l.qty) })));


async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('purchase.receipt.show', props.txnIdx));
        rc.value = data.receipt;
        checked.value = [];
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '입고를 찾을 수 없습니다.' : '입고를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}

function openInspection(l) {
    modalStore.open(
        IncomingInspectionForm,
        {
            lineIdx:  l.stock_txn_line_idx,
            canWrite: props.canWrite,
            onDone:   () => { load(); props.onChange?.(); },
            modalTitle: `입고검사 [ ${l.lot_no || rc.value.txn_no} ]`,
        },
        { size: 'lg', closeOnClickOutside: false }
    );
}

function openLabel() {
    modalStore.open(
        LabelIssueForm,
        { target: 'LOT', items: labelLots.value, modalTitle: `라벨 발행 [ ${rc.value.txn_no} ]` },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// 입고일시 수정 ( 11-25 ) — 전표 · 원장 일시 + 이 입고의 LOT 입고일 ( 그 자리에서 · InlineDateEdit )
const DATE_WARNING = '재고 원장의 일시가 바뀝니다. 날짜별 재고 · 수불 조회 결과가 달라질 수 있습니다. ( 현재 재고 수량은 그대로 )\n이 입고로 만든 LOT 의 입고일( 선입선출 기준 )도 함께 바뀝니다. ( 입고번호 · LOT 번호는 그대로 )';
function onDateSaved() { load(); props.onChange?.(); }

async function cancelChecked() {
    const labelNote = label.enabled ? '\n발행된 라벨은 함께 폐기됩니다.' : '';
    const r = await showAlert('입고 품목 취소', `선택한 품목 ${checked.value.length}개를 취소합니다.\n입고완료된 품목은 재고에서 빠지고 발주 입고 수량도 되돌아갑니다.${labelNote}\n되돌릴 수 없습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('purchase.receipt.cancel'), { line_idxs: checked.value });
        await load();
        props.onChange?.();
        if (data.labels_scrapped > 0) {
            showAlert('라벨 폐기', `취소한 LOT 의 라벨 ${data.labels_scrapped}장을 폐기했습니다.\n자재에 붙어 있는 라벨을 떼어 주세요. ( 찍으면 폐기 알림이 뜹니다 )`, 'warning');
        }
    } catch (e) {
        const status = e.response?.status;
        errorMsg.value = status === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n')
            : status === 403 ? '권한이 없습니다.' : '취소하지 못했습니다.';
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
