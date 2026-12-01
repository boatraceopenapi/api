<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\ArchivePlanner;

/**
 * アーカイブの Pages から外す年の zip が、Release にあり、アーカイブの今の中身と合っているかを確かめる。bin/archive.sh から呼ぶ。
 *
 * 使い方:
 *
 *     php bin/archive-verify-zips.php --releases=LIST --archive-tree=FILE --years=FILE
 *
 * - --releases: `YYYY:TREE` のカンマ区切り（bin/archive-plan.php と同じ）
 * - --archive-tree: アーカイブの `git ls-tree -r -t HEAD -- docs/v1` の出力
 * - --years: 確かめる年のファイル（1 行 1 年）
 *
 * 全部そろっていれば終了コード 0。そろっていなければ、その年を出して終了コード 1。
 */

$options = [];

foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(releases|archive-tree|years)=(.*)$/', $argument, $matches) !== 1) {
        fwrite(STDERR, "引数の形が違います: {$argument}" . PHP_EOL);

        exit(1);
    }

    $options[$matches[1]] = $matches[2];
}

if (!isset($options['releases'])) {
    fwrite(STDERR, '--releases を指定してください。' . PHP_EOL);

    exit(1);
}

$contents = [];

foreach (['archive-tree', 'years'] as $name) {
    $path = $options[$name] ?? '';
    $read = $path !== '' && is_file($path) ? file_get_contents($path) : false;

    if ($read === false) {
        fwrite(STDERR, "--{$name} のファイルを読めません: {$path}" . PHP_EOL);

        exit(1);
    }

    $contents[$name] = $read;
}

try {
    $releaseTrees = ArchivePlanner::parseReleases($options['releases']);
} catch (InvalidArgumentException) {
    fwrite(STDERR, "--releases は YYYY:TREE のカンマ区切りで指定してください（{$options['releases']} が指定されました）。" . PHP_EOL);

    exit(1);
}

$years = [];

foreach (preg_split('/\R/', $contents['years']) ?: [] as $line) {
    if ($line === '') {
        continue;
    }

    if (preg_match('/^\d{4}$/', $line) !== 1) {
        fwrite(STDERR, "--years の行が年ではありません: {$line}" . PHP_EOL);

        exit(1);
    }

    $years[] = (int) $line;
}

$unverified = ArchivePlanner::unverifiedZipYears(
    $years,
    $releaseTrees,
    ArchivePlanner::parseYearTrees($contents['archive-tree']),
);

if ($unverified !== []) {
    fwrite(STDERR, 'zip を確かめられない年があります: ' . implode(' ', $unverified) . PHP_EOL);

    exit(1);
}

echo 'verified_zips=' . count($years) . PHP_EOL;
