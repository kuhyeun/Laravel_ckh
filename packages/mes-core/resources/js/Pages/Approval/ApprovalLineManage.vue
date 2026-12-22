<!-- 결재선 관리 ( 13002 · 12-21 ) / 전자결재 > 결재선 관리 — 서버 Approval/ApprovalLineController · docs/전자결재-설계.md §3 · §6-1
     - 탭 「결재선」 : 왼쪽 결재선 목록( 종류 · 기본 · 사용 · 단계 요약 ) → 줄을 누르면 오른쪽에서 고친다 · [+ 새 결재선]
         단계 : 결재( 승인해야 다음 ) · 합의( 동의 · 흐름을 막음 ) · 참조( 알림만 · 바로 지나감 ) / 여러 명이면 전원 · 한 명
         결재자 : 사람마다 전결 권한( 결재 단계만 ) · 결재함을 열 권한이 없으면 ⚠ ( 권한은 사용자 · 템플릿에서 )
         기본 결재선은 종류마다 하나 ( 전결 규정이 안 맞을 때 ) · 고쳐도 이미 올린 결재는 그대로
     - 탭 「전결 규정」 : 문서 종류 + 금액 구간( 이상 ~ 이하 ) → 결재선 · 위에서부터 맞는 첫 규정 · 안 맞으면 기본 결재선 · 목록 통째로 [저장]
       12-21 : 일단 숨김 ( SHOW_RULES ) — 규정이 없으면 늘 기본 결재선이라 결재만 쓰는 데는 문제없다 · 서버 · 표는 그대로 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <PageTabs v-model="tab" :tabs="TABS">
            <span class="text-xs text-gray-400">고쳐도 이미 올린 결재는 그대로 진행됩니다.</span>
        </PageTabs>

        <p v-if="offTypes.length" class="mb-2 px-3 py-1.5 rounded border border-amber-200 bg-amber-50 text-xs text-amber-700 shrink-0">
            결재 사용이 꺼진 문서 : {{ offTypes.join(', ') }} — 시스템 설정 → 전자결재에서 켜야 결재를 받습니다.
        </p>

        <!-- ===== 결재선 ===== -->
        <div v-if="tab === 'line'" class="flex flex-1 min-h-0 gap-3">
            <section class="w-[40%] min-w-[380px] flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">결재선 <span class="text-xs font-normal text-gray-400">{{ lines.length }}</span></span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canWrite" size="sm" variant="primary" @click="startNew">+ 새 결재선</BaseButton>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto">
                    <p v-if="loading" class="py-8 text-center text-sm text-gray-400">불러오는 중…</p>
                    <p v-else-if="!lines.length" class="py-8 text-center text-sm text-gray-400">결재선이 없습니다.<template v-if="canWrite"> [+ 새 결재선] 으로 만드세요.</template></p>
                    <button v-for="l in lines" :key="l.approval_line_idx" type="button"
                        class="w-full text-left px-3 py-2 border-b border-gray-100 hover:bg-gray-50"
                        :class="[form.approval_line_idx === l.approval_line_idx ? 'bg-blue-50 hover:bg-blue-50' : '', l.is_use !== 'Y' ? 'opacity-60' : '']"
                        @click="edit(l)">
                        <div class="flex items-center gap-1.5 text-sm">
                            <span class="text-[11px] px-1.5 rounded bg-gray-200 text-gray-700">{{ l.type_name }}</span>
                            <b class="truncate">{{ l.line_name }}</b>
                            <span v-if="l.is_default === 'Y'" class="text-[11px] px-1.5 rounded bg-blue-600 text-white">기본</span>
                            <span v-if="l.is_use !== 'Y'" class="text-[11px] text-gray-400">사용 안 함</span>
                            <div class="flex-1"></div>
                            <span v-if="SHOW_RULES && l.ruled" class="text-[11px] text-gray-400">규정 {{ l.ruled }}</span>
                        </div>
                        <p class="mt-0.5 text-xs text-gray-500 truncate">{{ summary(l) }}</p>
                    </button>
                </div>
            </section>

            <section class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <p v-if="!editing" class="m-auto text-sm text-gray-400">왼쪽에서 결재선을 고르거나 새로 만드세요.</p>
                <template v-else>
                    <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                        <span class="text-sm font-semibold text-gray-700">{{ form.approval_line_idx ? '결재선 고치기' : '새 결재선' }}</span>
                        <span v-if="form.used" class="text-xs text-gray-400">올린 결재 {{ form.used }}건에 쓰임</span>
                        <div class="flex-1"></div>
                        <BaseButton v-if="canDelete && form.approval_line_idx" size="sm" variant="danger" :disabled="busy" @click="removeLine">삭제</BaseButton>
                    </div>
                    <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-3 text-sm">
                        <div class="flex flex-wrap items-center gap-3">
                            <label class="text-gray-600 font-semibold">문서 종류</label>
                            <BaseSelect v-model="form.doc_type" :options="lineDocTypes" class="w-32" :disabled="!canWrite" />
                            <label class="text-gray-600 font-semibold">결재선 명칭</label>
                            <BaseInput v-model="form.line_name" class="w-64" maxlength="60" placeholder="예 : 팀장 → 공장장" :disabled="!canWrite" />
                            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none" title="전결 규정이 안 맞을 때 쓰는 결재선 ( 종류마다 하나 )">
                                <input type="checkbox" class="accent-blue-600" :checked="form.is_default === 'Y'" :disabled="!canWrite" @change="form.is_default = $event.target.checked ? 'Y' : 'N'" /> 기본 결재선
                            </label>
                            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                                <input type="checkbox" class="accent-blue-600" :checked="form.is_use === 'Y'" :disabled="!canWrite" @change="form.is_use = $event.target.checked ? 'Y' : 'N'" /> 사용
                            </label>
                        </div>

                        <div class="space-y-2">
                            <div v-for="(st, i) in form.stages" :key="st._key" class="border rounded" :class="st.step_type === 'REFERENCE' ? 'border-sky-200' : 'border-gray-200'">
                                <div class="flex items-center gap-2 px-3 py-1.5 bg-gray-50/70 border-b border-gray-200">
                                    <b class="text-gray-700 w-12">{{ i + 1 }}단계</b>
                                    <BaseSelect v-model="st.step_type" :options="opts.step_types" size="md" class="w-24" :disabled="!canWrite" />
                                    <template v-if="st.members.length > 1 && st.step_type !== 'REFERENCE'">
                                        <BaseSelect v-model="st.parallel_rule" :options="PARALLEL" size="md" class="w-40" :disabled="!canWrite" />
                                    </template>
                                    <span class="text-xs text-gray-400">{{ STEP_HELP[st.step_type] }}</span>
                                    <div class="flex-1"></div>
                                    <template v-if="canWrite">
                                        <button type="button" class="px-1 text-gray-400 hover:text-gray-700 disabled:opacity-30" :disabled="i === 0" title="위로" @click="move(i, -1)">▲</button>
                                        <button type="button" class="px-1 text-gray-400 hover:text-gray-700 disabled:opacity-30" :disabled="i === form.stages.length - 1" title="아래로" @click="move(i, 1)">▼</button>
                                        <button type="button" class="px-1 text-gray-400 hover:text-red-500" title="단계 빼기" @click="form.stages.splice(i, 1)">✕</button>
                                    </template>
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5 px-3 py-2">
                                    <span v-for="(m, j) in st.members" :key="m.account_idx" class="inline-flex items-center gap-1 h-7 px-2 rounded border border-gray-300 bg-white">
                                        <span class="font-medium">{{ nameOf(m.account_idx) }}</span>
                                        <ExclamationTriangleIcon v-if="!boxOk(m.account_idx)" class="w-4 h-4 text-amber-500" title="결재함을 열 권한이 없습니다 ( 사용자 · 권한 템플릿에서 결재함 읽기를 주세요 )" />
                                        <label v-if="st.step_type === 'APPROVAL'" class="ml-1 inline-flex items-center gap-0.5 text-xs text-gray-500 cursor-pointer select-none" title="승인할 때 남은 단계를 건너뛰고 끝낼 수 있습니다">
                                            <input type="checkbox" class="accent-blue-600" :checked="m.can_final === 'Y'" :disabled="!canWrite" @change="m.can_final = $event.target.checked ? 'Y' : 'N'" />전결
                                        </label>
                                        <button v-if="canWrite" type="button" class="text-gray-400 hover:text-red-500" title="빼기" @click="st.members.splice(j, 1)">✕</button>
                                    </span>
                                    <UserSelect v-if="canWrite" :key="`${st._key}-${addSeq}`" :model-value="''" :users="pickable(st)" empty-label="+ 사람 추가" size="md" class="w-36"
                                        @update:model-value="v => addMember(st, v)" />
                                    <span v-if="!st.members.length" class="text-xs text-red-500">사람을 한 명 이상 넣으세요</span>
                                </div>
                            </div>
                            <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="addStage">+ 단계 추가</BaseButton>
                        </div>
                        <p class="text-xs text-gray-400 leading-5">
                            순서대로 진행합니다. 어느 단계든 한 명이라도 반려하면 문서 전체가 반려됩니다.<br>
                            ⚠ 표시는 결재함을 열 권한이 없는 사람입니다. 그대로 두면 그 사람은 결재할 수 없습니다.
                        </p>
                    </div>
                    <div v-if="canWrite" class="flex items-center justify-end gap-2 px-3 py-2 border-t border-gray-200 bg-gray-50/70 shrink-0">
                        <BaseButton variant="secondary" :disabled="busy" @click="cancelEdit">취소</BaseButton>
                        <BaseButton variant="primary" :disabled="busy" @click="saveLine">{{ busy ? '저장 중…' : '저장' }}</BaseButton>
                    </div>
                </template>
            </section>
        </div>

        <!-- ===== 전결 규정 ===== -->
        <div v-else class="flex flex-col flex-1 min-h-0 border border-gray-200">
            <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                <span class="text-sm font-semibold text-gray-600">전결 규정 <span class="text-xs font-normal text-gray-400">{{ rules.length }}</span></span>
                <span class="text-xs text-gray-400">위에서부터 맞는 첫 규정의 결재선을 씁니다. 맞는 규정이 없으면 그 종류의 기본 결재선. 금액을 비우면 그 쪽 끝이 없습니다.</span>
                <div class="flex-1"></div>
                <span v-if="rulesDirty" class="text-xs text-amber-600">저장하지 않은 변경이 있습니다</span>
                <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="addRule">+ 규정 추가</BaseButton>
                <BaseButton v-if="canWrite" size="sm" variant="primary" :disabled="busy || !rulesDirty" @click="saveRules">저장</BaseButton>
            </div>
            <LineTable :columns="ruleColumns" :empty="!rules.length" empty-text="전결 규정이 없습니다. 모든 결재는 기본 결재선으로 갑니다." size="sm" class="border-0 rounded-none flex-1 min-h-0">
                <tr v-for="(r, i) in rules" :key="r._key" class="align-middle" :class="r.is_use !== 'Y' ? 'bg-gray-50/60' : ''">
                    <td class="px-1 py-1 text-center whitespace-nowrap">
                        <template v-if="canWrite">
                            <button type="button" class="px-0.5 text-gray-400 hover:text-gray-700 disabled:opacity-30" :disabled="i === 0" @click="moveRule(i, -1)">▲</button>
                            <button type="button" class="px-0.5 text-gray-400 hover:text-gray-700 disabled:opacity-30" :disabled="i === rules.length - 1" @click="moveRule(i, 1)">▼</button>
                        </template>
                        <span class="ml-1 text-gray-500">{{ i + 1 }}</span>
                    </td>
                    <td class="px-2 py-1"><BaseSelect v-model="r.doc_type" :options="opts.doc_types" size="md" class="w-full" :disabled="!canWrite" @update:model-value="r.approval_line_idx = ''" /></td>
                    <td class="px-2 py-1"><BaseInput v-model="r.amount_min" type="number" min="0" class="w-full text-right" placeholder="하한 없음" :disabled="!canWrite" /></td>
                    <td class="px-2 py-1"><BaseInput v-model="r.amount_max" type="number" min="0" class="w-full text-right" placeholder="상한 없음" :disabled="!canWrite" /></td>
                    <td class="px-2 py-1"><BaseSelect v-model="r.approval_line_idx" :options="lineOptions(r.doc_type)" size="md" class="w-full" placeholder="결재선 선택" :disabled="!canWrite" /></td>
                    <td class="px-2 py-1">
                        <div class="flex items-center justify-center">
                            <input type="checkbox" class="w-4 h-4 m-0" :checked="r.is_use === 'Y'" :disabled="!canWrite" @change="r.is_use = $event.target.checked ? 'Y' : 'N'" />
                        </div>
                    </td>
                    <td class="px-2 py-1 text-xs text-gray-500">{{ ruleText(r) }}</td>
                    <td class="px-1 py-1 text-center">
                        <button v-if="canWrite && (!r.approval_rule_idx || canDelete)" type="button" class="text-gray-400 hover:text-red-500" title="빼기 ( 저장할 때 삭제 )" @click="rules.splice(i, 1)">✕</button>
                    </td>
                </tr>
            </LineTable>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline';
