<!-- 사용자 등록/수정/삭제 모달
     - member prop 있으면 수정( + 삭제 ), 없으면 등록
     - 저장/삭제 후 onSaved() 콜백으로 목록 새로고침 + close -->
<template>
    <div class="mt-3 text-sm">

        <!-- 속성 2열 그리드 -->
        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            <FormField label="아이디" required :error="errors.user_id">
                <BaseInput v-model="form.user_id" class="w-full" size="md" placeholder="로그인 아이디" />
            </FormField>
            <FormField label="이름" required :error="errors.user_name">
                <BaseInput v-model="form.user_name" class="w-full" size="md" placeholder="사용자 이름" />
            </FormField>
            <FormField label="비밀번호" :required="!isEdit" :error="errors.user_pw">
                <BaseInput v-model="form.user_pw" type="password" class="w-full" size="md" :placeholder="isEdit ? '변경 시에만 입력' : '8자 이상'" />
            </FormField>
            <FormField label="권한 레벨" required :error="errors.user_level">
                <BaseSelect v-model="form.user_level" :options="levelOptions" class="w-full" size="md" />
            </FormField>
            <FormField label="사번" :error="errors.emp_no">
                <BaseInput v-model="form.emp_no" class="w-full" size="md" maxlength="30" />
            </FormField>
            <FormField label="부서" :error="errors.dept_code">
                <BaseSelect v-model="form.dept_code" :options="codeSelect('DEPT')" class="w-full" size="md" />
            </FormField>
            <FormField label="직급" :error="errors.position_code">
                <BaseSelect v-model="form.position_code" :options="codeSelect('POSITION')" class="w-full" size="md" />
            </FormField>
            <div>
                <label class="block text-[13px] text-black font-medium mb-1">권한 템플릿</label>
                <BaseSelect v-if="Number(form.user_level) > 1" v-model="form.permission_template_idx" :options="templateOptions" class="w-full" size="md" />
                <p v-else class="h-[30px] flex items-center text-xs text-gray-400">관리자는 템플릿 없이 메뉴관리의 레벨 권한을 씁니다.</p>
                <p v-if="templateChanged" class="text-xs text-amber-600 mt-0.5">템플릿을 바꾸면 이 사용자의 개인 지정 권한은 초기화됩니다.</p>
                <FieldError :error="errors.permission_template_idx" />
            </div>
            <div class="flex items-end">
                <BaseCheckbox variant="switch" v-model="form.is_use">{{ form.is_use ? '사용' : '미사용' }}</BaseCheckbox>
            </div>
        </div>

        <!-- 액션 -->
        <div class="modal-foot flex items-center justify-end gap-2 mt-3 pt-4 border-t">
            <BaseButton v-if="isEdit && canDelete" variant="danger" size="sm" @click="remove">삭제</BaseButton>
            <div class="flex-1"></div>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" size="sm" :disabled="saving" @click="save">
                {{ isEdit ? '저장' : '등록' }}
            </BaseButton>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import FormField from '@core/Components/Common/FormField.vue';
import { showAlert } from '@core/Utils/message.js';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

// 부서 · 직급 = 공통코드 ( 코드관리에서 더하고 고친다 )
const { options: codeOptions } = useCommonCode(['DEPT', 'POSITION']);
const codeSelect = (group) => [{ value: '', label: '— 선택 안 함 —' }, ...codeOptions(group)];

const props = defineProps({
    member:    { type: Object,   default: null },   // 있으면 수정, 없으면 등록
    templates: { type: Array,    default: () => [] },   // 권한 템플릿 [{ template_idx, template_name }]
    canWrite:  { type: Boolean,  default: false },
    canDelete: { type: Boolean,  default: false },
    onSaved:   { type: Function, default: null },   // 저장/삭제 후 호출 ( 목록 새로고침 )
});
const emit = defineEmits(['close']);

const isEdit = computed(() => !!props.member?.account_idx);

