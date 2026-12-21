<?php

namespace MesCore\Support\Logging;

use Monolog\Handler\FilterHandler;
use Monolog\Logger;

// logging 'custom' 채널 만들기 — DailyFolderHandler 하나 ( 설정 : name · root · days · level · max_level )
//   max_level : 이 단계까지만 남긴다 ( app.log 는 warning 까지 — 오류는 error.log 에만 · 12-21 )
class DailyFolderLogger {

    public function __invoke(array $config): Logger {
        $logger = new Logger($config['name'] ?? 'mes');
        $handler = new DailyFolderHandler(
            $config['root'] ?? storage_path('logs'),
            $config['name'] ?? 'app',
            (int) ($config['days'] ?? 30),
            $config['level'] ?? 'debug',
        );
        if (!empty($config['max_level'])) {
            $handler = new FilterHandler($handler, $config['level'] ?? 'debug', $config['max_level']);
        }
        $logger->pushHandler($handler);
        return $logger;
    }
}
