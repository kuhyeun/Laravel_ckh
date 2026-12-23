<template>
    <section ref="floorEl" class="mes-floor" :class="{ 'floor-monitor': !manage && ready, 'floor-editor': manage && ready }"
        :data-monitor-expanded="expanded || undefined" aria-label="SKFI 공장 배치도">
        <div v-if="manage" class="floor-tools">
            <div v-if="ready" class="floor-title">
                <FloorManager :floors="floors" :floor-id="floorId" :machines="eligible" :pins="pins" :busy="busy"
                    :editable="canManage" :deletable="canDelete" :writable="writable" :apply="manageFloor" @switch="switchFloor" />
                <span v-if="!writable">조회 전용 · {{ canWrite ? 'SKFI 배치도 수정 권한과 설비 범위를 확인하세요.' : '설비관리 쓰기 권한이 필요합니다.' }}</span>
                <span v-else-if="!count">사용 중인 설비에 SKFI 설비 ID와 일치하는 PLC 코드를 등록하세요.</span>
                <span v-else-if="floorId !== 'default' && !pins.length">설비 선택에서 배치할 설비를 지정하세요.</span>
            </div>
            <div class="floor-end">
                <button v-if="ready" type="button" :disabled="busy" @click="reload()">새로고침</button>
                <slot />
            </div>
        </div>
        <div v-if="error" role="alert" class="floor-error" :class="{ center: !ready }">
            {{ error }}
            <button v-if="!ready" type="button" :disabled="busy" @click="reload()">다시 불러오기</button>
        </div>
        <div v-else-if="!ready" class="floor-wait" role="status">SKFI 공장 배치도를 불러오고 있습니다.</div>
        <div ref="host" v-show="ready" class="floor-host"></div>
        <Teleport v-if="caption && floors.length > 1" :to="caption">
            <select class="floor-picker" aria-label="공장 배치도 선택" :value="floorId" :disabled="busy"
                @change="switchFloor($event.target.value)">
                <option v-for="item in floors" :key="item.id" :value="item.id">{{ item.name }}</option>
            </select>
        </Teleport>
        <Teleport v-if="cameraTools" :to="cameraTools">
            <button type="button" class="floor-full" :disabled="fullBusy" :title="fullLabel" :aria-label="fullLabel"
                aria-keyshortcuts="Escape" @click.stop="toggleFull">
                <ArrowsPointingInIcon v-if="isFull" />
                <ArrowsPointingOutIcon v-else />
            </button>
        </Teleport>
        <span v-if="exitFailed" role="alert" class="floor-error">Esc 키를 눌러 전체화면을 종료하세요.</span>
    </section>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { ArrowsPointingInIcon, ArrowsPointingOutIcon } from '@heroicons/vue/24/outline';
import { useMonitorFullscreen } from '../Monitor/useMonitorFullscreen';
import { createFloorApi, floorPath, importFloorPins, loadFloorAssets, requestFloorTicket } from './floorApi';
import { applyFloorStatus, openFloorStream, refreshFloorLayout } from './floorStream';
import { createLocationViewer } from './locationViewer';
import { createFloorEditor } from './floorEditor';
import FloorManager from './FloorManager.vue';

const props = defineProps({ manage: Boolean, canWrite: Boolean, status: String });
const emit = defineEmits(['machines']);
const floorEl = ref(null);
const cameraTools = shallowRef(null);
const caption = shallowRef(null);
const floorId = ref('default');
const floors = shallowRef([]);
const eligible = shallowRef([]);
const pins = shallowRef([]);
const canManage = ref(false);
const canDelete = ref(false);
const { active: isFull, expanded, busy: fullBusy, exitFailed, toggle: toggleFull } = useMonitorFullscreen(floorEl);
const fullLabel = computed(() => isFull.value ? '3D 전체화면 종료' : '3D 전체화면');
const host = ref(null);
const ready = ref(false);
const busy = ref(false);
const count = ref(0);
const phase = ref('connecting');
const writable = ref(false);
const error = ref('');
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

function accept(result, pollVersion, id) {
    if (!Array.isArray(result?.machines) || !Array.isArray(result.allowed_machine_ids)
        || typeof result.revision !== 'string' || !result.layout_token || result.floor_id !== id
        || !result.floors?.some(item => item.id === id) || (result.unchanged && id !== floorId.value)) {
        throw new Error('SKFI 배치도 응답을 확인할 수 없습니다.');
    }
    snapshot = result.unchanged ? { ...result, data: snapshot.data } : result;
    if (result.unchanged && page) {
        refreshFloorLayout(live, result.machines, page, phase.value === 'live' || streamVersion !== pollVersion);
    } else {
        live = new Map(result.machines.map(m => [m.machine_id, m]));
    }
    count.value = live.size;
    floorId.value = id;
    floors.value = result.floors;
    eligible.value = props.manage ? result.machines : [];
    writable.value = props.manage && props.canWrite && result.can_write === true;
    canManage.value = props.manage && props.canWrite && result.can_manage_floors === true;
    canDelete.value = canManage.value && result.can_delete_floor === true;
    publish();
}

