import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import path from 'path';

const coreJsPath = path.resolve(__dirname, '../packages/mes-core/resources/js');
const corePath = path.resolve(__dirname, '../packages/mes-core/resources');
const nodeModulesPath = path.resolve(__dirname, 'node_modules');

export default defineConfig(({ mode }) => {
    // 개발 서버 주소 ( 브라우저가 JS 를 받는 곳 · HMR 웹소켓 ). 기본은 내 PC 만
    //   다른 PC 에서 내 개발 화면을 보려면 src/.env 에 VITE_DEV_HOST=192.168.0.22 ( 내 PC 의 내부 IP ) + 방화벽 5173 허용
    const devHost = process.env.VITE_DEV_HOST || loadEnv(mode, process.cwd(), '').VITE_DEV_HOST || '127.0.0.1';

    return {
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.js', 'resources/css/fonts.css'],   // fonts.css : 로그인 화면( blade )용 글꼴 ( 11-25 )
                refresh: true,
            }),
            vue(),
        ],
        resolve: {
            alias: {
                '@': path.resolve(__dirname, 'resources/js'),
                '@core': coreJsPath,
                '@core-css': path.resolve(corePath, 'css'),
                // 'vue' 는 기본 런타임 빌드 ( 문자열 template 을 쓰는 곳이 없다 — 템플릿 컴파일러 약 14KB 를 뺀다 · 코드 검사 D-4 )
                'vue': path.resolve(nodeModulesPath, 'vue'),
                // packages/ 내부에서 import하는 npm 모듈을 src/node_modules에서 찾도록
                'tui-grid': path.resolve(nodeModulesPath, 'tui-grid'),
                'tui-grid/dist/tui-grid.css': path.resolve(nodeModulesPath, 'tui-grid/dist/tui-grid.css'),
                'ziggy-js': path.resolve(nodeModulesPath, 'ziggy-js'),
                'pinia': path.resolve(nodeModulesPath, 'pinia'),
                'sweetalert2': path.resolve(nodeModulesPath, 'sweetalert2'),
                '@heroicons/vue/24/solid': path.resolve(nodeModulesPath, '@heroicons/vue/24/solid'),
                '@heroicons/vue/24/outline': path.resolve(nodeModulesPath, '@heroicons/vue/24/outline'),
                '@inertiajs/vue3': path.resolve(nodeModulesPath, '@inertiajs/vue3'),
                'vue-chartjs': path.resolve(nodeModulesPath, 'vue-chartjs'),
                'chart.js': path.resolve(nodeModulesPath, 'chart.js'),
                // tui-grid 가 끌고 오는 xlsx → 우리 빈 대체( vendor-stubs/xlsx )로 바로 ( 12-04 )
                //   package-lock 의 링크가 「node_modules/tui-grid/vendor-stubs/xlsx」( 없는 경로 )로 적혀 있어 —
                //   npm overrides + file: 의 npm 버그 — 새로 npm ci 하는 곳( 운영 이미지 빌드 · 새 PC )에서는 링크가 깨지고
                //   빌드에 「import … from "xlsx"」 가 풀리지 않은 채 남아 화면이 멈췄다 ( 개발 PC 는 예전 npm install 링크가 살아 있어 몰랐다 )
                'xlsx': path.resolve(__dirname, 'vendor-stubs/xlsx/index.js'),
                // 엑셀 내보내기 ( Utils/excel.js 가 버튼을 누를 때만 불러온다 )
                'exceljs': path.resolve(nodeModulesPath, 'exceljs'),
                // 날짜 · 일시 선택 ( Components/Base/BaseDatePicker.vue 만 쓴다 )
                '@vuepic/vue-datepicker/dist/main.css': path.resolve(nodeModulesPath, '@vuepic/vue-datepicker/dist/main.css'),
                '@vuepic/vue-datepicker': path.resolve(nodeModulesPath, '@vuepic/vue-datepicker'),
                // 1D 바코드( Code128 ) 그리기 ( Components/Label/Barcode.vue 만 쓴다 )
                'jsbarcode': path.resolve(nodeModulesPath, 'jsbarcode'),
                // QR 코드 그리기 ( Components/Label/QrCode.vue 만 쓴다 · 11-18 )
                'qrcode': path.resolve(nodeModulesPath, 'qrcode'),
                // LOT 추적 흐름도 ( Components/Shipment/LotFlowModal.vue 만 쓴다 — 노드 그래프 · 자동 배치 dagre )
                '@vue-flow/core': path.resolve(nodeModulesPath, '@vue-flow/core'),
                '@vue-flow/background': path.resolve(nodeModulesPath, '@vue-flow/background'),
                '@vue-flow/controls': path.resolve(nodeModulesPath, '@vue-flow/controls'),
                '@vue-flow/minimap': path.resolve(nodeModulesPath, '@vue-flow/minimap'),
                '@dagrejs/dagre': path.resolve(nodeModulesPath, '@dagrejs/dagre'),
            },
        },
        build: {
            // CommonJS 변환 대상에 vendor-stubs 도 ( 12-03 ) — node_modules/xlsx 는 vendor-stubs/xlsx 로 가는 링크( package.json overrides )라
            //   빌드가 링크를 따라가 node_modules 밖으로 보고 변환을 건너뛰어 「module.exports = {}」 가 그대로 남았다
            //   → 로그인 뒤 AppLayout 에서 「module is not defined」 로 화면이 하얗게 ( 개발 서버는 esbuild 가 따로 변환해 몰랐다 )
            commonjsOptions: {
                include: [/node_modules/, /vendor-stubs/],
            },
        },
        server: {
            host: '0.0.0.0',
            cors: true,
            hmr: {
                host: devHost
            },
            watch: {
                usePolling: true,
                paths: [coreJsPath],
            },
            fs: {
                allow: [
                    path.resolve(__dirname),
                    corePath,
                ],
            },
        }
    };
});