import AppLayout from '@core/Layouts/AppLayout.vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();

const page      = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

const SHOW_RULES = false;   // 전결 규정 탭 ( 12-21 일단 숨김 — 켜면 다시 보인다 )
const TABS = [{ key: 'line', label: '결재선' }, ...(SHOW_RULES ? [{ key: 'rule', label: '전결 규정' }] : [])];
const PARALLEL = [{ value: 'ALL', label: '전원 승인해야 다음' }, { value: 'ANY', label: '한 명만 승인하면 다음' }];
const STEP_HELP = { APPROVAL: '승인해야 다음 단계로', AGREEMENT: '동의해야 다음 단계로', REFERENCE: '알림만 · 바로 지나감' };

const tab     = ref('line');
const loading = ref(true);
const busy    = ref(false);
const opts    = reactive({ doc_types: [], step_types: [], users: [], doc_settings: {} });
const lines   = ref([]);
let keySeq = 0;

const userMap  = computed(() => Object.fromEntries(opts.users.map(u => [u.account_idx, u])));
const nameOf   = (idx) => userMap.value[idx] ? (userMap.value[idx].user_name || userMap.value[idx].user_id) : '( 사용 안 함 )';
const boxOk    = (idx) => userMap.value[idx]?.box !== false;
const typeName = (t) => opts.doc_types.find(d => d.value === t)?.label ?? t;
const offTypes = computed(() => opts.doc_types.filter(d => opts.doc_settings[d.value] === false).map(d => d.label));
// 결재선의 문서 종류 ( 12-22 ) — 시스템 설정에서 결재가 꺼진 문서는 보이되 고를 수 없다 ( 숨기지 않음 )
//   고치는 결재선의 원래 문서 종류는 꺼져 있어도 그대로 둔다 ( 값이 사라지지 않게 )
const isOn = (t) => opts.doc_settings[t] !== false;
const lineDocTypes = computed(() => opts.doc_types.map(d => ({
    ...d,
    label:    isOn(d.value) ? d.label : `${d.label} ( 꺼짐 )`,
    disabled: !isOn(d.value) && !(form.approval_line_idx && d.value === form.doc_type),
})));
const firstOnType = () => (opts.doc_types.find(d => isOn(d.value)) ?? opts.doc_types[0])?.value ?? 'SHIPMENT';
const stepName = (t) => opts.step_types.find(s => s.value === t)?.label ?? t;

