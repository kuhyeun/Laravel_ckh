<!-- 발주 등록 / 수정 폼 ( PUR-02 ) — 모달 본체. 수주 폼( SalesOrderForm )과 같은 모양
     - order prop( 목록 행 ) 있으면 수정 : 열릴 때 다시 조회 / 없으면 등록
     - 라우터를 모른다 : 저장 후 onSaved( 저장된 발주, 경고 ) 호출 + close
     - 머리 + 품목 줄 N 을 한 번에 저장. 금액 · 합계 · 발주번호는 서버가 정한다 ( 화면 금액은 미리보기 )
     - 품목을 고르면 발주단가 · 단위를 채운다 ( 단가는 건마다 고칠 수 있다 ). 자재가 기본, 제품은 경고 후 허용
     - [+ 수주 자재에서] : 확정 수주 줄의 수주 자재( 주 자재 )를 골라 줄로 담는다 — 수주 줄마다 따로 · 출처( 수주 줄 )를 같이 저장
       [합쳐서 담기] ( 11-24 ) : 자재마다 한 줄 · 수량 = 필요 발주( 남은 소요 합 − 현재고 ) · 출처 = 묶은 수주 줄 여럿( 몫 = 그 수주의 남은 소요 ) — 줄 아래 「수주 n건 ▸」
       출처가 있는 줄은 품목을 바꿀 수 없다 ( 연결 ✕ 로 끊으면 일반 줄 ) · 남은 소요보다 많으면 저장 때 경고
     - 입고된 줄( locked )은 품목 변경 · 삭제 불가, 수량은 입고량 아래로 못 줄인다 — 서버가 최종 판단
     - 완료 · 취소 상태는 읽기 전용. 완료는 [수정]으로 날짜만 ( 발주일 · 줄 입고 예정일 — 그 자리에서 날짜 칸만 열고 아래 [저장] · 11-25 )
     - [발주서] : 저장된 발주를 미리보기 · 인쇄 모달( PurchaseOrderPreview — A4 )로 — 저장한 내용 기준 ( 11-05 엑셀 → 인쇄 )
     - 첨부 탭 : 저장한 뒤 첨부 ( AttachFiles )
     - 구매요청 ( 11-30 · 구매관리 「공구 요청」 탭 ) : preset { lines, suppliers } 로 요청 품목이 담긴 채 열린다 — 줄 아래 「구매요청 PR-…」( 품목 고정 · ✕ 로 끊기 )
       수량을 줄이거나 줄을 빼고 저장하면 그 요청은 「일부 발주」로 남는다 · 구매처는 담은 공구가 모두 등록된 구매처가 있으면 그것으로
       고른 구매처가 그 공구의 등록 구매처가 아니면 줄 아래 · 위에 빨갛게 「구매처가 다릅니다」 ( 막지 않음 )
     - 결재 ( 12-21 · 전자결재 A안 — 결재 승인 = 확정 ) : 발주 결재를 켜면 새 발주는 미확정 · [결재 요청]( 저장하고 요청 ) → 승인되면 확정( 입고 가능 )
       결재 중에는 못 고친다( [회수] 하면 고친다 ) · 확정된 발주의 구매처 · 품목 · 수량 · 단가를 고치면 미확정으로 돌아가 다시 결재 ( 서버 OrderApprovalGate )
     - 계산 탭 ( 11-20 · 고칠 수 있을 때만 ) : 기간 · 기준( 수주 / 생산계획 ) · 리드타임으로 자재 발주 수량 계산 → 줄을 누르면 기본 탭 품목에 추가 ( PurchaseCalcPanel ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div v-if="!readonly && mismatchCount" class="mb-3 px-3 py-2 rounded border border-red-300 bg-red-50 text-sm text-red-700 font-semibold">
            구매처가 다른 공구가 {{ mismatchCount }}건 섞여 있습니다. 구매처별로 나눠 발주하세요. ( 그 줄을 ✕ 로 빼면 요청에 남습니다 )
        </div>

        <!-- 탭 -->
        <div class="flex gap-1 border-b shrink-0">
            <button
                v-for="t in tabs"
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
                    <FormField label="발주번호">
                        <p class="h-[30px] flex items-center text-gray-700">{{ form.order_no || '저장할 때 자동으로 매깁니다' }}</p>
                    </FormField>
                    <FormField label="발주일" required :error="errors.order_date">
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

                    <FormField label="구매처" required :error="errors.partner_idx">
                        <PartnerSelect v-model="form.partner_idx" :options="partners" class="w-full" placeholder="구매처 선택" :current="{ partner_name: form.partner_name }" :disabled="readonly || orderLocked" @update:model-value="onPartnerChange" />
                    </FormField>
                    <FormField label="발주명" :error="errors.order_name">
                        <BaseInput v-model="form.order_name" class="w-full" placeholder="예: 10월 1차" :disabled="readonly" />
                    </FormField>
                    <div></div>

                    <div class="col-span-3">
                        <label class="block text-[13px] text-black font-medium mb-1">비고 <span class="text-xs text-gray-400 font-normal">( 발주서에 찍힙니다 )</span></label>
                        <textarea v-model="form.remark" rows="2" class="base-input w-full" :class="readonly ? 'resize-none': 'resize-y'" :disabled="readonly"></textarea>
                    </div>
                </div>

                <!-- 품목 줄 -->
                <section>
                    <div class="flex items-center gap-2 mb-1.5">
                        <span class="text-xs font-semibold text-gray-500">품목 <span class="text-red-500">*</span></span>
                        <span class="text-xs text-gray-400">( {{ form.lines.length }} )</span>
                        <div class="flex-1"></div>
                        <template v-if="!readonly">
                            <span class="text-xs text-gray-500">입고 예정일 일괄</span>
                            <!-- 날짜 + [빈 칸에 적용] 한 덩어리 ( DateApplyInput · 11-25 ) -->
                            <DateApplyInput v-model="bulkDue" button-text="적용" @apply="applyBulkDue" />
                            <BaseButton size="sm" variant="secondary" @click="openOrderMaterials">+ 수주 자재에서</BaseButton>
                            <BaseButton size="sm" variant="secondary" @click="addLine">+ 품목</BaseButton>
                            <BaseButton size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 품목 여러 개</BaseButton>
                        </template>
                    </div>
                    <FieldError :error="errors.lines" :mark="false" />

                    <!-- 11-24 : 품목이 많으면 표 안에서만 스크롤( 높이 = 화면 − 위아래 영역 · 최소 약 5 줄 · 머리 · 합계 고정 ) — 창 제목 · 탭 · [취소] [등록] 이 밀려나지 않게 -->
                    <!-- 최소 폭 = 고정 칸 872 + 품목 300 ( 수정은 입고 칸 96 더 ) — 넓으면 가로 스크롤 ( 11-12 ) -->
                    <LineTable :columns="lineColumns" :empty="!form.lines.length" empty-text="품목을 추가하세요." :min-width="isEdit ? 'min-w-[1268px]' : 'min-w-[1172px]'" class="max-h-[max(14rem,calc(100vh-640px))]">
                        <tr v-for="(l, i) in form.lines" :key="l._key">
                            <td class="px-2 text-center text-gray-400 py-1 leading-[30px]">{{ i + 1 }}</td>
                            <td class="px-1.5 py-1">
                                <ItemPicker v-model="l.item_idx" :remote="ITEM_REMOTE" show-type :disabled="readonly || l.locked || l.sources.length > 0 || l.requests.length > 0" :current="{ item_code: l.item_code, item_name: l.item_name, spec: l.item_spec }" @select="row => onItemPicked(l, row)" />
                                <FieldError :error="lineError(i, 'item_idx')" />
                                <!-- 출처 수주 줄 ( 수주 자재에서 담은 줄 ) — 하나면 그대로 · 여럿이면 「수주 n건 ▸」 펼침 ( 11-24 ) -->
                                <p v-if="l.sources.length === 1" class="mt-0.5 flex items-start gap-1 text-[11px] leading-4 text-blue-700">
                                    <span class="shrink-0 whitespace-nowrap px-1 rounded bg-blue-50">수주</span>
                                    <!-- 11-25 : 누르면 그 수주 ( 위에 겹쳐 열림 ) -->
                                    <button v-if="l.sources[0].sales_order_idx" type="button" class="min-w-0 line-clamp-2 break-words text-left hover:underline" :title="`${l.sources[0].label} — 눌러서 수주 열기`" @click="openSourceOrder(l.sources[0])">{{ l.sources[0].label }}</button>
                                    <span v-else class="min-w-0 line-clamp-2 break-words" :title="l.sources[0].label">{{ l.sources[0].label }}</span>
                                    <button v-if="!readonly" type="button" class="shrink-0 text-gray-400 hover:text-red-500" title="수주 연결 끊기 ( 일반 품목으로 )" @click="unlinkSource(l, 0)">✕</button>
                                </p>
                                <div v-else-if="l.sources.length > 1" class="mt-0.5 text-[11px] leading-4 text-blue-700">
                                    <button type="button" class="inline-flex items-center gap-1 hover:underline" @click="l._open = !l._open">
                                        <span class="px-1 rounded bg-blue-50">수주 {{ l.sources.length }}건</span>
                                        <span class="text-gray-500">몫 합 {{ fmt(l.sources.reduce((s, x) => s + num(x.qty), 0)) }}</span>
                                        <span>{{ l._open ? '▾' : '▸' }}</span>
                                    </button>
                                    <ul v-if="l._open" class="mt-0.5 space-y-0.5">
                                        <li v-for="(s, k) in l.sources" :key="s.sales_order_line_idx" class="flex items-start gap-1">
                                            <button v-if="s.sales_order_idx" type="button" class="min-w-0 flex-1 truncate text-left hover:underline" :title="`${s.label} — 눌러서 수주 열기`" @click="openSourceOrder(s)">· {{ s.label }}</button>
                                            <span v-else class="min-w-0 flex-1 truncate" :title="s.label">· {{ s.label }}</span>
                                            <span class="shrink-0 text-gray-500">몫 {{ fmt(s.qty) }}</span>
                                            <button v-if="!readonly" type="button" class="shrink-0 text-gray-400 hover:text-red-500" title="이 수주 연결만 끊기" @click="unlinkSource(l, k)">✕</button>
                                        </li>
                                    </ul>
                                </div>
                                <!-- 출처 구매요청 ( 11-30 ) -->
                                <p v-for="(q, k) in l.requests" :key="q.purchase_request_line_idx" class="mt-0.5 flex items-start gap-1 text-[11px] leading-4 text-amber-700">
                                    <span class="shrink-0 whitespace-nowrap px-1 rounded bg-amber-50">요청</span>
                                    <span class="min-w-0 truncate" :title="q.label">{{ q.label }}</span>
                                    <span v-if="l.requests.length > 1" class="shrink-0 text-gray-500">몫 {{ fmt(q.qty) }}</span>
                                    <button v-if="!readonly" type="button" class="shrink-0 text-gray-400 hover:text-red-500" title="구매요청 연결 끊기 ( 일반 품목으로 )" @click="l.requests.splice(k, 1)">✕</button>
                                </p>
                                <p v-if="!readonly && mismatch(l)" class="mt-0.5 text-[11px] leading-4 text-red-600 font-semibold">
                                    구매처가 다릅니다 ( 등록 구매처 : {{ suppliers[l.item_idx].map(p => p.partner_name).join(', ') }} )
                                </p>
                            </td>
                            <td class="px-1.5 py-1">
                                <BaseInput v-model="l.qty" type="number" min="0" size="md" class="w-full text-right" :disabled="readonly" />
                                <FieldError :error="lineError(i, 'qty')" />
                                <p v-if="l.locked" class="text-[11px] text-gray-400">최소 {{ fmt(l.min_qty) }}</p>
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
                            <td v-if="isEdit" class="px-2 text-right text-gray-500 py-1 leading-[30px]">{{ fmt(l.received_qty) }}<span v-if="l.failed_qty" class="block text-[11px] text-red-500" title="수입검사 불합격 — 다시 받지 않습니다 ( 받음 + 불합격 = 완료 )">불합격 {{ fmt(l.failed_qty) }}</span></td>
                            <td class="px-1.5 py-1">
                                <BaseInput v-model="l.remark" size="md" class="w-full" :disabled="readonly" />
                            </td>
                            <td v-if="!readonly" class="px-1 text-center py-1 leading-[30px]">
                                <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500 disabled:opacity-30 disabled:hover:text-gray-400" :disabled="l.locked" :title="l.locked ? '입고가 시작된 품목은 지울 수 없습니다' : '품목 삭제'" @click="removeLine(i)">✕</button>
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
                    <p class="text-xs text-gray-400 mt-1">금액은 수량 × 단가( 원 단위 반올림 )로 저장할 때 다시 계산합니다. 같은 품목을 입고 예정일을 나눠 두 번 넣어도 됩니다.</p>
                </section>
            </div>

            <!-- 탭 · 계산 ( 11-20 ) — 줄을 누르면 기본 탭 품목에 추가 · 입력과 결과는 탭을 오가도 남는다 -->
            <PurchaseCalcPanel v-if="!readonly" v-show="tab === 'calc'" :purchase-order-idx="form.purchase_order_idx" :existing-items="form.lines.map(l => l.item_idx).filter(Boolean)" :today="today" @add="addFromCalc" />

            <!-- 탭 2 · 첨부 ( 견적서 · 거래명세서 등 — 수정 : 올리기 · 삭제는 바로 저장 / 신규 : 골라 두면 저장할 때 올린다 ) -->
            <div v-show="tab === 'files'" class="pt-4">
                <AttachFiles ref="attachRef" deferred ref-type="purchase_order" :ref-id="form.purchase_order_idx" category="ETC" :readonly="!canWrite" @change="n => fileCount = n" />
                <p v-if="isEdit && canWrite" class="mt-2 text-xs text-gray-400">첨부는 올리거나 지우면 바로 반영됩니다. ( [수정]을 누르지 않아도 됩니다 )</p>
            </div>
        </template>

        <!-- 액션 -->
        <ModalFooter>
            <!-- 발주서 : 저장된 내용 기준 ( 고친 뒤에는 [수정] 후 다시 열어 출력 ) -->
            <template v-if="isEdit && saved" #left>
                <BaseButton variant="secondary" size="sm" @click="openSheet">발주서</BaseButton>
            </template>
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
                <BaseButton v-if="canWrite && form.status === 'CLOSED'" variant="secondary" size="sm" :disabled="saving" @click="startDateEdit">수정</BaseButton>
                <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ readonly ? '닫기' : '취소' }}</BaseButton>
                <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading" @click="save()">
                    {{ isEdit ? '저장' : '등록' }}
                </BaseButton>
                <template v-if="canWrite && approvalLocked && form.approval_status !== 'PENDING'">
                    <BaseInput v-if="SHOW_DRAFT_COMMENT" v-model="draftComment" size="md" class="w-52" placeholder="상신 의견 ( 선택 )" maxlength="500" />
                    <BaseButton variant="primary" size="sm" :disabled="saving || loading" @click="save({ request: true })">결재 요청 및 저장</BaseButton>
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
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import DateApplyInput from '@core/Components/Common/DateApplyInput.vue';
import SalesOrderForm from '@core/Components/Order/SalesOrderForm.vue';
import PurchaseOrderPreview from '@core/Components/Purchase/PurchaseOrderPreview.vue';
import { showAlert } from '@core/Utils/message';
import { ORDER_STATUSES, EDITABLE_STATUSES, orderStatusLabel, orderStatusColor } from '@core/Components/Purchase/purchaseCodes';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import { qtyErrors } from '@core/Utils/lineQty';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import OrderMaterialPicker from '@core/Components/Purchase/OrderMaterialPicker.vue';
import PurchaseCalcPanel from '@core/Components/Purchase/PurchaseCalcPanel.vue';
import { useToast } from '@core/Composables/useToast';
import { useModalStore } from '@core/Stores/modalStore';
import { withSpec, fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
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
    order:    { type: Object,   default: null },   // 목록 행 ( purchase_order_idx 로 다시 조회 )
    preset:   { type: Object,   default: null },   // 새 발주에 담을 구매요청 품목 { lines: [ requestLines ], suppliers } ( 11-30 · 공구 요청 탭 )
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },   // 저장 후 ( 저장된 발주, 경고 )
});
const emit = defineEmits(['close']);

