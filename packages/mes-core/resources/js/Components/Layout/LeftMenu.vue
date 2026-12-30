<!-- 왼쪽 메뉴 ( 12-07 새 디자인 ) — AppLayout 의 사이드바 안
     - 펼침 : 대메뉴 아이콘 + 이름 · 하위 메뉴( MenuItem )
     - 접음( uiStore.collapsed ) : 아이콘만 — 마우스를 올리거나 누르면 오른쪽에 하위 메뉴 판( body 로 띄워 사이드바에 잘리지 않게 ) · 화면을 옮기면 닫힘 -->
<template>
    <div class="flex flex-col h-full">
        <!-- 회사 로고 가운데 ( 자사정보관리 ) — 로고가 없을 때만 첫 글자 네모 + 상호( 상호도 없으면 MES ) · 접으면 집 아이콘( 로고는 지우지 않고 숨기기만 — 펼 때 다시 불러오지 않게 ) · 누르면 대시보드 -->
        <!-- 폭 고정 ( 12-30 ) : 사이드바 폭이 줄고 느는 동안 가운데 아이콘 · 로고가 따라 미끄러지지 않게 ( 접힘 56 · 펼침 235 ) -->
        <Link :href="route('user.dashboard')" class="flex items-center justify-center gap-2.5 h-14 px-2 shrink-0 whitespace-nowrap overflow-hidden" :class="collapsed ? 'w-[56px]' : 'w-[235px]'" title="대시보드로">
            <Transition name="side-fade"><span v-show="collapsed" class="grid place-items-center w-[38px] h-[38px] rounded-lg text-gray-600 hover:bg-gray-100 hover:text-gray-900"><HomeIcon class="w-5 h-5" /></span></Transition>
            <Transition name="side-fade"><img v-if="page.props.company?.logo" v-show="!collapsed" :src="page.props.company.logo" alt="" class="h-11 w-auto max-w-[200px] object-contain" /></Transition>
            <template v-if="!page.props.company?.logo">
                <Transition name="side-fade"><span v-show="!collapsed" class="grid place-items-center w-[30px] h-[30px] rounded-[7px] bg-blue-600 text-white text-sm font-bold shrink-0">{{ companyMark }}</span></Transition>
                <Transition name="side-fade"><span v-show="!collapsed" class="text-[15px] font-bold text-gray-800 truncate">{{ company }}</span></Transition>
            </template>
        </Link>

        <!-- 펼침 -->
        <!-- 바뀔 때 흐려졌다 나타나기 ( 12-30 · side-fade — core.css ) : 나타나는 쪽만 · 사라지는 쪽은 바로 숨김 ( 둘이 함께 있으면 위아래로 쌓여 튄다 ) -->
        <Transition name="side-fade">
        <nav v-show="!collapsed" class="flex-1 min-h-0 w-[235px] overflow-y-auto overflow-x-hidden [scrollbar-gutter:stable] pl-3 pr-1.5 pb-3 whitespace-nowrap">
            <ul>
                <MenuItem v-for="item in menuItems" :key="keyOf(item)" :menu-item="item" />
            </ul>
            <!-- 시스템(관리자) 메뉴 별도 그룹 -->
            <div v-if="adminItems.length" class="mt-4 pt-3 border-t border-gray-200">
                <p class="px-2 mb-1 text-[11px] font-semibold tracking-wide text-gray-400">관리자</p>
                <ul>
                    <MenuItem v-for="item in adminItems" :key="keyOf(item)" :menu-item="item" />
                </ul>
            </div>
        </nav>
        </Transition>

        <!-- 접음 : 아이콘만 — 폭 고정 ( 12-30 · 전에는 접는 동안 넓은 사이드바 가운데에서 왼쪽으로 미끄러져 덜컹거렸다 ) -->
        <Transition name="side-fade">
        <nav v-show="collapsed" class="flex-1 min-h-0 w-[56px] overflow-y-auto overflow-x-hidden px-[9px] pb-3" @scroll="closeFly">
            <template v-for="(item, i) in [...menuItems, ...adminItems]" :key="keyOf(item)">
                <div v-if="adminItems.length && i === menuItems.length" class="my-2 border-t border-gray-200"></div>
                <button type="button" class="grid place-items-center w-[38px] h-[38px] mt-0.5 mx-auto rounded-lg"
                    :class="hasCurrent(item) ? 'bg-blue-50 text-blue-700' : (fly?.item === item ? 'bg-gray-100 text-gray-800' : 'text-gray-500 hover:bg-gray-100 hover:text-gray-800')"
                    :aria-label="item.menu_name"
                    @mouseenter="openFly(item, $event)" @mouseleave="leaveFly" @click="onMiniClick(item, $event)">
                    <component v-if="iconOf(item)" :is="iconOf(item)" class="w-5 h-5" />
                    <span v-else class="text-sm font-semibold">{{ item.menu_name?.[0] }}</span>
                </button>
            </template>
        </nav>
        </Transition>

        <Teleport to="body">
            <div v-if="collapsed && fly" ref="flyEl" class="fixed z-[900] pl-1" :style="{ left: fly.left + 'px', top: fly.top + 'px' }" @mouseenter="keepFly" @mouseleave="leaveFly">
                <div class="min-w-[190px] max-h-[calc(100vh-16px)] overflow-y-auto p-2 rounded-lg border border-gray-200 bg-white shadow-lg whitespace-nowrap">
                    <p class="px-2.5 pt-1 pb-1 text-xs font-semibold text-gray-400">{{ fly.item.menu_name }}</p>
                    <ul :key="keyOf(fly.item)">
                        <MenuItem v-for="c in (fly.item.children?.length ? fly.item.children : [fly.item])" :key="keyOf(c)" :menu-item="c" :depth="1" />
                    </ul>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { storeToRefs } from 'pinia';