function summary(l) {
    return l.stages.map((s, i) => `${i + 1}.${stepName(s.step_type)} ${s.members.map(m => m.name).join('·')}${s.members.length > 1 && s.step_type !== 'REFERENCE' ? (s.parallel_rule === 'ANY' ? '( 한 명 )' : '( 전원 )') : ''}`).join(' → ');
}

// ---- 결재선 편집 ----
const editing = ref(false);
const blankForm = () => ({ approval_line_idx: null, doc_type: firstOnType(), line_name: '', is_default: 'N', is_use: 'Y', used: 0,
    stages: [{ _key: ++keySeq, step_type: 'APPROVAL', parallel_rule: 'ALL', members: [] }] });
const form = reactive(blankForm());

function startNew() {
    Object.assign(form, blankForm());
    form.is_default = lines.value.some(l => l.doc_type === form.doc_type && l.is_default === 'Y') ? 'N' : 'Y';
    editing.value = true;
}
function edit(l) {
    Object.assign(form, {
        approval_line_idx: l.approval_line_idx, doc_type: l.doc_type, line_name: l.line_name, is_default: l.is_default, is_use: l.is_use, used: l.used,
        stages: l.stages.map(s => ({ _key: ++keySeq, step_type: s.step_type, parallel_rule: s.parallel_rule, members: s.members.map(m => ({ account_idx: m.account_idx, can_final: m.can_final })) })),
    });
    editing.value = true;
}
function cancelEdit() {
    editing.value = false;
    Object.assign(form, blankForm());
}
function addStage() {
    form.stages.push({ _key: ++keySeq, step_type: 'APPROVAL', parallel_rule: 'ALL', members: [] });
}
function move(i, d) {
    const [s] = form.stages.splice(i, 1);
    form.stages.splice(i + d, 0, s);
}
const addSeq = ref(0);
const pickable = (st) => opts.users.filter(u => !st.members.some(m => m.account_idx === u.account_idx));
function addMember(st, v) {
    if (v === '' || v === null) return;
    st.members.push({ account_idx: Number(v), can_final: 'N' });
    addSeq.value++;   // 고르기 칸을 다시 「+ 사람 추가」로
}