// 품목 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const lineColumns = computed(() => [
    { key: 'no',       label: '#',           width: 'w-10' },
    { key: 'item',     label: '품목',        align: 'left', required: true },
    { key: 'qty',      label: '수량',        width: 'w-32', align: 'right', required: true },
    { key: 'unit',     label: '단위',        width: 'w-14' },
    { key: 'price',    label: '단가',        width: 'w-32', align: 'right' },
    { key: 'amount',   label: '금액',        width: 'w-32', align: 'right' },
    { key: 'due',      label: '입고 예정일', width: 'w-40', required: true },
    { key: 'received', label: '입고',        width: 'w-24', align: 'right', show: isEdit.value },
    { key: 'remark',   label: '비고',        width: 'w-48', align: 'left' },
    { key: 'del',      label: '',            width: 'w-10', show: !readonly.value },
]);

const isEdit = computed(() => !!props.order?.purchase_order_idx);

const TABS = [
    { key: 'basic', label: '기본' },
    { key: 'calc',  label: '계산' },   // 11-20 · 고칠 수 있을 때만
    { key: 'files', label: '첨부' },
];
const tab       = ref('basic');
const tabs      = computed(() => TABS.filter(t => t.key !== 'calc' || !readonly.value));
const fileCount = ref(0);

const statusChoices = ORDER_STATUSES.filter(s => EDITABLE_STATUSES.includes(s.value));

