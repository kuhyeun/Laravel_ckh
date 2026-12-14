<!-- 거래처 등록/수정 폼 ( BAS-01 ) — 모달 본체
     - partner prop( 목록 행 ) 있으면 수정 : 열릴 때 출고지·담당자까지 다시 조회
     - 탭 : 기본 / 담당자(N) / 출고지(N)  → 저장은 한 번에 ( 거래처 + 출고지 + 담당자 ) · 12-14 : 출고지 탭에서 저장하면 창을 닫지 않고 목록만 다시 불러온 뒤 저장된 값으로 다시 채운다
       첨부 탭은 저장한 뒤 첨부 ( AttachFiles — 올리기 · 삭제는 바로 저장 )
     - 담당자 소속은 출고지 key 로 연결 ( 새로 추가한 출고지도 저장 전에 고를 수 있음 )
     - 입고검사( 검사함 / 검사 안 함 — 거래처 값이 가장 먼저 · 11-13 ) : 정책 quality.incoming_inspection 의 거래처 덮어쓰기. 구매처 · 외주처일 때만 ( 아니면 서버가 해제 )
       품목이 무검사면 거래처 값은 무시되고, 그 외에는 거래처 값이 있으면 거래처가 이긴다
     - 삭제 없음 : 사용 여부로 내림 -->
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
                <span v-if="t.key === 'contacts' || t.key === 'sites'" class="text-xs text-gray-400">( {{ t.key === 'contacts' ? form.contacts.length : form.sites.length }} )</span>
                <span v-if="t.key === 'files' && fileCount" class="text-xs text-gray-400">( {{ fileCount }} )</span>
                <span v-if="tabHasError(t.key)" class="ml-0.5 text-red-500">•</span>
            </button>
        </div>

        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
            <!-- 탭 1 · 기본 -->
            <div v-show="tab === 'basic'" class="grid grid-cols-2 gap-x-4 gap-y-3 pt-4">
                <!-- 맨 위 : 구분 · 사용 여부를 왼쪽에 나란히 — 11-19 -->
                <div class="col-span-2 flex items-start gap-10">
                    <div class="min-w-0">
                        <label class="block text-gray-500 font-medium mb-1">구분 <span class="text-red-400">*</span> <span class="text-xs text-gray-400">( 여러 개 선택 가능 )</span></label>
                        <div class="flex items-center gap-5 h-[30px]">
                            <BaseCheckbox v-for="r in ROLES" :key="r.key" v-model="form[r.key]" true-value="Y" false-value="N" :disabled="!canWrite">
                                {{ r.label }}
                            </BaseCheckbox>
                        </div>
                        <FieldError :error="errors.roles" />
                    </div>
                    <FormField label="사용 여부" class="shrink-0">
                        <div class="flex items-center h-[30px]">
                            <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="!canWrite">
                                {{ form.is_use === 'Y' ? '사용' : '미사용' }}
                            </BaseCheckbox>
                        </div>
                    </FormField>
                </div>
                <!-- 입고검사 ( 입고가 있는 거래처 = 구매처 · 외주처 ) — 구분 바로 아래 ( 구분을 고르면 나타난다 · 11-19 ) -->
                <div v-if="hasIncoming && incomingField" class="col-span-2 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60">
                    <PolicyOverrideField
                        v-model="policies['quality.incoming_inspection']"
                        :field="incomingField"
                        label="입고검사"
                        :disabled="!canWrite"
                        :error="errors['policies.quality.incoming_inspection']?.[0] ?? ''"
                    >
                        <template #default="{ effective }">
                            <p class="text-xs text-gray-400 mt-1">
                                여기에 값을 정하면 이 거래처에서 들어오는 자재는 품목 설정과 상관없이 모두 그렇게 처리합니다. 정하지 않으면 품목 → 시스템 설정 순서로 따릅니다.
                            </p>
                            <p v-if="policies['quality.incoming_inspection'] === 'FULL'" class="text-xs text-blue-600 mt-0.5">
                                이 거래처에서 들어오는 자재는 모두 입고검사를 합니다.
                            </p>
                            <p v-if="policies['quality.incoming_inspection'] === 'NONE'" class="text-xs text-amber-600 mt-0.5">
                                이 거래처에서 들어오는 자재는 품목이 검사함이어도 검사하지 않습니다.
                            </p>
                        </template>
                    </PolicyOverrideField>
                </div>
                <!-- 입고검사 사용 = N 이면 칸이 없다 ( depends_on ) → 이유 안내 ( 11-23 ) -->
                <div v-else-if="hasIncoming && policiesLoaded" class="col-span-2 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60">
                    <div class="mb-1 text-gray-500 font-medium">입고검사</div>
                    <p class="text-xs text-gray-500 leading-5">시스템 설정 '입고검사 사용'이 꺼져 있어 모든 입고가 검사 없이 재고에 잡힙니다.<br>거래처별로 정하려면 시스템 설정에서 먼저 켜 주세요.</p>
                </div>
                <!-- 새 거래처는 비우면 자동 ( 고객사 CU · 구매처 SU · 외주처 SC + 일련번호 · 11-12 ) -->
                <FormField label="거래처코드" :required="isEdit" :hint="isEdit ? '' : '비우면 자동'" :error="errors.partner_code">
                    <BaseInput v-model="form.partner_code" class="w-full" :placeholder="isEdit ? '예: PT-0012' : `비우면 자동 ( 예: ${autoCodeHint} )`" :disabled="!canWrite" />
                </FormField>
                <FormField label="거래처명" required :error="errors.partner_name">
                    <BaseInput v-model="form.partner_name" class="w-full" :disabled="!canWrite" />
                </FormField>

                <FormField label="사업자번호" :error="errors.biz_no">
                    <BaseInput v-model="form.biz_no" class="w-full" placeholder="000-00-00000" :disabled="!canWrite" />
                </FormField>
                <!-- 대표자 ( 11-25 — 예전 라벨이 「담당자」였다 · 담당자는 담당자 탭 ) · 문서( 거래명세서 · 발주서 … )의 거래처 대표자 -->
                <!--   순서 ( 11-25 ) : 사업자번호 · 대표자 / 거래처 전화 · 대표자 전화 / FAX · 이메일 — 두 칸씩 같은 폭 -->
                <FormField label="대표자" hint="담당자는 [ 담당자 ] 탭" :error="errors.ceo_name">
                    <BaseInput v-model="form.ceo_name" class="w-full" maxlength="50" :disabled="!canWrite" />
                </FormField>
                <FormField label="거래처 전화번호" :error="errors.tel">
                    <BaseInput v-model="form.tel" class="w-full" placeholder="000-0000-0000" maxlength="30" :disabled="!canWrite" />
                </FormField>
                <FormField label="대표자 전화번호" :error="errors.ceo_tel">
                    <BaseInput v-model="form.ceo_tel" class="w-full" placeholder="010-0000-0000" maxlength="30" :disabled="!canWrite" />
                </FormField>
                <FormField label="FAX" :error="errors.fax">
                    <BaseInput v-model="form.fax" class="w-full" placeholder="000-0000-0000" maxlength="30" :disabled="!canWrite" />
                </FormField>
                <FormField label="이메일" :error="errors.email">
                    <BaseInput v-model="form.email" type="email" class="w-full" placeholder="name@example.com" maxlength="100" :disabled="!canWrite" />
                </FormField>
                <FormField label="주소" :error="errors.address" class="col-span-2">
                    <BaseInput v-model="form.address" class="w-full" maxlength="200" :disabled="!canWrite" />
                </FormField>
                <!-- 비고 : 처음엔 한 줄( 주소 칸과 같은 높이 · 11-25 — 창에 스크롤이 덜 생기게 ) · 길면 모서리를 끌어 늘린다 / ! : 공통 textarea.base-input 이 최소 2줄 높이를 정해 두어서 · 처음 높이는 인라인( 끌어 늘리면 브라우저가 이 값을 바꾼다 ) -->
                <FormField label="비고" class="col-span-2">
                    <textarea v-model="form.remark" rows="1" class="base-input w-full !min-h-[30px] !py-[5px] !leading-[18px]" style="height: 30px" :class="!canWrite ? 'resize-none': 'resize-y'" :disabled="!canWrite"></textarea>
                </FormField>
            </div>

            <!-- 탭 2 · 담당자 N -->
            <div v-show="tab === 'contacts'" class="pt-4">
                <div class="flex items-center justify-between mb-2">
                    <p class="text-xs text-gray-400">구분은 역할, 소속은 출고지입니다. 소속을 비우면 본사로 봅니다.</p>
                    <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="addContact">+ 담당자</BaseButton>
                </div>
                <p v-if="!contactTypeLoading && !contactTypeOptions.length" class="mb-2 text-xs text-amber-600">
                    등록된 담당자 구분이 없습니다. 코드관리의 PARTNER_CONTACT_TYPE 그룹에 먼저 추가하세요.
                </p>

                <div class="overflow-x-auto border rounded">
                    <table class="w-full min-w-[696px] table-fixed text-sm">
                        <colgroup>
                            <col class="w-32">
                            <col class="w-32">
                            <col class="w-36">
                            <col class="w-48">
                            <col>
                            <col v-if="canWrite" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5 font-medium">구분 <span class="text-red-400">*</span></th>
                                <th class="px-2 py-1.5 font-medium">소속</th>
                                <th class="px-2 py-1.5 font-medium">이름 <span class="text-red-400">*</span></th>
                                <th class="px-2 py-1.5 font-medium">연락처</th>
                                <th class="px-2 py-1.5 font-medium">이메일</th>
                                <th v-if="canWrite" class="px-2 py-1.5"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.contacts.length">
                                <td :colspan="canWrite ? 6 : 5" class="px-2 py-4 text-center text-gray-400">담당자가 없습니다.</td>
                            </tr>
                            <tr v-for="(c, i) in form.contacts" :key="c._rowKey" class="border-t align-top">
                                <td class="px-1.5 py-1">
                                    <BaseSelect v-model="c.contact_type" :options="contactTypeRowOptions(c)" size="md" class="w-full" placeholder="선택" :disabled="!canWrite" />
                                    <FieldError :error="rowError('contacts', i, 'contact_type')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseSelect v-model="c.site_key" :options="siteOptions" size="md" class="w-full" :disabled="!canWrite" />
                                    <FieldError :error="rowError('contacts', i, 'site_key')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="c.contact_name" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('contacts', i, 'contact_name')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="c.phone" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('contacts', i, 'phone')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="c.email" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('contacts', i, 'email')" />
                                </td>
                                <td v-if="canWrite" class="px-1.5 text-center py-1 leading-[30px]">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="행 삭제" @click="form.contacts.splice(i, 1)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 탭 3 · 출고지 N -->
            <div v-show="tab === 'sites'" class="pt-4">
                <div class="flex items-center justify-between mb-2">
                    <p class="text-xs text-gray-400">출고지를 삭제하면 그 소속 담당자는 본사로 바뀝니다.</p>
                    <BaseButton v-if="canWrite" size="sm" variant="secondary" @click="addSite">+ 출고지</BaseButton>
                </div>

                <div class="overflow-x-auto border rounded">
                    <table class="w-full min-w-[584px] table-fixed text-sm">
                        <colgroup>
                            <col class="w-40">
                            <col>
                            <col class="w-36">
                            <col class="w-20">
                            <col v-if="canWrite" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5 font-medium">출고지명 <span class="text-red-400">*</span></th>
                                <th class="px-2 py-1.5 font-medium">주소</th>
                                <th class="px-2 py-1.5 font-medium">연락처</th>
                                <th class="px-2 py-1.5 font-medium">담당자</th>
                                <th v-if="canWrite" class="px-2 py-1.5"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.sites.length">
                                <td :colspan="canWrite ? 5 : 4" class="px-2 py-4 text-center text-gray-400">출고지가 없습니다.</td>
                            </tr>
                            <tr v-for="(s, i) in form.sites" :key="s.key" class="border-t align-top">
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="s.site_name" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('sites', i, 'site_name')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="s.address" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('sites', i, 'address')" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="s.tel" size="md" :disabled="!canWrite" />
                                    <FieldError :error="rowError('sites', i, 'tel')" />
                                </td>
                                <td class="px-1.5 text-center text-xs text-gray-500 py-1 leading-[30px]">
                                    {{ form.contacts.filter(c => c.site_key === s.key).length }} 명
                                </td>
                                <td v-if="canWrite" class="px-1.5 text-center py-1 leading-[30px]">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="행 삭제" @click="removeSite(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 탭 4 · 첨부 ( 사업자등록증 · 계약서 · 밀시트 등 — 수정 : 올리기 · 삭제는 바로 저장 / 신규 : 골라 두면 저장할 때 올린다 ) -->
            <div v-show="tab === 'files'" class="pt-4">
                <AttachFiles ref="attachRef" deferred ref-type="partner" :ref-id="form.partner_idx" category="ETC" :readonly="!canWrite" @change="n => fileCount = n" />
                <p v-if="isEdit && canWrite" class="mt-2 text-xs text-gray-400">첨부는 올리거나 지우면 바로 반영됩니다. ( [수정]을 누르지 않아도 됩니다 )</p>
            </div>
        </template>

        <!-- 액션 -->
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ canWrite ? '취소' : '닫기' }}</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" size="sm" :disabled="saving || loading" @click="save">
                {{ isEdit ? '저장' : '등록' }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useCommonCode } from '@core/Composables/useCommonCode';
