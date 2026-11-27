<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\ArchivePlanner;

/**
 * 本 API から消す予定のファイルが、アーカイブに同じ中身（blob ハッシュ）で入っているかを確かめる。bin/archive.sh から呼ぶ。
 *
 * 使い方:
 *
 *     php bin/archive-verify.php --api-tree=FILE --archive-tree=FILE --remove=FILE
 *
 * 全部そろっていれば終了コード 0。足りなければ、そのパスを出して終了コード 1。
 */

$options = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(api-tree|archive-tree|remove)=(.+)$/', $argument, $matches) !== 1) {
        fwrite(STDERR, "引数の形が違います: {$argument}" . PHP_EOL);

        exit(1);
    }

    $options[$matches[1]] = $matches[2];
}

$contents = [];

foreach (['api-tree', 'archive-tree', 'remove'] as $name) {
    $path = $options[$name] ?? '';
    $read = $path !== '' && is_file($path) ? file_get_contents($path) : false;

    if ($read === false) {
        fwrite(STDERR, "--{$name} のファイルを読めません: {$path}" . PHP_EOL);

        exit(1);
    }

    $contents[$name] = $read;
}

/** @var list<non-empty-string> $remove */
$remove = array_values(array_filter(
    preg_split('/\R/', $contents['remove']) ?: [],
    static fn(string $line): bool => $line !== '',
));

$unverified = ArchivePlanner::unverifiedRemovals(
    $remove,
    ArchivePlanner::parseTree($contents['api-tree']),
    ArchivePlanner::parseTree($contents['archive-tree']),
);

if ($unverified !== []) {
    fwrite(STDERR, 'アーカイブにない、または中身が違うファイルがあります（' . count($unverified) . ' 件）:' . PHP_EOL);

    foreach ($unverified as $path) {
        fwrite(STDERR, "  {$path}" . PHP_EOL);
    }

    exit(1);
}

echo 'verified=' . count($remove) . PHP_EOL;