// ---- 폼 ----
let keySeq = 0;
const blankLine = () => ({
    _key: ++keySeq, purchase_order_line_idx: null, item_idx: '', item_code: '', item_name: '', spec_unit: '',
    qty: '', unit_price: 0, due_date: '', received_qty: 0, locked: false, min_qty: 0, remark: '',
    sources: [], _open: false,   // 출처 수주 줄 [ { sales_order_line_idx, qty( 그 수주의 몫 ), label } ] ( 수주 자재에서 · 합쳐서 담으면 여럿 · 11-24 )
    requests: [],                // 출처 구매요청 [ { purchase_request_line_idx, qty, label } ] ( 11-30 )
});

// ---- 구매처가 다른 공구 ( 11-30 ) — 요청에서 담은 줄만 · 품목에 등록 구매처가 있는데 고른 구매처가 없으면 ----
const suppliers = ref({});   // { item_idx: [ { partner_idx, partner_name, is_main } ] }
const mismatch = (l) => l.requests?.length > 0 && form.partner_idx !== '' && form.partner_idx !== null
    && (suppliers.value[l.item_idx]?.length ?? 0) > 0 && !suppliers.value[l.item_idx].some(p => Number(p.partner_idx) === Number(form.partner_idx));
const mismatchCount = computed(() => form.lines.filter(mismatch).length);
async function loadSuppliers() {
    const ids = [...new Set(form.lines.filter(l => l.requests.length && l.item_idx).map(l => Number(l.item_idx)))].filter(id => !(id in suppliers.value));
    if (!ids.length) return;
    try {
        const { data } = await window.axios.get(route('purchase.order.itemSuppliers'), { params: { item_idxs: ids } });
        suppliers.value = { ...suppliers.value, ...(data.suppliers ?? {}) };
    } catch (e) { /* 못 불러와도 발주는 그대로 */ }
}
// 요청 품목을 담아 새로 열 때 : 줄 · 발주명 · 구매처( 담은 품목 모두에 등록된 구매처 — 주 거래처 먼저 · 없으면 첫 품목의 주 거래처 )
function applyPreset(p) {
    suppliers.value = { ...(p.suppliers ?? {}) };
    form.lines = (p.lines ?? []).map(r => ({
        ...blankLine(), item_idx: r.item_idx, item_code: r.item_code, item_name: r.item_name, item_spec: r.item_spec, spec_unit: r.spec_unit,
        qty: String(r.remain_qty), unit_price: Number(r.std_buy_price ?? 0), due_date: r.need_date && r.need_date >= today.value ? r.need_date : '',
        requests: [{ purchase_request_line_idx: r.purchase_request_line_idx, qty: r.remain_qty, label: `구매요청 ${r.request_no}${r.need_date ? ` · 필요일 ${r.need_date}` : ''}` }],
    }));
    const nos = [...new Set((p.lines ?? []).map(r => r.request_no))];
    form.order_name = `구매요청 ${nos.slice(0, 3).join(', ')}${nos.length > 3 ? ` 외 ${nos.length - 3}건` : ''}`.slice(0, 100);
    const lists = form.lines.map(l => suppliers.value[l.item_idx] ?? []).filter(x => x.length);
    const common = lists.length ? lists[0].find(c => lists.every(list => list.some(x => x.partner_idx === c.partner_idx))) : null;
    const pick = common ?? lists[0]?.[0] ?? null;
    if (pick && partners.value.some(pp => Number(pp.partner_idx) === Number(pick.partner_idx))) form.partner_idx = pick.partner_idx;
    sortLines();
    applyPartnerPrices(form.lines);
}

