<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\RefetchGuard;
use BOA\API\Storage;

/**
 * 取り直したファイルが、前の版にあった値を失っていないかを確かめる。bin/backfill.sh の REFETCH から呼ぶ。
 *
 * 使い方:
 *
 *     php bin/check-refetch.php OLD_JSON NEW_JSON
 *
 * 減っていなければ ok を出して終了コード 0。減っていれば、標準エラーに最初の 20 行を出して終了コード 1。
 */

$old = $argv[1] ?? '';
$new = $argv[2] ?? '';

if ($old === '' || $new === '') {
    fwrite(STDERR, "Usage: php {$argv[0]} OLD_JSON NEW_JSON" . PHP_EOL);

    exit(1);
}

$lost = RefetchGuard::lostValues(Storage::load($old), Storage::load($new));

if ($lost === []) {
    echo 'ok' . PHP_EOL;

    exit(0);
}

fwrite(STDERR, 'Lost values (' . count($lost) . '):' . PHP_EOL);

foreach (array_slice($lost, 0, 20) as $line) {
    fwrite(STDERR, "  {$line}" . PHP_EOL);
}

exit(1);
