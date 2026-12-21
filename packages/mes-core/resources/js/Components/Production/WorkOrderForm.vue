<!-- 작업지시서 등록 / 수정 ( PRD-03 ) — 모달 본체. docs/screens/50-생산.md §3 · "1단계 보완" B-4
     - 지시서 칸 : 착수 예정 · 생산 기한 · 담당 · 비고 — 모든 품목 줄에 적용 ( 줄마다 두지 않음 )
     - 품목 줄 : 줄 하나 = 지금의 작업지시 하나. 왼쪽 목록에서 고르면 오른쪽에 그 줄의 탭( WorkOrderLinePanel )
     - [+ 품목] 빈 줄 / [+ 수주 품목] 큰 찾기 창( OrderLinePick · 12-08 )에서 확정 수주 줄을 여럿 골라 같은 품목 줄이 있으면 병합, 품목을 안 고른 빈 줄이 있으면 그 줄에 채움, 없으면 새 줄
     - 줄 목록 · 줄 탭 내용은 모달 높이 안에서 각자 스크롤 ( 지시서 칸 · 아래 버튼은 고정 )
     - 저장 : 지시서 + 줄 전부 한 번에 ( 하나라도 틀리면 전부 취소 ) · 생산 LOT 는 줄마다 서버가 발급
     - 취소 : [줄 취소] 대기 줄 하나 / [지시서 취소] 모든 줄이 대기일 때 전부 ( 저장 안 한 줄은 ✕ 로 지움 )
     - 수주에서 열면( prefill ) 그 수주 줄을 담은 줄 하나짜리 지시서
     - 생산계획에서 열면( prefill.lines ) 계획마다 줄 하나 ( 출처 계획 · 그 계획의 수주 줄 · 남은 계획 수량 ) · 착수 = 가장 이른 시작일 · 기한 = 가장 늦은 완료 예정일
     - 부적합품 처리에서 열면( prefill.rework · 12-09 ) 그 불량의 재생산 지시 — 품목 · 수주는 바꿀 수 없다
       재작업( REWORK · 12-21 ) : 공정 = prefill.ops( 원래 지시의 고른 공정 ~ 끝 ) · 자재 없음 · 반제품 함께 지시 안 함
     - 반제품 함께 지시 ( 기본 켬 · 11-10 ) : 완제품 줄을 담으면 BOM 의 하위 반제품( 만드는 것만 · 깊은 것부터 ) 재고 지시 줄을 그 위에 → 줄 번호 1 반제품 · 2 완제품
       반제품 재고가 충분하면 체크를 끄거나 그 줄만 ✕ · 수량은 완제품 1개당 × 완제품 수량 ( 손대지 않으면 따라간다 ) · 재고 부족 경고는 없다 ( 자재출고에서 막힌다 )
       저장하면 반제품 지시에 부모( 그 완제품 지시 — parent_work_order_idx )가 남는다 ( 이력 · 수주 수량과 무관 ) → 다시 열어도 '0N 완제품 용'
     - 완료 지시서 : 아래 [수정]으로 착수 예정일 · 생산 기한 칸만 열어 [저장] ( 품목 줄에도 복사 · 11-25 )
     - 날짜 변경 이력 ( 11-27 ) : 착수 예정일 · 생산 기한이 바뀐 적이 있으면 생산 기한 이름 옆 「변경 이력 N」 → WorkOrderDateLogModal -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">

        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
            <p v-if="lotRuleMissing" class="mb-3 px-3 py-2 rounded border border-amber-200 bg-amber-50 text-xs text-amber-800">
                생산 기준( 생산일 · 종료일 ) LOT 규칙이 없습니다. LOT규칙관리에서 등록해야 작업지시를 저장할 수 있습니다.
            </p>

            <!-- 지시서 칸 — 지시서 번호 · 상태는 수정 창에서만 ( 12-16 · 등록할 때는 아직 없는 값 ) -->
            <div class="flex flex-wrap items-start gap-x-4 gap-y-3 shrink-0">
                <div v-if="isEdit" class="w-36">
                    <label class="lbl">지시서 번호</label>
                    <p class="h-[30px] flex items-center text-gray-700">{{ sheet.sheet_no || '저장할 때 매깁니다' }}</p>
                </div>
                <div v-if="isEdit" class="w-20">
                    <label class="lbl">상태</label>
                    <div class="h-[30px] flex items-center gap-2">
                        <span class="font-semibold" :style="{ color: woStatusColor(sheet.status) }">{{ woStatusLabel(sheet.status) }}</span>
                    </div>
                </div>
                <div class="w-44">
                    <label class="lbl">착수 예정일 <span class="text-red-500">*</span></label>
                    <BaseDatePicker v-model="sheet.start_date" class="w-full" :disabled="!sheetEditable && !dateEditing" />
                    <p v-if="errors.start_date" class="err">{{ errors.start_date[0] }}</p>
                </div>
                <div class="w-44">
                    <label class="lbl">생산 기한 <span class="text-red-500">*</span>
                        <button v-if="sheet.sheet_idx && sheet.date_changes > 0" type="button" class="ml-1 text-[11px] font-normal text-amber-700 hover:underline"
                            title="착수 예정일 · 생산 기한을 바꾼 기록" @click="openDateLogs">변경 이력 {{ sheet.date_changes }}</button>
                    </label>
                    <BaseDatePicker v-model="sheet.due_date" class="w-full" :disabled="!sheetEditable && !dateEditing" />
                    <p v-if="errors.due_date" class="err">{{ errors.due_date[0] }}</p>
                    <p v-else-if="sheet.due_date && sheet.start_date && sheet.due_date < sheet.start_date" class="text-[11px] text-amber-600">착수 예정일보다 앞입니다</p>
                </div>
                <!-- 달력에서 배치 ( 11-12 ) : 생산계획 달력 위에 이 지시서를 올려 보고 날짜를 정한다 → 착수 예정일 · 생산 기한 칸에 -->
                <div class="w-32">
                    <label class="lbl">일정</label>
                    <BaseButton variant="secondary" class="w-full" :title="`생산계획 ${placeIn === 'table' ? '테이블' : '달력'} 위에 이 지시서를 올려 보고 착수 예정일 · 생산 기한을 정합니다`" @click="openCalendar">{{ placeIn === 'table' ? '테이블' : '달력' }}에서 {{ sheetEditable ? '배치' : '보기' }}</BaseButton>
                </div>
                <div class="w-32">
                    <label class="lbl">담당자</label>
                    <UserSelect v-model="sheet.manager_idx" :users="ctx.workers" empty-label="—" placeholder="" class="w-full" :disabled="!sheetEditable" />
                </div>
                <div class="w-full">
                    <label class="lbl">비고</label>
                    <textarea v-model="sheet.remark" rows="1" class="base-input w-full" :class="!sheetEditable ? 'resize-none': 'resize-y'" :disabled="!sheetEditable"></textarea>
                </div>
            </div>

            <!-- 품목 줄 -->
            <div class="flex gap-4 flex-1 min-h-0 mt-4">
                <!-- 줄 목록 -->
                <!-- 너비 320px ( 11-18 — 240 에서는 품목 · LOT 가 잘렸다 ) · 품목 이름은 두 줄까지 -->
                <div class="w-80 shrink-0 flex flex-col self-start max-h-full">
                <div class="flex items-center gap-2 h-9 shrink-0">
                    <span class="text-xs font-semibold text-gray-500">품목 리스트</span>
                    <span class="text-xs text-gray-400">( {{ lines.length }} )</span>
                    <p v-if="errors.lines" class="err truncate" :title="errors.lines[0]">{{ errors.lines[0] }}</p>
                </div>
                <div class="min-h-0 border rounded overflow-y-auto">
                    <button v-for="(l, i) in lines" :key="l._key" type="button"
                        class="w-full text-left px-3 py-3 border-b last:border-b-0 transition-colors"
                        :class="selected === i ? 'bg-blue-50' : 'hover:bg-gray-50'"
                        @click="selected = i">
                        <div class="flex items-start gap-1.5">
                            <span class="shrink-0 text-xs text-gray-400 leading-5">{{ String(i + 1).padStart(2, '0') }}</span>
                            <span class="flex-1 min-w-0 font-medium leading-5 line-clamp-2 break-words" :class="l.status === 'CANCELED' ? 'line-through text-gray-400' : ''" :title="lineItemText(l)">{{ lineItemText(l) || '( 품목 선택 )' }}</span>
                            <span v-if="lineHasError(i)" class="text-red-500">•</span>
                            <button v-if="!l.work_order_idx && sheetEditable" type="button" class="text-gray-400 hover:text-red-500" title="저장 안 한 품목 지우기" @click.stop="removeLine(i)">✕</button>
                        </div>
                        <div v-if="l._semiOf || l.parent_work_order_idx || l.item_kind === 'SEMI'" class="flex items-center gap-1.5 mt-1.5 text-[11px] text-gray-500">
                            <span class="shrink-0 whitespace-nowrap px-1 rounded bg-violet-50 text-violet-600">반제품</span>
                            <span v-if="semiParentNo(l)" class="truncate">{{ semiParentNo(l) }} 용</span>
                            <span v-if="l._semiStock !== null" class="ml-auto shrink-0" :class="l._semiStock >= num(l.target_qty) ? 'text-emerald-600' : ''">재고 {{ fmt(l._semiStock) }}</span>
                        </div>
                        <div class="flex items-center gap-2 mt-1.5 text-xs text-gray-500">
                            <!-- 지시 수량 + 단위 · LOT ( 12-02 · 실제 LOT 번호가 있을 때만 — 실적마다 생기는 방식은 표시 안 함 ) -->
                            <span v-if="l.rework" class="shrink-0 whitespace-nowrap px-1 rounded bg-amber-50 text-amber-700">{{ l.rework.type === 'REWORK' ? '재작업' : '재생산' }}</span>
                            <span class="shrink-0">{{ l.target_qty ? `${fmt(l.target_qty)} ${l.spec_unit || ''}`.trim() : '—' }}</span>
                            <span v-if="l.lot_no && l.lot_no !== '실적마다 생성'" class="min-w-0 truncate" :title="`LOT ${l.lot_no}`">LOT {{ l.lot_no }}</span>
                            <span class="ml-auto shrink-0 whitespace-nowrap font-semibold" :style="{ color: woStatusColor(l.status) }">{{ woStatusLabel(l.status) }}</span>
                        </div>
                    </button>
                    <p v-if="!lines.length" class="px-3 py-4 text-center text-xs text-gray-400">[+ 품목] 또는 [+ 수주 품목]으로 품목을 넣으세요.</p>
                </div>
                </div>

                <!-- 선택한 줄 -->
                <div class="relative flex-1 min-w-0 min-h-0 flex flex-col">
                    <!-- 품목 더하기 : 탭( 기본 · 공정 … ) 줄의 오른쪽 끝 ( 12-08 ) — 품목이 하나도 없어 탭이 없을 때도 같은 자리 -->
                    <div v-if="sheetEditable" class="absolute right-0 top-0 z-10 flex items-center gap-2">
                        <label class="inline-flex items-center gap-1 mr-1 text-xs text-gray-600 cursor-pointer select-none"
                            title="완제품을 담을 때 BOM 의 하위 반제품 지시( 재고 지시 )을 그 위에 함께 넣습니다. 반제품 재고가 충분하면 끄거나 그 품목만 ✕ 로 빼세요.">
                            <input type="checkbox" class="base-checkbox w-3.5 h-3.5" v-model="withSemi" />
                            반제품 함께 지시
                        </label>
                        <BaseButton size="sm" variant="secondary" @click="addLine">+ 품목</BaseButton>
                        <BaseButton size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 품목 여러 개</BaseButton>
                        <BaseButton size="sm" variant="secondary" title="확정 수주 품목을 찾아 체크해 한 번에 여러 개" @click="openOrderLines">+ 수주 품목</BaseButton>
                    </div>
                    <WorkOrderLinePanel v-if="current" class="flex-1" :line="current" :ctx="ctx" :can-write="canWrite" :is-edit="isEdit" :errors="currentErrors" @issue="goIssue" />
                </div>
            </div>
        </template>

        <ModalFooter>
            <div class="flex-1"></div>
            <BaseButton v-if="canDelete && current?.work_order_idx && current.status === 'WAIT'" variant="danger" size="sm" :disabled="busy" @click="cancelLine">품목 취소</BaseButton>
            <BaseButton v-if="canDelete && sheet.sheet_idx && ['WAIT'].includes(sheet.status)" variant="danger" size="sm" :disabled="busy" @click="cancelSheet">지시서 취소</BaseButton>
            <!-- 완료 지시서 : [수정] → 날짜 칸만 열림 → [취소] [저장] ( 11-25 ) -->
            <template v-if="dateEditing">
                <span class="text-xs text-blue-600">착수 예정일 · 생산 기한만 고칠 수 있습니다.</span>
                <BaseButton variant="secondary" size="sm" :disabled="saving" @click="cancelDateEdit">취소</BaseButton>
                <BaseButton variant="primary" size="sm" :disabled="saving" @click="saveDateEdit">{{ saving ? '저장 중…' : '저장' }}</BaseButton>
            </template>
            <BaseButton v-else-if="canWrite && sheet.sheet_idx && sheet.status === 'DONE'" variant="secondary" size="sm" :disabled="busy" @click="startDateEdit">수정</BaseButton>
            <BaseButton v-if="sheetEditable" variant="primary" size="sm" :disabled="saving || loading || lotRuleMissing" @click="save">
                {{ saving ? '저장 중…' : (isEdit ? '저장' : '등록') }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { router } from '@inertiajs/vue3';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import WorkOrderDateLogModal from '@core/Components/Production/WorkOrderDateLogModal.vue';
import WorkOrderLinePanel from '@core/Components/Production/WorkOrderLinePanel.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import OrderLinePick from '@core/Components/Production/OrderLinePick.vue';
import WorkOrderCalendar from '@core/Components/Production/WorkOrderCalendar.vue';
import PlanTablePlacer from '@core/Components/Production/PlanTablePlacer.vue';
import { useToast } from '@core/Composables/useToast';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { woStatusLabel, woStatusColor } from '@core/Components/Production/productionCodes';
import { blankLine, lineFromServer, applyItemDefaults, linePayload, sameRouting, finishInfo, toOps } from '@core/Components/Production/workOrderLine';
import Swal from 'sweetalert2';
import { fmtNum, itemLabel, withSpec } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    order:     { type: Object,   default: null },   // { sheet_idx, work_order_idx? } — 있으면 수정 ( work_order_idx 는 처음 고를 줄 )
    prefill:   { type: Object,   default: null },   // 수주에서 { item_idx, target_qty, sources: [...] } → 줄 하나 / 생산계획에서 { lines: [ { …, production_plan_idx, plan_no, start_date, end_date } ], start_date, due_date } → 계획마다 줄
    placeIn:   { type: String,   default: 'calendar' },   // 일정 배치 창 : calendar 달력 · table 테이블 ( 생산계획관리 ( 테이블 ) 에서 열 때 · 12-17 )
    canWrite:  { type: Boolean,  default: false },
    canDelete: { type: Boolean,  default: false },
    onSaved:   { type: Function, default: null },   // ( 저장된 지시서, 경고 )
});
const emit = defineEmits(['close']);

