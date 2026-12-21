<?php

declare(strict_types=1);

namespace BOA\API;

use Carbon\CarbonImmutable;

/**
 * 本 API（api）とアーカイブ（api-archive）の docs/v1 を比べて、何をコピーし、何を zip にし、何を消すかを決める。
 *
 * - 本 API に残すのは、当年と前年（前年の 1 月 1 日以降）
 * - アーカイブの git の履歴には全期間を持つ（HEAD に残すのは直近 7 年）。当月より前の日（確定した日）を、中身が違うかまだないときにコピーする
 * - アーカイブの Pages に残すのは直近 7 年（当年を含む）。Y−7 年以前の年は、zip の確認が済んでから外す
 * - zip は当年より前の年ごとに作る。Release に記録した年の tree ハッシュがアーカイブの今の tree と違えば作り直す
 *   （コピーした年、アーカイブに直接書き込んだ年、前回の Release の更新が失敗した年、zip が消えた年のどれも拾える）。
 *   ただし、その年の日（365 または 366）がアーカイブにそろっていない年は作らず、incompleteYears に返す。
 *   アーカイブにファイルがない年（Pages から外した年）は作らない
 *
 * git や gh は扱わない。入力は `git ls-tree -r [-t] HEAD -- docs/v1` の出力と Release に記録した tree で、
 * 操作は bin/archive.sh が行う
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
    private const string YEAR_DIRECTORY_PATTERN = '#^docs/v1/(\d{4})$#';

    /**
     * @var non-empty-string
     */
    private const string LS_TREE_LINE_PATTERN = '#^\d{6} (\w+) ([0-9a-f]+)\t(.+)$#';

    /**
     * 本 API に残す前の年数（当年を除く）
     *
     * @var positive-int
     */
    private const int RETENTION_YEARS = 1;

    /**
     * アーカイブの Pages に残す前の年数（当年を除く。当年と合わせて 7 年）
     *
     * @var positive-int
     */
    private const int ARCHIVE_PAGES_YEARS = 6;

    /**
     * データがある最初の年
     *
     * @var positive-int
     */
    private const int FIRST_YEAR = 2020;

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

            // 正規表現の `+` で、ハッシュとパスは空にならない
            /** @var non-empty-string $hash */
            $hash = $matches[2];
            /** @var non-empty-string $path */
            $path = $matches[3];

            if (self::dateOf($path) !== null) {
                $tree[$path] = $hash;
            }
        }

        return $tree;
    }

    /**
     * `git ls-tree -r -t HEAD -- docs/v1` の出力から、年のディレクトリ（docs/v1/YYYY）の tree ハッシュを取り出す
     *
     * @param string $lsTreeOutput
     * @return array<int, non-empty-string> 年 => tree ハッシュ
     */
    public static function parseYearTrees(string $lsTreeOutput): array
    {
        $trees = [];

        foreach (preg_split('/\R/', $lsTreeOutput) ?: [] as $line) {
            if (
                preg_match(self::LS_TREE_LINE_PATTERN, $line, $matches) !== 1
                || $matches[1] !== 'tree'
                || preg_match(self::YEAR_DIRECTORY_PATTERN, $matches[3], $year) !== 1
            ) {
                continue;
            }

            // 正規表現の `+` で、ハッシュは空にならない
            /** @var non-empty-string $hash */
            $hash = $matches[2];
            $trees[(int) $year[1]] = $hash;
        }

        return $trees;
    }

    /**
     * 本 API に残すいちばん古い日。前年の 1 月 1 日
     *
     * @param \Carbon\CarbonImmutable $today JST の今日
     * @return \Carbon\CarbonImmutable
     */
    public static function retentionStart(CarbonImmutable $today): CarbonImmutable
    {
        return $today->startOfYear()->subYearsNoOverflow(self::RETENTION_YEARS);
    }

    /**
     * アーカイブの Pages に残すいちばん古い日。6 年前の 1 月 1 日
     *
     * @param \Carbon\CarbonImmutable $today JST の今日
     * @return \Carbon\CarbonImmutable
     */
    public static function archivePagesStart(CarbonImmutable $today): CarbonImmutable
    {
        return $today->startOfYear()->subYearsNoOverflow(self::ARCHIVE_PAGES_YEARS);
    }

    /**
     * @param \Carbon\CarbonImmutable $today JST の今日
     * @param array<non-empty-string, non-empty-string> $apiTree 本 API の parseTree()
     * @param array<non-empty-string, non-empty-string> $archiveTree アーカイブの parseTree()
     * @param array<int, string> $releaseTrees Release（v1-YYYY）がある年 => そこに記録した tree ハッシュ
     *                                         （zip がない、または記録がなければ空文字）
     * @param array<int, string> $archiveYearTrees アーカイブの今の docs/v1/YYYY の tree ハッシュ（parseYearTrees()）
     * @return \BOA\API\ArchivePlan
     */
    public static function plan(
        CarbonImmutable $today,
        array $apiTree,
        array $archiveTree,
        array $releaseTrees,
        array $archiveYearTrees,
    ): ArchivePlan
    {
        $confirmedBefore = $today->startOfMonth()->format('Ymd');
        $retentionStart = self::retentionStart($today)->format('Ymd');
        $currentYear = (int) $today->format('Y');
        $archivePagesStartYear = (int) self::archivePagesStart($today)->format('Y');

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

        // コピーの後のアーカイブにある日（アーカイブの tree とコピーするパスの和集合）を、年ごとに数える
        $archivedPaths = array_fill_keys($copy, true);

        foreach (array_keys($archiveTree) as $path) {
            $archivedPaths[$path] = true;
        }

        $archivedCounts = [];

        foreach (array_keys($archivedPaths) as $path) {
            $date = self::dateOf($path);

            if ($date !== null) {
                $year = (int) substr($date, 0, 4);
                $archivedCounts[$year] = ($archivedCounts[$year] ?? 0) + 1;
            }
        }

        $zipYears = [];
        $incompleteYears = [];
        $pagesRemoveYears = [];

        foreach ($archivedCounts as $year => $count) {
            if ($year < $archivePagesStartYear) {
                $pagesRemoveYears[] = $year;
            }

            if ($year >= $currentYear) {
                continue;
            }

            $recorded = $releaseTrees[$year] ?? '';

            if ($recorded !== '' && !isset($copiedYears[$year]) && $recorded === ($archiveYearTrees[$year] ?? null)) {
                continue;
            }

            $daysInYear = CarbonImmutable::parse(sprintf('%04d-01-01', $year), 'Asia/Tokyo')->daysInYear;

            if ($count === $daysInYear) {
                $zipYears[] = $year;
            } else {
                $incompleteYears[] = $year;
            }
        }

        // Pages から外す年は、アーカイブにも Release の zip にもなければ、あとから zip を作れない
        $missingZipYears = [];

        for ($year = self::FIRST_YEAR; $year < $archivePagesStartYear; $year++) {
            if (!isset($archivedCounts[$year]) && ($releaseTrees[$year] ?? '') === '') {
                $missingZipYears[] = $year;
            }
        }

        sort($copy);
        sort($remove);
        sort($zipYears);
        sort($incompleteYears);
        sort($pagesRemoveYears);

        return new ArchivePlan($copy, $zipYears, $remove, $pagesRemoveYears, $missingZipYears, $incompleteYears);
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
     * `YYYY:TREE` のカンマ区切りを、年 => tree ハッシュにする。空文字なら空の配列
     *
     * @param string $list
     * @return array<int, string> 年 => tree ハッシュ（記録がなければ空文字）
     * @throws \InvalidArgumentException 形が違う項目があるとき
     */
    public static function parseReleases(string $list): array
    {
        $releaseTrees = [];

        foreach (explode(',', $list) as $release) {
            if ($release === '') {
                continue;
            }

            if (preg_match('/^(\d{4}):([0-9a-f]*)$/', $release, $matches) !== 1) {
                throw new \InvalidArgumentException("YYYY:TREE の形ではありません: {$release}");
            }

            $releaseTrees[(int) $matches[1]] = $matches[2];
        }

        return $releaseTrees;
    }

    /**
     * zip を確かめられない年を返す。Release に記録した tree がない・空・アーカイブの今の tree と違う年
     * （アーカイブにその年の tree がない年も含む）
     *
     * @param list<int> $years 確かめる年
     * @param array<int, string> $releaseTrees parseReleases()
     * @param array<int, string> $archiveYearTrees parseYearTrees()
     * @return list<int>
     */
    public static function unverifiedZipYears(array $years, array $releaseTrees, array $archiveYearTrees): array
    {
        $unverified = [];

        foreach ($years as $year) {
            $recorded = $releaseTrees[$year] ?? '';

            if ($recorded === '' || $recorded !== ($archiveYearTrees[$year] ?? null)) {
                $unverified[] = $year;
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