// 로그인 사용자 레벨 ( 공유 prop )
const page    = usePage();
const myLevel = computed(() => Number(page.props.auth?.user?.user_level ?? 99));

const ALL_LEVELS = [
    { value: 0,  label: '시스템관리자 (0)' },
    { value: 1,  label: '관리자 (1)' },
    { value: 10, label: '중간관리자 (10)' },
    { value: 99, label: '사용자 (99)' },
];
// 나보다 하위 레벨( 숫자 > 내 레벨 )만 부여 가능 — 시스템관리자( 0 )만 같은 레벨까지 ( 서버 MemberController::minAssignable 과 같게 )
const levelOptions = computed(() => ALL_LEVELS.filter(o => myLevel.value === 0 ? o.value >= 0 : o.value > myLevel.value));

const form = reactive({
    account_idx: props.member?.account_idx ?? null,
    user_id:     props.member?.user_id ?? '',
    user_name:   props.member?.user_name ?? '',
    emp_no:        props.member?.emp_no ?? '',
    dept_code:     props.member?.dept_code ?? '',
    position_code: props.member?.position_code ?? '',
    user_level:  props.member?.user_level ?? 99,
    is_use:      props.member?.is_use ?? true,
    user_pw:     '',
    // 권한 템플릿 ( 11-13 — 등록하면서 바로 지정 · 세부 조정은 사용자권한관리 )
    permission_template_idx: props.member?.permission_template_idx ? String(props.member.permission_template_idx) : '',
});
const templateOptions = computed(() => [{ value: '', label: '템플릿 없음' }, ...props.templates.map(t => ({ value: String(t.template_idx), label: t.template_name }))]);
const templateChanged = computed(() => isEdit.value && Number(form.user_level) > 1
    && String(props.member?.permission_template_idx ?? '') !== String(form.permission_template_idx ?? ''));

const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

async function save() {
    // 비밀번호를 입력한 경우엔 변경됨을 한번 더 안내
    if (form.user_pw) {
        const msg = isEdit.value
            ? '입력한 비밀번호로 이 사용자의 비밀번호가 변경됩니다. 저장하시겠습니까?'
            : '입력한 비밀번호로 계정을 등록합니다. 등록하시겠습니까?';
        const result = await showAlert('비밀번호 확인', msg, 'question', 'confirm');
        if (!result.isConfirmed) return;
    }

    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        await window.axios.post(route('basic.mem.save'), { ...form, dept_code: form.dept_code || null, position_code: form.position_code || null,
            permission_template_idx: form.permission_template_idx ? Number(form.permission_template_idx) : null });
        props.onSaved?.();
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = e.response.data.errors || {};
        } else if (e.response?.status === 403) {
            errorMsg.value = '상위 권한 사용자는 수정할 수 없습니다.';
        } else {
            errorMsg.value = '저장에 실패했습니다.';
        }
    } finally {
        saving.value = false;
    }
}

async function remove() {
    const result = await showAlert('사용자 삭제', '이 사용자를 삭제합니다.\n권한 · 알림 설정 · 그리드 설정이 지워지고 목록 · 로그인 · 작업자 고르기에서 빠집니다.\n과거 기록에는 「이름 (삭제)」로 빨갛게 남고, 같은 아이디로 다시 만들 수 있습니다.\n( 잠깐 막기만 하려면 「사용」을 끄세요 )', 'warning', 'confirm');
    if (!result.isConfirmed) return;
    errorMsg.value = '';
    try {
        await window.axios.post(route('basic.mem.del'), { account_idx: form.account_idx });
        props.onSaved?.();
        emit('close');
    } catch (e) {
        if (e.response?.status === 409)      errorMsg.value = '자기 자신은 삭제할 수 없습니다.';
        else if (e.response?.status === 403) errorMsg.value = '상위 권한 사용자는 삭제할 수 없습니다.';
        else                                 errorMsg.value = '삭제에 실패했습니다.';
    }
}
</script>
