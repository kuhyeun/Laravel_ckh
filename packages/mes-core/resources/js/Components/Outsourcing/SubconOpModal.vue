<!-- 외주 출고 / 입고 ( 11-25 · MES_1125 #6 — 공정실적관리 개편 ) — 외주 공정의 [외주 출고 / 입고] 하나로
     - 위 : 이 공정에서 더 내보낼 수 있는 수량 + [외주 출고] ( SubconIssueForm )
     - 아래 : 이 공정의 출고 건 — 입고가 남은 건은 [입고] ( SubconReceiptForm ) · 검사 대기 건은 [검사] ( 12-14 · SubconInspectionForm · 외주 검사 사용 + 품질검사 쓰기 권한 )
     - 출고 · 입고 메뉴 권한이 없으면 그 단추가 없다 ( formData 의 subcon_issue_url / subcon_receipt_url ) -->
<template>
    <div class="text-sm flex flex-col min-h-0">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중…</p>
        <template v-else>
            <section class="px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60 flex items-center gap-4">
                <div class="flex-1 text-xs text-gray-600 leading-5">
                    <p><b class="text-gray-800">외주 출고</b> — {{ target ? `${target.prev_label} 기준 ${fmtNum(target.base_qty)} · 이미 출고 ${fmtNum(target.issued_qty)}` : '출고 대상이 아닙니다.' }}</p>
                    <p v-if="target">더 내보낼 수 있는 수량 <b class="text-blue-700">{{ fmtNum(target.available_qty) }}</b> {{ target.spec_unit }}</p>
                </div>
                <BaseButton v-if="canIssue" size="sm" variant="primary" :disabled="!target || !(target.available_qty > 0)" @click="openIssue">외주 출고</BaseButton>
                <span v-else class="text-xs text-gray-400">외주 출고 권한 없음</span>
            </section>

            <div class="mt-3 mb-1 text-xs font-semibold text-gray-500">출고 건 <span class="font-normal text-gray-400">( 입고가 남은 건은 [입고] )</span></div>
            <div class="border rounded overflow-auto max-h-[46vh]">
                <table class="line-table-cols w-full text-xs table-fixed">
                    <colgroup><col class="w-32"><col class="w-32"><col><col class="w-20"><col class="w-20"><col class="w-20"><col class="w-24"><col :class="canInspect || canCancel ? 'w-48' : 'w-20'"></colgroup>
                    <thead class="bg-gray-50 text-gray-500 sticky top-0">
                        <tr><th class="px-2 py-1.5 text-left">출고 번호</th><th class="px-2 py-1.5">출고 일시</th><th class="px-2 py-1.5 text-left">외주처</th>
                            <th class="px-2 py-1.5 text-right">출고</th><th class="px-2 py-1.5 text-right">입고</th><th class="px-2 py-1.5 text-right">남음</th><th class="px-2 py-1.5">상태</th><th></th></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!issues.length"><td colspan="8" class="py-5 text-center text-gray-400">출고한 건이 없습니다.</td></tr>
                        <!-- 줄 높이 고정 ( 12-14 — 단추 있는 줄 · 없는 줄이 같게 ) -->
                        <tr v-for="s in issues" :key="s.subcon_issue_idx" class="border-t h-10">
                            <td class="px-2 py-1.5 truncate">{{ s.issue_no }}</td>
                            <td class="px-2 py-1.5 text-center tabular-nums">{{ s.issued_at }}</td>
                            <td class="px-2 py-1.5 truncate" :title="s.partner_name">{{ s.partner_name }}</td>
                            <td class="px-2 py-1.5 text-right">{{ fmtNum(s.qty) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ fmtNum(s.received_qty) }}</td>
                            <td class="px-2 py-1.5 text-right font-semibold">{{ fmtNum(s.left_qty) }}</td>
                            <td class="px-2 py-1.5 text-center"><span class="px-1.5 py-0.5 rounded" :class="subconState(s).cls">{{ subconState(s).label }}</span></td>
                            <td class="px-2 py-1 text-center">
                                <div class="inline-flex gap-1">
                                    <BaseButton v-if="canReceipt && s.left_qty > 0" size="sm" variant="secondary" @click="openReceipt(s)">입고</BaseButton>
                                    <!-- 검사 대기 ( 12-14 ) — 외주 검사 사용 + 품질검사 쓰기 권한 · 여러 건이면 먼저 들어온 것부터 -->
                                    <BaseButton v-if="canInspect && s.waiting > 0 && !s.is_canceled" size="sm" variant="primary" :disabled="inspecting"
                                        :title="s.waiting > 1 ? `검사 대기 ${s.waiting} 건 — 먼저 들어온 것부터` : null" @click="openInspect(s)">검사{{ s.waiting > 1 ? ` ( ${s.waiting} )` : '' }}</BaseButton>
                                    <!-- 출고 취소 ( 12-14 ) — 외주 출고 삭제 권한 · 입고가 없을 때만 -->
                                    <BaseButton v-if="canCancel && canCancelIssue(s)" size="sm" variant="secondary" class="!text-red-600" :disabled="cancelling" @click="cancelIssue(s)">출고 취소</BaseButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import SubconIssueForm from '@core/Components/Outsourcing/SubconIssueForm.vue';
import SubconReceiptForm from '@core/Components/Outsourcing/SubconReceiptForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { fmtNum } from '@core/Utils/format';
import { subconState, loadSubconIssues, openSubconInspection, canCancelIssue, cancelSubconIssue } from '@core/Components/Outsourcing/subconOpState';

const props = defineProps({
    woNo:   { type: String, required: true },
    op:     { type: Object, required: true },
    urls:   { type: Object, default: () => ({}) },   // { issue, receipt, inspect, cancel } — 권한 있을 때만 값 ( inspect = 외주 검사 사용 + 품질검사 쓰기 · cancel = 외주 출고 삭제 · 12-14 )
    onDone: { type: Function, default: null },       // 출고 · 입고 뒤 ( 공정 화면 다시 읽기 )
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();
const modalStore = useModalStore();

const canIssue   = computed(() => !!props.urls.issue);
const canReceipt = computed(() => !!props.urls.receipt);
const canInspect = computed(() => !!props.urls.inspect);
const canCancel  = computed(() => !!props.urls.cancel);
const cancelling = ref(false);
async function cancelIssue(s) {
    cancelling.value = true;
    try {
        if (await cancelSubconIssue(s, showFlash)) { props.onDone?.(); load(); }
    } finally {
        cancelling.value = false;
    }
}
const inspecting = ref(false);
async function openInspect(s) {
    inspecting.value = true;
    try {
        const ok = await openSubconInspection(modalStore, { woNo: props.woNo, opIdx: props.op.work_order_op_idx, issueIdx: s.subcon_issue_idx }, done);
        if (!ok) { showFlash('검사 대기 입고가 없습니다. 새로고침합니다.', true); load(); }
    } catch (e) {
        showFlash(e.response?.status === 403 ? '외주 품질검사 권한이 없습니다.' : '검사 창을 열지 못했습니다.', true);
    } finally {
        inspecting.value = false;
    }
}
const loading = ref(true);
const target  = ref(null);
const issues  = ref([]);
const fd = { issue: null, receipt: null };

async function load() {
    loading.value = true;
    try {
        const jobs = [];
        if (canIssue.value) {
            jobs.push(window.axios.get(route('outsourcing.issue.candidates'), { params: { keyword: props.woNo, search_field: 'wo_no', _t: Date.now() } })
                .then(({ data }) => { target.value = (data.rows ?? []).find(r => r.work_order_op_idx === props.op.work_order_op_idx) ?? null; }));
            if (!fd.issue) jobs.push(window.axios.get(route('outsourcing.issue.formData')).then(({ data }) => { fd.issue = data; }));
        }
        if (canReceipt.value) {
            jobs.push(loadSubconIssues(props.woNo, props.op.work_order_op_idx).then(list => { issues.value = list; }));
            if (!fd.receipt) jobs.push(window.axios.get(route('outsourcing.receipt.formData')).then(({ data }) => { fd.receipt = data; }));
        }
        await Promise.all(jobs);
    } catch (e) {
        showFlash(e.response?.status === 403 ? '외주 권한이 없습니다.' : '외주 정보를 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
const done = (msg) => { showFlash(msg); props.onDone?.(); load(); };

function openIssue() {
    modalStore.open(SubconIssueForm, {
        modalTitle: `외주 출고 [ ${target.value.wo_no} · ${target.value.process_name} ]`,
        target: target.value, partners: fd.issue?.partners ?? [], now: fd.issue?.now,
        onDone: done,
    }, { size: 'lg', closeOnClickOutside: false });
}
function openReceipt(issue) {
    modalStore.open(SubconReceiptForm, {
        modalTitle: `외주 입고 [ ${issue.issue_no} ]`,
        issue, warehouses: fd.receipt?.warehouses ?? [], inspectionOn: !!fd.receipt?.inspection_on, now: fd.receipt?.now,
        onDone: done,
    }, { size: 'lg', closeOnClickOutside: false });
}

onMounted(load);
</script>