import PolicyOverrideField from '@core/Components/Config/PolicyOverrideField.vue';
import { PARTNER_ROLES } from '@core/Components/Config/partnerCodes';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import { showAlert } from '@core/Utils/message';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

// 신규 등록 때 골라 둔 첨부를 저장 뒤 올린다 ( AttachFiles deferred · 11-12 ) — 실패한 파일만 알린다
const attachRef = ref(null);
async function flushAttach(refId) {
    const failed = (await attachRef.value?.flush(refId)) ?? [];
    if (failed.length) await showAlert('첨부 일부 실패', `저장은 되었고, 아래 파일은 올리지 못했습니다. 수정 화면에서 다시 올리세요.\n${failed.join('\n')}`, 'warning');
}

const props = defineProps({
    partner:  { type: Object,   default: null },   // 목록 행 ( partner_idx 로 상세 재조회 )
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },   // 저장 후 호출 ( 저장된 거래처 전달 )
});
const emit = defineEmits(['close']);

const isEdit = computed(() => !!props.partner?.partner_idx);
// 거래처코드 자동 생성 예시 ( 서버 CodeGenerator 와 같은 머리글자 )
const autoCodeHint = computed(() => `${form.is_customer === 'Y' ? 'CU' : form.is_supplier === 'Y' ? 'SU' : form.is_subcon === 'Y' ? 'SC' : 'PT'}-0001`);

