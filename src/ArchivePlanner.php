<?php

declare(strict_types=1);

namespace BOA\API;

use Carbon\CarbonImmutable;

/**
 * 本 API（api）とアーカイブ（api-archive）の docs/v1 を比べて、何をコピーし、何を zip にし、何を消すかを決める。
 *
 * - 本 API に残すのは、当月とその前の 12 か月
 * - アーカイブは全期間を持つ。当月より前の日（確定した日）を、中身が違うかまだないときにコピーする
 * - zip は当年より前の年ごとに作り、その年のファイルをコピーしたときは作り直す
 *
 * git や gh は扱わない。入力は `git ls-tree -r HEAD -- docs/v1` の出力と Release 済みの年で、操作は bin/archive.sh が行う
 *
 * @author shimomo
 */
final class ArchivePlanner
{
    /**
     * @var non-empty-string
     */
    private const string DAILY_FILE_PATTERN = '#^docs/v1/(\d{4})/(\d{8})\.json$#';

    /**
     * @var non-empty-string
     */
    private const string LS_TREE_LINE_PATTERN = '#^\d{6} (\w+) ([0-9a-f]+)\t(.+)$#';

    /**
     * 本 API に残す月数（当月を除く）
     *
     * @var positive-int
     */
    private const int RETENTION_MONTHS = 12;

    /**
     * `git ls-tree -r HEAD -- docs/v1` の出力から、日付のファイル（docs/v1/YYYY/YYYYMMDD.json）だけを取り出す
     *
     * @param string $lsTreeOutput
     * @return array<non-empty-string, non-empty-string> パス => blob ハッシュ
     */
    public static function parseTree(string $lsTreeOutput): array
    {
        $tree = [];

        foreach (preg_split('/\R/', $lsTreeOutput) ?: [] as $line) {
            if (preg_match(self::LS_TREE_LINE_PATTERN, $line, $matches) !== 1 || $matches[1] !== 'blob') {
                continue;
            }

            $path = $matches[3];

            if ($path !== '' && $matches[2] !== '' && self::dateOf($path) !== null) {
                $tree[$path] = $matches[2];
            }
        }

        return $tree;
    }

    /**
     * 本 API に残すいちばん古い日。当月の 1 日から 12 か月前の 1 日
     *
     * @param \Carbon\CarbonImmutable $today JST の今日
     * @return \Carbon\CarbonImmutable
     */
    public static function retentionStart(CarbonImmutable $today): CarbonImmutable
    {
        return $today->startOfMonth()->subMonthsNoOverflow(self::RETENTION_MONTHS);
    }

    /**
     * @param \Carbon\CarbonImmutable $today JST の今日
     * @param array<non-empty-string, non-empty-string> $apiTree 本 API の parseTree()
     * @param array<non-empty-string, non-empty-string> $archiveTree アーカイブの parseTree()
     * @param list<int> $releasedYears Release（v1-YYYY）がすでにある年
     * @return \BOA\API\ArchivePlan
     */
    public static function plan(CarbonImmutable $today, array $apiTree, array $archiveTree, array $releasedYears): ArchivePlan
    {
        $confirmedBefore = $today->startOfMonth()->format('Ymd');
        $retentionStart = self::retentionStart($today)->format('Ymd');
        $currentYear = (int) $today->format('Y');

        $copy = [];
        $remove = [];
        $copiedYears = [];

        foreach ($apiTree as $path => $sha) {
            $date = self::dateOf($path);

            if ($date === null) {
                continue;
            }

            if ($date < $confirmedBefore && ($archiveTree[$path] ?? null) !== $sha) {
                $copy[] = $path;
                $copiedYears[(int) substr($date, 0, 4)] = true;
            }

            if ($date < $retentionStart) {
                $remove[] = $path;
            }
        }

        $archivedYears = $copiedYears;

        foreach (array_keys($archiveTree) as $path) {
            $date = self::dateOf($path);

            if ($date !== null) {
                $archivedYears[(int) substr($date, 0, 4)] = true;
            }
        }

        $zipYears = [];

        foreach (array_keys($archivedYears) as $year) {
            if ($year < $currentYear && (!in_array($year, $releasedYears, true) || isset($copiedYears[$year]))) {
                $zipYears[] = $year;
            }
        }

        sort($copy);
        sort($remove);
        sort($zipYears);

        return new ArchivePlan($copy, $zipYears, $remove);
    }

    /**
     * 消す予定のファイルのうち、アーカイブに同じ中身（blob ハッシュ）がないものを返す
     *
     * @param list<non-empty-string> $remove
     * @param array<non-empty-string, non-empty-string> $apiTree
     * @param array<non-empty-string, non-empty-string> $archiveTree
     * @return list<non-empty-string>
     */
    public static function unverifiedRemovals(array $remove, array $apiTree, array $archiveTree): array
    {
        $unverified = [];

        foreach ($remove as $path) {
            $sha = $apiTree[$path] ?? null;

            if ($sha === null || ($archiveTree[$path] ?? null) !== $sha) {
                $unverified[] = $path;
            }
        }

        return $unverified;
    }

    /**
     * @param string $path
     * @return ?non-empty-string YYYYMMDD。日付のファイルでなければ null
     */
    private static function dateOf(string $path): ?string
    {
        if (preg_match(self::DAILY_FILE_PATTERN, $path, $matches) !== 1) {
            return null;
        }

        // ディレクトリの年とファイル名の年が食い違うものは、日付のファイルとして扱わない
        if (!str_starts_with($matches[2], $matches[1])) {
            return null;
        }

        /** @var non-empty-string パターンの \d{8} なので空にはならない */
        return $matches[2];
    }
}
