<?php

namespace MesCore\Basic\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MesCore\Basic\Models\Attachment;

/**
 * 첨부파일 ( CMP-03 ) — 대상 등록 · 저장 · 삭제
 *
 *   대상( ref_type )은 등록한 것만 받는다 : ref_type → [ 권한을 따를 화면( page_component — 여럿이면 하나라도 ), 대상 모델 ]
 *     권한은 그 화면의 메뉴 권한 ( 보기 · 받기 = can_read, 올리기 · 삭제 = can_write )
 *     업체 모듈은 resolving 으로 더 붙일 수 있다 ( ExcelImportService 와 같은 방식 )
 *   저장 경로 ( 12-30 ) : attachments/{DB명}/{대상 종류 ref_type}/{yyyy}/{mm}/{dd}/{uuid}.{확장자} — 업체 구분 폴더 ( 멀티테넌시 대비, ADR 0027 )
 *     대상 종류가 먼저 : 「도면( item_cad )만 백업」 처럼 종류 폴더 하나로 다룰 수 있게 · 날짜는 올린 날( 일 단위 — 매일 백업이 어제 폴더만 복사 · backup.ps1 )
 *     대상 종류 폴더 ( 12-03 ) : 메뉴가 아니라 무엇에 붙었나로 — 같은 대상을 여러 메뉴에서 올린다( 수주 = 수주관리 · 성적서관리 등 )
 *     그 전에 올린 파일은 옛 경로 그대로 ( 행마다 storage_path 가 있어 그대로 열린다 )
 *   삭제 : 행과 파일 모두. 파일은 커밋 후에 지운다 ( 롤백되면 파일만 사라지는 일이 없도록 )
 */
class AttachmentService {

    // 파일당 최대 크기 ( KB ) — Apache LimitRequestBody( apache/000-default.conf ) · PHP upload_max_filesize 와 맞출 것
    public const MAX_KB = 51200;

    // 한 번에 올릴 수 있는 파일 수
    public const MAX_FILES = 10;

    // 허용 확장자 ( 내려받기만 하므로 브라우저에서 열리지 않는다 )
    public const EXTENSIONS = [
        'pdf',
        'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp',
        'xls', 'xlsx', 'doc', 'docx', 'ppt', 'pptx', 'hwp', 'hwpx', 'txt', 'csv',
        'dwg', 'dxf',
        'zip', '7z',
        // CAD DATA ( 12-01 · 3D · 교환 형식 )
        'step', 'stp', 'igs', 'iges', 'x_t', 'x_b', 'sat', 'stl', 'sldprt', 'sldasm', 'slddrw', 'ipt', 'iam', 'idw', 'prt', 'asm', 'catpart', 'catproduct', '3dm', 'jt',
        // NC DATA ( 12-01 · NC 프로그램 )
        'nc', 'tap', 'ngc', 'gcode', 'cnc', 'mpf', 'spf', 'eia', 'ptp', 'iso', 'h', 'min',
    ];

    /** @var array<string, array{menu: string|string[], model: class-string, delete: string}> */
    private array $refs = [];

    // $deleteAction : 파일 삭제에 볼 권한 ( 기본 = 올리기와 같은 can_write · 문서관리는 can_delete )
    public function register(string $refType, string|array $menu, string $model, string $deleteAction = 'can_write'): void {
        $this->refs[$refType] = ['menu' => $menu, 'model' => $model, 'delete' => $deleteAction];
    }

    // 대상 종류 폴더 이름 ( 영문 · 숫자 · _ 만 — 업체 모듈이 이상한 이름을 붙여도 경로가 깨지지 않게 )
    private function folderOf(string $refType): string {
        return preg_replace('/[^a-z0-9_]/', '_', strtolower($refType)) ?: 'etc';
    }

    public function ref(string $refType): ?array {
        return $this->refs[$refType] ?? null;
    }

    // 대상이 실제로 있는지
    public function targetExists(string $refType, int $refIdx): bool {
        $model = $this->refs[$refType]['model'] ?? null;
        return $model !== null && $model::whereKey($refIdx)->exists();
    }

    public function list(string $refType, int $refIdx) {
        return Attachment::with('creator:account_idx,user_id,user_name')
            ->where('ref_type', $refType)
            ->where('ref_idx', $refIdx)
            ->orderBy('attachment_idx')
            ->get();
    }

    /**
     * @param UploadedFile[] $files
     * @return Attachment[]
     */
    public function store(string $refType, int $refIdx, string $category, array $files): array {
        $disk  = config('mes.attachment_disk', 'local');
        $dir   = 'attachments/' . DB::connection()->getDatabaseName() . '/' . $this->folderOf($refType) . '/' . now()->format('Y/m/d');
        $saved = [];   // 실패 시 지울 경로

        try {
            return DB::transaction(function () use ($files, $disk, $dir, $refType, $refIdx, $category, &$saved) {
                $rows = [];
                foreach ($files as $file) {
                    $ext  = strtolower($file->getClientOriginalExtension());
                    $path = $file->storeAs($dir, Str::uuid() . '.' . $ext, $disk);
                    if ($path === false) {
                        throw new \RuntimeException('파일을 저장하지 못했습니다.');
                    }
                    $saved[] = $path;

                    $rows[] = Attachment::create([
                        'ref_type'      => $refType,
                        'ref_idx'       => $refIdx,
                        'category_code' => $category,
                        'file_name'     => mb_substr($file->getClientOriginalName(), 0, 255),
                        'file_ext'      => $ext,
                        'file_size'     => $file->getSize(),
                        'mime_type'     => mb_substr((string) $file->getClientMimeType(), 0, 120),
                        'storage_disk'  => $disk,
                        'storage_path'  => $path,
                    ]);
                }
                return $rows;
            });
        } catch (\Throwable $e) {
            // DB 가 롤백됐으니 이미 쓴 파일도 지운다
            foreach ($saved as $path) {
                Storage::disk($disk)->delete($path);
            }
            throw $e;
        }
    }

    public function delete(Attachment $attachment): void {
        $disk = $attachment->storage_disk;
        $path = $attachment->storage_path;

        $attachment->delete();

        DB::afterCommit(function () use ($disk, $path) {
            if (!Storage::disk($disk)->delete($path)) {
                Log::warning('첨부파일 삭제 실패 ( 행은 지워짐 )', ['disk' => $disk, 'path' => $path]);
            }
        });
    }
}
