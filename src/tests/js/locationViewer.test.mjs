import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as assets from '../../public/skfi-floor/floor.js';
import { applyFloorStatus, refreshFloorLayout } from '../../../packages/mes-core/resources/js/Components/Skfi/floorStream.js';
import { createLocationViewer } from '../../../packages/mes-core/resources/js/Components/Skfi/locationViewer.js';

// 실제 SKFI의 필터, 알림, 상세 카드 렌더링을 사용하고 DOM과 WebGL 출력만 대체한다.
function viewer(t, machines, settings = {}) {
    globalThis.document = { hidden: false, activeElement: null };
    t.after(() => { delete globalThis.document; });
    const live = new Map(machines.map((fields, index) => {
        const id = 'mes-' + (index + 1);
        return [id, { machine_id: id, name: 'CNC ' + (index + 1), is_online: true, ...fields }];
    }));
    const detail = {};
    const notice = { dataset: {}, style: { setProperty() {} }, querySelector: () => ({}) };
    const results = { contains: () => false, querySelector: () => null };
    const elements = { '.ft-detail': detail, '.ft-event': notice, '.ft-results': results };
    let status = '';
    const page = createLocationViewer(assets, {
        liveMachines: () => live, syncShell() {}, spectrum: () => null, site: () => settings,
        user: () => ({ permissions: [] }), isDigitalTwinMenuMachine: () => false,
    }, () => status);
    const plan = { machines: Array.from(live, ([id, { name }]) => ({ id, name })) };
    Object.assign(page, {
        floor: {}, plan, names: new Map(plan.machines.map(pin => [pin.id, pin])),
        filters: [], rates: new Map(), get: selector => elements[selector] ?? {},
        scene: { setColors() {}, select(id, focus) { assert.equal(focus, false); } },
        labels() {},
    });
    t.after(() => clearTimeout(page.eventTimer));
    page.clearPopups();
    page.refresh();
    return {
        page, detail, notice,
        filter(value) { status = value; page.refresh(); },
        update(...changes) { applyFloorStatus(live, changes, page); page.refresh(); },
        snapshot(...changes) { applyFloorStatus(live, changes, page, true); page.refresh(); },
        poll(change) {
            refreshFloorLayout(live, [{ ...live.get(change.machine_id), ...change }], page, false);
            page.refresh();
        },
        checkVisible(...ids) {
            assert.equal(page.plan, plan);
            assert.deepEqual(page.results.map(row => row.pin.id), ids);
            assert.deepEqual(plan.machines.filter(pin => pin.color != null).map(pin => pin.id), ids);
        },
    };
}

test('가동·대기·정지·미확인 카드로 해당 설비만 강조하고 선택을 해제하면 모두 표시한다', t => {
    const { filter, checkVisible } = viewer(t, [
        { status: 'Run' }, { status: 'Hold' }, { status: 'Stop' }, { status: 'Emergency' },
        { status: 'Alarm', has_alarm: true }, { status: 'Disconnected' },
        { status: 'Run', is_online: false }, { status: 'Run', collection_paused: true },
    ]);
    filter('RUN');
    checkVisible('mes-1');
    filter('IDLE');
    checkVisible('mes-2');
    filter('STOP');
    checkVisible('mes-3', 'mes-4', 'mes-5');
    filter('UNKNOWN');
    checkVisible('mes-6', 'mes-7', 'mes-8');
    filter('');
    checkVisible('mes-1', 'mes-2', 'mes-3', 'mes-4', 'mes-5', 'mes-6', 'mes-7', 'mes-8');
});

test('선택한 상태로 설비가 들어오고 나갈 때 강조와 빈 카드가 실시간으로 갱신된다', t => {
    const { filter, checkVisible, detail, update, page } = viewer(t, [{ status: 'Run' }]);
    filter('STOP');
    checkVisible();
    assert.equal(detail.textContent, '선택한 상태의 설비가 없습니다.');
    update({ machine_id: 'mes-1', status: 'Alarm', has_alarm: true, alarm_code: 'A-101' });
    checkVisible('mes-1');
    assert.match(detail.innerHTML, /A-101/);
    update({ machine_id: 'mes-1', status: 'Run', has_alarm: false });
    checkVisible();
    assert.equal(page.selected, '');
    assert.equal(detail.rendered, null);
    filter('');
    checkVisible('mes-1');
    assert.match(detail.innerHTML, /<h3>CNC 1<\/h3>/);
});