const isEdit = computed(() => !!props.order?.sheet_idx);

const sheet = reactive({ sheet_idx: props.order?.sheet_idx ?? null, sheet_no: '', status: 'WAIT', start_date: '', due_date: '', manager_idx: '', remark: '', date_changes: 0 });
const lines    = ref([]);
const selected = ref(0);
const current  = computed(() => lines.value[selected.value] ?? null);

// 지시서가 완료 · 취소가 아니면 지시서 칸 · 줄 추가를 고칠 수 있다 ( 줄 내용은 줄 상태 규칙 — 패널 )
const sheetEditable = computed(() => props.canWrite && ['WAIT', 'RUN'].includes(sheet.status));

// ---- 선택지 ( 줄 패널과 함께 ) ----
const ctx = reactive({ routings: [], processes: [], workers: [], warehouses: [], lot: { enabled: true, rules: [] }, issueUrl: null, runQtyDefault: '' });
const lotRuleMissing = computed(() => ctx.lot.enabled && !ctx.lot.rules.length && !lines.value.some(l => l.lot_no));

const num = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const fmt = (v) => fmtNum(num(v));   // 빈 칸 · 글자는 0 ( 입력 칸용 ) — 모양은 공용 fmtNum
// 줄 이름 : 고를 때 · 불러올 때 정한 품목 이름( savedItem ) — 품목 목록을 받아 두지 않는다 ( 서버 모드 ItemPicker )
const lineItemText = (l) => (l.item_idx ? l.savedItem || `#${l.item_idx}` : '');
const lineLabel = (l) => `${String(lines.value.indexOf(l) + 1).padStart(2, '0')} ${lineItemText(l)}`;

