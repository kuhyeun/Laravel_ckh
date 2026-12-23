import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as assets from '../../public/skfi-floor/floor.js';
import { createFloorEditor } from '../../../packages/mes-core/resources/js/Components/Skfi/floorEditor.js';

function editor(named) {
    const machines = ['mes-1', 'mes-2', 'mes-3'].map(machine_id => ({ machine_id }));
    const page = createFloorEditor(assets, { machines: () => machines }, { named });
    Object.assign(page, {
        machineIds: new Set(['MES-1', 'MES-2']), editing: true, saved: null,
        undo: [], redo: [], selection: [], canEdit: () => true, drawing: { reset() {} },
        note() {}, refresh() {},
    });
    page.plan = assets.freeFloorPlan(page.floorMachines());
    return page;
}

test('기본 배치도에는 허용된 설비를 자동 배치하고 추가 배치도는 비어 있다', () => {
    const main = editor(false);
    const second = editor(true);
    assert.deepEqual(main.plan.pins.map(p => p.id), ['mes-1', 'mes-2']);
    assert.deepEqual(second.plan.pins, []);
    second.setMachines(['mes-2', 'mes-3', 'other']);
    assert.deepEqual(second.plan.pins.map(p => p.id), ['mes-2']);
    assert.deepEqual(main.plan.pins.map(p => p.id), ['mes-1', 'mes-2']);
    assert.deepEqual(second.floorMachines({ pins: [{ id: 'mes-1' }] }), [{ machine_id: 'mes-1' }]);
});

test('설비 선택과 실행 취소로 위치, 3D 모델, 도면 정보가 보존되고 취소 시 저장 목록으로 돌아간다', () => {
    const page = editor(true);
    page.setMachines(['mes-1']);
    Object.assign(page.plan, { version: 3, walls: [], fixtures: [], aspect: 1200 });
    Object.assign(page.plan.pins[0], {
        x: 1234, y: 4567, rotation: 90, modelAsset: 'a'.repeat(64), modelName: '밀링.glb',
    });
    page.saved = structuredClone(page.plan);
    page.setMachines(['mes-1', 'mes-2']);
    assert.deepEqual(page.plan.pins[0], page.saved.pins[0]);
    assert.equal(page.plan.aspect, 1200);
    page.setMachines(['mes-2']);
    assert.equal(page.plan.pins.length, 1);
    page.restore(page.undo, page.redo);
    assert.deepEqual(page.plan.pins[0], page.saved.pins[0]);
    assert.equal(page.plan.pins.length, 2);
    page.restore(page.redo, page.undo);
    assert.deepEqual(page.floorMachines(), [{ machine_id: 'mes-2' }]);
    page.editing = false;
    assert.deepEqual(page.floorMachines(), [{ machine_id: 'mes-1' }]);
});
