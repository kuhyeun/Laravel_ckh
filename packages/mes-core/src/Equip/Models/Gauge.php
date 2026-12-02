<?php

namespace MesCore\Equip\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 계측기 ( 12-01 · 계측기 관리 ) — 점검 이력은 GaugeCheck
class Gauge extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'gauge';
    protected $primaryKey = 'gauge_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['gauge_no', 'gauge_name', 'model', 'maker', 'serial_no', 'measure_range', 'accuracy', 'location',
        'equipment_idx', 'manager_idx', 'purchase_date', 'check_cycle', 'check_base', 'is_use', 'remark'];

    protected function casts(): array {
        return ['purchase_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
        static::updating(fn (self $m) => $m->update_account_idx = Auth::id());
    }

    public function checks() {
        return $this->hasMany(GaugeCheck::class, 'gauge_idx', 'gauge_idx');
    }
}