// ---- 달력에서 배치 ( 11-12 ) — 정한 날짜는 지시서 칸에만 넣는다 ( DB 저장은 아래 [저장] ) ----
const modalStore = useModalStore();
function openCalendar() {
    const named = lines.value.filter(l => l.item_idx);
    modalStore.open(props.placeIn === 'table' ? PlanTablePlacer : WorkOrderCalendar, {
        modalTitle: `작업지시 일정 배치${sheet.sheet_no ? ` [ ${sheet.sheet_no} ]` : ''}`,
        startDate: sheet.start_date || '', dueDate: sheet.due_date || '', sheetNo: sheet.sheet_no || '', sheetIdx: sheet.sheet_idx ?? null,
        title: named.length ? named.map(l => `${lineItemText(l)} ${fmt(l.target_qty)}`).join(' · ') : '품목 없음',
        planIdxs: [...new Set(lines.value.map(l => l.production_plan_idx).filter(Boolean))],
        editable: sheetEditable.value,
        onApply: (start, due) => { sheet.start_date = start; sheet.due_date = due; },
    }, { size: 'full' });
}

// ---- 줄 ----
const newLine = () => blankLine({ lot_rule_idx: ctx.lot.rules[0]?.lot_rule_idx ?? '', run_qty_mode: ctx.runQtyDefault });
function addLine() {
    lines.value.push(newLine());
    selected.value = lines.value.length - 1;
}
// 품목 여러 개 ( 11-27 · 수주 · 발주와 같은 창 ) — 품목 칸과 같은 조건( 제품 ) · 빈 줄부터 채우고 모자라면 줄 추가
//   줄마다 품목 공정 · 활성 BOM 을 불러오고 「반제품 함께 지시」 가 켜져 있으면 하위 반제품 줄도 ( 한 줄씩 고를 때와 같음 )
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '품목 여러 개 추가',
        remote: { types: ['PRODUCT'] }, showType: true, multiple: true,
        onPickMany: async (items) => {
            let n = 0;
            for (const it of items) {
                const empty = emptyLine();
                const line  = empty ?? newLine();
                let defaults;
                try {
                    defaults = await applyItemDefaults(line, it.item_idx);
                } catch (e) {
                    errorMsg.value = `${it.item_code} : 품목 정보를 불러오지 못했습니다.`;
                    continue;
                }
                line.item_idx  = it.item_idx;
                line.savedItem = withSpec(itemLabel(it), it.spec);
                if (!empty) lines.value.push(line);
                try { await addSemiFor(line, defaults?.semi_parts); } catch (e) { errorMsg.value = '반제품 정보를 불러오지 못했습니다.'; }
                selected.value = lines.value.indexOf(line);
                n++;
            }
            if (n) showFlash(`품목 ${n}개를 더했습니다. 지시 수량을 넣으세요.`);
        },
    }, { size: 'xl' });
}
// 저장 안 한 품목 지우기 — 완제품 줄이면 함께 넣은 ( 저장 안 한 ) 반제품 줄도
function removeLine(i) {
    const gone = lines.value[i];
    lines.value = lines.value.filter(x => x !== gone && !(x._semiOf === gone._key && !x.work_order_idx));
    selected.value = Math.min(selected.value, Math.max(0, lines.value.length - 1));
    errors.value = {};
}

