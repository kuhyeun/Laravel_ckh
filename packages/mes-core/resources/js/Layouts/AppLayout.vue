<template>
    <div class="flex flex-col h-screen">
        <header class="border-b">
            <TopFrame></TopFrame>
        </header>

        <div class="flex flex-1 overflow-hidden">
            <aside id="app-sidebar" class="app-sidebar w-[230px] border-r transition-all duration-300 ease-in-out overflow-y-auto overflow-x-hidden">
                <LeftMenu :menu-items="menuItems" :admin-items="adminItems"></LeftMenu>
            </aside>

            <main class="app-content flex flex-col flex-1 overflow-y-auto p-[12px] bg-white">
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