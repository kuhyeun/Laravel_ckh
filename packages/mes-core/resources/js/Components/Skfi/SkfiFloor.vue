<template>
    <section class="mes-floor" :class="{ 'floor-monitor': !manage && ready, 'floor-editor': manage && ready }" aria-label="SKFI 공장 배치도">
        <div class="floor-tools">
            <div v-if="ready" class="floor-title">
                <strong>PLC 연결 {{ count }}대</strong>
                <span v-if="!manage && count" class="floor-stream" :class="phase" role="status">
                    {{ phase === 'live' ? '실시간' : phase === 'connecting' ? '연결 중' : '주기 조회' }}
                </span>
                <template v-if="manage">
                    <span v-if="!writable">조회 전용 · {{ canWrite ? 'SKFI 배치도 수정 권한과 설비 범위를 확인하세요.' : '설비관리 쓰기 권한이 필요합니다.' }}</span>
                    <span v-else-if="!count">사용 중인 설비에 SKFI 설비 ID와 일치하는 PLC 코드를 등록하세요.</span>
                    <span v-else>설비를 끌어 위치를 조정하고 배치 저장을 누르세요.</span>
                </template>
            </div>
            <div class="floor-end">
                <button v-if="ready" type="button" :disabled="busy" @click="reload">새로고침</button>
                <slot />
            </div>
        </div>
        <div v-if="error" role="alert" class="floor-error" :class="{ center: !ready }">
            {{ error }}
            <button v-if="!ready" type="button" :disabled="busy" @click="reload">다시 불러오기</button>
        </div>
        <div v-else-if="!ready" class="floor-wait" role="status">SKFI 공장 배치도를 불러오고 있습니다.</div>
        <div ref="host" v-show="ready" class="floor-host"></div>
    </section>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { createFloorApi, floorPath, importFloorPins, loadFloorAssets, requestFloorTicket } from './floorApi';
import { applyFloorStatus, openFloorStream, refreshFloorLayout } from './floorStream';

const props = defineProps({ manage: Boolean, canWrite: Boolean });
const emit = defineEmits(['machines']);
const host = ref(null);
const ready = ref(false);
const busy = ref(false);
const count = ref(0);
const phase = ref('connecting');
const writable = ref(false);
const error = ref('');
const request = createFloorApi(props.manage);
const life = new AbortController();
let assets, snapshot, page, live, timer, stopStream;
let settings = {};
let streamVersion = 0;

const editing = () => !!(page?.editing && (page.undo?.length || page.drawing?.points?.length || page.drawing?.anchor));
defineExpose({ editing });

function publish() {
    if (!props.manage) emit('machines', new Map(live));
}

function receive(message) {
    const initial = message.type === 'snapshot';
    if (initial) settings = message.settings ?? {};
    streamVersion++;
    applyFloorStatus(live, message.machines, page, initial);
    publish();
    page.update();
}

function accept(result, pollVersion) {
    if (!Array.isArray(result?.machines) || !Array.isArray(result.allowed_machine_ids)
        || typeof result.revision !== 'string' || !result.layout_token) {
        throw new Error('SKFI 배치도 응답을 확인할 수 없습니다.');
    }
    snapshot = result.unchanged ? { ...result, data: snapshot.data } : result;
    if (result.unchanged && page) {
        refreshFloorLayout(live, result.machines, page, phase.value === 'live' || streamVersion !== pollVersion);
    } else {
        live = new Map(result.machines.map(m => [m.machine_id, m]));
    }
    count.value = live.size;
    writable.value = props.manage && props.canWrite && result.can_write === true;
    publish();
}

async function fetchLayout(signal, token) {
    const pollVersion = streamVersion;
    const result = await request(floorPath, { signal, params: token ? { layout_token: token } : {} });
    signal.throwIfAborted();
    accept(result, pollVersion);
    return result.unchanged;
}

// SKFI 2D 편집기와 3D 뷰어는 API, 설비 목록, 상태 이력을 같은 시점의 값으로 읽는다.
function context() {
    let initial = true;
    return {
        site: () => ({ site_name: 'SKFI', ...settings }),
        user: () => ({ id: 'mes', permissions: writable.value ? ['configure_system'] : [] }),
        menuEnabled: () => false,
        syncShell: () => {},
        canViewToolpath: () => false,
        isDigitalTwinMenuMachine: () => false,
        machines: () => snapshot.machines,
        liveMachines: () => live,
        spectrum: () => snapshot.spectrum,
        spectrumTime: () => snapshot.spectrum_time,
        api: async (path, options = {}) => {
            if (path !== floorPath) return request(path, options);
            try {
                error.value = '';
                if (options.method === 'PUT') {
                    if (!writable.value) throw new Error('배치도 수정 권한이 없습니다.');
                    const body = { ...JSON.parse(options.body), layout_token: snapshot.layout_token };
                    const saved = await request(path, { ...options, body });
                    options.signal.throwIfAborted();
                    snapshot = { ...snapshot, data: body.data, revision: saved.revision, layout_token: saved.layout_token };
                    return saved;
                }
                if (!initial) await fetchLayout(options.signal);
                initial = false;
                return snapshot;
            } catch (e) {
                if (!options.signal?.aborted) error.value = e.message;
                throw e;
            }
        },
    };
}