// ---- 반제품 함께 지시 ( 기본 켬 — 11-10 사용자 결정 ) ----
//   완제품 줄을 담을 때 서버가 준 하위 반제품( semi_parts — 깊은 것부터 )마다 재고 지시 줄을 그 완제품 줄 위에 넣는다 → 1 반제품 · 2 완제품
//   수량 = 완제품 1개당 × 완제품 수량 ( 손대지 않은 동안은 완제품 수량을 따라간다 ) · 재고가 충분하면 체크를 끄거나 그 줄만 ✕
const withSemi = ref(true);
//   생산 가능 수량( 반제품 1개로 제품 N개 · 11-12 )으로 넣은 줄을 거친 반제품은 올림 ( 서버 SemiPartService 의 ceil )
const semiQty  = (per, parentQty, ceil = false) => ceil ? Math.ceil(Number(per) * num(parentQty) - 1e-6) : Math.round(Number(per) * num(parentQty) * 1000) / 1000;
// 이 반제품 줄을 쓰는 완제품 줄 ( 저장 전 = 화면의 줄 · 저장 후 = 부모 지시 — 이력 )
const semiParentNo = (l) => {
    if (l._semiOf) {
        const p = lines.value.find(x => x._key === l._semiOf);
        return p ? lineLabel(p) : '';
    }
    if (!l.parent_work_order_idx) return '';
    const p = lines.value.find(x => Number(x.work_order_idx) === Number(l.parent_work_order_idx));
    return p ? lineLabel(p) : `${l.parent_wo_no} ${l.parent_item}`.trim();
};

