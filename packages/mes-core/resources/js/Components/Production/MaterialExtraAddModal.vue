<!-- BOM 외 자재 추가 창 ( 12-14 · 자재출고 패널 머리줄 [BOM 외 자재 추가] ) — 자재 고르기 · 사유 → [추가] 하면 출고 자재 목록에 'BOM 외' 자재가 생긴다
     - 처리는 패널의 onAdd( item, reason ) — 서버 extraAdd 후 목록을 다시 불러온다 · 실패하면 오류 문구를 돌려준다 ( 창은 그대로 ) -->
<template>
    <div class="flex flex-col gap-3 text-sm">
        <p class="text-xs text-gray-500">이 작업지시의 BOM 에 없는 자재를 출고 목록에 더합니다. 더한 뒤 수량을 넣고 [출고] 하세요.</p>

        <FormField label="자재" required :error="errors.item_idx">
            <ItemPicker v-model="form.item_idx" :remote="{ types: ['MATERIAL'] }" :exclude="exclude" class="w-full" placeholder="자재 선택" :disabled="saving" @select="it => picked = it" />
        </FormField>
        <FormField label="사유" :error="errors.reason">
            <BaseInput v-model="form.reason" class="w-full" maxlength="200" placeholder="예 : 불량 보충 ( 선택 )" :disabled="saving" @keyup.enter="save" />
        </FormField>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">{{ saving ? '추가 중…' : '추가' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    exclude: { type: Array, default: () => [] },       // 이미 출고 목록에 있는 자재 item_idx
    onAdd:   { type: Function, required: true },       // async ( item, reason ) → 오류 문구( 없으면 '' )
});
const emit = defineEmits(['close']);

const form   = reactive({ item_idx: '', reason: '' });
const picked = ref(null);
const saving = ref(false);
const errors = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);

async function save() {
    if (saving.value) return;
    errors.value = {};
    errorMsg.value = '';
    if (!form.item_idx || !picked.value) {
        errors.value = { item_idx: '자재를 고르세요.' };
        return;
    }
    saving.value = true;
    try {
        const err = await props.onAdd(picked.value, form.reason?.trim() || null);
        if (err) {
            errorMsg.value = err;
            return;
        }
        emit('close');
    } finally {
        saving.value = false;
    }
}
</script>
