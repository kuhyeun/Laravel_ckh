<!-- 결재함 ( 13001 · 12-21 ) / 전자결재 > 결재함 — 서버 Approval/ApprovalBoxController · docs/전자결재-설계.md §6-1
     - 탭 : 내가 결재할( 지금 내 단계 · 건수 배지 ) · 내가 올린 · 참조 · 내가 처리한
     - 왼쪽 목록 → 줄을 누르면 오른쪽 상세 ( 같은 화면이라 고른 줄을 칠한다 )
     - 상세 : 상신할 때의 요약( 항목 · 줄 ) · 진행( 회차 · 단계 · 결재자 · 의견 ) · [원본 보기]( 그 화면을 읽을 수 있을 때 )
       [원본 보기] ( 12-22 ) : 페이지를 옮기지 않고 그 문서의 상세 창( 발주 · 수주 · 출하 창 )을 읽기 전용 모달로 — 지금 결재자면 그 창에서도 승인 · 반려
       지금 내 단계면 의견 + [반려] [전결 승인] [승인] · 내가 올린 결재 중 문서면 [회수]
     - 알림에서 오면 ?kw=문서 번호 → 그 문서를 찾아 연다 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <PageTabs v-model="tab" :tabs="TABS" @update:model-value="onTab">
            <template #label="{ tab: t }">
                {{ t.label }}<span v-if="t.key === 'todo' && todoCount" class="ml-1.5 px-1.5 rounded-full bg-red-500 text-white text-[11px] font-semibold">{{ todoCount }}</span>
            </template>
        </PageTabs>

        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-if="tab !== 'todo'" v-model="status" :options="STATUS_OPTIONS" class="w-28" @update:model-value="load" />
            <BaseInput v-model="keyword" class="w-60" placeholder="문서 번호 · 제목" @keyup.enter="load" />
            <BaseButton variant="primary" :disabled="loading" @click="load">조회</BaseButton>
            <BaseButton variant="secondary" @click="reset">초기화</BaseButton>
        </div>

        <div class="flex flex-1 min-h-0 gap-3">
            <section class="w-[50%] min-w-[480px] flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">{{ TAB_LABEL[tab] }} · <span class="text-xs text-gray-400">{{ rows.length }} 건</span></span>
                    <div class="flex-1"></div>
                    <GridSettingButton :grid="grid" />
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="grid" :loading="loading" setting-key="box" class="flex-1" :data="rows" :columns="columns"
                        active-field="approval_doc_idx" :active-key="doc?.approval_doc_idx ?? null"
                        :empty-text="EMPTY[tab]" @row-click="(r) => pick(r.approval_doc_idx)" />
                </div>
            </section>

            <section class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <p v-if="dLoading" class="m-auto text-sm text-gray-400">불러오는 중…</p>
                <p v-else-if="!doc" class="m-auto text-sm text-gray-400">왼쪽에서 문서를 고르세요.</p>
                <template v-else>
                    <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                        <span class="text-[11px] px-1.5 py-0.5 rounded bg-gray-200 text-gray-700">{{ doc.type_name }}</span>
                        <b class="text-[15px]">{{ doc.doc_no }}</b>
                        <span class="text-xs font-semibold" :style="{ color: STATUS_COLOR_MAP[doc.status] }">{{ doc.status_name }}</span>
                        <span v-if="doc.round > 1" class="text-xs text-gray-400">{{ doc.round }}회차</span>
                        <span v-if="doc.origin_state" class="text-[11px] px-1.5 py-0.5 rounded border" :style="{ color: ORIGIN_COLOR[doc.origin_state], borderColor: ORIGIN_COLOR[doc.origin_state] }">{{ doc.origin_state_name }}</span>
                        <div class="flex-1"></div>
                        <BaseButton v-if="doc.can_origin" size="sm" variant="secondary" @click="openOrigin">원본 보기</BaseButton>
                        <BaseButton v-if="doc.can_recall" size="sm" variant="secondary" :disabled="busy" @click="recall">회수</BaseButton>
                    </div>

                    <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-3 text-sm">
                        <!-- 원본 상태 ( 12-22 ) -->
                        <p v-if="doc.origin_state" class="px-3 py-1.5 rounded border text-xs"
                            :class="doc.origin_state === 'DELETED' ? 'border-red-200 bg-red-50 text-red-700' : doc.origin_state === 'CHANGED' ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-gray-200 bg-gray-50 text-gray-600'">{{ ORIGIN_NOTE[doc.origin_state] }}</p>
                        <div>
                            <p class="font-semibold text-gray-800">{{ doc.title }}</p>
                            <p class="text-xs text-gray-500 mt-0.5">
                                올린 사람 {{ doc.drafter }} · {{ doc.drafted_at }}
                                <template v-if="doc.closed_at"> · 종결 {{ doc.closed_at }}</template>
                                <template v-if="doc.final_by"> · 전결 {{ doc.final_by }}</template>
                            </p>
                        </div>
                        <p v-if="doc.draft_comment" class="px-3 py-2 rounded bg-gray-50 border border-gray-200 text-gray-700 whitespace-pre-line">{{ doc.draft_comment }}</p>
                        <p v-if="doc.status === 'REJECTED' && doc.reject_reason" class="px-3 py-2 rounded bg-red-50 border border-red-200 text-red-700 whitespace-pre-line">반려 사유 : {{ doc.reject_reason }}</p>

                        <!-- 요약 ( 상신할 때 값 ) -->
                        <div class="grid grid-cols-[7rem_1fr] border border-gray-200 rounded overflow-hidden text-[13px]">
                            <template v-for="f in doc.body.fields" :key="f[0]">
                                <span class="px-2 py-1 bg-gray-50 text-gray-500 border-b border-gray-100">{{ f[0] }}</span>
                                <span class="px-2 py-1 border-b border-gray-100 break-words">{{ f[1] }}</span>
                            </template>
                            <template v-if="doc.amount !== null">
                                <span class="px-2 py-1 bg-gray-50 text-gray-500">금액</span>
                                <span class="px-2 py-1 font-semibold tabular-nums">{{ won(doc.amount) }}</span>
                            </template>
                        </div>
                        <LineTable v-if="doc.body.lines.length" :columns="lineColumns" size="sm" :empty="false" class="max-h-[30vh]">
                            <tr v-for="(l, i) in doc.body.lines" :key="i">
                                <td v-for="c in lineColumns" :key="c.key" class="px-2 py-1" :class="['qty', 'price', 'sum'].includes(c.key) ? 'text-right tabular-nums' : ''">{{ l[c.key] }}</td>
                            </tr>
                        </LineTable>

                        <div>
                            <p class="mb-1 text-xs font-semibold text-gray-600">결재 진행</p>
                            <ApprovalProgress :doc="doc" />
                        </div>
                    </div>

                    <div v-if="doc.can_act" class="px-3 py-2 border-t border-gray-200 bg-gray-50/70 shrink-0">
                        <ApprovalDecide :doc="doc" @done="afterAct" />
                    </div>
                </template>
            </section>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue';