async function addSemiFor(parent, parts) {
    parent._semiParts = parts?.length ? parts : null;
    if (!withSemi.value || !parent._semiParts) return;
    const made = [];
    for (const part of parent._semiParts) {
        if (lines.value.some(x => x._semiOf === parent._key && Number(x.item_idx) === Number(part.item_idx))) continue;
        const line = newLine();
        await applyItemDefaults(line, part.item_idx);   // 반제품의 품목 공정 · 활성 BOM
        const q = semiQty(part.qty_per, parent.target_qty, part.ceil);
        Object.assign(line, {
            item_idx: part.item_idx, savedItem: part.item_label, item_kind: 'SEMI', source: 'STOCK',
            target_qty: String(q), _semiOf: parent._key, _semiPer: part.qty_per, _semiCeil: !!part.ceil, _semiAuto: String(q), _semiStock: Number(part.stock_qty ?? 0),
        });
        made.push(line);
    }
    if (made.length) lines.value.splice(lines.value.indexOf(parent), 0, ...made);
}

// 체크를 끄면 저장 안 한 반제품 줄을 빼고, 다시 켜면 저장 안 한 완제품 줄에 다시 넣는다
watch(withSemi, async (on) => {
    const keep = current.value;
    if (!on) {
        lines.value = lines.value.filter(x => !(x._semiOf && !x.work_order_idx));
    } else {
        for (const p of lines.value.filter(x => !x.work_order_idx && x._semiParts)) {
            try { await addSemiFor(p, p._semiParts); } catch (e) { errorMsg.value = '반제품 정보를 불러오지 못했습니다.'; }
        }
    }
    selected.value = Math.max(0, lines.value.indexOf(keep));
});

// 완제품 수량이 바뀌면 손대지 않은 반제품 수량도 따라간다
watch(() => lines.value.map(l => `${l._key}:${l.target_qty}`).join(','), () => {
    for (const s of lines.value) {
        if (!s._semiOf || s.work_order_idx || s.target_qty !== s._semiAuto) continue;
        const p = lines.value.find(x => x._key === s._semiOf);
        if (!p) continue;
        const q = String(semiQty(s._semiPer, p.target_qty, s._semiCeil));
        if (q !== s.target_qty) { s.target_qty = q; s._semiAuto = q; }
    }
});

// ---- 수주 줄 ( 모든 품목 ) ----
// 병합 대상 : 같은 품목 · 대기 · 수주를 담은 줄 중 공정 순서가 같은 줄 ( 공정이 다른 수주 줄 · 재고 지시 줄은 새 줄로 )
const mergeTarget = (l) => lines.value.find(x => Number(x.item_idx) === Number(l.item_idx) && x.status === 'WAIT' && !x.rework && x.sources.length && sameRouting(x, l));
// 채울 빈 줄 : 저장 전 · 품목 미선택 · 수주 연결 없음 ( 기본으로 만든 줄 ) — 고른 줄이 비었으면 그 줄, 아니면 첫 빈 줄
const isEmptyLine = (x) => !x.work_order_idx && !x.item_idx && !x.sources.length;
const emptyLine = () => (lines.value[selected.value] && isEmptyLine(lines.value[selected.value])) ? lines.value[selected.value] : lines.value.find(isEmptyLine);
function openOrderLines() {
    modalStore.open(OrderLinePick, {
        modalTitle: '수주 품목 찾기',
        kind: 'workOrder',
        exclude: lines.value.flatMap(x => x.sources.map(s => s.sales_order_line_idx)),
        onPickMany: async (list) => {
            let n = 0;
            for (const l of list) if (await pickSource(l)) n++;   // 하나씩 — 앞에서 담은 줄에 합쳐질 수 있다
            if (n) showFlash(`수주 품목 ${n}개를 담았습니다.`);
        },
    }, { size: 'xl' });
}
async function pickSource(l) {
    const src = { ...l, qty: String(l.remaining) };
    const target = mergeTarget(l);
    if (target) {
        target.sources.push(src);
        selected.value = lines.value.indexOf(target);
    } else {
        const empty = emptyLine();
        const line  = empty ?? newLine();
        let defaults;
        try {
            defaults = await applyItemDefaults(line, l.item_idx, { salesOrderLineIdx: l.sales_order_line_idx });
        } catch (e) {
            errorMsg.value = `${l.order_no} #${l.line_no} : 품목 정보를 불러오지 못했습니다.`;
            return false;
        }
        line.item_idx   = l.item_idx;
        line.savedItem  = l.item_label ?? '';
        line.target_qty = String(l.remaining);
        line.sources    = [src];
        if (!empty) lines.value.push(line);
        try {
            await addSemiFor(line, defaults?.semi_parts);   // 하위 반제품 줄을 위에
        } catch (e) {
            errorMsg.value = '반제품 정보를 불러오지 못했습니다.';
        }
        selected.value = lines.value.indexOf(line);
    }
    // 생산 기한 기본 = 가장 이른 납품일
    const dues = lines.value.flatMap(x => x.sources.map(s => s.due_date)).filter(Boolean).sort();
    if (!isEdit.value && dues.length) sheet.due_date = dues[0];
    return true;
}

