<!-- 결재 처리 ( 12-21 · 전자결재 ) — 지금 단계 결재자에게만 보인다 ( doc.can_act ) · 결재함 상세 · 출하 창
     - 의견( 반려면 사유 — 꼭 ) + [반려] [전결 승인]( 전결 권한자만 ) [승인]( 합의 단계면 [합의] )
     - 처리하면 @done( 문서 상태 ) — 부른 화면이 다시 불러온다 -->
<template>
    <div v-if="doc.can_act" class="flex items-center gap-1.5" :class="inline ? '' : 'flex-wrap'">
        <BaseInput v-model="comment" size="md" :class="inline ? 'w-56' : 'flex-1 min-w-[12rem]'" maxlength="500"
            :placeholder="`의견 ( 반려면 사유 — 꼭 )`" @keydown.enter.prevent />
        <BaseButton variant="danger" :disabled="busy" @click="reject">반려</BaseButton>
        <BaseButton v-if="doc.can_final" variant="secondary" :disabled="busy" title="이후 단계를 건너뛰고 여기서 승인으로 끝냅니다" @click="approve(true)">전결 승인</BaseButton>
        <BaseButton variant="primary" :disabled="busy" @click="approve(false)">{{ doc.act_type === 'AGREEMENT' ? '합의' : '승인' }}</BaseButton>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';

const props = defineProps({
    doc:    { type: Object, required: true },   // ApprovalService::progress
    inline: { type: Boolean, default: false },   // 한 줄 ( 창 아래 버튼 줄 )
});
const emit = defineEmits(['done']);
const { showFlash } = useToast();

const comment = ref('');
const busy    = ref(false);

const DONE_TEXT = { APPROVED: '승인으로 결재가 끝났습니다.', REJECTED: '반려했습니다.', PENDING: '처리했습니다. 다음 결재자에게 넘어갑니다.' };

async function send(name, body, text) {
    busy.value = true;
    try {
        const { data } = await window.axios.post(route(`approval.box.${name}`), { approval_doc_idx: props.doc.approval_doc_idx, ...body });
        showFlash(`${props.doc.doc_no} ${text ?? DONE_TEXT[data.status] ?? '처리했습니다.'}`);
        comment.value = '';
        emit('done', data.status);
    } catch (e) {
        showFlash(failMsg(e, '처리하지 못했습니다.'), true);
    } finally {
        busy.value = false;
    }
}

async function approve(final) {
    if (final) {
        const r = await showAlert('전결 승인', `${props.doc.doc_no} 를 전결로 승인합니다.\n남은 단계는 건너뛰고 결재가 끝납니다.`, 'question', 'confirm');
        if (!r.isConfirmed) return;
    }
    send('approve', { comment: comment.value, final }, final ? '전결로 승인했습니다.' : null);
}

async function reject() {
    if (!comment.value.trim()) { showFlash('반려 사유를 의견 칸에 넣으세요.', true); return; }
    const r = await showAlert('반려', `${props.doc.doc_no} 를 반려합니다.\n사유 : ${comment.value.trim()}`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    send('reject', { comment: comment.value });
}
</script>