import { router } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ApprovalProgress from '@core/Components/Approval/ApprovalProgress.vue';
import ApprovalDecide from '@core/Components/Approval/ApprovalDecide.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';
import { useModalStore } from '@core/Stores/modalStore';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();

const TABS = [{ key: 'todo', label: '결재 해야할 문서' }, { key: 'mine', label: '상신한 문서' }, { key: 'ref', label: '참조 문서' }, { key: 'done', label: '승인한 문서' }];
const TAB_LABEL = Object.fromEntries(TABS.map(t => [t.key, t.label]));
const EMPTY = { todo: '결재할 문서가 없습니다.', mine: '올린 결재가 없습니다.', ref: '참조로 받은 결재가 없습니다.', done: '처리한 결재가 없습니다.' };
const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, { value: 'PENDING', label: '결재 중' }, { value: 'APPROVED', label: '승인' }, { value: 'REJECTED', label: '반려' }, { value: 'CANCELED', label: '회수' }];
const STATUS_COLOR_MAP = { PENDING: COLORS.blue600, APPROVED: COLORS.green700, REJECTED: COLORS.red600, CANCELED: COLORS.gray400 };
const ORIGIN_COLOR     = { DELETED: COLORS.red600, CANCELED: COLORS.gray500, CHANGED: COLORS.amber700 };   // 원본 상태 ( 12-22 )
const ORIGIN_NOTE      = {
    DELETED:  '원본이 삭제되었습니다. 아래 내용은 결재할 때의 내용입니다.',
    CANCELED: '원본이 취소되었습니다.',
    CHANGED:  '승인 뒤 원본이 바뀌어 다시 결재가 필요한 상태입니다. ( 다시 요청하면 다음 회차로 이 문서에 이어집니다 )',
};

const won = (v) => v === null || v === undefined || v === '' ? '' : `${Number(v).toLocaleString()} 원`;

const columns = [
    { header: '종류', name: 'type_name', width: 60, align: 'center', className: 'cursor-pointer' },
    { header: '문서 번호', name: 'doc_no', width: 130, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '제목', name: 'title', minWidth: 180, className: 'cursor-pointer', escapeHTML: true },
    { header: '상태', name: 'status_name', width: 70, align: 'center', className: 'cursor-pointer',
        formatter: ({ row }) => `<span style="color:${STATUS_COLOR_MAP[row.status]};font-weight:600">${escapeHtml(row.status_name)}</span>${row.round > 1 ? ` <span style="color:${COLORS.gray400}">${row.round}회</span>` : ''}` },
    // 원본 상태 ( 12-22 ) — 승인 · 반려 뒤 원본이 지워지거나 · 취소되거나 · 고쳐진 것 ( 결재 상태는 그대로 )
    { header: '원본', name: 'origin_state_name', width: 100, align: 'center', className: 'cursor-pointer',
        formatter: ({ row }) => row.origin_state ? `<span style="color:${ORIGIN_COLOR[row.origin_state]};font-size:12px">${escapeHtml(row.origin_state_name)}</span>` : '' },
    { header: '올린 사람', name: 'drafter', width: 90, align: 'center', className: 'cursor-pointer', escapeHTML: true },
    { header: '올린 일시', name: 'drafted_at', width: 125, align: 'center', sortable: true, className: 'cursor-pointer' },
    // { header: '금액', name: 'amount', width: 110, align: 'right', sortable: true, className: 'cursor-pointer', formatter: ({ value }) => value === null ? '' : Number(value).toLocaleString() },
    // { header: '지금 단계', name: 'step', width: 150, className: 'cursor-pointer', escapeHTML: true },
];