async function saveLine() {
    if (!form.line_name.trim()) { showFlash('결재선 이름을 넣으세요.', true); return; }
    if (!form.stages.length) { showFlash('단계를 하나 이상 넣으세요.', true); return; }
    const empty = form.stages.findIndex(s => !s.members.length);
    if (empty >= 0) { showFlash(`${empty + 1}단계에 사람을 넣으세요.`, true); return; }
    busy.value = true;
    try {
        const payload = { ...form, stages: form.stages.map(({ _key, ...s }) => s) };
        delete payload.used;
        const { data } = await window.axios.post(route('approval.line.saveLine'), payload);
        showFlash(`${form.line_name} 결재선을 저장했습니다.`);
        await loadLines();
        const saved = lines.value.find(l => l.approval_line_idx === data.approval_line_idx);
        if (saved) edit(saved);
    } catch (e) {
        showFlash(failMsg(e, '저장하지 못했습니다.'), true);
    } finally {
        busy.value = false;
    }
}

async function removeLine() {
    const r = await showAlert('결재선 삭제', `${form.line_name} 결재선을 지웁니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        await window.axios.post(route('approval.line.deleteLine'), { approval_line_idx: form.approval_line_idx });
        showFlash(`${form.line_name} 결재선을 지웠습니다.`);
        cancelEdit();
        loadLines();
    } catch (e) {
        showFlash(failMsg(e, '지우지 못했습니다.'), true);
    } finally {
        busy.value = false;
    }
}

// ---- 전결 규정 ----
const ruleColumns = [
    { key: 'no',   label: '순서',      width: 'w-20' },
    { key: 'type', label: '문서 종류', width: 'w-32' },
    { key: 'min',  label: '금액 이상', width: 'w-40' },
    { key: 'max',  label: '금액 이하', width: 'w-40' },
    { key: 'line', label: '결재선',    width: 'w-64' },
    { key: 'use',  label: '사용',      width: 'w-16' },
    { key: 'text', label: '뜻',        align: 'left' },
    { key: 'del',  label: '',          width: 'w-10' },
];
const rules     = ref([]);
const rulesOrig = ref('');
const toRule = (r) => ({ _key: ++keySeq, approval_rule_idx: r.approval_rule_idx ?? null, doc_type: r.doc_type, amount_min: r.amount_min ?? '', amount_max: r.amount_max ?? '', approval_line_idx: r.approval_line_idx ?? '', is_use: r.is_use ?? 'Y' });
const ruleSnap = () => JSON.stringify(rules.value.map(({ _key, ...r }) => r));
const rulesDirty = computed(() => ruleSnap() !== rulesOrig.value);
const lineOptions = (t) => lines.value.filter(l => l.doc_type === t).map(l => ({ value: l.approval_line_idx, label: `${l.line_name}${l.is_use !== 'Y' ? ' ( 사용 안 함 )' : ''}` }));
const won = (v) => Number(v).toLocaleString();
function ruleText(r) {
    const min = r.amount_min !== '' && r.amount_min !== null, max = r.amount_max !== '' && r.amount_max !== null;
    const range = min && max ? `${won(r.amount_min)} ~ ${won(r.amount_max)}원` : min ? `${won(r.amount_min)}원 이상` : max ? `${won(r.amount_max)}원 이하` : '금액과 상관없이';
    const line = lines.value.find(l => l.approval_line_idx === Number(r.approval_line_idx));
    return `${typeName(r.doc_type)} ${range} → ${line ? line.line_name : '?'}`;
}
function addRule() {
    rules.value.push(toRule({ doc_type: opts.doc_types[0]?.value ?? 'SHIPMENT' }));
}
function moveRule(i, d) {
    const [r] = rules.value.splice(i, 1);
    rules.value.splice(i + d, 0, r);
}
async function saveRules() {
    const bad = rules.value.findIndex(r => !r.approval_line_idx);
    if (bad >= 0) { showFlash(`${bad + 1}번째 규정의 결재선을 고르세요.`, true); return; }
    busy.value = true;
    try {
        const payload = rules.value.map(({ _key, ...r }) => ({ ...r, amount_min: r.amount_min === '' ? null : r.amount_min, amount_max: r.amount_max === '' ? null : r.amount_max }));
        const { data } = await window.axios.post(route('approval.line.saveRules'), { rules: payload });
        applyRules(data.rules);
        showFlash('전결 규정을 저장했습니다.');
        loadLines();
    } catch (e) {
        showFlash(failMsg(e, '저장하지 못했습니다.'), true);
    } finally {
        busy.value = false;
    }
}
function applyRules(list) {
    rules.value = (list ?? []).map(toRule);
    rulesOrig.value = ruleSnap();
}

// ---- 불러오기 ----
async function loadLines() {
    const { data } = await window.axios.get(route('approval.line.lines'));
    lines.value = data.lines ?? [];
}
onMounted(async () => {
    try {
        const [f, , r] = await Promise.all([
            window.axios.get(route('approval.line.formData')), loadLines(), window.axios.get(route('approval.line.rules')),
        ]);
        Object.assign(opts, f.data);
        applyRules(r.data.rules);
    } catch (e) {
        showFlash(failMsg(e, '불러오지 못했습니다.'), true);
    } finally {
        loading.value = false;
    }
});
</script>
