<?php

namespace MesCore\Support\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * 날짜별 폴더 로그 — storage/logs/{YYYY-MM-DD}/{name}.log ( 쓸 때마다 날짜를 다시 본다 — 자정을 넘긴 프로세스도 새 폴더로 )
 *   새 날 폴더를 처음 만들 때 보관 일수( days )가 지난 날짜 폴더를 지운다
 *   파일 · 폴더 권한은 그룹 쓰기( 0664 · 0775 ) — 웹( www-data ) · 콘솔( artisan ) 어느 쪽이 먼저 만들어도 서로 쓸 수 있게
 *   root 로 돌던 명령( 컨테이너 시작 등 )이 먼저 만들면 소유자를 logs 폴더 주인( www-data )으로 넘긴다 ( 11-09 — 웹 로그가 안 남던 것 )
 *   그래도 쓸 수 없으면 logs 바로 아래 {날짜}-{이름}.log 에 남긴다 ( 로그를 잃지 않게 )
 *   모아 쓰기 ( 12-03 ) : 웹 요청은 줄을 모았다가 요청이 끝날 때( 처리기 close · 종료 함수 ) 파일마다 한 번에 쓴다
 *     — 전에는 줄마다 파일을 열고 · 잠그고 · 쓰고 · 닫았다 → Windows 폴더를 연결한 개발 환경에서 줄당 약 12ms ( SQL 로그 all 이면 요청마다 수백 ms )
 *     오류( error 이상 ) 줄 · 모은 양이 256KB 를 넘으면 그 자리에서 쓴다 · 콘솔( artisan · 스케줄 · 큐 )은 전처럼 바로 쓴다
 *     날짜 폴더 · 쓸 파일 확인도 날짜마다 한 번만
 */
class DailyFolderHandler extends AbstractProcessingHandler {

    public function __construct(
        private string $root,
        private string $name,
        private int $days = 30,
        int|string|Level $level = Level::Debug,
    ) {
        parent::__construct($level, true);
        $f = new LineFormatter("[%datetime%] %level_name% %extra% %message% %context%\n", 'Y-m-d H:i:s.v', true, true);
        $f->includeStacktraces(true);
        $this->setFormatter($f);
    }

    private array  $buf     = [];      // 파일 → 모은 글
    private int    $bufLen  = 0;
    private array  $fresh   = [];      // 새로 만들 파일 ( 처음 쓴 뒤 권한 · 주인 )
    private ?string $day    = null;    // 쓸 파일을 정한 날짜
    private ?string $file   = null;
    private bool   $hooked  = false;   // 종료 함수 걸었는가

    protected function write(LogRecord $record): void {
        $file = $this->target($record->datetime->format('Y-m-d'));
        $line = (string) $record->formatted;
        $this->buf[$file] = ($this->buf[$file] ?? '') . $line;
        $this->bufLen += strlen($line);
        if (PHP_SAPI === 'cli' || $record->level->value >= Level::Error->value || $this->bufLen > 262144) {
            $this->flush();
            return;
        }
        if (!$this->hooked) {   // 처리기를 닫지 못하고 끝나도( 치명 오류 등 ) 남게
            $this->hooked = true;
            register_shutdown_function(fn () => $this->flush());
        }
    }

    // 모은 줄 쓰기
    public function flush(): void {
        if (!$this->buf) return;
        $buf = $this->buf;
        $this->buf = [];
        $this->bufLen = 0;
        foreach ($buf as $file => $text) {
            @file_put_contents($file, $text, FILE_APPEND | LOCK_EX);
            if (isset($this->fresh[$file])) {
                unset($this->fresh[$file]);
                @chmod($file, 0664);
                $this->giveToOwner($file);
            }
        }
    }

    public function close(): void {
        $this->flush();
        parent::close();
    }

    // 쓸 파일 — 날짜가 바뀔 때만 폴더 · 권한을 본다
    private function target(string $day): string {
        if ($this->day === $day && $this->file !== null) {
            return $this->file;
        }
        $dir = rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR . $day;
        if (!is_dir($dir)) {
            $old = umask(0002);
            @mkdir($dir, 0775, true);
            umask($old);
            $this->giveToOwner($dir);
            $this->prune();
        }
        $file  = $dir . DIRECTORY_SEPARATOR . $this->name . '.log';
        $fresh = !is_file($file);
        if (($fresh ? !is_writable($dir) : !is_writable($file))) {
            $file  = rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR . "{$day}-{$this->name}.log";   // 날짜 폴더를 못 쓰면
            $fresh = !is_file($file);
        }
        if ($fresh) $this->fresh[$file] = true;
        $this->day  = $day;
        $this->file = $file;
        return $file;
    }

    // root 로 만들었으면 logs 폴더 주인( 보통 www-data )에게 넘긴다
    private function giveToOwner(string $path): void {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @fileowner($this->root);
        $group = @filegroup($this->root);
        if ($owner !== false) @chown($path, $owner);
        if ($group !== false) @chgrp($path, $group);
    }

    // 보관 일수가 지난 날짜 폴더 지우기 ( YYYY-MM-DD 이름만 )
    private function prune(): void {
        if ($this->days <= 0) {
            return;
        }
        $limit = date('Y-m-d', strtotime("-{$this->days} days"));
        foreach (glob(rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $base = basename($dir);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $base) && $base < $limit) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir);
            }
        }
        // 날짜 폴더를 못 써서 대신 남긴 파일( logs/YYYY-MM-DD-이름.log )도 같은 기한으로 ( 코드 검사 B-9 — 전에는 계속 쌓였다 )
        foreach (glob(rtrim($this->root, '/\\') . DIRECTORY_SEPARATOR . '*.log') ?: [] as $f) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})-.+\.log$/', basename($f), $m) && $m[1] < $limit) {
                @unlink($f);
            }
        }
    }
}
