<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use MesCore\Basic\Services\PolicyService;
use MesCore\Production\Services\MonitorMesContext;
use Tests\TestCase;

class MonitorMesContextTest extends TestCase
{
    public function test_monitors_use_active_equipment_its_assigned_jobs_and_todays_valid_runs(): void
    {
        config([
            'database.default' => 'monitor_test',
            'database.connections.monitor_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        $this->travelTo(now()->setDate(2026, 12, 23)->setTime(12, 0));
        $this->mock(PolicyService::class)->shouldReceive('get')->with('Common.item_label_format')->andReturn('NAME_CODE');
        DB::connection('monitor_test')->getPdo()->exec(<<<'SQL'
            CREATE TABLE equipment (equipment_idx INTEGER PRIMARY KEY, is_use, equipment_name, equipment_code, plc_code);
            CREATE TABLE equipment_layout (kind, label, x, y, w, h, equipment_idx, equipment_layout_idx, sort_order);
            CREATE TABLE work_order (work_order_idx, wo_no, target_qty, item_idx, status, start_date, due_date);
            CREATE TABLE work_order_op (work_order_op_idx, work_order_idx, equipment_idx, worker_idx, status, seq, qty, process_idx, started_at, start_date, due_date);
            CREATE TABLE work_order_op_equipment (op_equipment_idx, work_order_op_idx, equipment_idx, sort_order);
            CREATE TABLE work_order_op_worker (op_equipment_idx, worker_idx, sort_order);
            CREATE TABLE work_order_op_run (run_idx, work_order_op_idx, equipment_idx, qty, operator_idx, worked_at, is_canceled);
            CREATE TABLE item (item_idx, item_name, item_code, spec_unit);
            CREATE TABLE process (process_idx, system_key, process_name);
            CREATE TABLE account_member (account_idx, user_name);

            INSERT INTO equipment VALUES (1,'Y','A','01','101'),(2,'Y','B','02','102'),(3,'Y','C','03',NULL),(4,'N','D','04',NULL);
            INSERT INTO equipment_layout VALUES ('ZONE','Z',0,0,100,100,NULL,1,0),('EQUIP',NULL,10,10,15,15,1,2,1),('EQUIP',NULL,20,20,15,15,4,3,2);
            INSERT INTO item VALUES (1,'Part','IT01','EA');
            INSERT INTO process VALUES (1,NULL,'Cut');
            INSERT INTO account_member VALUES (11,'Kim'),(12,'Lee');
            INSERT INTO work_order VALUES
                (1,'WO1',100,1,'RUN','2026-12-22','2026-12-25'),
                (2,'WO2',50,1,'WAIT','2026-12-24','2026-12-25'),
                (3,'WO3',80,1,'CANCELED','2026-12-23','2026-12-24');
            INSERT INTO work_order_op VALUES
                (1,1,1,11,'RUN',10,20,1,'2026-12-22 08:00:00',NULL,NULL),
                (2,2,1,12,'WAIT',10,0,1,NULL,NULL,NULL),
                (3,3,3,11,'RUN',10,0,1,'2026-12-23 00:00:00',NULL,NULL);
            INSERT INTO work_order_op_equipment VALUES (1,1,1,1),(2,1,2,2);
            INSERT INTO work_order_op_worker VALUES (1,11,1),(2,12,1);
            INSERT INTO work_order_op_run VALUES
                (1,1,3,15,11,'2026-12-23 08:12:00','N'),(2,1,3,16,12,'2026-12-23 08:12:00','N'),
                (3,1,3,99,11,'2026-12-23 09:12:00','Y'),(4,1,3,25,11,'2026-12-22 23:59:00','N'),
                (5,1,3,25,11,'2026-12-24 00:00:00','N');
            SQL);

        $context = new MonitorMesContext();
        foreach (['result', 'status'] as $screen) {
            $this->assertSame([1, 2, 3], array_column($context->read($screen)['equipments'], 'equipment_idx'));
        }
        $overview = $context->read('overview');
        $this->assertSame(['A', 'B'], array_column($overview['plans'], 'equip'));
        $this->assertSame($overview['plans'], $context->read('rate')['plans']);
        $this->assertSame('Part [IT01]', $overview['equipments'][2]['job']['item']);

        $rows = $context->read('info')['equipments'];
        $this->assertSame(['101', '102', null], array_column($rows, 'plc_code'));
        $this->assertSame(['ASSIGNED', 'ASSIGNED', 'RECENT'], array_column($rows, 'source'));
        $this->assertSame('WO2', $rows[0]['next'][0]['wo_no']);
        $this->assertSame('Lee', $rows[1]['job']['worker']);
        $this->assertNull($rows[2]['job']['target']);

        $location = $context->read('location');
        $this->assertSame([null, 1], array_column($location['boxes'], 'equipment_idx'));
        $stats = $location['equipments'][2]['stats'];
        $this->assertSame(31.0, $stats['today_qty']);
        $this->assertSame(2, $stats['today_runs']);
        $this->assertSame('Lee', $stats['operator']);
        $this->assertSame('08:12', $stats['last_at']);
    }
}