// ---- 오류 ( lines.{n}.* → 줄별 ) ----
const loading  = ref(true);
const saving   = ref(false);
const busy     = ref(false);
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const { showFlash } = useToast();
const lineErrors = (i) => Object.fromEntries(Object.entries(errors.value)
    .filter(([k]) => k.startsWith(`lines.${i}.`)).map(([k, v]) => [k.slice(`lines.${i}.`.length), v]));
const currentErrors = computed(() => lineErrors(selected.value));
const lineHasError  = (i) => Object.keys(errors.value).some(k => k.startsWith(`lines.${i}.`));

// ---- 자재출고 ( 품목 줄 단위 ) ----
function goIssue(line) {
    emit('close');
    router.visit(`${ctx.issueUrl}?wo=${line.work_order_idx}`);
}

// 완료 지시서의 [수정] : 그 자리에서 착수 예정일 · 생산 기한 칸만 열고 아래 [저장] ( 11-25 — 창을 따로 띄우면 무엇이 바뀌는지 알기 어렵다 )
//   품목 줄에도 복사 ( 서버 ) · 상태 · 수량 · 공정은 그대로 · [취소]는 원래 값으로
const dateEditing = ref(false);
let dateSnap = null;
function startDateEdit() {
    dateSnap = { start_date: sheet.start_date, due_date: sheet.due_date };
    errors.value = {};
    errorMsg.value = '';
    dateEditing.value = true;
}
function cancelDateEdit() {
    if (dateSnap) Object.assign(sheet, dateSnap);
    errors.value = {};
    errorMsg.value = '';
    dateEditing.value = false;
}
async function saveDateEdit() {
    const body = { sheet_idx: sheet.sheet_idx };
    if (sheet.start_date !== dateSnap.start_date) body.start_date = sheet.start_date;
    if (sheet.due_date !== dateSnap.due_date) body.due_date = sheet.due_date;
    if (Object.keys(body).length === 1) { dateEditing.value = false; return; }   // 바뀐 것 없음
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('production.workOrder.editDate'), body);
        showFlash(data?.message ?? '날짜를 고쳤습니다.', false, data?.warnings ?? []);
        if (data?.sheet) fillSheet(data.sheet);
        dateEditing.value = false;
        props.onSaved?.(data?.sheet, [], { silent: true });   // 목록은 새로고침만 ( 알림은 위에서 )
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data.errors ?? {};
            const other = Object.entries(errors.value).filter(([k]) => !['start_date', 'due_date'].includes(k)).flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
        } else {
            errorMsg.value = e.response?.status === 403 ? '권한이 없습니다.' : '날짜를 고치지 못했습니다.';
        }
    } finally {
        saving.value = false;
    }
}

// ---- 불러오기 ----
function fillSheet(s) {
    Object.assign(sheet, {
        sheet_idx: s.sheet_idx, sheet_no: s.sheet_no, status: s.status, start_date: s.start_date, due_date: s.due_date,
        manager_idx: s.manager_idx ?? '', remark: s.remark ?? '', date_changes: s.date_changes ?? 0,
    });
    lines.value = s.lines.map(lineFromServer);
}

// 날짜 변경 이력 ( 11-27 )
function openDateLogs() {
    modalStore.open(WorkOrderDateLogModal, { modalTitle: `날짜 변경 이력 [ ${sheet.sheet_no} ]`, sheetIdx: sheet.sheet_idx }, { size: 'lg' });
}

async function reload() {
    const { data } = await window.axios.get(route('production.workOrder.show', sheet.sheet_idx));
    const keep = current.value?.work_order_idx;
    fillSheet(data.sheet);
    const i = lines.value.findIndex(l => l.work_order_idx === keep);
    selected.value = i >= 0 ? i : 0;
}

