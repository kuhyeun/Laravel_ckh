<?php

namespace MesCore\Equip\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 공구 정보 ( 11-30 ) — 품목( 대분류 TOOL ) 하나에 한 행 · 공구 전용 칸만 ( 품번 · 품명 · 규격 · 단위 · 적정 재고 = item )
class ToolInfo extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'tool_info';
    protected $primaryKey = 'item_idx';
    public $incrementing  = false;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['item_idx', 'tool_group', 'equipment_idx', 'location', 'remark'];

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
        static::updating(fn (self $m) => $m->update_account_idx = Auth::id());
    }
}