const form = reactive({
    purchase_order_idx: props.order?.purchase_order_idx ?? null,
    order_no:        '',
    order_date:      '',
    partner_idx:     '',
    partner_name:    '',
    order_name:      '',
    status:          'CONFIRMED',
    approval_status: 'NONE',   // 결재 ( 12-21 ) — NONE · PENDING · APPROVED · REJECTED
    approval:        null,     // 결재 진행 ( ApprovalService::progress )
    remark:          '',
    locked:          false,
    lines:           [],
});

const editableStatus = computed(() => EDITABLE_STATUSES.includes(form.status));
const readonly       = computed(() => !props.canWrite || !editableStatus.value || form.approval_status === 'PENDING');   // 결재 중에는 못 고친다 ( 회수하면 고친다 )

// 결재 ( 12-21 · A안 — 결재 승인 = 확정 ) : 결재를 켜면 미확정 발주는 [결재 요청]으로만 확정된다
const approvalRequired = ref(false);
const approvalLocked   = computed(() => approvalRequired.value && form.status === 'DRAFT');
const approvalNote     = computed(() => ({
    PENDING:  { text: '결재 중 — 승인되면 확정됩니다',            cls: 'text-amber-700' },
    REJECTED: { text: '반려 — 고쳐서 다시 결재 요청하세요',       cls: 'text-red-600' },
}[form.approval_status] ?? { text: '결재 승인되면 확정됩니다', cls: 'text-gray-500' }));
const draftComment = ref('');
const SHOW_DRAFT_COMMENT = false;   // 상신 의견 칸 — 일단 숨김 ( 12-22 사용자 요청 · true 로 바꾸면 다시 보인다 )
const orderLocked    = computed(() => form.locked);   // 입고된 줄이 있으면 구매처 고정
// # · 품목 · 수량 · 단위 · 단가 · 금액 · 입고 예정일 · 비고 = 8 ( + 입고 · 삭제 )