const tab      = ref('todo');
const status   = ref('');
const keyword  = ref('');
const rows     = ref([]);
const loading  = ref(false);
const todoCount = ref(0);
const grid     = ref(null);
const doc      = ref(null);
const dLoading = ref(false);
const busy     = ref(false);

const lineColumns = computed(() => Object.entries(doc.value?.body?.line_cols ?? {}).map(([key, label]) => ({
    key, label, align: ['qty', 'price', 'sum'].includes(key) ? 'right' : 'left', width: key === 'item' ? '' : 'w-28',
})));

async function load() {
    loading.value = true;
    try {
        const params = { tab: tab.value, ...(status.value && tab.value !== 'todo' ? { status: status.value } : {}), ...(keyword.value.trim() ? { keyword: keyword.value.trim() } : {}) };
        const { data } = await window.axios.get(route('approval.box.list'), { params });
        rows.value = data.rows ?? [];
        todoCount.value = data.counts?.todo ?? 0;
        return rows.value;
    } catch (e) {
        showFlash(failMsg(e, '목록을 불러오지 못했습니다.'), true);
        return [];
    } finally {
        loading.value = false;
    }
}

async function pick(idx) {
    dLoading.value = true;
    try {
        const { data } = await window.axios.get(route('approval.box.show', idx));
        doc.value = data.doc;
    } catch (e) {
        doc.value = null;
        showFlash(failMsg(e, '문서를 불러오지 못했습니다.'), true);
    } finally {
        dLoading.value = false;
    }
}

function onTab() {
    doc.value = null;
    status.value = '';
    load();
}
function reset() {
    status.value = '';
    keyword.value = '';
    load();
}

// 처리 · 회수 뒤 : 목록 · 상세를 다시 ( 내가 결재할 탭이면 그 줄은 빠진다 — 상세는 그대로 보여 준다 )
async function afterAct() {
    const idx = doc.value?.approval_doc_idx;
    await load();
    if (idx) pick(idx);
}

// ---- 원본 보기 ( 12-22 ) — 그 문서의 상세 창을 읽기 전용 모달로 ( 창은 누를 때 불러온다 ) ----
//   창 안에서 승인 · 반려하면 결재함 목록 · 상세를 다시 불러온다
const modalStore = useModalStore();
const ORIGIN_FORMS = {
    PURCHASE_ORDER: { comp: defineAsyncComponent(() => import('@core/Components/Purchase/PurchaseOrderForm.vue')), props: (d) => ({ order: { purchase_order_idx: d.ref_idx } }) },
    SALES_ORDER:    { comp: defineAsyncComponent(() => import('@core/Components/Order/SalesOrderForm.vue')),       props: (d) => ({ order: { sales_order_idx: d.ref_idx } }) },
    SHIPMENT:       { comp: defineAsyncComponent(() => import('@core/Components/Shipment/ShipmentForm.vue')),      props: (d) => ({ shipmentIdx: d.ref_idx }) },
};
function openOrigin() {
    const d = doc.value;
    const f = ORIGIN_FORMS[d.doc_type];
    if (!f) {
        if (d.origin_url) router.visit(d.origin_url);   // 상세 창이 없는 문서 종류 — 예전처럼 그 화면으로
        return;
    }
    modalStore.open(f.comp, {
        ...f.props(d),
        canWrite:   false,
        canDelete:  false,
        onSaved:    () => afterAct(),
        modalTitle: `${d.type_name} 상세 [ ${d.doc_no} ]`,
    }, { size: 'xl' });
}

async function recall() {
    const r = await showAlert('회수', `${doc.value.doc_no} 결재를 회수합니다.\n원본은 결재 요청 전으로 돌아갑니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        await window.axios.post(route('approval.box.recall'), { approval_doc_idx: doc.value.approval_doc_idx });
        showFlash(`${doc.value.doc_no} 회수했습니다.`);
        afterAct();
    } catch (e) {
        showFlash(failMsg(e, '회수하지 못했습니다.'), true);
    } finally {
        busy.value = false;
    }
}

// 알림에서 온 경우 ?kw=문서 번호 — 탭을 차례로 찾아 그 문서를 연다
onMounted(async () => {
    const kw = new URLSearchParams(window.location.search).get('kw')?.trim() || '';
    if (!kw) { load(); return; }
    keyword.value = kw;
    for (const t of ['todo', 'ref', 'done', 'mine']) {
        tab.value = t;
        const found = await load();
        if (found.length) { pick(found[0].approval_doc_idx); return; }
    }
    tab.value = 'todo';
    keyword.value = '';
    load();
});
</script>
