import { inject, reactive, onMounted, onBeforeUnmount } from 'vue';
import { route } from 'ziggy-js';

export const STATUS_LABEL = { RUN: '가동', IDLE: '대기', STOP: '정지', UNKNOWN: '미확인' };
export const monitorStatusKey = Symbol('monitorStatus');

export function stateCounts(equipments) {
    const counts = { RUN: 0, IDLE: 0, STOP: 0, UNKNOWN: 0 };
    for (const row of equipments) counts[row.state]++;
    return counts;
}

// 화면 하나당 요청 하나만 진행한다. 화면을 옮기면 늦게 도착한 결과도 폐기한다.
export function useMonitorData(screen) {
    const status = inject(monitorStatusKey);
    const data = reactive({ equipments: [], plans: [], hourly: [], feed: [], now: '', nowMinute: 0 });
    const controller = new AbortController();
    let timer;

    async function refresh() {
        try {
            const { data: result } = await window.axios.get(route(`production.monitor.${screen}`), {
                signal: controller.signal, timeout: 25000, background: true,
            });
            if (controller.signal.aborted) return;
            if (!Array.isArray(result?.equipments)) throw new Error();
            Object.assign(data, result);
            const warning = result.warnings.join(' · ');
            status.value = {
                time: result.now,
                warning,
                // 위치 화면에서는 설비가 없어도 SKFI 도면과 구역을 보여 준다.
                message: screen === 'location' || result.equipments.length ? '' : warning || '표시할 설비가 없습니다. SKFI의 설비와 조회 권한을 확인하세요.',
            };
        } catch (error) {
            if (controller.signal.aborted) return;
            status.value = {
                message: error.response?.status === 403
                    ? '이 모니터링 화면의 조회 권한이 없습니다.'
                    : '모니터링 정보를 불러오지 못했습니다. 잠시 후 다시 조회합니다.',
            };
        } finally {
            if (!controller.signal.aborted) timer = setTimeout(refresh, 10000);
        }
    }

    onMounted(() => {
        status.value = { message: '설비 정보를 불러오고 있습니다.' };
        refresh();
    });
    onBeforeUnmount(() => {
        controller.abort();
        clearTimeout(timer);
        status.value = null;
    });
    return data;
}