const TABS = [
    { key: 'basic',    label: '기본' },
    { key: 'contacts', label: '담당자' },
    { key: 'sites',    label: '출고지' },
    { key: 'files',    label: '첨부' },
];

const fileCount = ref(0);   // 첨부 탭 머리의 개수
const ROLES = PARTNER_ROLES;

const tab = ref('basic');

// ---- 폼 ----
let rowSeq = 0;
const newKey = (prefix) => `${prefix}${Date.now().toString(36)}${++rowSeq}`;

const form = reactive({
    partner_idx:  props.partner?.partner_idx ?? null,
    partner_code: '',
    partner_name: '',
    is_supplier:  'N',
    is_customer:  'Y',
    is_subcon:    'N',
    biz_no:       '',
    ceo_name:     '',
    address:      '',
    tel:          '',
    ceo_tel:      '',
    fax:          '',
    email:        '',
    is_use:       'Y',
    remark:       '',
    sites:        [],   // [{ site_idx, key, site_name, address, tel, remark }]
    contacts:     [],   // [{ contact_idx, _rowKey, contact_type, site_key, contact_name, phone, email, remark }]
});

function applyPartner(p) {
    Object.assign(form, {
        partner_idx:  p.partner_idx,
        partner_code: p.partner_code ?? '',
        partner_name: p.partner_name ?? '',
        is_supplier:  p.is_supplier ?? 'N',
        is_customer:  p.is_customer ?? 'N',
        is_subcon:    p.is_subcon ?? 'N',
        biz_no:       p.biz_no ?? '',
        ceo_name:     p.ceo_name ?? '',
        address:      p.address ?? '',
        tel:          p.tel ?? '',
        ceo_tel:      p.ceo_tel ?? '',
        fax:          p.fax ?? '',
        email:        p.email ?? '',
        is_use:       p.is_use ?? 'Y',
        remark:       p.remark ?? '',
        sites:        (p.sites ?? []).map(s => ({ ...s })),
        contacts:     (p.contacts ?? []).map(c => ({ ...c, site_key: c.site_key ?? '', _rowKey: `c${c.contact_idx}` })),
    });
}

