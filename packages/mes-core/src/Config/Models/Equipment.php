<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 설비 ( BAS-07 )
class Equipment extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'equipment';
    protected $primaryKey = 'equipment_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = [
        'equipment_code',
        'equipment_name',
        'line_code',   // 라인 ( 공통코드 EQUIPMENT_LINE · 11-25 )
        'plc_code',    // PLC 코드 ( 관리자만 · 11-25 )
        // 관리 항목 ( 11-19 ) — 담당자( 정 · 부 ) · 구매 · 점검 기준
        'manager_idx', 'sub_manager_idx', 'purchase_date', 'purchase_cost', 'check_cycle', 'check_base',
        'is_use',
        'remark',
        'create_account_idx',
        'update_account_idx',
    ];

    protected $attributes = [
        'is_use'      => 'Y',
        'check_cycle' => 'NONE',
    ];

    // 점검 기준 ( check_base 의 뜻 : 주간 = 요일 1 ~ 7 · 월간 = 날 1 ~ 31 · 연간 = 날짜 )
    public const CHECK_CYCLES = \MesCore\Support\CheckSchedule::CYCLES;
    public const WEEKDAYS     = \MesCore\Support\CheckSchedule::WEEKDAYS;

    protected function casts(): array {
        return ['purchase_date' => 'date:Y-m-d'];
    }

    /**
     * 다음 점검일 ( 11-19 ) — $from( 기본 오늘 ) 이후 처음 오는 점검일 · 오늘이 점검일이면 오늘 · 미지정이면 null
     *   주간 : 그 요일 · 월간 : 그 날 — 그 달에 없는 날( 29 ~ 31일 )이면 그 달의 말일 ( 2월에 31일 → 2월 28 / 29일 )
     *   연간 : 기준날짜의 월 · 일 — 2월 29일은 윤년이 아닌 해에 2월 28일
     *   화면 EquipmentForm 의 미리 보기( nextCheck )와 같은 규칙
     */
    public function nextCheckDate(?\Carbon\CarbonInterface $from = null): ?\Carbon\Carbon {
        return \MesCore\Support\CheckSchedule::next($this->check_cycle, $this->check_base, $from);   // 계산은 한 곳 ( 12-01 · 계측기 · 설비 보전과 같이 )
    }

    // 점검 기준 글자 ( 목록 · 엑셀 ) — 예: 주간 · 월요일 / 월간 · 15일 / 연간 · 03-02
    public function checkText(): string {
        return \MesCore\Support\CheckSchedule::text($this->check_cycle, $this->check_base);
    }

    protected static function booted(): void {
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) {
                $m->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }
}