onMounted(async () => {
    try {
        const reqs = [window.axios.get(route('production.workOrder.formData'))];
        if (isEdit.value) reqs.push(window.axios.get(route('production.workOrder.show', sheet.sheet_idx)));
        const [fd, show] = await Promise.all(reqs);
        Object.assign(ctx, {
            routings: fd.data.routings ?? [], processes: fd.data.processes ?? [], workers: fd.data.workers ?? [], warehouses: fd.data.warehouses ?? [],
            lot: fd.data.lot ?? { enabled: true, rules: [] }, issueUrl: fd.data.issue_url ?? null,
            runQtyDefault: fd.data.run_qty_default ?? '',
        });

        if (show) {
            fillSheet(show.data.sheet);
            const i = lines.value.findIndex(l => Number(l.work_order_idx) === Number(props.order?.work_order_idx));
            selected.value = i >= 0 ? i : 0;
        } else {
            sheet.start_date = fd.data.today;
            sheet.due_date   = fd.data.today;
            // 수주에서 = 줄 하나 / 생산계획에서 = 계획마다 줄 ( prefill.lines )
            const pre = props.prefill?.lines ?? (props.prefill ? [props.prefill] : []);
            const built = [];
            const parts = new Map();   // 줄 _key → 하위 반제품
            for (const p of pre) {
                const line = newLine();
                line.item_idx   = p.item_idx;
                line.savedItem  = p.item_label ?? '';
                line.target_qty = String(p.target_qty ?? '');
                const d = await applyItemDefaults(line, line.item_idx, { salesOrderLineIdx: p.sources?.[0]?.sales_order_line_idx });
                line.sources    = (p.sources ?? []).map(s => ({ ...s, qty: String(s.qty) }));
                line.production_plan_idx = p.production_plan_idx ?? null;
                line.plan_no    = p.plan_no ?? '';
                line.rework     = p.rework ?? null;
                // 재작업 ( 12-21 ) : 원래 지시의 고른 공정 ~ 끝 · 자재 없음 · 하위 반제품 없음
                const rw = p.rework?.type === 'REWORK';
                if (rw && p.ops) line.ops = toOps(p.ops);
                if (rw) line.bom = null;
                built.push(line);
                parts.set(line._key, rw ? null : d?.semi_parts);
            }
            if (props.prefill?.lines) {
                sheet.start_date = props.prefill.start_date ?? sheet.start_date;
                sheet.due_date   = props.prefill.due_date ?? sheet.due_date;
            } else if (props.prefill) {
                sheet.due_date = props.prefill.sources?.[0]?.due_date ?? sheet.due_date;
            }
            lines.value = built.length ? built : [newLine()];
            // 수주 · 계획에서 연 완제품 줄 위에 하위 반제품 줄
            for (const line of built) await addSemiFor(line, parts.get(line._key));
            selected.value = built.length ? lines.value.indexOf(built[0]) : 0;
        }
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '작업지시서를 찾을 수 없습니다.' : (e.response?.status === 403 ? '작업지시 권한이 없습니다.' : '작업지시서 정보를 불러오지 못했습니다.');
    } finally {
        loading.value = false;
    }
});

// ---- 진행 중 지시를 시작된 공정에서 마무리 ( 12-09 ) — 저장 전에 한 번 묻는다 ( 실적이 있으면 입고 창고 ) ----
const WH_KEY = 'mes.opResult.warehouse';   // 공정실적 완료창과 같은 기억
const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
async function confirmFinish(l) {
    const f = finishInfo(l);
    l._finishWh = null;
    if (!f) return true;
    const name = ctx.processes.find(p => Number(p.process_idx) === Number(f.op.process_idx))?.process_name ?? '';
    const notes = [
        `<b>${escHtml(l.wo_no)}</b> : ${escHtml(name)} 이 마지막 공정이 됩니다.`,
        f.qty > 0 ? `지금까지의 실적 <b>${fmtNum(f.qty)}</b> 을 제품으로 입고합니다.</br>( 공정 LOT의 경우 제품 LOT 번호로 변경됩니다 )` : '앞으로 이 공정의 실적은 바로 제품으로 입고됩니다.',
        f.allDone ? '남은 공정이 모두 완료되어 <b>작업지시도 완료</b>합니다.' : '',
        '입고처리가 된 후에는 현재 마지막 공정 뒤에 다른 공정을 추가할 수 없습니다.',
    ].filter(Boolean);
    let saved = '';
    try { saved = localStorage.getItem(WH_KEY) ?? ''; } catch (e) { /* 무시 */ }
    const def = saved || (ctx.warehouses[0]?.warehouse_idx ?? '');
    const select = `<label style="display:block;text-align:left;font-size:13px;color:#6b7280;margin:12px 0 4px">입고 창고 <span style="color:#ef4444">*</span></label>`
        + `<select id="wo-finish-wh" class="base-select w-full"><option value="">창고 선택</option>`
        + ctx.warehouses.map(w => `<option value="${escHtml(w.warehouse_idx)}"${String(w.warehouse_idx) === String(def) ? ' selected' : ''}>${escHtml(w.label ?? w.name)}</option>`).join('') + '</select>';
    const r = await showAlert('시작된 공정에서 마무리', '', 'question', 'confirm', {
        html: `<div style="font-size:14px;line-height:1.6">${notes.map(t => `<div>${t}</div>`).join('')}</div>` + (f.qty > 0 ? select : ''),
        confirmButtonText: '저장', focusConfirm: false,
        preConfirm: () => {
            const wh = f.qty > 0 ? document.getElementById('wo-finish-wh')?.value ?? '' : '';
            if (f.qty > 0 && !wh) { Swal.showValidationMessage('입고 창고를 고르세요.'); return false; }
            return wh;
        },
    });
    if (!r.isConfirmed) return false;
    if (r.value) {
        l._finishWh = r.value;
        try { localStorage.setItem(WH_KEY, String(r.value)); } catch (e) { /* 무시 */ }
    }
    return true;
}