// ---- 정책 덮어쓰기 ( 입고검사 ) ----
const policyFields  = ref([]);        // PolicyService::entityFields
const policiesLoaded = ref(false);    // 불러온 뒤에만 '꺼져 있음' 안내 ( 깜빡임 방지 )
const policies      = reactive({});   // key → 덮어쓴 값 ( '' = 설정에 맞춤 )
const incomingField = computed(() => policyFields.value.find(f => f.key === 'quality.incoming_inspection') ?? null);
const hasIncoming   = computed(() => form.is_supplier === 'Y' || form.is_subcon === 'Y');

async function loadPolicies() {
    try {
        const { data } = await window.axios.get(route('config.partner.policies'), {
            params: form.partner_idx ? { partner_idx: form.partner_idx } : {},
        });
        policyFields.value = data.policies ?? [];
        policyFields.value.forEach(f => { policies[f.key] = f.override ?? ''; });
        policiesLoaded.value = true;
    } catch (e) {
        errorMsg.value = '입고검사 설정을 불러오지 못했습니다.';
    }
}

// 수정이면 출고지·담당자까지 조회
const loading = ref(false);
onMounted(async () => {
    loadPolicies();
    if (!isEdit.value) return;
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.partner.show', form.partner_idx));
        applyPartner(data.partner);
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '거래처를 찾을 수 없습니다. 목록을 새로고침하세요.' : '거래처를 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

function addContact() {
    form.contacts.push({
        contact_idx: null, _rowKey: newKey('c'),
        contact_type: contactTypeOptions.value[0]?.value ?? '',
        site_key: '', contact_name: '', phone: '', email: '', remark: '',
    });
}

function addSite() {
    form.sites.push({ site_idx: null, key: newKey('n'), site_name: '', address: '', tel: '', remark: '' });
}

// 출고지 행 삭제 → 그 소속 담당자는 본사로
function removeSite(i) {
    const key = form.sites[i].key;
    form.contacts.forEach(c => { if (c.site_key === key) c.site_key = ''; });
    form.sites.splice(i, 1);
}

// 소속 선택지 : 본사 + 출고지( 저장 전 새 출고지 포함 )
const siteOptions = computed(() => [
    { value: '', label: '본사' },
    ...form.sites.map(s => ({ value: s.key, label: s.site_name || '( 이름 없음 )' })),
]);

// ---- 담당자 구분 ( 코드 마스터 PARTNER_CONTACT_TYPE ) ----
const { options: codeOptions, loading: contactTypeLoading } = useCommonCode(['PARTNER_CONTACT_TYPE']);
const contactTypeOptions = computed(() => codeOptions('PARTNER_CONTACT_TYPE'));
// 기존 담당자의 구분이 미사용으로 내려가 목록에 없으면 현재 값은 보이도록 추가
function contactTypeRowOptions(c) {
    const opts = contactTypeOptions.value;
    if (c.contact_type && !contactTypeLoading.value && !opts.some(o => o.value === c.contact_type)) {
        return [...opts, { value: c.contact_type, label: `${c.contact_type} ( 미사용 )` }];
    }
    return opts;
}

// ---- 저장 ----
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

// 오류 키 → 탭 ( sites.0.site_name → sites / contacts.1.email → contacts / 그 외 기본 )
const tabOf = (field) => field.startsWith('sites.') ? 'sites' : field.startsWith('contacts.') ? 'contacts' : 'basic';
const tabHasError = (key) => Object.keys(errors.value).some(f => tabOf(f) === key);
const rowError = (list, i, field) => errors.value[`${list}.${i}.${field}`]?.[0] ?? '';

async function save() {
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const payload = {
            ...form,
            sites:    form.sites.map(({ site_idx, key, site_name, address, tel, remark }) => ({ site_idx, key, site_name, address, tel, remark })),
            contacts: form.contacts.map(({ _rowKey, ...c }) => ({ ...c, site_key: c.site_key || null })),
            // '' = 설정에 맞춤 → null ( 덮어쓰기 해제 )
            policies: Object.fromEntries(Object.entries(policies).map(([k, v]) => [k, v === '' ? null : v])),
        };
        const { data } = await window.axios.post(route('config.partner.save'), payload);
        await flushAttach(data.partner?.partner_idx);
        props.onSaved?.(data.partner);   // 목록 다시 불러오기 · 알림 ( PartnerManage )
        // 12-14 : 출고지 탭에서 저장하면 창은 그대로 두고 저장된 값으로 다시 채운다 ( 출고지를 이어서 넣기 )
        //   새 출고지 · 담당자에 번호( site_idx · contact_idx )가 붙어야 다음 저장 때 또 새로 만들지 않는다 → 상세를 다시 읽는다
        if (tab.value === 'sites' && data.partner?.partner_idx) {
            form.partner_idx = data.partner.partner_idx;
            try {
                const { data: d } = await window.axios.get(route('config.partner.show', form.partner_idx));
                applyPartner(d.partner);
            } catch {
                emit('close');   // 저장은 됐다 — 다시 읽지 못하면 창을 닫는다 ( 같은 출고지를 또 만들지 않게 )
            }
            return;
        }
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data.errors || {};
            const first = Object.keys(errors.value)[0];
            if (first) tab.value = tabOf(first);
        } else if (e.response?.status === 403) {
            errorMsg.value = '저장 권한이 없습니다.';
        } else if (e.response?.status === 404) {
            errorMsg.value = '거래처를 찾을 수 없습니다. 목록을 새로고침하세요.';
        } else {
            errorMsg.value = '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
