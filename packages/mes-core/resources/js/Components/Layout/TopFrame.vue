<!-- 상단바 ( 12-07 새 디자인 ) : [메뉴 접기] 상위 메뉴 / 지금 메뉴 ······ [스캔] [알림] | 사용자 [로그아웃]  ( 대시보드는 왼쪽 위 회사 이름 ) -->
<template>
    <div class="flex items-center h-14 px-4 gap-2">
        <button id="sidebar-toggle" type="button" class="p-1.5 rounded-md text-gray-600 hover:bg-gray-100" :title="uiStore.collapsed ? '메뉴 펴기' : '메뉴 접기'" @click="uiStore.toggleSidebar()">
            <Bars3Icon class="h-5 w-5" />
        </button>

        <div v-if="menuPath.length" class="flex items-baseline gap-1.5 min-w-0 ml-1 whitespace-nowrap">
            <template v-for="(name, i) in menuPath.slice(0, -1)" :key="i">
                <span class="text-sm text-gray-500">{{ name }}</span>
                <span class="text-sm text-gray-300">/</span>
            </template>
            <h2 class="text-lg font-bold tracking-tight text-gray-900 truncate">{{ menuPath[menuPath.length - 1] }}</h2>
            <span v-if="page.props.readOnly && page.props.auth?.user?.user_level === 0" class="ml-1 self-center text-xs px-1.5 py-0.5 rounded bg-gray-100 text-gray-500">조회 전용</span>
        </div>
        <div class="flex-1"></div>
        <!-- 스캔 ( 11-26 ) — 스캐너는 어디서 찍어도 된다( 전역 감지 · 포커스를 뺏지 않음 )
             평소엔 QR 아이콘만 · 누르면 손으로 넣는 칸이 펼쳐진다( Enter = 이동 후 접힘 · Esc · 바깥 누르면 접힘 ) · 처리 중엔 아이콘이 깜빡인다 -->
        <div v-if="scanOn" class="flex items-center">
            <span class="relative flex items-center">
                <button v-if="!scanOpen" type="button" class="p-1.5 rounded-md text-gray-600 hover:bg-gray-100"
                    :class="scanState.busy ? 'animate-pulse text-blue-600' : ''"
                    title="바코드 · QR 은 어디서나 찍으면 됩니다. 번호를 손으로 넣으려면 누르세요" @click="openScan">
                    <QrCodeIcon class="h-5 w-5" />
                </button>
                <template v-else>
                    <QrCodeIcon class="absolute left-2 h-4 w-4 pointer-events-none" :class="scanState.busy ? 'animate-pulse text-blue-600' : 'text-gray-400'" />
                    <input ref="scanEl" v-model="scanText" v-scan-input type="text" class="h-8 w-52 rounded border border-gray-300 bg-white pl-7 pr-2 text-sm placeholder:text-gray-400 focus:border-blue-500 focus:outline-none"
                        :class="scanState.busy ? 'opacity-60' : ''" placeholder="번호 입력 후 Enter"
                        @keydown.enter.prevent="onScanEnter" @keydown.esc.prevent="closeScan" @blur="closeScan" />
                </template>
            </span>
        </div>
        <div class="flex items-center gap-1 shrink-0 whitespace-nowrap">
            <NotificationBell class="ml-1.5" />
            <span class="w-px h-5 mr-1.5 bg-gray-200"></span>
            <button id="user-info" type="button" class="flex items-center gap-1.5 h-8 px-1.5 rounded-md text-sm text-gray-700 hover:bg-gray-100" title="로그인 정보" @click="openUserInfo">
                <UserCircleIcon class="h-5 w-5" />{{ page.props.auth?.user?.user_name }}
            </button>
            <button type="button" class="p-1.5 rounded-md text-gray-600 hover:bg-gray-100" title="로그아웃" @click="logout"><ArrowRightOnRectangleIcon class="h-5 w-5" /></button>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, nextTick } from 'vue';
import { route } from 'ziggy-js';
import { useUiStore } from '@core/Stores/uiStore';
import { useModalStore } from '@core/Stores/modalStore';
import { usePage } from '@inertiajs/vue3';
import NotificationBell from '@core/Components/Layout/NotificationBell.vue';
import { Bars3Icon, QrCodeIcon, UserCircleIcon, ArrowRightOnRectangleIcon } from '@heroicons/vue/24/outline';
import { installScanner, dispatchScan, scanState } from '@core/Composables/useScanner';
import { vScanInput } from '@core/Composables/scanInput';

// 스캔 ( 11-26 ) — 전역 감지 설치 · 손으로 넣는 칸
const scanOn   = route().has('production.scan.resolve');
const scanText = ref('');
const scanOpen = ref(false);   // 손으로 넣는 칸 펼침 ( 평소엔 아이콘만 )
const scanEl   = ref(null);
if (scanOn) installScanner();
function openScan() {
    scanOpen.value = true;
    nextTick(() => scanEl.value?.focus());
}
function closeScan() {
    scanOpen.value = false;
    scanText.value = '';
}
function onScanEnter() {
    const code = scanText.value.trim();
    closeScan();
    if (code) dispatchScan(code);
}

// 로그아웃은 POST ( 11-09 코드 검사 A-4 — GET 이면 다른 사이트의 링크 · 이미지 하나로 강제 로그아웃됐다 ) · axios 가 XSRF 토큰을 붙인다
async function logout() {
    if (!await useModalStore().confirmLeave()) return;   // 최소화한 창이 있으면 묻는다 ( 12-07 )
    try { await window.axios.post(route('user.logout')); } catch (e) { /* 이미 끊긴 세션이어도 로그인으로 */ }
    window.location.href = route('user.login');
}
import UserDetail from '@core/Components/Modals/UserDetails.vue';

const uiStore = useUiStore();
const modalStore = useModalStore();
const page = usePage();

// 지금 화면의 메뉴 이름들 [ 상위 …, 지금 메뉴 ] ( 서버가 준 menuCode 로 메뉴 트리에서 찾는다 — 메뉴가 아닌 화면은 비움 )
const menuPath = computed(() => {
    const code = page.props.menuCode;
    if (!code) return [];
    const find = (items, path) => {
        for (const m of items ?? []) {
            const here = [...path, m.menu_name];
            if (m.menu_code === code) return here;
            const hit = find(m.children, here);
            if (hit) return hit;
        }
        return null;
    };
    return find(page.props.userMenu, []) ?? find(page.props.adminMenu, []) ?? [];
});

// 로그인한 사람 ( 서버 공유 props auth.user — HandleInertiaRequests ) · 사번 · 부서 · 직급은 myProfile
const openUserInfo = () => {
    const me = page.props.auth?.user ?? {};

    console.log( me );

    const user = {
        id: me.user_id ?? '',
        name: me.user_name ?? '',
        level: me.user_level ?? 99,
        // 사용자관리의 사번 · 부서 · 직급 ( 12-08 )
        empNo: page.props.myProfile?.emp_no ?? '',
        dept: page.props.myProfile?.dept_name ?? '',
        position: page.props.myProfile?.position_name ?? '',
    };

    const modalOptions = {
        size: "xs",
        closeOnClickOutside: true,
        closeOnEsc: true
    };

    modalStore.open( UserDetail, { modalTitle: "로그인 정보", user }, modalOptions );
};
</script>
