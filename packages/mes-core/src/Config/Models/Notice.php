<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 공지사항 ( 11-27 ) — 모니터링 화면 아래에 흐르는 글 · 게시 기간( 일시 — 비우면 항상 ) · 사용( N = 숨김 )
class Notice extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'notice';
    protected $primaryKey = 'notice_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['content', 'sort_order', 'start_date', 'end_date', 'is_use', 'is_urgent'];

    protected $attributes = ['is_use' => 'Y', 'is_urgent' => 'N'];

    protected $casts = ['start_date' => 'datetime', 'end_date' => 'datetime'];   // 게시 기간 = 일시 ( 11-27 · 전에는 날짜 )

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

    // 일반 공지 ( 긴급 공지 제외 — 11-27 )
    public function scopeRegular(Builder $q): Builder {
        return $q->where('is_urgent', 'N');
    }

    // 지금 띄우는 긴급 공지 ( 시작 ≤ 지금 < 끝 · 가장 늦게 띄운 것 하나 )
    public function scopeUrgentNow(Builder $q): Builder {
        $now = now()->format('Y-m-d H:i:s');
        return $q->where('is_urgent', 'Y')->where('is_use', 'Y')->where('start_date', '<=', $now)->where('end_date', '>', $now)->orderByDesc('notice_idx');
    }

    // 지금 게시할 공지 ( 일반 · 사용 · 기간 안 — 시작 일시 ≤ 지금 ≤ 종료 일시 · 순서대로 )
    public function scopeShowingToday(Builder $q): Builder {
        $now = now()->format('Y-m-d H:i:s');
        return $q->where('is_urgent', 'N')->where('is_use', 'Y')
            ->where(fn ($w) => $w->whereNull('start_date')->orWhere('start_date', '<=', $now))
            ->where(fn ($w) => $w->whereNull('end_date')->orWhere('end_date', '>=', $now))
            ->orderBy('sort_order')->orderBy('notice_idx');
    }
}
