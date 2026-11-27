<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\ArchiveZipper;

/**
 * 年の zip（v1-YYYY.zip）を作る。bin/archive.sh から呼ぶ。
 *
 * 使い方:
 *
 *     php bin/archive-zip.php VERSION_DIR YEAR ZIP_PATH
 *
 * VERSION_DIR はアーカイブの docs/v1。標準出力に入れたファイルの数を出す。
 */

if (!isset($argv[1], $argv[2], $argv[3]) || $argv[1] === '' || $argv[3] === '' || preg_match('/^\d{4}$/', $argv[2]) !== 1) {
    fwrite(STDERR, 'Usage: php bin/archive-zip.php VERSION_DIR YEAR ZIP_PATH' . PHP_EOL);

    exit(1);
}

try {
    echo ArchiveZipper::create($argv[1], (int) $argv[2], $argv[3]) . PHP_EOL;
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);

    exit(1);
}