test('수동 선택 후 상태가 바뀐 설비로 전환하고 알림 종료와 측정값 갱신 후에도 유지한다', t => {
    const { page, detail, update, notice } = viewer(t, [{ status: 'Run' }, { status: 'Run' }]);
    assert.equal(page.selected, 'mes-1');
    page.choose('mes-2', false);
    update({ machine_id: 'mes-1', progress: 42, spindle_load: 13, main_program: 'OP10.NC' });
    assert.match(detail.innerHTML, /<h3>CNC 2<\/h3>/);
    update({ machine_id: 'mes-1', status: 'Alarm', has_alarm: true, alarm_code: 'A-102' });
    assert.equal(notice.dataset.machineId, 'mes-1');
    assert.equal(page.selected, 'mes-1');
    assert.match(detail.innerHTML, /<h3>CNC 1<\/h3>/);
    assert.match(detail.innerHTML, /A-102/);
    page.dismiss();
    update({ machine_id: 'mes-2', status: 'Run', progress: 43 });
    assert.equal(page.selected, 'mes-1');
    update({ machine_id: 'mes-2', status: 'Hold', main_program: 'OP20.NC' });
    assert.equal(page.selected, 'mes-2');
    assert.match(detail.innerHTML, /OP20\.NC/);
});

test('연속 변경 시 팝업 대기열과 관계없이 가장 최근에 바뀐 설비를 보여 준다', t => {
    const { page, detail, update } = viewer(t, [{ status: 'Run' }, { status: 'Run' }, { status: 'Run' }]);
    update({ machine_id: 'mes-2', status: 'Hold' });
    assert.equal(page.selected, 'mes-2');
    update({ machine_id: 'mes-3', status: 'Stop' });
    assert.equal(page.selected, 'mes-3');
    assert.match(detail.innerHTML, /<h3>CNC 3<\/h3>/);
    page.choose('mes-1', false);
    page.dismiss();
    assert.equal(page.selected, 'mes-1');
});

test('팝업이 꺼져 있어도 상태 변경을 따라가며 재연결 기준값에는 전환하지 않는다', t => {
    const { page, notice, snapshot, update, poll } = viewer(t, [{ status: 'Run' }, { status: 'Run' }],
        { factory_popup_seconds: 0 });
    snapshot({ machine_id: 'mes-2', status: 'Hold' });
    assert.equal(page.selected, 'mes-1');
    update({ machine_id: 'mes-2', status: 'Stop' });
    assert.equal(page.selected, 'mes-2');
    assert.equal(notice.hidden, true);
    poll({ machine_id: 'mes-1', is_online: false });
    assert.equal(page.selected, 'mes-1');
    poll({ machine_id: 'mes-2', collection_paused: true });
    assert.equal(page.selected, 'mes-2');
});

test('상태 필터 안으로 들어온 설비만 자동 선택하고 필터 밖 변경은 무시한다', t => {
    const { filter, page, update } = viewer(t, [{ status: 'Run' }, { status: 'Hold' }, { status: 'Stop' }]);
    filter('RUN');
    page.choose('mes-1', false);
    update({ machine_id: 'mes-2', status: 'Run' });
    assert.equal(page.selected, 'mes-2');
    update({ machine_id: 'mes-3', status: 'Alarm', has_alarm: true });
    filter('');
    assert.equal(page.selected, 'mes-2');
});

test('같은 정지 분류에서도 알람에서 비상정지로 바뀌거나 알람 코드가 바뀌면 해당 설비를 선택한다', t => {
    const { page, filter, update } = viewer(t, [
        { status: 'Stop' }, { status: 'Alarm', has_alarm: true, alarm_code: 'A-1' },
    ]);
    filter('STOP');
    page.choose('mes-1', false);
    update({ machine_id: 'mes-2', status: 'Emergency' });
    assert.equal(page.selected, 'mes-2');
    page.choose('mes-1', false);
    update({ machine_id: 'mes-2', alarm_code: 'A-2' });
    assert.equal(page.selected, 'mes-2');
});

test('설비가 없는 도면은 필터가 비어 있어도 안내 문구를 표시한다', t => {
    const { checkVisible, detail } = viewer(t, []);
    checkVisible();
    assert.equal(detail.textContent, '표시할 설비가 없습니다.');
});
