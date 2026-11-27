<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 공지사항 ( 11-27 ) — 모니터링 화면 아래에 흐르는 글 · 게시 기간( 비우면 항상 ) · 사용( N = 숨김 )
class Notice extends Model {

    protected $table      = 'notice';
    protected $primaryKey = 'notice_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['content', 'sort_order', 'start_date', 'end_date', 'is_use'];

    protected $attributes = ['is_use' => 'Y'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date'];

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

    // 오늘 게시할 공지 ( 사용 · 기간 안 · 순서대로 )
    public function scopeShowingToday(Builder $q): Builder {
        $today = now()->toDateString();
        return $q->where('is_use', 'Y')
            ->where(fn ($w) => $w->whereNull('start_date')->orWhere('start_date', '<=', $today))
            ->where(fn ($w) => $w->whereNull('end_date')->orWhere('end_date', '>=', $today))
            ->orderBy('sort_order')->orderBy('notice_idx');
    }
}