import { route } from 'ziggy-js';
import { Link, usePage, router } from '@inertiajs/vue3';
import { HomeIcon } from '@heroicons/vue/24/outline';
import * as OutlineIcons from '@heroicons/vue/24/outline';
import { useUiStore } from '@core/Stores/uiStore';
import MenuItem from './MenuItem.vue';

defineProps({
    menuItems: {
        type: Array,
        default: () => [],
    },
    adminItems: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const { collapsed } = storeToRefs(useUiStore());

const company     = computed(() => page.props.company?.name || 'MES');
// 회사 표시 : (주) · 주식회사 를 뺀 첫 글자
const companyMark = computed(() => company.value.replace(/\(주\)|㈜|주식회사|\s/g, '')[0] ?? 'M');

const keyOf  = (m) => m.menu_idx ?? m.id ?? m.menu_route_name ?? m.menu_name;
const iconOf = (m) => OutlineIcons[m.menu_icon] ?? null;
// 지금 화면이 이 메뉴( 또는 그 아래 )인가
const hasCurrent = (m) => !!page.props.menuCode && (m.menu_code === page.props.menuCode || (m.children ?? []).some(hasCurrent));

// ---- 접은 메뉴의 펼침판 ----
const fly   = ref(null);   // { item, left, top }
const flyEl = ref(null);
let timer = null;
async function openFly(item, e) {
    clearTimeout(timer);
    const r = e.currentTarget.getBoundingClientRect();
    fly.value = { item, left: r.right, top: r.top };
    // 화면 아래로 넘치면 끌어 올린다
    await nextTick();
    const h = flyEl.value?.offsetHeight ?? 0;
    if (fly.value?.item === item) fly.value.top = Math.max(8, Math.min(r.top, window.innerHeight - h - 8));
}
const keepFly  = () => clearTimeout(timer);
const leaveFly = () => { clearTimeout(timer); timer = setTimeout(closeFly, 180); };
function closeFly() {
    clearTimeout(timer);
    fly.value = null;
}
// 하위가 없는 메뉴는 바로 이동 · 있으면 펼침판 ( 터치 · 키보드 )
function onMiniClick(item, e) {
    if (!item.children?.length && item.url_path) return router.visit(item.url_path);
    openFly(item, e);
}
// 터치로 연 펼침판은 바깥을 누르면 닫는다
function onDown(e) {
    if (fly.value && !flyEl.value?.contains(e.target) && !e.target.closest?.('#app-sidebar')) closeFly();
}
function onKey(e) {
    if (e.key === 'Escape') closeFly();
}
let offNav = null;
onMounted(() => {
    offNav = router.on('navigate', closeFly);
    document.addEventListener('pointerdown', onDown);
    document.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    offNav?.();
    clearTimeout(timer);
    document.removeEventListener('pointerdown', onDown);
    document.removeEventListener('keydown', onKey);
});
</script>
