<?php

declare(strict_types=1);

/* 职责：等待父进程屏障后连续触发小文件轮转，用退出状态报告实际文件系统告警。 */

use Viswoole\Log\Drives\File;
use Viswoole\Log\LogManager;

require dirname(__DIR__, 3) . '/bootstrap.php';
$drive = new File(maxFiles: 3, fileSize: 1, log_dir: $argv[1]);
set_error_handler(static function (int $level, string $message): never {
  throw new ErrorException($message, severity: $level);
});
echo "READY\n";
if (trim((string)fgets(STDIN)) !== 'GO') { exit(1); }
for ($batch = 0; $batch < 16; ++$batch) {
  $record = LogManager::createLogData('info', "worker-$argv[2]-$batch", []);
  $drive->save([$record, $record, $record]);
}
