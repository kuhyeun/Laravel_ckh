// 기본 배치도만 기존 자동 배치를 사용한다. 추가 배치도에서는 현재 도면의 핀이 설비 목록이다.
export function createFloorEditor({ MobileFloorPage, freeFloorPlan }, context, { named, importPins, onUpdate }) {
    class EquipmentEditor extends MobileFloorPage {
        floorMachines(plan = this.editing ? this.plan : this.saved) {
            const eligible = super.floorMachines();
            if (!named) return eligible;
            const ids = new Set(plan?.pins?.map(pin => pin.id));
            return eligible.filter(m => ids.has(m.machine_id));
        }

        setMachines(ids) {
            if (!named || !this.canEdit()) return;
            const selected = new Set(ids);
            const machines = super.floorMachines().filter(m => selected.has(m.machine_id));
            const same = this.plan.pins.length === machines.length && this.plan.pins.every(pin => selected.has(pin.id));
            if (same) return;
            this.drawing.reset();
            this.modify(() => {
                this.tool = 'select';
                this.shape = null;
                // 기존 위치, 모델과 도면은 유지하고 새 설비에만 빈자리를 배정한다.
                this.plan = freeFloorPlan(machines, this.plan);
            });
        }

        update() {
            super.update();
            if (!this.root || this.busy || this.revision === null) return;
            if (this.allowed && !this.editing) this.get('[data-mf="edit"]')?.click();
            else onUpdate(this.plan.pins.map(pin => pin.id));
        }

        save() {
            // 자동 재배치 후에도 현재 배치도에 포함한 설비를 저장한다.
            if (named && this.canEdit()) this.custom = true;
            return super.save();
        }

        importPins(plan, signal) {
            return importPins(plan, signal);
        }
    }
    return new EquipmentEditor(context);
}