function dispose() {
    stopStream?.();
    stopStream = null;
    settings = {};
    phase.value = 'connecting';
    page?.unmount();
    page = null;
    host.value?.replaceChildren();
}

function createEditor() {
    // SKFI가 도면을 모두 읽은 다음 편집 모드로 진입한다. 저장·취소 후에도 같은 도구를 유지한다.
    class EquipmentEditor extends assets.MobileFloorPage {
        update() {
            super.update();
            if (this.root && this.allowed && !this.editing && !this.busy && this.revision !== null) {
                error.value = '';
                this.get('[data-mf="edit"]')?.click();
            }
        }

        importPins(plan, signal) {
            return importFloorPins(plan, live, signal);
        }
    }
    return new EquipmentEditor(context());
}

async function mountPage() {
    dispose();
    await nextTick();
    if (life.signal.aborted) return;
    page = props.manage ? createEditor() : new assets.FactoryTwinPage(context());
    await page.mount(host.value);
    if (!props.manage && count.value && !life.signal.aborted) {
        const token = snapshot.layout_token;
        stopStream = openFloorStream({
            issue: signal => requestFloorTicket(token, signal),
            receive,
            phase: value => { phase.value = value; },
        });
    }
}

async function reload(poll = false) {
    if (busy.value || page?.busy) return;
    if (editing()) {
        error.value = '편집을 저장하거나 취소한 뒤 새로고침하세요.';
        return;
    }
    clearTimeout(timer);
    const { signal } = life;
    busy.value = true;
    try {
        if (poll === true && document.hidden) return;
        const [module, unchanged] = await Promise.all([
            loadFloorAssets(), fetchLayout(signal, poll === true ? snapshot?.layout_token : null),
        ]);
        if (signal.aborted) return;
        assets = module;
        error.value = '';
        ready.value = true;
        // 배치와 PLC 연결이 그대로면 카메라·선택·검색 조건을 유지하고 상태만 갱신한다.
        if (unchanged && page) page.update();
        else await mountPage();
    } catch (e) {
        if (signal.aborted) return;
        dispose();
        snapshot = null;
        ready.value = false;
        emit('machines', null);
        error.value = e.message || 'SKFI 배치도를 표시할 수 없습니다.';
    } finally {
        busy.value = false;
        if (!props.manage && !signal.aborted) timer = setTimeout(() => reload(true), 10000);
    }
}

onMounted(reload);
onBeforeUnmount(() => {
    life.abort();
    clearTimeout(timer);
    dispose();
});
</script>