// ---- 저장 ----
async function save() {
    // 완료 · 취소 줄은 보내지 않는다 ( 서버도 건드리지 않음 ) — 보낸 순서로 오류 키( lines.{n} )가 오므로 화면 순번과 맞춘다
    const sent = lines.value.map((l, i) => ({ l, i })).filter(({ l }) => !['DONE', 'CANCELED'].includes(l.status));
    for (const { l } of sent) {
        if (!(await confirmFinish(l))) return;
    }
    saving.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const payload = {
            sheet_idx:   sheet.sheet_idx,
            start_date:  sheet.start_date || null,
            due_date:    sheet.due_date || null,
            manager_idx: sheet.manager_idx === '' ? null : Number(sheet.manager_idx),
            remark:      sheet.remark || null,
            // 반제품 줄의 부모( 완제품 줄 ) — 저장된 줄이면 번호, 같이 저장하는 새 줄이면 보낸 순번
            lines:       sent.map(({ l }) => {
                const parent = l._semiOf ? lines.value.find(x => x._key === l._semiOf) : null;
                return {
                    ...linePayload(l),
                    parent_work_order_idx: parent ? (parent.work_order_idx ?? null) : (l.parent_work_order_idx ?? null),
                    parent_line: parent && !parent.work_order_idx ? sent.findIndex(s => s.l === parent) : null,
                };
            }),
        };
        const { data } = await window.axios.post(route('production.workOrder.save'), payload);
        props.onSaved?.(data.sheet, data.warnings ?? []);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            // 보낸 순번 → 화면 순번
            const raw = e.response.data.errors || {};
            errors.value = Object.fromEntries(Object.entries(raw).map(([k, v]) => {
                const m = k.match(/^lines\.(\d+)\.(.+)$/);
                return m ? [`lines.${sent[Number(m[1])]?.i ?? m[1]}.${m[2]}`, v] : [k, v];
            }));
            const shown = /^(start_date|due_date|lines|lines\.\d+\.(item_idx|target_qty|scan_qty|run_qty_mode|lot_rule_idx|ops(\.\d+\.\w+)?|sources\.\d+\.qty))$/;
            const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
            const firstLine = Object.keys(errors.value).map(k => k.match(/^lines\.(\d+)\./)).find(Boolean);
            if (firstLine) selected.value = Number(firstLine[1]);
        } else {
            errorMsg.value = status === 403 ? '작업지시 권한이 없습니다.' : '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}

// ---- 취소 ----
// 줄 취소 — 이 줄을 부모로 둔 반제품 지시( 대기 )가 있으면 함께 취소할지 묻는다 ( 11-10 ) : [함께 취소] · [이 줄만] · [닫기]
//   진행 · 완료된 반제품 지시는 취소되지 않는다 ( 서버도 그대로 둔다 ) · 하나라도 막히면 전부 되돌린다
async function cancelLine() {
    const l = current.value;
    const semi = lines.value.filter(x => x.work_order_idx && Number(x.parent_work_order_idx) === Number(l.work_order_idx) && x.status !== 'CANCELED');
    const waitSemi = semi.filter(x => x.status === 'WAIT');
    const head = `${l.wo_no} ( ${lineItemText(l)} )를 취소합니다.`;

    let withSemi = false;
    if (waitSemi.length) {
        const list = waitSemi.map(x => `· ${x.wo_no} ${lineItemText(x)}`).join('\n');
        const rest = semi.length > waitSemi.length ? `\n( 진행 · 완료된 반제품 지시 ${semi.length - waitSemi.length}개는 취소되지 않습니다 )` : '';
        const r = await showAlert('품목 취소', `${head}\n\n연결된 반제품 지시도 함께 취소할까요?\n${list}${rest}`, 'warning', 'confirm', {
            showDenyButton: true, confirmButtonText: '함께 취소', denyButtonText: '현재 품목만', cancelButtonText: '닫기',
        });
        if (!r.isConfirmed && !r.isDenied) return;
        withSemi = r.isConfirmed;
    } else {
        const r = await showAlert('품목 취소', head, 'warning', 'confirm');
        if (!r.isConfirmed) return;
    }

    busy.value = true; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('production.workOrder.cancelLine'), { work_order_idx: l.work_order_idx, with_semi: withSemi });
        await reload();
        const done = (data.semi ?? []);
        props.onSaved?.({ sheet_no: sheet.sheet_no, canceled_line: done.length ? `${l.wo_no} · 반제품 ${done.join(', ')}` : l.wo_no }, []);
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        busy.value = false;
    }
}

async function cancelSheet() {
    const r = await showAlert('지시서 취소', `${sheet.sheet_no} 의 품목 전부를 취소합니다.\n발급된 LOT 번호는 미사용으로 남습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true; errorMsg.value = '';
    try {
        await window.axios.post(route('production.workOrder.cancel'), { sheet_idxs: [sheet.sheet_idx] });
        props.onSaved?.({ sheet_no: sheet.sheet_no, canceled: true }, []);
        emit('close');
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        busy.value = false;
    }
}

const failMsg = (e) => {
    const s = e.response?.status;
    return s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n') : s === 403 ? '권한이 없습니다.' : '처리하지 못했습니다.';
};
</script>

<style scoped>
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 0.25rem; }
.err { font-size: 11px; color: theme('colors.red.500'); margin-top: 0.125rem; }
</style>
