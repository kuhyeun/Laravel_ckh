<!-- 사용자 정보 ( 상단 ⓘ — TopFrame ) : 로그인한 아이디 · 이름 · 사번 · 부서 · 직급 · 계정 유형
     12-14 UI 정리 — 위 : 이름 첫 글자 동그라미 + 이름 · 아이디 + 권한 배지 / 아래 : 사번 · 부서 · 직급 목록 -->
<template>
    <div class="pt-1">
        <!-- 머리 : 동그라미 · 이름 · 아이디 · 권한 -->
        <div class="flex items-center gap-3">
            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-blue-100 text-lg font-bold text-blue-700">
                {{ initial }}
            </div>
            <div class="min-w-0 flex-1">
                <div class="truncate text-base font-semibold text-gray-900">{{ user.name || '-' }}</div>
                <div class="truncate text-sm text-gray-500">{{ user.id || '-' }}</div>
            </div>
            <span class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset" :class="level.cls">
                {{ level.text }}
            </span>
        </div>

        <!-- 목록 : 사번 · 부서 · 직급 -->
        <dl class="mt-4 divide-y divide-gray-100 rounded-lg border border-gray-200 bg-gray-50/60">
            <div v-for="row in rows" :key="row.label" class="flex items-center gap-3 px-3 py-2.5">
                <component :is="row.icon" class="h-4 w-4 shrink-0 text-gray-400" />
                <dt class="w-12 shrink-0 text-sm text-gray-500">{{ row.label }}</dt>
                <dd class="min-w-0 flex-1 truncate text-right text-sm font-medium" :class="row.value ? 'text-gray-800' : 'text-gray-400'">
                    {{ row.value || '-' }}
                </dd>
            </div>
        </dl>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { IdentificationIcon, BuildingOffice2Icon, BriefcaseIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
    user: {
        type: Object,
        required: true,
    }
});

// 계정 권한 → 이름 · 배지 색
const LEVELS = {
    0:  { text: '시스템 관리자', cls: 'bg-red-50 text-red-700 ring-red-200' },
    1:  { text: '관리자',       cls: 'bg-indigo-50 text-indigo-700 ring-indigo-200' },
    10: { text: '중간 관리자',  cls: 'bg-amber-50 text-amber-700 ring-amber-200' },
    99: { text: '사용자',       cls: 'bg-gray-50 text-gray-600 ring-gray-200' },
};

const level = computed(() => {
    const lv = props.user.level;

    if (lv == null || lv === '') return { text: '-', cls: 'bg-gray-50 text-gray-500 ring-gray-200' };
    return LEVELS[lv] ?? { text: `레벨 ${lv}`, cls: 'bg-gray-50 text-gray-600 ring-gray-200' };
});

// 동그라미 글자 : 이름 첫 글자 ( 없으면 아이디 첫 글자 )
const initial = computed(() => {
    const s = String(props.user.name || props.user.id || '?').trim();
    return (s[0] || '?').toUpperCase();
});

const rows = computed(() => [
    { label: '사번', value: props.user.empNo,    icon: IdentificationIcon },
    { label: '부서', value: props.user.dept,     icon: BuildingOffice2Icon },
    { label: '직급', value: props.user.position, icon: BriefcaseIcon },
]);
</script>