<style scoped>
.mes-floor {
    min-width: 0; min-height: 0; display: flex; flex-direction: column; gap: 10px; padding: 12px;
    background: #f7f9fd; border: 1px solid #d8e2ef; border-radius: 12px; color: #173055; color-scheme: light;
    font-size: 14px; line-height: 1.45;
}
.floor-tools, .floor-end, .floor-title, .floor-error, .floor-wait { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.floor-tools { font-size: 13px; }
.floor-tools span { color: #526681; }
.floor-end { margin-left: auto; }
.floor-tools button, .floor-error button { cursor: pointer; font-weight: 600; color: #345176; padding: 6px 13px; border-radius: 7px; background: white; border: 1px solid #cbd9ea; }
.floor-tools button:hover, .floor-error button:hover { border-color: #6b99e7; }
.floor-tools button:disabled { opacity: .65; cursor: default; }
.floor-wait, .floor-error.center { flex: 1; justify-content: center; }
.floor-error { padding: 10px 14px; border-radius: 8px; background: #fff4e6; color: #8d420b; }
.floor-host { flex: 1; min-height: 0; min-width: 0; overflow: auto; }
.floor-host :deep(.ft-shortcuts) { display: none; }
/* 제목과 저장·닫기 단추를 한 줄에 놓고 남은 세로 공간을 도면과 속성에 나누어 준다. */
.floor-editor {
    display: grid; grid-template-columns: minmax(0,1fr) auto auto;
    grid-template-rows: auto auto auto auto minmax(0,1fr); row-gap: 0; padding: 6px 8px 8px; overflow: auto;
}
.floor-editor .floor-tools, .floor-editor .floor-host, .floor-editor :deep(.mobile-floor) { display: contents; }
.floor-editor .floor-title { grid-area: 1 / 1; font-size: 13px; }
.floor-editor .floor-title strong { color: #154b97; }
.floor-editor .floor-end { grid-area: 1 / 3; gap: 6px; align-self: center; }
.floor-editor :deep(.mf-header) { grid-area: 1 / 2; }
.floor-editor :deep(.mf-header > div:first-child) { display: none; }
.floor-editor .floor-error { grid-area: 2 / 1 / 3 / -1; margin-top: 5px; }
.floor-editor :deep(.mf-note) { grid-area: 3 / 1 / 4 / -1; margin-top: 5px; padding: 4px 8px; font-size: 13px; }
.floor-editor :deep(.mf-tools), .floor-editor :deep(.mf-status) { grid-area: 4 / 1 / 5 / -1; margin: 6px 0; padding: 6px 8px; gap: 5px; }
.floor-editor :deep(.mf-tools p) { margin: 0; font-size: 12px; }
.floor-editor :deep(.mf-body) { grid-area: 5 / 1 / 6 / -1; min-height: 280px; align-items: stretch; grid-template-rows: minmax(0,1fr); gap: 8px; }
.floor-editor :deep(.mf-body > .mf-panel:first-child) { display: flex; flex-direction: column; }
.floor-editor :deep(.mf-scroll) { flex: 1; min-height: 0; height: auto; }
.floor-editor :deep(.mf-info) { padding: 12px; overflow: auto; }
.floor-editor :deep(.mf-toolbar) { padding: 6px 8px; }
.floor-editor :deep(.mobile-floor :is(.mf-btn,.mf-list,.mf-zoom button)) { min-height: 32px; font-size: 13px; }
@media (min-width: 1200px) {
    .floor-editor :deep(.mf-tools) { grid-template-columns: auto minmax(0,1fr) auto; column-gap: 12px; }
    .floor-editor :deep(.mf-tools-row) { display: contents; }
    .floor-editor :deep(.mf-palette) { grid-area: 1 / 1; }
    .floor-editor :deep(.mf-combine) { grid-area: 1 / 2; border-left: 1px solid #d8e2ef; padding-left: 12px; }
    .floor-editor :deep(.mf-history) { grid-area: 1 / 3; }
    .floor-editor :deep(:is(.mf-presets,.mf-files,.mf-hint)) { grid-column: 1 / -1; }
}
@media (max-width: 940px) {
    .floor-editor { grid-template-rows: auto auto auto auto auto; }
    .floor-editor :deep(.mf-body) { grid-template-rows: 60dvh auto; }
    .floor-editor .floor-title span { display: none; }
}

/* 위치별 상태정보에서는 상태 필터와 공장·지표 선택, MES 버튼을 한 줄에서 사용한다. */
.floor-monitor {
    display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; grid-template-rows: auto auto minmax(0, 1fr); row-gap: 0;
    align-items: center; overflow: auto; container-type: inline-size;
}
.floor-monitor .floor-tools, .floor-monitor .floor-host, .floor-monitor :deep(.factory-ui) { display: contents; }
.floor-monitor .floor-title { grid-area: 1 / 1; white-space: nowrap; flex-wrap: nowrap; gap: 7px; }
.floor-monitor .floor-stream { display: inline-flex; gap: 4px; align-items: center; font-size: 12px; }
.floor-monitor .floor-stream::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.floor-monitor .floor-stream.live { color: #087754; }
.floor-monitor .floor-stream.polling { color: #985400; }
.floor-monitor :deep(.ft-filters) { grid-area: 1 / 2; flex-wrap: nowrap; overflow-x: auto; scrollbar-width: thin; }
.floor-monitor :deep(.ft-filters button) { flex: none; }
.floor-monitor :deep(.ft-bar) { grid-area: 1 / 3; flex-flow: row-reverse nowrap; justify-self: end; }
.floor-monitor :deep(.ft-layout) { max-width: 15em; }
.floor-monitor :deep(.ft-selects) { flex: none; }
.floor-monitor :deep(.ft-selects select) { max-width: 155px; }
.floor-monitor .floor-end { grid-area: 1 / 4; flex-wrap: nowrap; white-space: nowrap; }
.floor-monitor :deep(.ft-body) {
    grid-area: 3 / 1 / 4 / -1; align-self: stretch; min-height: 270px; margin-top: 10px;
    grid-template: minmax(0, 1fr) / minmax(0, 1fr);
}
.floor-monitor :deep(.ft-panel) { display: none; }
.floor-monitor :deep(.ft-camera) { opacity: 0; transition: opacity .15s ease; }
.floor-monitor :deep(.ft-viewport:not(:hover) .ft-camera:not(:has(:focus-visible)) > div) { pointer-events: none; }
.floor-monitor :deep(.ft-viewport:hover .ft-camera),
.floor-monitor :deep(.ft-camera:has(:focus-visible)) { opacity: 1; }
@container (max-width: 1150px) {
    .floor-monitor :deep(.ft-filters button) { padding-inline: 6px; gap: 4px; }
    .floor-monitor :deep(.ft-layout) { max-width: 7em; }
    .floor-monitor :deep(.ft-selects select) { min-width: 0; max-width: 112px; }
}
@container (max-width: 960px) {
    .floor-monitor :deep(.ft-filters) { grid-area: 2 / 1 / 3 / -1; margin-top: 8px; }
}
@container (max-width: 660px) {
    .floor-monitor .floor-title { display: none; }
    .floor-monitor :deep(.ft-bar) { grid-area: 1 / 1 / 2 / 4; }
    .floor-monitor :deep(.ft-layout) { display: none; }
    .floor-monitor :deep(.ft-selects select) { max-width: 92px; padding-inline: 4px; }
}
@media (max-width: 900px) {
    .mes-floor { padding: 8px; }
    .floor-monitor { grid-template-rows: auto auto auto; }
}
</style>
