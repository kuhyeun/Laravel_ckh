<template>
    <SkfiFloor ref="floor" manage :can-write="canWrite">
        <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
    </SkfiFloor>
</template>

<script setup>
import { ref } from 'vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import SkfiFloor from '@core/Components/Skfi/SkfiFloor.vue';

defineProps({ canWrite: Boolean });
const emit = defineEmits(['close']);
const floor = ref(null);

function canClose() {
    return !floor.value?.editing() || window.confirm('편집 중인 배치도를 저장하지 않고 닫을까요?');
}
defineExpose({ canClose });
</script>

<style>
/* 설비 위치 지정 창만 화면의 위아래 여백을 줄인다. */
.modal-overlay:has(.mes-floor) { padding: 1vh 1vw; }
.modal-overlay:has(.mes-floor) .modal-inner.size-full { height: 98vh; max-height: 98vh; max-width: 98vw; }
.modal-overlay:has(.mes-floor) .modal-body { padding: 6px; }
</style>