// ---- 선택지 ----
const partners = ref([]);
const today    = ref('');



// 품목 고르기 : 사용 중 전부( 자재 먼저 · 제품은 배지 ) · 발주단가 함께 ( 서버에서 30개씩 )
// 발주할 수 있는 품목 = 조달 구분이 구매인 것 ( 자재 · 제품 상관없이 — 품목관리 · 11-13 )
const ITEM_REMOTE = { use: 'PURCHASE', extra: ['std_buy_price'] };

// 품목을 고르면( 고른 줄 ) 단위 · 발주단가를 채운다 → 구매처가 정해져 있고 품목 「거래처」 탭에 그 구매처 단가가 있으면 그 단가로 ( 11-25 )
function onItemPicked(line, it) {
    if (!it) return;
    line.item_spec  = it.spec;
    line.item_code  = it.item_code;
    line.item_name  = it.item_name;
    line.spec_unit  = it.spec_unit;
    line.unit_price = Number(it.std_buy_price ?? 0);
    if (it.item_idx) line.item_idx = it.item_idx;   // select 가 v-model 보다 먼저 올 수 있다 → 단가 찾기 전에 품목을 맞춰 둔다
    applyPartnerPrices([line]);
}

// ---- 구매처 단가 ( 11-25 ) — 품목 「거래처」 탭의 이 구매처 단가 ----
//   있는 품목만 바꾸고 없는 품목은 그대로 ( 기본 발주단가 · 손으로 고친 값 ) · 저장된 발주를 불러올 때는 부르지 않는다
async function applyPartnerPrices(lines, { notify = false } = {}) {
    const partnerIdx = form.partner_idx;
    const targets = lines.filter(l => l.item_idx !== '' && l.item_idx !== null);
    if (readonly.value || partnerIdx === '' || partnerIdx === null || !targets.length) return;
    try {
        const { data } = await window.axios.get(route('purchase.order.partnerPrices'), {
            params: { partner_idx: partnerIdx, item_idxs: [...new Set(targets.map(l => Number(l.item_idx)))] },
        });
        if (form.partner_idx !== partnerIdx) return;   // 그 사이 구매처를 또 바꿨다
        const prices = data.prices ?? {};
        let n = 0;
        targets.forEach(l => {
            const p = prices[l.item_idx];
            if (p !== undefined && p !== null && Number(l.unit_price) !== Number(p)) { l.unit_price = Number(p); n++; }
        });
        if (notify && n) showFlash(`구매처 단가 ${n}건을 적용했습니다.`);
    } catch (e) {
        // 단가를 못 불러와도 발주는 그대로 ( 손으로 넣으면 된다 )
    }
}
// 구매처를 고르거나 바꾸면 : 이미 넣은 품목 줄에 그 구매처 단가를 ( 있는 것만 )
function onPartnerChange() {
    applyPartnerPrices(form.lines, { notify: true });
}

