import { locationStatus } from './floorStream.js';

// SKFI의 도면, 카메라, 알림은 유지하고 우측에는 설비 상세 카드만 사용한다.
export function createLocationViewer({ FactoryTwinPage, factoryTransition }, context, currentStatus) {
    class LocationViewer extends FactoryTwinPage {
        matchesLocation(machine) {
            const status = currentStatus();
            return !status || locationStatus(machine).state === status;
        }

        observe(before, after) {
            super.observe(before, after);
            // 팝업 표시 설정이나 대기열과 무관하게 마지막으로 상태가 바뀐 설비를 표시한다.
            // SKFI에서 알람과 비상정지처럼 같은 색으로 표시하는 운전 상태도 구분한다.
            const changed = after.is_online && !after.collection_paused && before.status !== after.status;
            if ((changed || factoryTransition(before, after)) && this.lookup?.has(after.machine_id)
                && this.matchesLocation(after)) {
                this.picked = after.machine_id;
            }
        }

        choose(id, focus) {
            if (id && this.lookup.get(id)?.shown) this.picked = id;
            super.choose(id, focus);
        }

        panel() {
            // 뒤늦게 표시되는 알림보다 최근 상태 변경 또는 직접 선택을 우선한다.
            const picked = this.lookup.get(this.picked);
            const row = picked?.shown ? picked : this.lookup.get(this.selected)
                ?? this.results.find(r => r.machine.is_online && !r.machine.collection_paused)
                ?? this.results[0];
            if (row && row.pin.id !== this.selected) this.selectMachine(row.pin.id, false);
            if (row) {
                super.panel();
            } else {
                const detail = this.get('.ft-detail');
                detail.rendered = null;
                detail.textContent = currentStatus() ? '선택한 상태의 설비가 없습니다.' : '표시할 설비가 없습니다.';
            }
        }
    }

    return new LocationViewer(context);
}
