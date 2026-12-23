import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyFloorStatus, locationRow, openFloorStream, refreshFloorLayout } from '../../../packages/mes-core/resources/js/Components/Skfi/floorStream.js';

const machine = { machine_id: 'mes-1', name: 'CNC', is_online: true, status: 'Run', timestamp: '2026-12-23T12:00:02Z' };
const url = 'ws://skfi.test:5080/ws/monitoring';
const ticket = 'X'.repeat(43);
const fixture = () => {
    const observed = [];
    const page = {
        observe: (before, after) => observed.push([before.status, after.status]),
        clearPopups: () => observed.splice(0),
    };
    return { observed, page, live: new Map([[machine.machine_id, machine]]) };
};

test('처음 수신한 상태는 기준으로만 사용하고, 짧은 상태 변경도 순서대로 전달한다', () => {
    const { live, page, observed } = fixture();
    const hold = { machine_id: 'mes-1', name: 'external', status: 'Hold' };
    applyFloorStatus(live, [hold], page, true);
    assert.deepEqual(observed, []);
    applyFloorStatus(live, [{ machine_id: 'mes-2', status: 'Alarm' }, { ...hold, status: 'Alarm' }], page);
    applyFloorStatus(live, [hold], page);
    assert.deepEqual(observed, [['Hold', 'Alarm'], ['Alarm', 'Hold']]);
    assert.equal(live.size, 1);
    assert.equal(live.get('mes-1').name, 'CNC');
    applyFloorStatus(live, [machine], page, true);
    assert.deepEqual(observed, []);
});

test('배치도 조회는 실시간 상태를 덮어쓰지 않고, 연결 단절 시 새 폴링 결과를 비교한다', () => {
    const { live, page, observed } = fixture();
    const stale = { ...machine, status: 'Hold', name: 'MCT' };
    refreshFloorLayout(live, [stale], page, true);
    assert.equal(live.get('mes-1').name, 'MCT');
    refreshFloorLayout(live, [{ ...stale, timestamp: '2026-12-23T12:00:01Z' }], page, false);
    assert.equal(live.get('mes-1').status, 'Run');
    assert.deepEqual(observed, []);
    refreshFloorLayout(live, [{ ...stale, timestamp: '2026-12-23T12:00:03Z' }], page, false);
    assert.deepEqual(observed, [['Run', 'Hold']]);
});

test('상단 대수와 목록이 실시간 상태를 사용하고 실적과 작업지시는 보존된다', () => {
    const row = { state: 'IDLE', minutes: 8, production: 13, current: { wo_no: 'WO' } };
    for (const [patch, state, reason] of [
        [{}, 'RUN', null], [{ status: 'Hold' }, 'IDLE', '일시 대기'], [{ status: 'Alarm' }, 'STOP', '알람'],
        [{ status: 'Stop', program_completed: true }, 'STOP', '가공 완료'], [{ status: 'Emergency' }, 'STOP', '비상정지'],
        [{ is_online: false }, 'UNKNOWN', '연결 끊김'], [{ collection_paused: true }, 'UNKNOWN', '수집 중지'],
    ]) {
        const value = locationRow(row, { ...machine, ...patch });
        assert.deepEqual([value.state, value.reason], [state, reason]);
        assert.equal(value.minutes, state === 'IDLE' ? 8 : null);
        assert.equal(value.current, row.current);
        assert.equal(value.production, 13);
    }
});

function socketFixture(t, issue = async () => ({ url, ticket })) {
    const sockets = [], phases = [], events = [];
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const original = globalThis.WebSocket;
    globalThis.WebSocket = class {
        constructor(address) { this.url = address; sockets.push(this); }
        send(text) { this.sent = JSON.parse(text); }
        close() { this.closed = true; }
        frame(type) { this.onmessage({ data: JSON.stringify({ type, machines: [machine] }) }); }
    };
    const stop = openFloorStream({ issue, phase: p => phases.push(p), receive: m => events.push(m.type) });
    t.after(() => { stop(); globalThis.WebSocket = original; });
    return { sockets, phases, events, stop };
}

test('티켓은 첫 메시지로만 전송하고 heartbeat 단절 시 새 티켓으로 재연결한다', async t => {
    let issued = 0;
    const { sockets, phases, events, stop } = socketFixture(t, async () => ({ url, ticket: String(++issued).repeat(43) }));
    await Promise.resolve();
    const first = sockets[0];
    assert.equal(first.url, url);
    first.onopen();
    assert.deepEqual(first.sent, { type: 'auth', ticket: '1'.repeat(43) });
    first.frame('snapshot');
    t.mock.timers.tick(20000);
    first.frame('heartbeat');
    first.frame('status');
    t.mock.timers.tick(20000);
    assert.deepEqual(phases, ['connecting', 'live']);
    assert.deepEqual(events, ['snapshot', 'status']);
    t.mock.timers.tick(15001);
    assert.ok(first.closed);
    assert.equal(phases.at(-1), 'polling');
    t.mock.timers.tick(1500);
    await Promise.resolve();
    sockets[1].onopen();
    assert.equal(sockets[1].sent.ticket, '2'.repeat(43));
    sockets[1].frame('snapshot');
    stop();
    assert.ok(sockets[1].closed);
    t.mock.timers.tick(100000);
    assert.equal(sockets.length, 2);
});

test('인증 전 데이터, 잘못된 연결 주소, 발급 오류에 폴링을 유지한다', async t => {
    let attempt = 0;
    const { sockets, phases, events } = socketFixture(t, async () => {
        if (++attempt === 1) throw new Error('unavailable');
        return { url: attempt === 2 ? url + '?ticket=invalid' : url, ticket };
    });
    await Promise.resolve();
    t.mock.timers.tick(1500);
    await Promise.resolve();
    assert.equal(sockets.length, 0);
    t.mock.timers.tick(2500);
    await Promise.resolve();
    sockets[0].frame('status');
    assert.ok(sockets[0].closed);
    assert.deepEqual(events, []);
    assert.deepEqual(phases, ['connecting', 'polling', 'polling', 'polling']);
});

test('HTTPS로 연 MES에서는 원격 WS를 차단하고 WSS로만 연결한다', async t => {
    const saved = Object.getOwnPropertyDescriptor(globalThis, 'location');
    Object.defineProperty(globalThis, 'location', { configurable: true, value: new URL('https://smartmes.test') });
    t.after(() => {
        if (saved) Object.defineProperty(globalThis, 'location', saved);
        else delete globalThis.location;
    });
    const secure = 'wss://skfi.test/ws/monitoring';
    let attempt = 0;
    const { sockets, phases } = socketFixture(t, async () => ({ url: ++attempt === 1 ? url : secure, ticket }));
    await Promise.resolve();
    assert.equal(sockets.length, 0);
    assert.equal(phases.at(-1), 'polling');
    t.mock.timers.tick(1500);
    await Promise.resolve();
    assert.equal(sockets[0].url, secure);
});

test('화면을 닫으면 발급 중인 요청을 취소하고 지연 응답은 무시한다', async t => {
    let done, signal;
    const { sockets, stop } = socketFixture(t, s => {
        signal = s;
        return new Promise(resolve => { done = resolve; });
    });
    stop();
    done({ url, ticket });
    await Promise.resolve();
    assert.equal(signal.aborted, true);
    assert.equal(sockets.length, 0);
});
