// 연결을 다시 열 때마다 MES 권한과 배치 버전을 확인하고 일회용 티켓을 받는다.
export function openFloorStream({ issue, receive, phase }) {
    const life = new AbortController();
    let socket, timer, attempts = 0;

    function disconnect() {
        clearTimeout(timer);
        if (!socket) return;
        socket.onopen = socket.onmessage = socket.onclose = socket.onerror = null;
        socket.close();
        socket = null;
    }

    function retry() {
        disconnect();
        if (life.signal.aborted) return;
        phase('polling');
        const wait = Math.min(30000, 1000 * 2 ** attempts++);
        timer = setTimeout(connect, wait + Math.random() * 500);
    }

    async function connect() {
        try {
            const { url, ticket } = await issue(life.signal);
            if (life.signal.aborted) return;
            const endpoint = new URL(url);
            const allowWs = globalThis.location?.protocol !== 'https:';
            if ((endpoint.protocol !== 'wss:' && !(allowWs && endpoint.protocol === 'ws:'))
                || endpoint.pathname !== '/ws/monitoring' || endpoint.search || endpoint.hash
                || endpoint.username || endpoint.password || !/^[\w-]{43}$/.test(ticket)) {
                return retry();
            }
            let initialized = false;
            socket = new WebSocket(url);
            timer = setTimeout(retry, 8000);
            socket.onerror = socket.onclose = retry;
            socket.onopen = () => socket.send(JSON.stringify({ type: 'auth', ticket }));
            socket.onmessage = ({ data }) => {
                try {
                    const message = JSON.parse(data);
                    if (message.type !== 'heartbeat') {
                        if (message.type !== (initialized ? 'status' : 'snapshot') || !Array.isArray(message.machines)) {
                            return retry();
                        }
                        receive(message);
                        if (!initialized) {
                            initialized = true;
                            attempts = 0;
                            phase('live');
                        }
                    }
                    if (initialized) {
                        clearTimeout(timer);
                        timer = setTimeout(retry, 35000);
                    }
                } catch {
                    retry();
                }
            };
        } catch {
            retry();
        }
    }

    phase('connecting');
    connect();
    return () => {
        life.abort();
        disconnect();
    };
}

// SKFI의 표시 상태 비교는 장면 갱신 전에 수행한다. 처음 연결하거나 재연결한 시점은 기준값이다.
export function applyFloorStatus(live, machines, page, initial = false) {
    if (initial) page.clearPopups();
    for (const machine of machines) {
        const before = live.get(machine.machine_id);
        if (!before) continue;
        const after = { ...before, ...machine, name: before.name, controller_type: before.controller_type };
        if (!initial) page.observe(before, after);
        live.set(after.machine_id, after);
    }
}

// 배치도 조회에 포함된 10초 캐시는 스트림보다 오래된 상태일 수 있다.
export function refreshFloorLayout(live, machines, page, useStream) {
    for (const machine of machines) {
        const before = live.get(machine.machine_id);
        if (!before) continue;
        if (useStream || Date.parse(machine.timestamp) < Date.parse(before.timestamp)) {
            live.set(machine.machine_id, { ...before, name: machine.name, controller_type: machine.controller_type });
        } else {
            page.observe(before, machine);
            live.set(machine.machine_id, machine);
        }
    }
}

// SkfiTimeline::status와 같은 분류를 상단 집계와 3D 강조에 공통 적용한다.
export function locationStatus(machine) {
    const { status, collection_paused, is_online, program_completed } = machine;
    let state = 'UNKNOWN', reason = '상태 미확인';
    if (collection_paused) reason = '수집 중지';
    else if (!is_online || status === 'Disconnected') reason = '연결 끊김';
    else if (status === 'Run') [state, reason] = ['RUN', null];
    else if (status === 'Hold') [state, reason] = ['IDLE', '일시 대기'];
    else if (status === 'Stop') [state, reason] = ['STOP', program_completed ? '가공 완료' : '정지'];
    else if (status === 'Alarm') [state, reason] = ['STOP', machine.alarm_message || '알람'];
    else if (status === 'Emergency') [state, reason] = ['STOP', '비상정지'];
    return { state, reason };
}

export function locationRow(row, machine) {
    const { state, reason } = locationStatus(machine);
    const same = row.state === state;
    return {
        ...row, state, name: machine.name,
        reason: same && state === 'IDLE' && row.reason ? row.reason : reason,
        program: machine.main_program || machine.run_program || null,
        minutes: same ? row.minutes : null,
    };
}
