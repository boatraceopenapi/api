<?php

declare(strict_types=1);

namespace BOA\API\Tests;

use BOA\API\ArchivePlanner;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class ArchivePlannerTest extends TestCase
{
    /**
     * today.json や *.md など、日付のファイル以外はコピーも削除もしない
     *
     * @return void
     */
    #[Test]
    public function parseTreeKeepsOnlyDailyJsonFiles(): void
    {
        $output = implode("\n", [
            "100644 blob aaa\tdocs/v1/2025/20250101.json",
            "100644 blob bbb\tdocs/v1/today.json",
            "100644 blob ccc\tdocs/v1/codes.md",
            "100644 blob ddd\tdocs/v1/2025/README.md",
        ]) . "\n";

        $this->assertSame(['docs/v1/2025/20250101.json' => 'aaa'], ArchivePlanner::parseTree($output));
    }

    /**
     * @return void
     */
    #[Test]
    public function retentionStartIsFirstDayTwelveMonthsBeforeCurrentMonth(): void
    {
        $cases = [
            '2027-01-15' => '2026-01-01',
            '2026-12-31' => '2025-12-01',
            '2026-03-01' => '2025-03-01',
            '2027-01-01' => '2026-01-01',
        ];

        foreach ($cases as $today => $expected) {
            $this->assertSame(
                $expected,
                ArchivePlanner::retentionStart(CarbonImmutable::parse($today))->toDateString(),
                "today={$today}",
            );
        }
    }

    /**
     * 当月の日は、まだ確定していないのでコピーしない
     *
     * @return void
     */
    #[Test]
    public function planCopiesOnlyConfirmedMonths(): void
    {
        $api = [self::path('2026-11-30') => 'a', self::path('2026-12-01') => 'b'];

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2026-12-01'), $api, [], [], []);

        $this->assertSame([self::path('2026-11-30')], $plan->copy);
        $this->assertSame([], $plan->zipYears);
    }

    /**
     * 本 API 側で取り直した日は、アーカイブにも反映する
     *
     * @return void
     */
    #[Test]
    public function planCopiesFilesWhoseContentDiffers(): void
    {
        $api = [self::path('2025-10-01') => 'new', self::path('2025-10-02') => 'x'];
        $archive = [self::path('2025-10-01') => 'old', self::path('2025-10-02') => 'x'];

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2025-12-01'), $api, $archive, [2024 => 't'], [2024 => 't']);

        $this->assertSame([self::path('2025-10-01')], $plan->copy);
    }

    /**
     * @return void
     */
    #[Test]
    public function planRemovesOnlyDaysBeforeRetentionStart(): void
    {
        $api = [self::path('2025-12-31') => 'a', self::path('2026-01-01') => 'b'];
        $archive = $api;

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2027-01-01'), $api, $archive, [2025 => 't'], [2025 => 't']);

        $this->assertSame([self::path('2025-12-31')], $plan->remove);
    }

    /**
     * 当年は終わっていないので zip にしない
     *
     * @return void
     */
    #[Test]
    public function planZipsFinishedYearsWithoutRelease(): void
    {
        $tree = [
            self::path('2024-01-01') => 'a',
            self::path('2025-01-01') => 'b',
            self::path('2026-01-01') => 'c',
        ];

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2026-12-01'),
            $tree,
            $tree,
            [2024 => 't'],
            [2024 => 't', 2025 => 'u', 2026 => 'v'],
        );

        $this->assertSame([2025], $plan->zipYears);
    }

    /**
     * 終わった年の日を取り直したら、その年の zip を作り直す
     *
     * @return void
     */
    #[Test]
    public function planRezipsReleasedYearWhenItsFileIsCopied(): void
    {
        $api = [self::path('2025-06-01') => 'new'];
        $archive = [self::path('2025-06-01') => 'old'];

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2026-12-01'), $api, $archive, [2025 => 't'], [2025 => 't']);

        $this->assertSame([self::path('2025-06-01')], $plan->copy);
        $this->assertSame([2025], $plan->zipYears);
    }

    /**
     * 毎日の回のほとんどはこれ。コミットも Release も作らずに終わる
     *
     * @return void
     */
    #[Test]
    public function planIsEmptyWhenEverythingIsUpToDate(): void
    {
        $api = self::days('2025-12-01', '2026-12-15', 'x');
        $archive = self::days('2020-01-01', '2026-11-30', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2026-12-15'),
            $api,
            $archive,
            self::trees(2020, 2025, 't'),
            self::trees(2020, 2025, 't') + [2026 => 'u'],
        );

        $this->assertTrue($plan->isEmpty());
    }

    /**
     * 定期実行が何か月も起動しなかったときも、溜まった分をまとめて片付ける
     *
     * @return void
     */
    #[Test]
    public function planCatchesUpAfterMissedMonths(): void
    {
        $api = self::days('2025-12-01', '2027-03-10', 'x');
        $archive = self::days('2025-12-01', '2026-12-31', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-03-10'),
            $api,
            $archive,
            [2025 => 't'],
            [2025 => 't', 2026 => 'u'],
        );

        $this->assertSame(array_keys(self::days('2027-01-01', '2027-02-28', 'x')), $plan->copy);
        $this->assertSame(array_keys(self::days('2025-12-01', '2026-02-28', 'x')), $plan->remove);
        $this->assertSame([2026], $plan->zipYears);
    }

    /**
     * 前回の run がコピーの後で失敗したときは、削除だけが残っている
     *
     * @return void
     */
    #[Test]
    public function planRemovesWithoutCopyWhenArchiveIsAlreadyUpToDate(): void
    {
        $api = self::days('2025-11-01', '2026-12-02', 'x');
        $archive = self::days('2020-01-01', '2026-11-30', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2026-12-02'),
            $api,
            $archive,
            self::trees(2020, 2025, 't'),
            self::trees(2020, 2025, 't') + [2026 => 'u'],
        );

        $this->assertSame([], $plan->copy);
        $this->assertSame(array_keys(self::days('2025-11-01', '2025-11-30', 'x')), $plan->remove);
        $this->assertSame([], $plan->zipYears);
    }

    /**
     * 12 月に切り替えたときの件数（手順書の Task 8 の見込みと同じ）
     *
     * @return void
     */
    #[Test]
    public function planForInitialCutoverInDecember(): void
    {
        $api = self::days('2020-01-01', '2026-12-05', 'x');

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2026-12-05'), $api, [], [], []);

        $this->assertCount(2526, $plan->copy);
        $this->assertCount(2161, $plan->remove);
        $this->assertSame([2020, 2021, 2022, 2023, 2024, 2025], $plan->zipYears);
        $this->assertSame(self::path('2020-01-01'), $plan->copy[0]);
        $this->assertSame(self::path('2026-11-30'), $plan->copy[2525]);
        $this->assertSame(self::path('2025-11-30'), $plan->remove[2160]);
    }

    /**
     * `git ls-tree -r -t` の出力から、年のディレクトリの tree ハッシュを取り出す
     *
     * @return void
     */
    #[Test]
    public function parseYearTreesReadsYearDirectories(): void
    {
        $output = implode("\n", [
            "040000 tree aaa\tdocs/v1/2024",
            "100644 blob bbb\tdocs/v1/2024/20240101.json",
            "040000 tree ccc\tdocs/v1/2025",
            "040000 tree ddd\tdocs/v1/2025/extra",
            "100644 blob eee\tdocs/v1/today.json",
        ]) . "\n";

        $this->assertSame([2024 => 'aaa', 2025 => 'ccc'], ArchivePlanner::parseYearTrees($output));
    }

    /**
     * 範囲より古い日をアーカイブに直接書き込んだ（DOCS_DIR）ときは、コピーがなくても zip を作り直す
     *
     * @return void
     */
    #[Test]
    public function planRezipsYearWhenReleaseTreeDiffersFromArchive(): void
    {
        $tree = [self::path('2024-06-01') => 'a'];

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2026-12-01'), [], $tree, [2024 => 'old'], [2024 => 'new']);

        $this->assertSame([], $plan->copy);
        $this->assertSame([2024], $plan->zipYears);
    }

    /**
     * Release はあるが、tree が記録されていない（zip が消えた、下書きの残りなど）年は作り直す
     *
     * @return void
     */
    #[Test]
    public function planRezipsYearWhoseReleaseHasNoRecordedTree(): void
    {
        $tree = [self::path('2024-06-01') => 'a'];

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2026-12-01'), $tree, $tree, [2024 => ''], [2024 => 't']);

        $this->assertSame([2024], $plan->zipYears);
    }

    /**
     * 前回の run がアーカイブへの push の後、Release の更新で失敗したとき。次の回はコピーがないが、zip は作り直す
     *
     * @return void
     */
    #[Test]
    public function planRezipsAfterAFailedReleaseUpload(): void
    {
        $api = [self::path('2026-05-10') => 'new'];
        $archiveBefore = [self::path('2026-05-10') => 'old'];
        $today = CarbonImmutable::parse('2027-03-01');

        $first = ArchivePlanner::plan($today, $api, $archiveBefore, [2026 => 'tree-old'], [2026 => 'tree-old']);
        $this->assertSame([2026], $first->zipYears);

        // コピーと push は済んだが、Release は前のまま（記録された tree も古いまま）
        $second = ArchivePlanner::plan($today, $api, $api, [2026 => 'tree-old'], [2026 => 'tree-new']);

        $this->assertSame([], $second->copy);
        $this->assertSame([2026], $second->zipYears);
    }

    /**
     * @return void
     */
    #[Test]
    public function unverifiedRemovalsListsMissingOrDifferentBlobs(): void
    {
        $remove = [self::path('2025-01-01'), self::path('2025-01-02'), self::path('2025-01-03')];
        $api = [self::path('2025-01-01') => 'a', self::path('2025-01-02') => 'b', self::path('2025-01-03') => 'c'];
        $archive = [self::path('2025-01-01') => 'a', self::path('2025-01-02') => 'other'];

        $this->assertSame(
            [self::path('2025-01-02'), self::path('2025-01-03')],
            ArchivePlanner::unverifiedRemovals($remove, $api, $archive),
        );
    }

    /**
     * @param non-empty-string $date
     * @return non-empty-string
     */
    private static function path(string $date): string
    {
        $date = CarbonImmutable::parse($date);

        return "docs/v1/{$date->format('Y')}/{$date->format('Ymd')}.json";
    }

    /**
     * @param int $from
     * @param int $to
     * @param non-empty-string $tree
     * @return array<int, non-empty-string>
     */
    private static function trees(int $from, int $to, string $tree): array
    {
        return array_fill_keys(range($from, $to), $tree);
    }

    /**
     * @param non-empty-string $from
     * @param non-empty-string $to
     * @param non-empty-string $sha
     * @return array<non-empty-string, non-empty-string>
     */
    private static function days(string $from, string $to, string $sha): array
    {
        $tree = [];

        for ($date = CarbonImmutable::parse($from); $date->lte(CarbonImmutable::parse($to)); $date = $date->addDay()) {
            $tree[self::path($date->toDateString())] = $sha;
        }

        return $tree;
    }
}