async function fetchLayout(signal, id, token) {
    const pollVersion = streamVersion;
    const request = createFloorApi(props.manage, id);
    const result = await request(floorPath, { signal, params: token ? { layout_token: token } : {} });
    signal.throwIfAborted();
    accept(result, pollVersion, id);
    return result.unchanged;
}

// SKFI 2D 편집기와 3D 뷰어는 API, 설비 목록, 상태 이력을 같은 시점의 값으로 읽는다.
function context() {
    const id = floorId.value;
    const request = createFloorApi(props.manage, id);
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
                if (!initial) await fetchLayout(options.signal, id);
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
    cameraTools.value = null;
    caption.value = null;
    stopStream?.();
    stopStream = null;
    settings = {};
    phase.value = 'connecting';
    page?.unmount();
    page = null;
    host.value?.replaceChildren();
}

function createEditor() {
    return createFloorEditor(assets, context(), {
        named: floorId.value !== 'default',
        importPins: (plan, signal) => importFloorPins(plan, live, signal),
        onUpdate: ids => { pins.value = ids; },
    });
}

async function mountPage(changed) {
    const picked = changed ? undefined : page?.picked;
    dispose();
    await nextTick();
    if (life.signal.aborted) return;
    page = props.manage ? createEditor() : createLocationViewer(assets, context(), () => props.status);
    if (!props.manage) page.picked = picked;
    await page.mount(host.value);
    if (props.manage || life.signal.aborted) return;
    const card = page.get('.ft-panel');
    caption.value = page.get('.ft-caption');
    card.setAttribute('aria-label', '선택 설비');
    page.get('.ft-viewport').append(card);
    const fit = page.get('[data-ft="fit"]');
    fit.textContent = '맞춤';
    cameraTools.value = fit.parentElement;
    if (count.value) {
        const id = floorId.value;
        const token = snapshot.layout_token;
        stopStream = openFloorStream({
            issue: signal => requestFloorTicket(id, token, signal),
            receive,
            phase: value => { phase.value = value; },
        });
    }
}

function switchFloor(id) {
    if (id === floorId.value || busy.value || page?.busy) return;
    if (editing() && !window.confirm('저장하지 않은 편집 내용을 버리고 배치도를 전환할까요?')) return;
    return reload(false, id);
}

async function manageFloor(action, name, ids) {
    if (busy.value || page?.busy) throw new Error('진행 중인 작업이 끝나면 다시 시도하세요.');
    if (action === 'machines') {
        if (!page?.canEdit()) throw new Error('설비 편집 권한을 확인하세요.');
        page.setMachines(ids);
        return true;
    }
    if (!canManage.value || (action === 'delete' && !canDelete.value)) throw new Error('배치도 관리 권한을 확인하세요.');
    if (action !== 'rename' && editing() && !window.confirm('저장하지 않은 편집 내용을 버리고 계속할까요?')) return false;
    const request = createFloorApi(true, floorId.value);
    const body = { action, catalog_revision: snapshot.catalog_revision };
    if (action === 'delete') Object.assign(body, { revision: snapshot.revision, layout_token: snapshot.layout_token });
    else body.name = name;
    busy.value = true;
    let result;
    try {
        result = await request(floorPath, { method: 'POST', signal: life.signal, body });
        life.signal.throwIfAborted();
        snapshot.catalog_revision = result.catalog_revision;
        error.value = '';
    } finally {
        busy.value = false;
    }
    if (action === 'rename') {
        floors.value = floors.value.map(f => f.id === floorId.value ? { ...f, name } : f);
    } else {
        await reload(false, action === 'delete' ? 'default' : result.floor_id);
    }
    return true;
}

