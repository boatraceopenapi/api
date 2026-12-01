<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\ArchivePlanner;
use Carbon\CarbonImmutable;

/**
 * 本 API とアーカイブの tree を比べて、コピー・zip・削除の対象をファイルに書き出す。bin/archive.sh から呼ぶ。
 *
 * 使い方:
 *
 *     php bin/archive-plan.php --api-tree=FILE --archive-tree=FILE --releases=LIST --out=DIR [--today=YYYY-MM-DD]
 *
 * - --api-tree: 本 API の `git ls-tree -r HEAD -- docs/v1` の出力を保存したファイル
 * - --archive-tree: アーカイブの `git ls-tree -r -t HEAD -- docs/v1` の出力（年のディレクトリの tree も要る）
 * - --releases: Release（v1-YYYY）がある年と、そこに記録した tree ハッシュの `YYYY:TREE` のカンマ区切り。
 *   zip がない、または記録がなければ `YYYY:`。Release がまだなければ空（--releases=）
 * - --out: copy.txt・zip-years.txt・remove.txt・pages-remove-years.txt・missing-zip-years.txt を書くディレクトリ（1 行 1 件。なければ空のファイル）
 * - --today: JST の日付。省略すると JST の今日
 *
 * 標準出力には `today=… retention_start=… archive_pages_start=… copy=N zip_years=… remove=M pages_remove_years=…
 * missing_zip_years=…` を 1 行出す（年はカンマ区切り）。
 * zip にする年に欠けている日があれば、ファイルを書かずに終了コード 1 で失敗する。
 */

const TIMEZONE = 'Asia/Tokyo';

/**
 * @param list<string> $arguments
 * @return array<string, string>
 */
function parseOptions(array $arguments): array
{
    $options = [];

    foreach ($arguments as $argument) {
        if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $matches) !== 1) {
            fail("引数の形が違います: {$argument}");
        }

        $options[$matches[1]] = $matches[2];
    }

    return $options;
}

/**
 * @param string $message
 * @return never
 */
function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);

    exit(1);
}

/**
 * @param string $path
 * @return string
 */
function readFileOrFail(string $path): string
{
    $contents = is_file($path) ? file_get_contents($path) : false;

    if ($contents === false) {
        fail("ファイルを読めません: {$path}");
    }

    return $contents;
}

/**
 * @param string $path
 * @param list<int|string> $lines
 * @return void
 */
function writeLines(string $path, array $lines): void
{
    $contents = $lines === [] ? '' : implode("\n", $lines) . "\n";

    if (file_put_contents($path, $contents) === false) {
        fail("ファイルに書き込めません: {$path}");
    }
}

$options = parseOptions(array_slice($argv, 1));

foreach (['api-tree', 'archive-tree', 'releases', 'out'] as $required) {
    if (!array_key_exists($required, $options)) {
        fail("--{$required} を指定してください。");
    }
}

try {
    $releaseTrees = ArchivePlanner::parseReleases($options['releases']);
} catch (InvalidArgumentException) {
    fail("--releases は YYYY:TREE のカンマ区切りで指定してください（{$options['releases']} が指定されました）。");
}

if (isset($options['today']) && $options['today'] !== '') {
    $today = CarbonImmutable::createFromFormat('!Y-m-d', $options['today'], TIMEZONE);

    if ($today === null || $today->format('Y-m-d') !== $options['today']) {
        fail("--today は YYYY-MM-DD で指定してください（{$options['today']} が指定されました）。");
    }
} else {
    $today = CarbonImmutable::today(TIMEZONE);
}

$out = $options['out'];

if (!is_dir($out) && !mkdir($out, 0755, true) && !is_dir($out)) {
    fail("ディレクトリを作れません: {$out}");
}

$archiveTree = readFileOrFail($options['archive-tree']);

$plan = ArchivePlanner::plan(
    $today,
    ArchivePlanner::parseTree(readFileOrFail($options['api-tree'])),
    ArchivePlanner::parseTree($archiveTree),
    $releaseTrees,
    ArchivePlanner::parseYearTrees($archiveTree),
);

if ($plan->incompleteYears !== []) {
    fail('zip にする年に、欠けている日があります: ' . implode(',', $plan->incompleteYears) . '。その年の全日をアーカイブにそろえてから流してください。');
}

writeLines("{$out}/copy.txt", $plan->copy);
writeLines("{$out}/zip-years.txt", $plan->zipYears);
writeLines("{$out}/remove.txt", $plan->remove);
writeLines("{$out}/pages-remove-years.txt", $plan->pagesRemoveYears);
writeLines("{$out}/missing-zip-years.txt", $plan->missingZipYears);

printf(
    'today=%s retention_start=%s archive_pages_start=%s copy=%d zip_years=%s remove=%d pages_remove_years=%s missing_zip_years=%s%s',
    $today->toDateString(),
    ArchivePlanner::retentionStart($today)->toDateString(),
    ArchivePlanner::archivePagesStart($today)->toDateString(),
    count($plan->copy),
    implode(',', $plan->zipYears),
    count($plan->remove),
    implode(',', $plan->pagesRemoveYears),
    implode(',', $plan->missingZipYears),
    PHP_EOL,
);
