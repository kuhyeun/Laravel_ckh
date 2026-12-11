<!-- 칸 오류 표시 ( 공통 · 12-11 ) — FormField 를 못 쓰는 칸( 표 줄 · 묶음 칸 )용
     <div><BaseInput v-model="x" /><FieldError :error="errors.x" label="수량" /></div>
     - 글씨를 그리지 않는다 : 감싼 요소( 부모 )에 빨간 테두리 · Toast · 그 안 첫 입력 요소에 포커스 ( fieldErrorBus )
     - 고치기 시작하면( input · change ) 빨강을 끈다 -->
<template>
    <span ref="root" class="hidden"></span>
</template>

<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { errorSeq, field as reportField, message as toastMessage } from '@core/Utils/fieldErrorBus';

const props = defineProps({
    error: { type: [String, Array], default: '' },
    label: { type: String, default: '' },
    mark:  { type: Boolean, default: true },   // false : 묶음( 표 전체 ) 오류 — 테두리 · 포커스 없이 Toast 만
});
const text = computed(() => (Array.isArray(props.error) ? props.error[0] : props.error) || '');

const root = ref(null);
let host = null;
const off = () => host?.classList.remove('field-has-error');

function report() {
    if (!props.mark) { if (text.value) toastMessage(() => text.value); return; }
    host = root.value?.parentElement ?? null;
    if (!host) return;
    host.classList.toggle('field-has-error', !!text.value);
    host.removeEventListener('input', off);
    host.removeEventListener('change', off);
    if (!text.value) return;
    host.addEventListener('input', off, { once: true });
    host.addEventListener('change', off, { once: true });
    reportField(host, props.label, () => text.value);
}
watch([() => props.error, errorSeq], report, { flush: 'post' });
onMounted(() => { if (text.value) report(); });
onBeforeUnmount(() => { off(); host?.removeEventListener('input', off); host?.removeEventListener('change', off); });
</script>