async function reload(poll = false, id = floorId.value) {
    if (busy.value || page?.busy) return;
    if (editing() && id === floorId.value) {
        error.value = '편집을 저장하거나 취소한 뒤 새로고침하세요.';
        return;
    }
    clearTimeout(timer);
    const { signal } = life;
    busy.value = true;
    try {
        if (poll === true && document.hidden) return;
        const previous = floorId.value;
        const [module, unchanged] = await Promise.all([
            loadFloorAssets(), fetchLayout(signal, id, poll ? snapshot?.layout_token : null)
                .catch(e => {
                    if (e.status !== 404 || id === 'default') throw e;
                    return fetchLayout(signal, 'default');
                }),
        ]);
        if (signal.aborted) return;
        assets = module;
        error.value = '';
        ready.value = true;
        // 배치와 PLC 연결이 그대로면 카메라·선택·검색 조건을 유지하고 상태만 갱신한다.
        if (unchanged && page) page.update();
        else await mountPage(previous !== floorId.value);
    } catch (e) {
        if (signal.aborted) return;
        if (page && id !== floorId.value) {
            error.value = e.message;
            return;
        }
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

watch(() => props.status, () => {
    if (!props.manage && page?.floor) page.refresh();
});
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

/* 선택 설비 카드는 3D 뷰포트 안에서 시점 도구 아래에 고정한다. */
.floor-monitor { border: 0; padding: 0; container-type: inline-size; }
.floor-monitor .floor-picker {
    order: -1; min-width: 0; max-width: min(45%, 260px); padding: 3px 9px; border-radius: 6px;
    border: 1px solid var(--m-border); color: var(--m-text); background: var(--m-surface);
    font-size: 14px; font-weight: 700; cursor: pointer; text-overflow: ellipsis;
}
.mes-floor:fullscreen, .mes-floor[data-monitor-expanded] {
    position: fixed; inset: 0; z-index: 50; width: 100%; height: 100%; border-radius: 0;
}
.floor-full :deep(svg) { width: 16px; height: 16px; stroke-width: 2; }
.floor-monitor .floor-host, .floor-monitor :deep(.factory-ui) { display: contents; }
.floor-monitor :deep(.ft-body) { flex: 1; grid-template: minmax(0,1fr) / minmax(0,1fr); }
.floor-monitor :deep(.ft-bar), .floor-monitor :deep(.ft-filters),
.floor-monitor :deep(.ft-panel > :not(.ft-detail)) { display: none; }
.floor-monitor :deep(.ft-viewport) { --card-width: clamp(224px, 20cqw, 308px); }
.floor-monitor :deep(.ft-panel) {
    position: absolute; z-index: 1; top: 62px; right: 12px; width: var(--card-width);
    max-height: calc(100% - 74px); scrollbar-width: thin; overscroll-behavior: contain;
    color: var(--m-text); background: var(--m-surface); border-color: #9db4d161;
    box-shadow: 0 4px 16px #173b6314; border-radius: 12px; --secondary: var(--m-sub);
}
.floor-monitor :deep(.ft-detail) { padding: 1.4vh 1.6vh; }
.floor-monitor :deep(.ft-title) {
    border-bottom: 1px solid var(--m-border-soft); padding-bottom: .9vh; margin-bottom: .7vh;
}
.floor-monitor :deep(.ft-title h3) {
    display: flex; align-items: center; gap: .8vh; font-size: max(15px, 2vh); line-height: 1.35;
}
.floor-monitor :deep(.ft-title h3::before) {
    content: ''; flex: none; width: .5vh; height: 2vh; background: var(--m-bar); border-radius: .3vh;
}
.floor-monitor :deep(.ft-detail dl) { margin: .9vh 0; gap: .4vh 10px; }
.floor-monitor :deep(.ft-values) { grid-template-columns: 1fr 1fr; background: var(--m-surface); }
.floor-monitor :deep(.ft-values span) { padding: .6vh 1vh; background: var(--m-surface-2); color: var(--m-sub); }
.floor-monitor :deep(.ft-values b) { font-size: max(13px, 1.55vh); color: var(--m-text); }
.floor-monitor :deep(.ft-camera) { opacity: 0; transition: opacity .15s ease; }
.floor-monitor :deep(.ft-viewport:not(:hover) .ft-camera:not(:has(:focus-visible)) > div) { pointer-events: none; }
.floor-monitor :deep(.ft-viewport:hover .ft-camera),
.floor-monitor :deep(.ft-camera:has(:focus-visible)) { opacity: 1; }
@container (max-width: 1200px) {
    .floor-monitor :deep(.ft-detail) { padding: 10px 12px; }
    .floor-monitor :deep(.ft-viewport) { --card-width: clamp(184px, 23cqw, 245px); }
    .floor-monitor :deep(:is(.ft-host,.ft-signs,.ft-labels,.ft-gauges)) { width: calc(100% - var(--card-width) - 12px); }
}
@media (max-width: 900px) {
    .mes-floor:not(.floor-monitor) { padding: 8px; }
}
</style>
