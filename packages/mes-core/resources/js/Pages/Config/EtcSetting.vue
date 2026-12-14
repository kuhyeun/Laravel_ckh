<!-- 기타 설정 ( 11-27 ) / 기준정보관리 > 기타 설정 — 전에는 따로 있던 세 메뉴를 탭 하나로
     - 탭 : LOT 규칙( Config/LotRuleManage ) · 라벨 양식( Label/LabelTemplateManage ) · 문서 양식( Config/DocTemplateManage ) — 화면은 그대로 넣는다
     - 권한은 이 메뉴 하나 ( 탭 화면들은 page.props.menuCode = 이 메뉴로 쓰기 · 삭제 권한을 본다 · API 도 Config/EtcSetting 권한 )
     - 보일 탭 = 서버( config.etc.tabs ) : LOT 규칙 = feature.lot · 라벨 양식 = feature.barcode
     - 고른 탭은 주소 ?tab= 에 남는다 ( 새로고침 · 예전 메뉴 주소에서 넘어올 때 ) · 한 번 연 탭은 살려 둔다( KeepAlive — 고치던 내용이 탭을 바꿔도 남게 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 탭 -->
        <PageTabs :tabs="tabs" :model-value="tab" class="!mb-3" @update:model-value="switchTab">
            <span v-if="loaded && !tabs.length" class="text-sm text-gray-400">쓸 수 있는 설정이 없습니다.</span>
        </PageTabs>

        <KeepAlive>
            <component :is="current" v-if="current" :key="tab" />
        </KeepAlive>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

const PAGES = {
    lot:   defineAsyncComponent(() => import('@core/Pages/Config/LotRuleManage.vue')),
    label: defineAsyncComponent(() => import('@core/Pages/Label/LabelTemplateManage.vue')),
    doc:   defineAsyncComponent(() => import('@core/Pages/Config/DocTemplateManage.vue')),
};

const tabs   = ref([]);
const tab    = ref('');
const loaded = ref(false);
const current = computed(() => PAGES[tab.value] ?? null);

function switchTab(key) {
    tab.value = key;
    try {
        const url = new URL(window.location.href);
        url.searchParams.set('tab', key);
        window.history.replaceState(window.history.state, '', url);   // Inertia 상태는 그대로 두고 주소만
    } catch (e) { /* 주소를 못 바꿔도 탭은 바뀐다 */ }
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('config.etc.tabs'));
        tabs.value = data.tabs ?? [];
    } catch (e) {
        tabs.value = [];
    }
    loaded.value = true;
    const want = new URLSearchParams(window.location.search).get('tab');
    const first = tabs.value.find(t => t.key === want) ?? tabs.value[0];
    if (first) switchTab(first.key);
});
</script>
