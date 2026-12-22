<!-- 수주 등록 / 수정 폼 ( SAL-02 ) — 모달 본체
     - order prop( 목록 행 ) 있으면 수정 : 열릴 때 다시 조회 / 없으면 등록
     - 라우터를 모른다 : 저장 후 onSaved( 저장된 수주, 경고 ) 호출 + close
     - 머리 + 품목 줄 N 을 한 번에 저장. 금액 · 합계 · 수주번호는 서버가 정한다 ( 화면 금액은 미리보기 )
     - 품목을 고르면 판매단가 · 단위를 채운다 ( 단가는 건마다 고칠 수 있다 )
     - 생산 · 출하가 붙은 줄( locked )은 품목 변경 · 삭제 불가, 수량은 생산 · 출하량 아래로 못 줄인다 — 서버가 최종 판단
     - 완료 · 취소 상태는 읽기 전용. 완료는 [수정]으로 날짜만 ( 수주일 · 줄 납품일 — 그 자리에서 날짜 칸만 열고 아래 [저장] · 11-25 )
     - 첨부 탭 : 저장한 뒤 첨부 ( AttachFiles )
     - 줄 [공정] : 수주 라우팅( ③ ) — 품목을 고르면 품목 공정을 불러오고, 이 수주에 맞게 고친다 ( OrderLineRoutingForm )
       그 줄로 작업지시가 생기면 잠김 · 고친 줄만 보낸다( routing_lines ) · docs/라우팅-3단계-설계.md
     - [+ 새 품목] : 품목관리 등록 창( ItemForm ) → 저장하면 품목 목록에 더하고 줄에 바로 고른다 ( 품목관리 쓰기 권한 )
     - 줄 [자재] : 수주 자재 — 품목을 고르면 품목 BOM( 대체 자재 포함 )을 불러오고, 이 수주에 맞게 고친다 ( OrderLineMaterialForm )
       공정과 같은 잠금 · 고친 줄만 보낸다( material_lines ) · 투입 공정은 수주 공정의 순서로 · docs/대체자재-수주자재-설계.md
     - 결재 ( 12-21 · 전자결재 A안 — 결재 승인 = 확정 ) : 수주 결재를 켜면 새 수주는 미확정 · [결재 요청]( 저장하고 요청 ) → 승인되면 확정
       결재 중에는 못 고친다( [회수] 하면 고친다 ) · 확정된 수주의 고객사 · 품목 · 수량 · 단가를 고치면 미확정으로 돌아가 다시 결재 ( 서버 OrderApprovalGate ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">

        <!-- 탭 -->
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
                <!-- 결재 진행 ( 12-21 · 전자결재 ) — 결재선 단계 · 결재자 · 의견 -->
                <div v-if="form.approval" class="px-3 py-2 rounded border border-gray-200 bg-gray-50/60">
                    <ApprovalProgress :doc="form.approval" />
                </div>
                <!-- 머리 -->
                <div class="grid grid-cols-3 gap-x-4 gap-y-3">
                    <FormField label="수주번호">
                        <p class="h-[30px] flex items-center text-gray-700">{{ form.order_no || '저장할 때 자동으로 매깁니다' }}</p>
                    </FormField>
                    <FormField label="수주일" required :error="errors.order_date">
                        <BaseDatePicker v-model="form.order_date" class="w-full" :disabled="readonly && !dateEditing" />
                    </FormField>
                    <FormField label="상태">
                        <!-- 결재를 켜면 확정은 결재 승인으로만 ( 12-21 · A안 ) — 미확정이면 고르는 칸 대신 결재 안내 · 확정된 건은 미확정으로 되돌릴 수 있다 -->
                        <div v-if="editableStatus && !approvalLocked" class="h-[30px] flex items-center gap-4">
                            <label v-for="s in statusChoices" :key="s.value" class="inline-flex items-center gap-1.5" :class="readonly ? 'opacity-60' : 'cursor-pointer'">
                                <input type="radio" class="accent-blue-600" :value="s.value" v-model="form.status" :disabled="readonly" />
                                <span>{{ s.label }}</span>
                            </label>
                        </div>
                        <div v-else class="h-[30px] flex items-center gap-2">
                            <span class="px-2 py-0.5 rounded text-xs text-white" :style="{ background: orderStatusColor(form.status) }">{{ orderStatusLabel(form.status) }}</span>
                            <span v-if="approvalLocked" class="text-xs" :class="approvalNote.cls">{{ approvalNote.text }}</span>
                        </div>
                    </FormField>

                    <FormField label="고객사" required :error="errors.partner_idx">
                        <PartnerSelect v-model="form.partner_idx" :options="partners" class="w-full" placeholder="고객사 선택" :current="{ partner_name: form.partner_name }" :disabled="readonly || orderLocked" />
                    </FormField>
                    <FormField label="프로젝트명" :error="errors.order_name">
                        <BaseInput v-model="form.order_name" class="w-full" placeholder="예: 10월 정기분" :disabled="readonly" />
                    </FormField>
                    <FormField label="고객 발주번호" :error="errors.customer_po_no">
                        <BaseInput v-model="form.customer_po_no" class="w-full" :disabled="readonly" />
                    </FormField>

                    <FormField label="담당자" :error="errors.manager_name">
                        <BaseInput v-model="form.manager_name" class="w-full" maxlength="50" :disabled="readonly" />
                    </FormField>
                    <FormField label="비고" class="col-span-2">
                        <!-- 처음 높이 = 다른 칸( 32px · 한 줄 ) — 길게 쓰면 오른쪽 아래를 끌어 늘린다 ( 11-23 · 높이를 고정하면 끌어도 안 늘어나서 최소 높이만 ) -->
                        <textarea v-model="form.remark" rows="1" class="base-input w-full !min-h-[30px] !py-[5px] !leading-[18px]" style="height: 30px" :class="readonly ? 'resize-none': 'resize-y'" :disabled="readonly"></textarea>
                    </FormField>
                </div>

                <!-- 품목 줄 -->
                <section>
                    <div class="flex items-center gap-2 mb-1.5">
                        <span class="text-xs font-semibold text-gray-500">품목 <span class="text-red-500">*</span></span>
                        <span class="text-xs text-gray-400">( {{ form.lines.length }} )</span>
                        <!-- 생산 · 출하가 붙은 줄을 그 양보다 적게 줄이면 저장을 막는다 -->
                        <span v-if="underMin.length" class="text-xs font-medium text-red-500">
                            ⚠ 이미 생산 · 출하된 수량보다 적게 줄일 수 없습니다 ( {{ underMin.map(u => `${u.no}번 품목 ${fmt(u.min)} 이상`).join(' · ') }} )
                        </span>
                        <div class="flex-1"></div>
                        <template v-if="!readonly">
                            <span class="text-xs text-gray-500">납품일 일괄</span>
                            <!-- 날짜 + [빈 칸에 적용] 한 덩어리 ( DateApplyInput · 11-25 ) -->
                            <DateApplyInput v-model="bulkDue" button-text="적용" @apply="applyBulkDue" />
                            <BaseButton v-if="canCreateItem" size="sm" variant="secondary" @click="openNewItem">+ 새 품목 등록</BaseButton>
                            <BaseButton size="sm" variant="secondary" @click="addLine">+ 품목</BaseButton>
                            <BaseButton size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 품목 여러 개</BaseButton>
                        </template>
                    </div>
                    <FieldError :error="errors.lines" :mark="false" />

                    <LineTable :columns="lineColumns" :empty="!form.lines.length" empty-text="품목을 추가하세요.">
                        <tr v-for="(l, i) in form.lines" :key="l._key">
                            <td class="px-2 text-center text-gray-400 py-1 leading-[30px]">{{ i + 1 }}</td>
                            <td class="px-1.5 py-1">
                                <ItemPicker v-model="l.item_idx" :remote="ITEM_REMOTE" :disabled="readonly || l.locked" :current="{ item_code: l.item_code, item_name: l.item_name, spec: l.item_spec }" @select="row => onItemPicked(l, row)" />
                                <FieldError :error="lineError(i, 'item_idx')" />
                            </td>
                            <td class="px-1.5 py-1">
                                <BaseInput v-model="l.qty" type="number" min="0" size="md" class="w-full text-right" :class="isUnderMin(l) ? '!border-red-400' : ''" :disabled="readonly" />
                                <FieldError :error="lineError(i, 'qty')" />
                            </td>
                            <td class="px-2 text-center text-gray-500 py-1 leading-[30px]">{{ l.spec_unit }}</td>
                            <td class="px-1.5 py-1">
                                <BaseInput v-model="l.unit_price" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                <FieldError :error="lineError(i, 'unit_price')" />
                            </td>
                            <td class="px-2 text-right text-gray-700 py-1 leading-[30px]">{{ fmt(lineAmount(l)) }}</td>
                            <td class="px-1.5 py-1">
                                <BaseDatePicker v-model="l.due_date" size="md" class="w-full" :disabled="readonly && !dateEditing" />
                                <FieldError :error="lineError(i, 'due_date')" />
                            </td>
                            <td class="px-1.5 text-center py-1 leading-[30px]">
                                <button v-if="l.item_idx" type="button" class="text-blue-700 hover:underline" @click="openRouting(l, i)">공정 {{ l.routing_lines.length }}</button>
                                <span v-else class="text-gray-300">—</span>
                                <span v-if="l.routing_locked" class="shrink-0 whitespace-nowrap ml-1 text-[10px] px-1 rounded bg-gray-100 text-gray-500" title="작업지시가 생성되어 공정을 바꿀 수 없습니다">잠김</span>
                                <span v-else-if="l.routing_modified" class="ml-1 text-[10px] px-1 rounded bg-amber-50 text-amber-700" title="품목 공정과 다르게 고쳤습니다">수정됨</span>
                                <p v-if="routingError(i)" class="text-[11px] text-red-500">공정을 확인하세요</p>
                            </td>
                            <td class="px-1.5 text-center py-1 leading-[30px]">
                                <button v-if="l.item_idx" type="button" class="text-blue-700 hover:underline" @click="openMaterial(l, i)">자재 {{ l.material_lines.length }}</button>
                                <span v-else class="text-gray-300">—</span>
                                <span v-if="l.material_locked" class="shrink-0 whitespace-nowrap ml-1 text-[10px] px-1 rounded bg-gray-100 text-gray-500" title="작업지시가 생성되어 자재를 바꿀 수 없습니다">잠김</span>
                                <span v-else-if="l.material_modified" class="ml-1 text-[10px] px-1 rounded bg-amber-50 text-amber-700" title="품목 BOM 과 다르게 고쳤습니다">수정됨</span>
                                <p v-if="materialError(i)" class="text-[11px] text-red-500">자재를 확인하세요</p>
                            </td>
                            <!-- 도면 버전 ( 12-01 ) — 제품만 · 누르면 도면 고르기 · 지정 안 하면 저장 때 최신 -->
                            <td class="px-1.5 text-center py-1 leading-[30px]">
                                <template v-if="l.item_idx && l.item_type !== 'MATERIAL'">
                                    <button type="button" class="text-blue-700 hover:underline whitespace-nowrap" :title="l.drawing_no ? '눌러서 도면 보기 · 바꾸기' : '눌러서 도면 고르기 · 올리기'" @click="openDrawing(l)">
                                        {{ l.drawing_no ? `${l.drawing_no} · 파일 ${l.drawing_files}` : (l.sales_order_line_idx ? '도면 없음' : '저장 때 최신') }}
                                    </button>
                                    <span v-if="l.drawing_latest_no" class="block -mt-1.5 text-[10px] leading-4 text-amber-700" :title="`이 품목에 더 새 도면 ${l.drawing_latest_no} 이 있습니다`">새 버전 {{ l.drawing_latest_no }}</span>
                                </template>
                                <span v-else class="text-gray-300">—</span>
                            </td>
                            <!-- 비고란 숨김처리 -->
                            <!-- <td class="px-1.5 py-1">
                                <BaseInput v-model="l.remark" size="md" class="w-full" maxlength="200" :disabled="readonly" />
                                <FieldError :error="lineError(i, 'remark')" />
                            </td> -->
                            <td v-if="isEdit" class="px-1.5 text-center py-1 leading-[30px]">
                                <!-- 11-25 : 담은 작업지시가 있으면 그 지시 번호( 누르면 그 지시서 ) · 남은 수량이 있으면 [+ 지시] / 없으면 [작업지시] 등록 -->
                                <template v-if="l.work_orders?.length">
                                    <button v-for="w in l.work_orders" :key="w.work_order_idx" type="button" class="block w-full truncate text-blue-700 hover:underline"
                                        :title="`${w.wo_no} · ${woStatusLabel(w.status)} · 담은 수량 ${fmt(w.qty)} — 눌러서 열기`" @click="openDirected(w)">{{ w.wo_no }}</button>
                                    <button v-if="canDirect(l)" type="button" class="text-[11px] text-gray-500 hover:text-blue-700 hover:underline whitespace-nowrap" :title="`남은 ${fmt(num(l.qty) - num(l.directed_qty))} 을 지시`" @click="openWorkOrder(l, i)">+ 지시</button>
                                </template>
                                <button v-else-if="canDirect(l)" type="button" class="text-blue-700 hover:underline whitespace-nowrap" @click="openWorkOrder(l, i)">작업지시</button>
                                <span v-else class="text-gray-300">—</span>
                            </td>
                            <td v-if="!readonly" class="px-1 text-center py-1 leading-[30px]">
                                <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500 disabled:opacity-30 disabled:hover:text-gray-400" :disabled="l.locked" :title="l.locked ? '생산 · 출하가 시작된 품목은 지울 수 없습니다' : '품목 삭제'" @click="removeLine(i)">✕</button>
                            </td>
                        </tr>
                        <template #foot="{ span }">
                            <tr>
                                <td colspan="5" class="px-2 py-1.5 text-right text-gray-500">합계</td>
                                <td class="px-2 py-1.5 text-right font-semibold text-gray-800">{{ fmt(totalAmount) }}</td>
                                <td :colspan="span - 6"></td>
                            </tr>
                        </template>
                    </LineTable>
                    <p class="text-xs text-gray-400 mt-1">금액은 수량 × 단가( 원 단위 반올림 )로 저장할 때 다시 계산합니다. 같은 품목을 납품일을 나눠 두 번 넣어도 됩니다.</p>
                </section>
            </div>

            <!-- 탭 2 · 첨부 ( 고객 발주서 등 — 수정 : 올리기 · 삭제는 바로 저장 / 신규 : 골라 두면 저장할 때 올린다 ) -->
            <div v-show="tab === 'files'" class="pt-4">
                <AttachFiles ref="attachRef" deferred ref-type="sales_order" :ref-id="form.sales_order_idx" category="CERT" :readonly="!canWrite" @change="n => fileCount = n" />
                <p v-if="isEdit && canWrite" class="mt-2 text-xs text-gray-400">첨부는 올리거나 지우면 바로 반영됩니다. ( [수정]을 누르지 않아도 됩니다 )</p>
            </div>
        </template>

        <!-- 액션 -->
        <ModalFooter>
            <!-- 완료 건 : 날짜만 고친다 ( 상태 · 번호는 그대로 · 11-25 — 예전 [다시 열기] 대신 ) · 아래 오른쪽 단추 중 맨 왼쪽 -->
            <!-- 날짜 고치는 중 : 날짜 칸만 열려 있다 → [취소] [저장] -->
            <template v-if="dateEditing">
                <span class="text-xs text-blue-600">날짜만 고칠 수 있습니다.</span>
                <BaseButton variant="secondary" size="sm" :disabled="saving" @click="cancelDateEdit">취소</BaseButton>
                <BaseButton variant="primary" size="sm" :disabled="saving" @click="saveDateEdit">{{ saving ? '저장 중…' : '저장' }}</BaseButton>
            </template>
            <template v-else>
                <!-- 결재 ( 12-21 · A안 — 승인되면 확정 ) : [결재 요청 및 저장]은 저장하고 바로 요청( 저장 버튼 오른쪽 · 12-22 ) · 결재 중에는 [회수] · 지금 결재자에게는 승인 · 반려 -->
                <BaseButton v-if="canWrite && form.approval_status === 'PENDING' && form.approval?.can_recall" variant="secondary" size="sm" :disabled="saving" @click="recallApproval">회수</BaseButton>
                <ApprovalDecide v-if="form.approval_status === 'PENDING' && form.approval?.can_act" :doc="form.approval" inline @done="afterDecide" />
                <BaseButton v-if="!readonly" variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
                <BaseButton v-if="canWrite && form.status === 'CLOSED'" variant="primary" size="sm" :disabled="saving" @click="startDateEdit">수정</BaseButton>
                <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading || underMin.length > 0" @click="save()">
                    {{ isEdit ? '저장' : '등록' }}
                </BaseButton>
                <template v-if="canWrite && approvalLocked && form.approval_status !== 'PENDING'">
                    <BaseInput v-if="SHOW_DRAFT_COMMENT" v-model="draftComment" size="md" class="w-52" placeholder="상신 의견 ( 선택 )" maxlength="500" />
                    <BaseButton variant="primary" size="sm" :disabled="saving || loading || underMin.length > 0" @click="save({ request: true })">결재 요청 및 저장</BaseButton>
                </template>
            </template>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import FormField from '@core/Components/Common/FormField.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import DateApplyInput from '@core/Components/Common/DateApplyInput.vue';
import { woStatusLabel } from '@core/Components/Production/productionCodes';
import { useToast } from '@core/Composables/useToast';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import ItemForm from '@core/Components/Config/ItemForm.vue';
import OrderLineRoutingForm from '@core/Components/Order/OrderLineRoutingForm.vue';
import OrderLineMaterialForm from '@core/Components/Order/OrderLineMaterialForm.vue';
import { linkRouting, toMaterialPayload } from '@core/Components/Order/orderMaterial';
import { toLinePayload } from '@core/Components/Config/routingLines';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { ORDER_STATUSES, EDITABLE_STATUSES, orderStatusLabel, orderStatusColor } from '@core/Components/Order/orderCodes';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import SalesDrawingPicker from '@core/Components/Order/SalesDrawingPicker.vue';
import { qtyErrors } from '@core/Utils/lineQty';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import { withSpec, fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';
import ApprovalProgress from '@core/Components/Approval/ApprovalProgress.vue';
import ApprovalDecide from '@core/Components/Approval/ApprovalDecide.vue';
import { failMsg } from '@core/Composables/useFlash';

// 신규 등록 때 골라 둔 첨부를 저장 뒤 올린다 ( AttachFiles deferred · 11-12 ) — 실패한 파일만 알린다
const attachRef = ref(null);
async function flushAttach(refId) {
    const failed = (await attachRef.value?.flush(refId)) ?? [];
    if (failed.length) await showAlert('첨부 일부 실패', `저장은 되었고, 아래 파일은 올리지 못했습니다. 수정 화면에서 다시 올리세요.\n${failed.join('\n')}`, 'warning');
}

const props = defineProps({
    order:    { type: Object,   default: null },   // 목록 행 ( sales_order_idx 로 다시 조회 )
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },   // 저장 후 ( 저장된 수주, 경고 )
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();

const isEdit = computed(() => !!props.order?.sales_order_idx);

const TABS = [
    { key: 'basic', label: '기본' },
    { key: 'files', label: '첨부' },
];
const tab       = ref('basic');
const fileCount = ref(0);

const statusChoices = ORDER_STATUSES.filter(s => EDITABLE_STATUSES.includes(s.value));

// ---- 폼 ----
let keySeq = 0;
const blankLine = () => ({
    _key: ++keySeq, sales_order_line_idx: null, item_idx: '', item_code: '', item_name: '', spec_unit: '',
    qty: '', unit_price: 0, due_date: '', produced_qty: 0, shipped_qty: 0, directed_qty: 0, locked: false, min_qty: 0, remark: '',
    // 공정( ③ ) : 줄 · 고쳤는가( 보낼지 ) · 품목 공정과 다른가 · 잠김
    routing_lines: [], routing_dirty: false, routing_modified: false, routing_locked: false,
    // 자재( 수주 자재 ) : 줄( 대체 자재 포함 ) · 고쳤는가 · 품목 BOM 과 다른가 · 잠김
    material_lines: [], material_dirty: false, material_modified: false, material_locked: false,
    // 도면 버전 ( 12-01 ) — 비우면 저장 때 최신
    item_type: '', drawing_version_idx: null, drawing_no: null, drawing_files: 0, drawing_latest_no: null,
});

const form = reactive({
    sales_order_idx: props.order?.sales_order_idx ?? null,
    order_no:        '',
    order_date:      '',
    partner_idx:     '',
    partner_name:    '',
    order_name:      '',
    customer_po_no:  '',
    manager_name:    '',
    status:          'CONFIRMED',
    approval_status: 'NONE',   // 결재 ( 12-21 ) — NONE · PENDING · APPROVED · REJECTED
    approval:        null,     // 결재 진행 ( ApprovalService::progress )
    remark:          '',
    locked:          false,
    lines:           [],
});

const editableStatus = computed(() => EDITABLE_STATUSES.includes(form.status));
const readonly       = computed(() => !props.canWrite || !editableStatus.value || form.approval_status === 'PENDING');   // 결재 중에는 못 고친다 ( 회수하면 고친다 )

// 결재 ( 12-21 · A안 — 결재 승인 = 확정 ) : 결재를 켜면 미확정 수주는 [결재 요청]으로만 확정된다
const approvalRequired = ref(false);
const approvalLocked   = computed(() => approvalRequired.value && form.status === 'DRAFT');
const approvalNote     = computed(() => ({
    PENDING:  { text: '결재 중 — 승인되면 확정됩니다',            cls: 'text-amber-700' },
    REJECTED: { text: '반려 — 고쳐서 다시 결재 요청하세요',       cls: 'text-red-600' },
}[form.approval_status] ?? { text: '결재 승인되면 확정됩니다', cls: 'text-gray-500' }));
const draftComment = ref('');
const SHOW_DRAFT_COMMENT = false;   // 상신 의견 칸 — 일단 숨김 ( 12-22 사용자 요청 · true 로 바꾸면 다시 보인다 )
const orderLocked    = computed(() => form.locked);   // 생산 · 출하가 붙은 줄이 있으면 고객사 고정
// 품목 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다 · 비고는 숨김( 켤 때는 줄의 비고 <td> 주석도 같이 )
const lineColumns = computed(() => [
    { key: 'no',       label: '#',        width: 'w-10' },
    { key: 'item',     label: '품목',     width: 'w-72', align: 'left',  required: true },
    { key: 'qty',      label: '수량',     width: 'w-24', align: 'right', required: true },
    { key: 'unit',     label: '단위',     width: 'w-14' },
    { key: 'price',    label: '단가',     width: 'w-32', align: 'right' },
    { key: 'amount',   label: '금액',     width: 'w-32', align: 'right' },
    { key: 'due',      label: '납품일',   width: 'w-40', required: true },
    { key: 'routing',  label: '공정',     width: 'w-24' },
    { key: 'material', label: '자재',     width: 'w-24' },
    { key: 'drawing',  label: '도면',     width: 'w-24' },
    { key: 'wo',       label: '작업지시', width: 'w-32', show: isEdit.value },
    { key: 'del',      label: '',         width: 'w-10', show: !readonly.value },
]);

// ---- 선택지 ----
const partners  = ref([]);
const today     = ref('');
const processes = ref([]);       // 줄 공정 편집기
const canCreateItem = ref(false);   // [+ 새 품목 등록] ( 품목관리 쓰기 권한 )



// 품목 고르기 : 제품 · 사용 중 · 판매단가 함께 ( 서버에서 30개씩 — ItemPicker 서버 모드 )
// 수주할 수 있는 품목 = 판매 여부가 켜진 제품 ( 품목관리 · 11-13 ) · 판매 자재 · 세트 ( 11-27 — 세트는 고르면 구성품 줄로 펼친다 )
const ITEM_REMOTE = { types: ['PRODUCT', 'MATERIAL', 'SET'], use: 'SALE', extra: ['std_sale_price'] };

// 세트 펼치기 ( 11-27 ) — 세트를 고른 줄 자리에 구성품 줄들 ( 첫 구성품 = 그 줄 · 나머지는 바로 아래 ) · 수량 · 납품일은 그 줄 값 그대로 · 비고 「세트 품번」
//   세트 자체는 수주에 남지 않는다
async function expandSet(line, set) {
    let parts = [];
    try {
        const { data } = await window.axios.get(route('order.sales.setItems', set.item_idx));
        parts = data.rows ?? [];
    } catch (e) { /* 아래에서 안내 */ }
    if (!parts.length) {
        Object.assign(line, { item_idx: '', item_code: '', item_name: '', item_spec: '' });
        showAlert('세트', `${set.item_code} 세트에 들어 있는 품목이 없습니다. 품목관리에서 세트 구성을 확인하세요.`, 'info');
        return;
    }
    const at = form.lines.indexOf(line);
    const tag = `세트 ${set.item_code}`;
    parts.forEach((it, k) => {
        let target = line;
        if (k > 0) {
            target = blankLine();
            Object.assign(target, { qty: line.qty, due_date: line.due_date });
            form.lines.splice(at + k, 0, target);
        }
        target.item_idx = it.item_idx;
        target.remark   = target.remark ? target.remark : tag;
        onItemPicked(target, it, true);
    });
    showFlash(`${set.item_code} 세트 → 품목 ${parts.length}개로 넣었습니다.`);
}

// 품목을 고르면( 고른 줄 ) 단위 · 판매단가를 채우고 품목 공정( ② ) · 품목 BOM 을 불러온다
// 도면 고르기 ( 12-01 ) — 그 품목의 도면 버전 · 지정 · [+ 새 버전] ( 수주관리 쓰기 권한 ) · 고칠 수 없는 수주는 보기만
function openDrawing(l) {
    modalStore.open(SalesDrawingPicker, {
        item: { item_idx: Number(l.item_idx), item_code: l.item_code, item_name: l.item_name, item_spec: l.item_spec },
        selectedIdx: l.drawing_version_idx, canWrite: props.canWrite, canPick: !readonly.value,
        onPick: (v) => Object.assign(l, { drawing_version_idx: v.drawing_version_idx, drawing_no: v.version_no, drawing_files: v.file_count, drawing_latest_no: v.is_latest ? null : v.latest_no }),
        modalTitle: `도면 [ ${itemLabel(l)} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

async function onItemPicked(line, it, fromSet = false) {
    if (!it) return;
    if (it.item_type === 'SET' && !fromSet) { expandSet(line, it); return; }
    const value = it.item_idx;
    line.item_spec  = it.spec;
    line.item_code  = it.item_code;
    line.item_name  = it.item_name;
    line.spec_unit  = it.spec_unit;
    line.unit_price = Number(it.std_sale_price ?? 0);
    // 품목을 바꾸면 도면은 다시 ( 저장 때 그 품목의 최신 ) — 12-01
    Object.assign(line, { item_type: it.item_type ?? '', drawing_version_idx: null, drawing_no: null, drawing_files: 0, drawing_latest_no: null });
    try {
        const { data } = await window.axios.get(route('order.sales.itemRouting', value));
        if (Number(line.item_idx) !== Number(value)) return;   // 그 사이 다른 품목을 골랐다
        Object.assign(line, { routing_lines: data.lines ?? [], routing_dirty: true, routing_modified: false });
    } catch (e) {
        // 못 불러오면 보내지 않는다 → 서버가 품목 공정을 복사한다
        Object.assign(line, { routing_lines: [], routing_dirty: false, routing_modified: false });
    }
    // 자재 : 품목 BOM ( 투입 공정은 방금 불러온 수주 공정 줄에 잇는다 )
    try {
        const { data } = await window.axios.get(route('order.sales.itemBom', value));
        if (Number(line.item_idx) !== Number(value)) return;
        Object.assign(line, { material_lines: linkRouting(data.lines ?? [], line.routing_lines), material_dirty: true, material_modified: false });
    } catch (e) {
        Object.assign(line, { material_lines: [], material_dirty: false, material_modified: false });
    }
}

// ---- 자재 ( 수주 자재 ) ----
const materialError = (i) => Object.keys(errors.value).some(k => k.startsWith(`lines.${i}.material_lines`));

function openMaterial(l, i) {
    modalStore.open(
        OrderLineMaterialForm,
        {
            initial: linkRouting(l.material_lines, l.routing_lines),
            routingRows: l.routing_lines,
            processes: processes.value,
            canCreate: canCreateItem.value,
            itemIdx: l.item_idx,
            readonly: readonly.value,
            locked: l.material_locked,
            errors: errors.value,
            errorPrefix: `lines.${i}.material_lines`,
            onApply: (rows) => Object.assign(l, { material_lines: rows, material_dirty: true, material_modified: true }),
            modalTitle: `자재 [ #${i + 1} ${itemLabel(l)} ]`,
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// ---- 공정 ( 수주 라우팅 ③ ) ----
const routingError = (i) => Object.keys(errors.value).some(k => k.startsWith(`lines.${i}.routing_lines`));

function openRouting(l, i) {
    modalStore.open(
        OrderLineRoutingForm,
        {
            initial: l.routing_lines,
            processes: processes.value,
            itemIdx: l.item_idx,
            readonly: readonly.value,
            locked: l.routing_locked,
            errors: errors.value,
            errorPrefix: `lines.${i}.routing_lines`,
            onApply: (rows) => Object.assign(l, { routing_lines: rows, routing_dirty: true, routing_modified: true }),
            modalTitle: `공정 [ #${i + 1} ${itemLabel(l)} ]`,
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// ---- 새 품목 ( 품목관리 등록 창 ) → 목록에 더하고 줄에 고른다 ----
function openNewItem() {
    modalStore.open(
        ItemForm,
        {
            canWrite: true,
            onlyTypes: ['PRODUCT'],   // 수주할 수 있는 품목은 제품뿐
            onSaved: (item) => {
                if (item.item_type !== 'PRODUCT' || item.is_use !== 'Y') {
                    showAlert('품목 등록', '등록했지만 수주할 수 있는 품목이 아닙니다. ( 제품 대분류의 사용 중 품목만 )', 'info');
                    return;
                }
                let line = form.lines.find(x => x.item_idx === '' || x.item_idx === null);
                if (!line) {
                    addLine();
                    line = form.lines[form.lines.length - 1];
                }
                line.item_idx = item.item_idx;
                onItemPicked(line, item);
            },
            modalTitle: '품목 등록',
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// ---- 품목 여러 개 ( 11-27 ) — 품목 목록에서 체크해 한 번에 · 빈 줄부터 채우고 모자라면 줄을 더한다 ( 납품일 일괄 값이 있으면 그 날짜 ) ----
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 여러 개 추가',
        remote: ITEM_REMOTE, showType: true, multiple: true,   // 오른쪽에 선택한 품목 — 넓게
        onPickMany: (items) => {
            for (const it of items) {
                let line = form.lines.find(x => (x.item_idx === '' || x.item_idx === null) && !x.locked);
                if (!line) {
                    addLine();
                    line = form.lines[form.lines.length - 1];
                }
                line.item_idx = it.item_idx;
                onItemPicked(line, it);   // 세트면 구성품 줄로 펼친다
            }
            if (items.some(it => it.item_type !== 'SET')) showFlash(`품목 ${items.length}개를 더했습니다. 수량을 넣으세요.`);
        },
    }, { size: 'xl' });
}

// ---- 줄 ----
const bulkDue = ref('');

function addLine() {
    const l = blankLine();
    l.due_date = bulkDue.value || '';
    form.lines.push(l);
}
function removeLine(i) {
    form.lines.splice(i, 1);
    errors.value = {};   // 줄 번호가 밀리므로 줄 오류는 비운다
}
function applyBulkDue() {
    form.lines.forEach(l => { if (!l.due_date) l.due_date = bulkDue.value; });
}

const num = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const fmt = (v) => fmtNum(num(v));   // 빈 칸 · 글자는 0 ( 입력 칸용 ) — 모양은 공용 fmtNum
const lineAmount  = (l) => Math.round(num(l.qty) * num(l.unit_price));
const totalAmount = computed(() => form.lines.reduce((s, l) => s + lineAmount(l), 0));

// ---- 불러오기 ----
const loading  = ref(true);
const errors   = ref({});
const { showFlash } = useToast();
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

const lineError = (i, f) => errors.value[`lines.${i}.${f}`]?.[0] ?? '';

function fillForm(o) {
    Object.assign(form, {
        sales_order_idx: o.sales_order_idx,
        order_no:        o.order_no,
        order_date:      o.order_date,
        partner_idx:     o.partner_idx,
        partner_name:    o.partner_name,
        order_name:      o.order_name ?? '',
        customer_po_no:  o.customer_po_no ?? '',
        manager_name:    o.manager_name ?? '',
        status:          o.status,
        approval_status: o.approval_status ?? 'NONE',
        approval:        o.approval ?? null,
        remark:          o.remark ?? '',
        locked:          o.locked === true,
        lines:           (o.lines ?? []).map(({ routing, material, ...l }) => {
            const routingLines = routing?.lines ?? [];
            return {
                ...blankLine(), ...l, remark: l.remark ?? '',
                routing_lines: routingLines, routing_modified: routing?.modified === true, routing_locked: routing?.locked === true,
                material_lines: linkRouting(material?.lines ?? [], routingLines), material_modified: material?.modified === true, material_locked: material?.locked === true,
            };
        }),
    });
}

onMounted(async () => {
    try {
        const reqs = [window.axios.get(route('order.sales.formData'))];
        if (isEdit.value) reqs.push(window.axios.get(route('order.sales.show', form.sales_order_idx)));
        const [fd, show] = await Promise.all(reqs);
        partners.value = fd.data.partners ?? [];
        today.value    = fd.data.today;
        processes.value     = fd.data.processes ?? [];
        canCreateItem.value = fd.data.can_create_item === true && props.canWrite;
        approvalRequired.value = fd.data.approval_required === true;

        if (show) {
            fillForm(show.data.order);
        } else {
            form.order_date = today.value;
            if (approvalRequired.value) form.status = 'DRAFT';   // 결재를 켜면 미확정으로 — 결재 승인되면 확정 ( 기본 상태보다 우선 · 12-21 )
            else if (EDITABLE_STATUSES.includes(fd.data.default_status)) form.status = fd.data.default_status;   // 시스템 설정 > 수주 기본 상태 ( 12-21 )
            form.lines.push(blankLine());
        }
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '수주를 찾을 수 없습니다. 목록을 새로고침하세요.' : '수주 정보를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

// ---- 작업지시 ( 수주 줄 → 지시 — 50-생산 §4 ) ----
// 저장된 줄 · 확정 수주 · 남은 지시 수량이 있을 때. 권한은 지시 화면( 서버 )이 본다
const canDirect = (l) => isEdit.value && l.sales_order_line_idx && form.status === 'CONFIRMED' && num(l.qty) - num(l.directed_qty) > 0;

// 담은 작업지시 열기 ( 그 줄이 선택된 지시서 — 작업지시관리 행 클릭과 같다 · 11-25 ) — 고치면 수주 다시 조회
function openDirected(w) {
    modalStore.open(
        WorkOrderForm,
        {
            order: { sheet_idx: w.sheet_idx, work_order_idx: w.work_order_idx },
            canWrite: true,
            onSaved: async () => {
                const { data } = await window.axios.get(route('order.sales.show', form.sales_order_idx));
                fillForm(data.order);
                props.onSaved?.(data.order, [], { silent: true });
            },
            modalTitle: `작업지시서 [ ${String(w.wo_no).replace(/-\d+$/, '')} ]`,
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

function openWorkOrder(l, i) {
    const remaining = num(l.qty) - num(l.directed_qty);
    modalStore.open(
        WorkOrderForm,
        {
            prefill: {
                item_idx: l.item_idx,
                item_label: withSpec(itemLabel(l), l.item_spec),
                target_qty: remaining,
                sources: [{ sales_order_line_idx: l.sales_order_line_idx, order_no: form.order_no, line_no: i + 1,
                            partner_name: form.partner_name, due_date: l.due_date, remaining, qty: remaining }],
            },
            canWrite: true,
            onSaved: async (sheet) => {
                errorMsg.value = '';
                const { data } = await window.axios.get(route('order.sales.show', form.sales_order_idx));
                fillForm(data.order);
                props.onSaved?.(data.order, [`작업지시서 ${sheet.sheet_no} 를 만들었습니다.`]);
            },
            modalTitle: `작업지시서 등록 [ ${form.order_no} #${i + 1} ]`,
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// 생산 · 출하가 붙은 줄( 잠김 )의 수량이 그 양( min_qty ) 아래인가 — 서버도 막지만 화면에서 먼저
const isUnderMin = (l) => l.locked && l.qty !== '' && l.qty !== null && Number(l.qty) < Number(l.min_qty ?? 0);
const underMin   = computed(() => form.lines.map((l, i) => ({ l, no: i + 1 })).filter(({ l }) => isUnderMin(l)).map(({ l, no }) => ({ no, min: l.min_qty })));

// ---- 저장 ----
//   request : [결재 요청] — 저장하고 바로 결재 요청 ( 12-21 ) · 요청이 막히면 저장만 된 채로 닫는다 ( 새 수주면 번호가 생겼다 )
async function save({ request = false } = {}) {
    if (underMin.value.length) return;
    // 수량 0 · 빈칸은 보내지 않고 그 줄에 바로 ( 11-30 )
    const qErr = qtyErrors(form.lines);
    if (Object.keys(qErr).length) { errors.value = qErr; errorMsg.value = ''; return; }
    saving.value   = true;
    errors.value   = {};
    errorMsg.value = '';
    try {
        const payload = {
            sales_order_idx: form.sales_order_idx,
            order_date:      form.order_date,
            partner_idx:     form.partner_idx === '' ? null : Number(form.partner_idx),
            order_name:      form.order_name || null,
            customer_po_no:  form.customer_po_no || null,
            manager_name:    form.manager_name.trim() || null,
            status:          form.status,
            remark:          form.remark || null,
            lines: form.lines.map(l => ({
                sales_order_line_idx: l.sales_order_line_idx,
                item_idx:   l.item_idx === '' ? null : Number(l.item_idx),
                qty:        l.qty === '' ? null : l.qty,
                unit_price: l.unit_price === '' ? 0 : l.unit_price,
                due_date:   l.due_date || null,
                remark:     l.remark || null,
                drawing_version_idx: l.drawing_version_idx ?? null,   // 도면 버전 ( 12-01 · 비우면 최신 )
                // 고친 줄만 공정을 보낸다 ( null = 그대로 · 서버가 없으면 품목 공정을 복사 )
                routing_lines: l.routing_dirty && !l.routing_locked ? l.routing_lines.map(toLinePayload) : null,
                // 고친 줄만 자재를 보낸다 ( 투입 공정 = 지금 공정 줄의 순서 )
                material_lines: l.material_dirty && !l.material_locked ? toMaterialPayload(l.material_lines, l.routing_lines) : null,
            })),
        };
        const { data } = await window.axios.post(route('order.sales.save'), payload);
        await flushAttach(data.order?.sales_order_idx);
        if (request) {
            await requestAfterSave(data);
            return;
        }
        props.onSaved?.(data.order, data.warnings ?? []);
        emit('close');
    } catch (e) {
        handleError(e, '저장에 실패했습니다.');
    } finally {
        saving.value = false;
    }
}

// 완료 건 [수정] : 그 자리에서 날짜 칸( 주문일 · 줄 날짜 )만 열고 아래 [저장] ( 11-25 — 창을 따로 띄우면 무엇이 바뀌는지 알기 어렵다 )
//   상태 · 번호는 그대로 · 바뀐 날짜만 보낸다 · [취소]는 원래 값으로
const dateEditing = ref(false);
let dateSnap = null;
function startDateEdit() {
    dateSnap = { order_date: form.order_date, lines: form.lines.map(l => l.due_date) };
    errors.value = {};
    errorMsg.value = '';
    dateEditing.value = true;
}
// ---- 결재 ( 12-21 · A안 ) — 요청 · 회수는 이 화면 권한 · 승인 · 반려는 ApprovalDecide( 결재함 주소 · 지금 단계 결재자 ) ----
async function requestAfterSave(data) {
    const no = data.order?.order_no;
    try {
        await window.axios.post(route('order.sales.requestApproval'), { sales_order_idx: data.order.sales_order_idx, comment: draftComment.value || null });
        showFlash(`${no} 저장하고 결재를 요청했습니다.`, false, data.warnings ?? []);
    } catch (e) {
        await showAlert('결재 요청 실패', `${no} 저장은 되었고, 결재 요청은 하지 못했습니다.\n${failMsg(e)}`, 'warning');
    }
    props.onSaved?.(data.order, [], { silent: true });
    emit('close');
}

async function recallApproval() {
    const r = await showAlert('회수', `${form.order_no} 결재를 회수합니다.\n결재 요청 전( 미확정 )으로 돌아갑니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('order.sales.recallApproval'), { sales_order_idx: form.sales_order_idx });
        showFlash(`${form.order_no} 결재를 회수했습니다.`);
        props.onSaved?.(data.order, [], { silent: true });
        emit('close');
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        saving.value = false;
    }
}

// 승인 · 반려 뒤 : 목록만 새로고침하고 닫는다 ( 알림은 ApprovalDecide 가 띄웠다 )
function afterDecide() {
    props.onSaved?.(null, [], { silent: true });
    emit('close');
}

function cancelDateEdit() {
    if (dateSnap) {
        form.order_date = dateSnap.order_date;
        form.lines.forEach((l, i) => { l.due_date = dateSnap.lines[i]; });
    }
    errors.value = {};
    errorMsg.value = '';
    dateEditing.value = false;
}
async function saveDateEdit() {
    const body = { sales_order_idx: form.sales_order_idx };
    if (form.order_date !== dateSnap.order_date) body.order_date = form.order_date;
    form.lines.forEach((l, i) => { if (l.due_date !== dateSnap.lines[i]) body[`due_${l.sales_order_line_idx}`] = l.due_date || ''; });
    if (Object.keys(body).length === 1) { dateEditing.value = false; return; }   // 바뀐 것 없음
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('order.sales.editDate'), body);
        showFlash(data?.message ?? '날짜를 고쳤습니다.', false, data?.warnings ?? []);
        if (data?.order) fillForm(data.order);
        dateEditing.value = false;
        props.onSaved?.(data?.order, [], { silent: true });   // 목록은 새로고침만 ( 알림은 위에서 )
    } catch (e) {
        if (e.response?.status === 422) {
            // 서버 키 due_{줄 IDX} → 화면 줄 칸 lines.{i}.due_date
            const mapped = {};
            const other  = [];
            Object.entries(e.response.data.errors ?? {}).forEach(([k, v]) => {
                const m = /^due_(\d+)$/.exec(k);
                const i = m ? form.lines.findIndex(l => Number(l.sales_order_line_idx) === Number(m[1])) : -1;
                if (i >= 0) mapped[`lines.${i}.due_date`] = v;
                else if (k === 'order_date') mapped.order_date = v;
                else other.push(...v);
            });
            errors.value = mapped;
            if (other.length) errorMsg.value = other.join('\n');
        } else {
            handleError(e, '날짜를 고치지 못했습니다.');
        }
    } finally {
        saving.value = false;
    }
}

function handleError(e, fallback) {
    const status = e.response?.status;
    if (status === 422) {
        errors.value = e.response.data.errors || {};
        // 줄 · 머리 칸에 붙지 않는 오류( status 등 )는 위에 모아 보여 준다
        const shown = /^(order_date|partner_idx|order_name|customer_po_no|manager_name|lines(\.\d+\.\w+)?|lines\.\d+\.(routing|material)_lines\..+)$/;
        const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
        if (other.length) errorMsg.value = other.join('\n');
        tab.value = 'basic';
    } else if (status === 403) {
        errorMsg.value = '권한이 없습니다.';
    } else if (status === 404) {
        errorMsg.value = '수주를 찾을 수 없습니다. 목록을 새로고침하세요.';
    } else {
        errorMsg.value = fallback;
    }
}
</script>
