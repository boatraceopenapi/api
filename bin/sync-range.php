<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use BOA\API\Synchronizer;
use Carbon\CarbonImmutable as Carbon;

/**
 * 指定した期間の JSON を 1 日ずつ取り直す。
 *
 * 使い方: php bin/sync-range.php START_DATE END_DATE [VERSION]
 *
 * 環境変数 MIN_CALL_INTERVAL_SECONDS で、公式サイトへのリクエスト間隔の下限（秒、1 以上。既定 1）を指定できる。
 * 長時間かけて遡るときに、頻度を下げて回すためのもの。
 *
 * 環境変数 DOCS_DIR で、JSON を書き込む docs のディレクトリを指定できる（既定は本リポジトリの docs）。
 * 本 API の範囲（前年の 1 月 1 日以降）より古い日を取り直すとき、アーカイブ（api-archive）の docs を指すためのもの。
 * Pages から外した年（zip だけの年）は、その年をまるごとアーカイブの git 履歴から戻してから直す。
 *
 * 失敗した日は間隔を空けて再試行し、それでも失敗した日は飛ばして最後に一覧を出す（終了コード 1）。
 * 途中で止めたときは、続きから再開するコマンドを出す。夜間だけ遡るときは bin/backfill.sh から呼ぶ。
 */

const TIMEZONE = 'Asia/Tokyo';
const MAX_ATTEMPTS = 3;
const RETRY_WAIT_SECONDS = 30;

/**
 * @param float $seconds
 * @return string
 */
function formatDuration(float $seconds): string
{
    $seconds = (int) max(0, $seconds);

    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
}

date_default_timezone_set(TIMEZONE);

if (!isset($argv[1], $argv[2])) {
    echo 'Usage: php bin/sync-range.php START_DATE END_DATE [VERSION]' . PHP_EOL;

    exit(1);
}

$startDate = Carbon::parse($argv[1], TIMEZONE)->startOfDay();
$endDate = Carbon::parse($argv[2], TIMEZONE)->startOfDay();
$version = $argv[3] ?? '';

if ($version === '') {
    $version = 'v1';
}

$minCallIntervalSource = getenv('MIN_CALL_INTERVAL_SECONDS');
$minCallIntervalSeconds = 1.0;

if (is_string($minCallIntervalSource) && $minCallIntervalSource !== '') {
    if (!is_numeric($minCallIntervalSource) || (float) $minCallIntervalSource < 1.0) {
        echo "MIN_CALL_INTERVAL_SECONDS は 1 以上の数で指定してください（{$minCallIntervalSource} が指定されました）。" . PHP_EOL;

        exit(1);
    }

    $minCallIntervalSeconds = (float) $minCallIntervalSource;
}

$docsDirectorySource = getenv('DOCS_DIR');
$docsDirectory = null;

if (is_string($docsDirectorySource) && $docsDirectorySource !== '') {
    $resolved = realpath($docsDirectorySource);

    if ($resolved === false || !is_dir($resolved)) {
        echo "DOCS_DIR は既存のディレクトリを指定してください（{$docsDirectorySource} が指定されました）。" . PHP_EOL;

        exit(1);
    }

    $docsDirectory = $resolved;
    Synchronizer::setDocsDirectory($docsDirectory);
}

if ($startDate->gt($endDate)) {
    echo "開始日 ({$startDate->toDateString()}) が終了日 ({$endDate->toDateString()}) より後です。" . PHP_EOL;

    exit(1);
}

$dates = [];

for ($date = $startDate; $date->lte($endDate); $date = $date->addDay()) {
    $dates[] = $date;
}

$total = count($dates);
$completedCount = 0;
$failedDates = [];
$startedAt = microtime(true);

$docsLabel = $docsDirectory === null ? '' : " / 出力先 {$docsDirectory}";

echo "対象期間: {$startDate->toDateString()} 〜 {$endDate->toDateString()}（{$total}日 / {$version} / 間隔 {$minCallIntervalSeconds} 秒{$docsLabel}）" . PHP_EOL;
echo PHP_EOL;

register_shutdown_function(
    static function () use (&$completedCount, $dates, $total, $endDate, $version, $minCallIntervalSource, $docsDirectory): void {
        if ($completedCount >= $total) {
            return;
        }

        $resumeDate = $dates[$completedCount]->toDateString();

        echo PHP_EOL . '中断しました。再開するには:' . PHP_EOL;
        $env = is_string($minCallIntervalSource) && $minCallIntervalSource !== ''
            ? "MIN_CALL_INTERVAL_SECONDS={$minCallIntervalSource} "
            : '';

        if ($docsDirectory !== null) {
            $env .= "DOCS_DIR={$docsDirectory} ";
        }

        echo "  {$env}php bin/sync-range.php {$resumeDate} {$endDate->toDateString()} {$version}" . PHP_EOL;
    }
);

// Ctrl+C でも shutdown 関数を通して再開コマンドを出す
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static fn(): never => exit(130));
}

foreach ($dates as $index => $date) {
    $elapsed = microtime(true) - $startedAt;
    $remaining = $index > 0 ? $elapsed / (float) $index * (float) ($total - $index) : null;

    printf(
        '[%d/%d] %s 処理開始... 経過=%s 残り=%s%s',
        $index + 1,
        $total,
        $date->toDateString(),
        formatDuration($elapsed),
        $remaining === null ? '--:--:--' : formatDuration($remaining),
        PHP_EOL,
    );

    $succeeded = false;

    for ($attempt = 1; $attempt <= MAX_ATTEMPTS && !$succeeded; $attempt++) {
        try {
            Synchronizer::sync($date, $version, $minCallIntervalSeconds);

            $succeeded = true;
        } catch (Throwable $exception) {
            printf(
                '  %s 失敗 (%d/%d): %s%s',
                $date->toDateString(),
                $attempt,
                MAX_ATTEMPTS,
                $exception->getMessage(),
                PHP_EOL,
            );

            if ($attempt < MAX_ATTEMPTS) {
                sleep(RETRY_WAIT_SECONDS);
            }
        }
    }

    if (!$succeeded) {
        $failedDates[] = $date->toDateString();

        echo "  {$date->toDateString()} をスキップしました。" . PHP_EOL;
    }

    $completedCount = $index + 1;
}

echo PHP_EOL;
printf(
    '全日付の処理が完了しました。(成功=%d 失敗=%d 所要=%s)%s',
    $total - count($failedDates),
    count($failedDates),
    formatDuration(microtime(true) - $startedAt),
    PHP_EOL,
);

if ($failedDates !== []) {
    echo '失敗した日付: ' . implode(', ', $failedDates) . PHP_EOL;

    exit(1);
}
