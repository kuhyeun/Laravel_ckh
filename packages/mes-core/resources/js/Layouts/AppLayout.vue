<!-- 앱 틀 ( 12-07 새 디자인 ) : 왼쪽 메뉴가 맨 위까지( 회사 이름은 메뉴 위 ) · 오른쪽에 상단바 + 본문
     메뉴 접기 = html.sidebar-collapsed ( 폭은 core.css · 아이콘만 남는다 ) -->
<template>
    <div class="flex h-screen">
        <aside id="app-sidebar" class="app-sidebar w-[236px] shrink-0 border-r border-gray-200 bg-white overflow-hidden transition-[width] duration-[250ms] ease-[cubic-bezier(0.2,0,0,1)]">
            <LeftMenu :menu-items="menuItems" :admin-items="adminItems"></LeftMenu>
        </aside>

        <div class="flex flex-col flex-1 min-w-0">
            <header class="shrink-0 border-b border-gray-200 bg-white">
                <TopFrame></TopFrame>
            </header>

            <main class="app-content flex flex-col flex-1 min-h-0 overflow-y-auto p-[12px] bg-white">
                <slot></slot>
            </main>
            <DevSourceTag class="fixed bottom-1.5 right-2 z-40" :name="page.component ? `Pages/${page.component}.vue` : ''" />
        </div>

        <!-- <footer class="app-footer border-t">
            <BottomFrame></BottomFrame>
        </footer> -->

        <BaseModal></BaseModal>
        <ToastHost></ToastHost>
        <SessionWatcher></SessionWatcher>
    </div>
</template>

<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import TopFrame from '../Components/Layout/TopFrame.vue';
import LeftMenu from '../Components/Layout/LeftMenu.vue';
import BottomFrame from '../Components/Layout/BottomFrame.vue';
import BaseModal from '../Components/Modals/BaseModal.vue';
import ToastHost from '../Components/Common/ToastHost.vue';
import SessionWatcher from '../Components/Layout/SessionWatcher.vue';
import DevSourceTag from '../Components/Common/DevSourceTag.vue';
import { useDeletedUserMark } from '../Composables/useDeletedUserMark';

const page = usePage();
useDeletedUserMark();   // 삭제한 사용자 이름 빨간색 ( 12-01 · 화면 어디서든 )
const menuItems = computed(() => page.props.userMenu ?? []);
const adminItems = computed(() => page.props.adminMenu ?? []);
</script>