// ---- 줄 ----
const bulkDue = ref('');

function addLine() {
    const l = blankLine();
    l.due_date = bulkDue.value || '';
    form.lines.push(l);
}
// ---- 품목 여러 개 ( 11-27 · 수주와 같은 창 ) — 품목 칸과 같은 조건( 조달 구분 = 구매 ) · 빈 줄부터 채우고 모자라면 줄을 더한다
//   입고 예정일 일괄 값이 있으면 그 날짜 · 다 넣은 뒤 구매처 단가를 한 번에 ( 있는 것만 )
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 여러 개 추가',
        remote: ITEM_REMOTE, showType: true, multiple: true,
        onPickMany: (items) => {
            const touched = [];
            for (const it of items) {
                let line = form.lines.find(x => (x.item_idx === '' || x.item_idx === null) && !x.locked && !x.sources.length);
                if (!line) {
                    addLine();
                    line = form.lines[form.lines.length - 1];
                }
                Object.assign(line, {
                    item_idx: it.item_idx, item_code: it.item_code, item_name: it.item_name, item_spec: it.spec,
                    spec_unit: it.spec_unit, unit_price: Number(it.std_buy_price ?? 0),
                });
                touched.push(line);
            }
            applyPartnerPrices(touched);
            if (items.length) showFlash(`품목 ${items.length}개를 더했습니다. 수량을 넣으세요.`);
        },
    }, { size: 'xl' });
}

