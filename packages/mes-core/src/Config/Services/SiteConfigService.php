<?php

namespace MesCore\Config\Services;

use MesCore\Basic\Services\PolicyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 사이트설정 ( 1012 ) — 회사 정보 · 거래명세서 · ( 세금계산서 — 기능이 생기면 묶음 추가 )
 *
 *   값은 정책( system_config )의 묶음 GROUPS 에 둔다 — 시스템 환경설정 화면에서는 빠진다 ( ConfigController )
 *   이미지( 직인 · 로고 · 파비콘 ) : 파일은 site/{DB명}/{kind}-{uuid}.{확장자} , 경로는 정책 company.{kind}_image ( 화면 숨김 )
 *     바꾸면 옛 파일은 커밋 후에 지운다 / 인쇄용으로 data URI 를 만든다 ( 거래명세서 )
 */
class SiteConfigService {

    // 이 화면이 맡는 정책 묶음 ( 순서 = 화면 섹션 순서 )
    public const GROUPS = ['company', 'invoice'];

    public const IMAGES     = ['seal', 'logo', 'favicon'];
    public const IMAGE_EXTS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];
    public const IMAGE_KB   = 1024;
    public const FAVICON_PX = 64;   // 파비콘은 이 크기 정사각형 PNG 로 줄여 저장 ( 탭에는 16~32px 로 보인다 · 고해상도 화면 대비 64 )

    public function __construct(private PolicyService $policy) {}

    public static function ownsKey(string $policyKey): bool {
        return in_array(strstr($policyKey, '.', true), self::GROUPS, true);
    }

    private function imageKey(string $kind): string {
        return "company.{$kind}_image";
    }

    private function disk() {
        return Storage::disk(config('mes.attachment_disk', 'local'));
    }

    public function imagePath(string $kind): ?string {
        $path = $this->policy->get($this->imageKey($kind));
        return $path && $this->disk()->exists($path) ? $path : null;
    }

    // 화면 표시용 : 있으면 바뀐 시각( 캐시 무효화 )
    public function imageVersion(string $kind): ?int {
        $path = $this->imagePath($kind);
        return $path ? $this->disk()->lastModified($path) : null;
    }

    // $cache : 주소에 ?v=수정시각 이 붙은 곳만 — 브라우저가 1년 저장( 그림을 바꾸면 주소가 바뀐다 · 12-08 )
    public function imageResponse(string $kind, bool $cache = false) {
        $path = $this->imagePath($kind) ?? abort(404, '이미지가 없습니다.');
        return response($this->disk()->get($path), 200, [
            'Content-Type'  => $this->disk()->mimeType($path) ?: 'application/octet-stream',
            'Cache-Control' => $cache ? 'private, max-age=31536000, immutable' : 'private, max-age=0',
        ]);
    }

    // 인쇄용 data URI ( 없으면 null )
    public function imageDataUri(string $kind): ?string {
        $path = $this->imagePath($kind);
        if (!$path) return null;
        $mime = $this->disk()->mimeType($path) ?: 'image/png';
        return "data:{$mime};base64," . base64_encode($this->disk()->get($path));
    }

    // 로그인 화면 로고 · 상호 ( 12-17 ) — 로고 주소( common.companyLogo )는 로그인해야 열리니 그림을 바로 넣는다 · 못 읽어도 로그인은 되게
    public function loginBrand(): array {
        $name = '';
        $logo = null;
        try {
            $name = trim((string) $this->policy->get('company.name'));
            $logo = $this->imageDataUri('logo');
        } catch (\Throwable) {
            // 못 읽으면 기본 표시
        }
        $name = $name !== '' ? $name : 'MES';
        // 첫 글자 : 왼쪽 메뉴( LeftMenu companyMark )와 같은 규칙
        $mark = mb_substr((string) preg_replace('/\(주\)|㈜|주식회사|\s/u', '', $name), 0, 1);
        return ['name' => $name, 'logo' => $logo, 'mark' => $mark !== '' ? $mark : 'M'];
    }

    // 파비콘 주소 ( 12-15 · 로그인 전 화면도 쓰니 로그인 없이 · 올린 게 없으면 기본 favicon.svg ) — app · login 화면 <link rel="icon">
    public function faviconHref(): array {
        try {
            if ($path = $this->imagePath('favicon')) {
                return ['href' => route('companyFavicon', ['v' => $this->disk()->lastModified($path)], false), 'type' => $this->disk()->mimeType($path) ?: 'image/png'];
            }
        } catch (\Throwable) {
            // 못 읽으면 기본 아이콘
        }
        return ['href' => '/favicon.svg', 'type' => 'image/svg+xml'];
    }

    public function storeImage(string $kind, UploadedFile $file): void {
        $old  = $this->policy->get($this->imageKey($kind));
        $dir  = 'site/' . DB::connection()->getDatabaseName();
        $png  = $kind === 'favicon' ? $this->squarePng($file, self::FAVICON_PX) : null;   // 파비콘은 줄여서 ( 줄이지 못하는 형식이면 원본 그대로 )
        if ($png !== null) {
            $path = $dir . '/favicon-' . Str::uuid() . '.png';
            if (!$this->disk()->put($path, $png)) $path = false;
        } else {
            $path = $file->storeAs($dir, $kind . '-' . Str::uuid() . '.' . strtolower($file->getClientOriginalExtension()), config('mes.attachment_disk', 'local'));
        }
        if ($path === false) {
            throw new \RuntimeException('이미지를 저장하지 못했습니다.');
        }
        try {
            DB::transaction(fn () => $this->policy->set($this->imageKey($kind), $path));
        } catch (\Throwable $e) {
            $this->disk()->delete($path);
            throw $e;
        }
        if ($old && $old !== $path) $this->disk()->delete($old);
    }

    // 정사각형 PNG 로 줄인다 ( 비율 유지 · 남는 곳은 투명 · 가운데 ) — 큰 사진을 올려도 탭 아이콘은 작게
    //   서버 GD 가 못 여는 형식( 예전 이미지의 JPEG · WebP )이면 null = 원본 그대로 저장 · 그림이 아니면 거부
    private function squarePng(UploadedFile $file, int $px): ?string {
        $raw = (string) file_get_contents($file->getRealPath());
        $src = @imagecreatefromstring($raw);
        if (!$src) {
            if (@getimagesizefromstring($raw)) return null;
            throw ValidationException::withMessages(['file' => '이미지를 읽지 못했습니다. 다른 파일로 올려 주세요.']);
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min($px / $w, $px / $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($px, $px);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, intdiv($px - $nw, 2), intdiv($px - $nh, 2), 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagepng($dst);
        return (string) ob_get_clean();
    }

    public function deleteImage(string $kind): void {
        $old = $this->policy->get($this->imageKey($kind));
        DB::transaction(fn () => $this->policy->set($this->imageKey($kind), null));
        if ($old) $this->disk()->delete($old);
    }
}