// ---- 수주 자재에서 ----
const modalStore = useModalStore();
function openOrderMaterials() {
    modalStore.open(OrderMaterialPicker, {
        purchaseOrderIdx: form.purchase_order_idx,
        existing: form.lines.flatMap(l => l.sources.map(s => `${s.sales_order_line_idx}:${l.item_idx}`)),
        onPick: addFromOrders,
        modalTitle: '수주 자재에서 발주',
    }, { size: 'full' });   // 오른쪽 「선택한 것」 칸까지 ( 12-11 )
}
// 고른 수주 자재 → 발주 줄 — 빈 줄은 먼저 지운다
//   [담기]        : 수주 줄마다 따로 · 수량 = 남은 소요 · 단가 = 발주단가
//   [합쳐서 담기] : 자재마다 한 줄 · 수량 = 남은 소요 합 ( 12-15 · 전에는 − 현재고 — 이 수주 몫 재고까지 빼 모자란 몫을 못 담았다 ) · 출처 = 묶은 수주 줄( 몫 = 남은 소요 ) ( 11-24 )
const srcLabel = (r) => `${r.order_no} #${r.line_no} · ${withSpec(itemLabel({ item_code: r.product_code, item_name: r.product_name }), r.product_spec)}`;
function addFromOrders(rows, merged = false) {
    form.lines = form.lines.filter(l => l.item_idx !== '' || l.purchase_order_line_idx);
    const base = (r) => ({ ...blankLine(), item_idx: r.item_idx, item_code: r.item_code, item_name: r.item_name, item_spec: r.item_spec, spec_unit: r.spec_unit,
        unit_price: Number(r.std_buy_price ?? 0), due_date: bulkDue.value || '' });
    if (!merged) {
        rows.forEach(r => form.lines.push({ ...base(r), qty: r.remain_qty > 0 ? String(r.remain_qty) : '',
            sources: [{ sales_order_line_idx: r.sales_order_line_idx, sales_order_idx: r.sales_order_idx, qty: r.remain_qty, label: srcLabel(r) }] }));
    } else {
        const by = new Map();
        rows.forEach(r => { if (!by.has(r.item_idx)) by.set(r.item_idx, []); by.get(r.item_idx).push(r); });
        by.forEach(g => {
            const need = Math.round(g.reduce((s, r) => s + Math.max(0, Number(r.remain_qty) || 0), 0) * 1e6) / 1e6;
            form.lines.push({ ...base(g[0]), qty: need > 0 ? String(need) : '', _open: false,
                sources: g.map(r => ({ sales_order_line_idx: r.sales_order_line_idx, sales_order_idx: r.sales_order_idx, qty: Math.max(0, Number(r.remain_qty) || 0), label: srcLabel(r) })) });
        });
    }
    sortLines();
    errors.value = {};
    applyPartnerPrices(form.lines);   // 구매처 단가 ( 11-25 )
}
// [계산] 탭에서 고른 자재 → 발주 줄 ( 수량 = 발주 수량 · 단가 = 발주단가 · 입고 예정일 = 일괄 ) — 이미 있는 품목은 패널이 거른다 · 빈 줄은 먼저 지운다
const { showFlash } = useToast();
function addFromCalc(rows) {
    form.lines = form.lines.filter(l => l.item_idx !== '' || l.purchase_order_line_idx);
    rows.forEach(r => {
        form.lines.push({
            ...blankLine(),
            item_idx: r.item_idx, item_code: r.item_code, item_name: r.item_name, item_spec: r.item_spec, spec_unit: r.spec_unit,
            qty: String(r.order_qty), unit_price: Number(r.std_buy_price ?? 0), due_date: bulkDue.value || '',
        });
    });
    sortLines();
    errors.value = {};
    applyPartnerPrices(form.lines);   // 구매처 단가 ( 11-25 )
    showFlash(rows.length === 1 ? `발주 품목에 추가했습니다 : ${itemLabel(rows[0])}` : `자재 ${rows.length}건을 발주 품목에 추가했습니다.`);
}
// 품목 줄 정렬 ( 11-24 ) — 품번 → 입고 예정일 → 원래 순서 ( 수주 자재에서 가져온 줄도 수주가 아니라 품목별로 ) · 품목을 안 고른 줄은 뒤로
//   불러올 때 · 수주 자재 · 계산에서 담을 때만 ( 손으로 고치는 중에는 줄이 움직이지 않게 ) — 저장하면 이 순서가 줄 번호
function sortLines() {
    const keyed = form.lines.map((l, i) => ({ l, i }));
    keyed.sort((a, b) => {
        const ca = a.l.item_code || '', cb = b.l.item_code || '';
        if (!ca !== !cb) return ca ? -1 : 1;
        if (ca !== cb) return ca.localeCompare(cb);
        const da = a.l.due_date || '', db = b.l.due_date || '';
        if (da !== db) return da < db ? -1 : 1;
        return a.i - b.i;
    });
    form.lines = keyed.map(x => x.l);
}
// 수주 연결 끊기 — 그 수주만 ( 다 끊으면 일반 줄 )
function unlinkSource(l, k) {
    l.sources.splice(k, 1);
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
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

const lineError = (i, f) => errors.value[`lines.${i}.${f}`]?.[0] ?? '';

const saved = ref(null);   // 불러온( 저장된 ) 발주 — 발주서 출력용
// 발주서 미리보기 · 인쇄 ( 저장된 내용 기준 )
function openSheet() {
    modalStore.open(PurchaseOrderPreview, { modalTitle: `발주서 [ ${saved.value.order_no} ]`, ids: [saved.value.purchase_order_idx] }, { size: 'xl' });
}

function fillForm(o) {
    saved.value = o;
    Object.assign(form, {
        purchase_order_idx: o.purchase_order_idx,
        order_no:        o.order_no,
        order_date:      o.order_date,
        partner_idx:     o.partner_idx,
        partner_name:    o.partner_name,
        order_name:      o.order_name ?? '',
        status:          o.status,
        approval_status: o.approval_status ?? 'NONE',
        approval:        o.approval ?? null,
        remark:          o.remark ?? '',
        locked:          o.locked === true,
        lines:           (o.lines ?? []).map(l => ({ ...blankLine(), ...l, sources: l.sources ?? [], requests: l.requests ?? [], remark: l.remark ?? '' })),
    });
    sortLines();
    loadSuppliers();
}

onMounted(async () => {
    try {
        const reqs = [window.axios.get(route('purchase.order.formData'))];
        if (isEdit.value) reqs.push(window.axios.get(route('purchase.order.show', form.purchase_order_idx)));
        const [fd, show] = await Promise.all(reqs);
        partners.value = fd.data.partners ?? [];
        today.value    = fd.data.today;
        approvalRequired.value = fd.data.approval_required === true;
        if (approvalRequired.value && !show) form.status = 'DRAFT';   // 새 발주는 미확정으로 — 결재 승인되면 확정 ( 12-21 )

        if (show) {
            fillForm(show.data.order);
        } else {
            form.order_date = today.value;
            if (props.preset?.lines?.length) applyPreset(props.preset);
            else form.lines.push(blankLine());
        }
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '발주를 찾을 수 없습니다. 목록을 새로고침하세요.' : '발주 정보를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

// ---- 저장 ----
//   request : [결재 요청] — 저장하고 바로 결재 요청 ( 12-21 ) · 요청이 막히면 저장만 된 채로 닫는다 ( 새 발주면 번호가 생겼다 )
async function save({ request = false } = {}) {
    // 수량 0 · 빈칸은 보내지 않고 그 줄에 바로 ( 11-30 )
    const qErr = qtyErrors(form.lines);
    if (Object.keys(qErr).length) { errors.value = qErr; errorMsg.value = ''; return; }
    saving.value   = true;
    errors.value   = {};
    errorMsg.value = '';
    try {
        const payload = {
            purchase_order_idx: form.purchase_order_idx,
            order_date:      form.order_date,
            partner_idx:     form.partner_idx === '' ? null : Number(form.partner_idx),
            order_name:      form.order_name || null,
            status:          form.status,
            remark:          form.remark || null,
            lines: form.lines.map(l => ({
                purchase_order_line_idx: l.purchase_order_line_idx,
                item_idx:   l.item_idx === '' ? null : Number(l.item_idx),
                qty:        l.qty === '' ? null : l.qty,
                unit_price: l.unit_price === '' ? 0 : l.unit_price,
                due_date:   l.due_date || null,
                remark:     l.remark || null,
                sources: l.sources.map(s => ({ sales_order_line_idx: s.sales_order_line_idx, qty: l.sources.length > 1 ? s.qty : null })),   // 출처 하나 = 몫은 줄 수량( 서버 )
                requests: l.requests.map(q => ({ purchase_request_line_idx: q.purchase_request_line_idx, qty: l.requests.length > 1 ? q.qty : null })),   // 구매요청 ( 11-30 ) — 하나면 줄 수량
            })),
        };
        const { data } = await window.axios.post(route('purchase.order.save'), payload);
        await flushAttach(data.order?.purchase_order_idx);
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

// ---- 결재 ( 12-21 · A안 ) — 요청 · 회수는 이 화면 권한 · 승인 · 반려는 ApprovalDecide( 결재함 주소 · 지금 단계 결재자 ) ----
async function requestAfterSave(data) {
    const no = data.order?.order_no;
    try {
        await window.axios.post(route('purchase.order.requestApproval'), { purchase_order_idx: data.order.purchase_order_idx, comment: draftComment.value || null });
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
        const { data } = await window.axios.post(route('purchase.order.recallApproval'), { purchase_order_idx: form.purchase_order_idx });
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
    props.onSaved?.(saved.value, [], { silent: true });
    emit('close');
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
    const body = { purchase_order_idx: form.purchase_order_idx };
    if (form.order_date !== dateSnap.order_date) body.order_date = form.order_date;
    form.lines.forEach((l, i) => { if (l.due_date !== dateSnap.lines[i]) body[`due_${l.purchase_order_line_idx}`] = l.due_date || ''; });
    if (Object.keys(body).length === 1) { dateEditing.value = false; return; }   // 바뀐 것 없음
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('purchase.order.editDate'), body);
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
                const i = m ? form.lines.findIndex(l => Number(l.purchase_order_line_idx) === Number(m[1])) : -1;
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

// 출처 수주 열기 ( 발주 줄의 「수주 SO-… #n」 — 11-25 ) — 보기 전용 ( 고치는 것은 수주관리에서 ) · 수주 창의 작업지시 칸에서 지시까지 이어서 볼 수 있다
function openSourceOrder(s) {
    const no = String(s.label ?? '').split(' ')[0];
    modalStore.open(
        SalesOrderForm,
        { order: { sales_order_idx: s.sales_order_idx }, canWrite: false, modalTitle: `수주 상세 [ ${no} ]` },
        { size: 'xl' }
    );
}

function handleError(e, fallback) {
    const status = e.response?.status;
    if (status === 422) {
        errors.value = e.response.data.errors || {};
        // 줄 · 머리 칸에 붙지 않는 오류( status 등 )는 위에 모아 보여 준다
        const shown = /^(order_date|partner_idx|order_name|lines(\.\d+\.\w+)?)$/;
        const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
        if (other.length) errorMsg.value = other.join('\n');
        tab.value = 'basic';
    } else if (status === 403) {
        errorMsg.value = '권한이 없습니다.';
    } else if (status === 404) {
        errorMsg.value = '발주를 찾을 수 없습니다. 목록을 새로고침하세요.';
    } else {
        errorMsg.value = fallback;
    }
}
</script>
