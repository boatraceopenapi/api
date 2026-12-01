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
    public function retentionStartIsJanuaryFirstOfPreviousYear(): void
    {
        $cases = [
            '2027-01-15' => '2026-01-01',
            '2026-12-31' => '2025-01-01',
            '2026-03-01' => '2025-01-01',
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
        $tree = self::days('2024-01-01', '2026-12-01');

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
        $archive = [self::path('2025-06-01') => 'old'] + self::days('2025-01-01', '2025-12-31');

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
        $api = self::days('2025-01-01', '2026-12-15', 'x');
        $archive = self::days('2020-01-01', '2026-11-30', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2026-12-15'),
            $api,
            $archive,
            self::trees(2020, 2025, 't'),
            self::trees(2020, 2025, 't') + [2026 => 'u'],
        );

        $this->assertTrue($plan->isEmpty());
        $this->assertSame([], $plan->missingZipYears);
        $this->assertSame([], $plan->incompleteYears);
    }

    /**
     * 定期実行が何か月も起動しなかったときも、溜まった分をまとめて片付ける
     *
     * @return void
     */
    #[Test]
    public function planCatchesUpAfterMissedMonths(): void
    {
        $api = self::days('2025-01-01', '2027-03-10', 'x');
        $archive = self::days('2020-01-01', '2026-12-31', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-03-10'),
            $api,
            $archive,
            self::trees(2020, 2025, 't'),
            self::trees(2020, 2025, 't') + [2026 => 'u'],
        );

        $this->assertSame(array_keys(self::days('2027-01-01', '2027-02-28', 'x')), $plan->copy);
        $this->assertSame(array_keys(self::days('2025-01-01', '2025-12-31', 'x')), $plan->remove);
        $this->assertSame([2026], $plan->zipYears);
        $this->assertSame([2020], $plan->pagesRemoveYears);
    }

    /**
     * 前回の run がコピーの後で失敗したときは、削除だけが残っている
     *
     * @return void
     */
    #[Test]
    public function planRemovesWithoutCopyWhenArchiveIsAlreadyUpToDate(): void
    {
        $api = self::days('2025-01-01', '2027-01-02', 'x');
        $archive = self::days('2021-01-01', '2026-12-31', 'x');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-01-02'),
            $api,
            $archive,
            self::trees(2020, 2026, 't'),
            self::trees(2021, 2026, 't'),
        );

        $this->assertSame([], $plan->copy);
        $this->assertSame(array_keys(self::days('2025-01-01', '2025-12-31', 'x')), $plan->remove);
        $this->assertSame([], $plan->zipYears);
        $this->assertSame([], $plan->pagesRemoveYears);
        $this->assertSame([], $plan->missingZipYears);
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
        $this->assertCount(1827, $plan->remove);
        $this->assertSame([2020, 2021, 2022, 2023, 2024, 2025], $plan->zipYears);
        $this->assertSame([], $plan->pagesRemoveYears);
        $this->assertSame([], $plan->missingZipYears);
        $this->assertSame(self::path('2020-01-01'), $plan->copy[0]);
        $this->assertSame(self::path('2026-11-30'), $plan->copy[2525]);
        $this->assertSame(self::path('2024-12-31'), $plan->remove[1826]);
    }

    /**
     * 1 月に切り替えたときの件数。前年が丸ごと確定しているので、前年も zip にする
     *
     * @return void
     */
    #[Test]
    public function planForInitialCutoverInJanuary(): void
    {
        $api = self::days('2020-01-01', '2027-01-05', 'x');

        $plan = ArchivePlanner::plan(CarbonImmutable::parse('2027-01-05'), $api, [], [], []);

        $this->assertCount(2557, $plan->copy);
        $this->assertCount(2192, $plan->remove);
        $this->assertSame([2020, 2021, 2022, 2023, 2024, 2025, 2026], $plan->zipYears);
        $this->assertSame([2020], $plan->pagesRemoveYears);
        $this->assertSame(self::path('2026-12-31'), $plan->copy[2556]);
        $this->assertSame(self::path('2025-12-31'), $plan->remove[2191]);
    }

    /**
     * @return void
     */
    #[Test]
    public function archivePagesStartIsJanuaryFirstSixYearsBefore(): void
    {
        $cases = [
            '2027-06-15' => '2021-01-01',
            '2026-12-31' => '2020-01-01',
            '2027-01-01' => '2021-01-01',
        ];

        foreach ($cases as $today => $expected) {
            $this->assertSame(
                $expected,
                ArchivePlanner::archivePagesStart(CarbonImmutable::parse($today))->toDateString(),
                "today={$today}",
            );
        }
    }

    /**
     * 7 年より古い年は、zip が揃っていればアーカイブの Pages から外す対象になる
     *
     * @return void
     */
    #[Test]
    public function planRemovesYearsOlderThanSevenFromArchivePages(): void
    {
        $days = self::days('2020-01-01', '2021-12-31');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-06-15'),
            $days,
            $days,
            self::trees(2020, 2021, 't'),
            self::trees(2020, 2021, 't'),
        );

        $this->assertSame([2020], $plan->pagesRemoveYears);
        $this->assertSame([], $plan->zipYears);
    }

    /**
     * Pages から外した年で、アーカイブにも zip にもない年は、zip を作れないので失敗の印として返す
     *
     * @return void
     */
    #[Test]
    public function planListsRemovedYearsWithoutZip(): void
    {
        $archive = self::days('2022-01-01', '2027-12-31');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2028-02-01'),
            [],
            $archive,
            [2020 => ''] + self::trees(2022, 2027, 't'),
            self::trees(2022, 2027, 't'),
        );

        $this->assertSame([2020, 2021], $plan->missingZipYears);
        $this->assertSame([], $plan->zipYears);
        $this->assertSame([], $plan->pagesRemoveYears);
    }

    /**
     * Pages から外した年（ファイルがない年）は、Release の記録と違っても作り直さない
     *
     * @return void
     */
    #[Test]
    public function planDoesNotRezipYearsRemovedFromArchivePages(): void
    {
        $archive = self::days('2021-01-01', '2021-12-31');

        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-06-15'),
            [],
            $archive,
            [2020 => 'old', 2021 => 't'],
            [2021 => 't'],
        );

        $this->assertSame([], $plan->zipYears);
        $this->assertSame([], $plan->missingZipYears);
    }

    /**
     * 日がそろっていない年は、zip にすると欠けたまま残ってしまうので作らない
     *
     * @return void
     */
    #[Test]
    public function planRefusesToZipIncompleteYear(): void
    {
        $plan = ArchivePlanner::plan(
            CarbonImmutable::parse('2027-06-15'),
            [self::path('2020-01-05') => 'x'],
            self::days('2021-01-01', '2026-12-31'),
            self::trees(2020, 2026, 't'),
            self::trees(2021, 2026, 't'),
        );

        $this->assertSame([self::path('2020-01-05')], $plan->copy);
        $this->assertSame([], $plan->zipYears);
        $this->assertSame([2020], $plan->incompleteYears);
    }

    /**
     * うるう年は 366 日そろって初めて zip にする
     *
     * @return void
     */
    #[Test]
    public function planZipsLeapYearOnlyWithAll366Days(): void
    {
        $today = CarbonImmutable::parse('2026-12-01');
        $full = self::days('2024-01-01', '2024-12-31');
        $short = $full;
        unset($short[self::path('2024-02-29')]);

        $incomplete = ArchivePlanner::plan($today, [], $short, [2024 => 'old'], [2024 => 'new']);
        $this->assertSame([2024], $incomplete->incompleteYears);
        $this->assertSame([], $incomplete->zipYears);

        $complete = ArchivePlanner::plan($today, [], $full, [2024 => 'old'], [2024 => 'new']);
        $this->assertSame([2024], $complete->zipYears);
        $this->assertSame([], $complete->incompleteYears);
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
        $tree = self::days('2024-01-01', '2024-12-31');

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
        $tree = self::days('2024-01-01', '2024-12-31');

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
        $archiveBefore = [self::path('2026-05-10') => 'old'] + self::days('2026-01-01', '2026-12-31');
        $archiveAfter = [self::path('2026-05-10') => 'new'] + $archiveBefore;
        $today = CarbonImmutable::parse('2027-03-01');

        $first = ArchivePlanner::plan($today, $api, $archiveBefore, [2026 => 'tree-old'], [2026 => 'tree-old']);
        $this->assertSame([2026], $first->zipYears);

        // コピーと push は済んだが、Release は前のまま（記録された tree も古いまま）
        $second = ArchivePlanner::plan($today, $api, $archiveAfter, [2026 => 'tree-old'], [2026 => 'tree-new']);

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
     * @return void
     */
    #[Test]
    public function parseReleasesReadsYearTreePairs(): void
    {
        $this->assertSame([2020 => 'abc', 2021 => ''], ArchivePlanner::parseReleases('2020:abc,2021:'));
        $this->assertSame([], ArchivePlanner::parseReleases(''));
    }

    /**
     * @return void
     */
    #[Test]
    public function parseReleasesRejectsMalformedItems(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ArchivePlanner::parseReleases('2020');
    }

    /**
     * 記録した tree がない・空・アーカイブの今の tree と違う年は、zip を確かめられない
     *
     * @return void
     */
    #[Test]
    public function unverifiedZipYearsListsMissingOrStaleZips(): void
    {
        $this->assertSame(
            [2021, 2022, 2023],
            ArchivePlanner::unverifiedZipYears(
                [2020, 2021, 2022, 2023],
                [2020 => 'a', 2021 => '', 2023 => 'old'],
                [2020 => 'a', 2021 => 'b', 2022 => 'c', 2023 => 'new'],
            ),
        );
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
    private static function days(string $from, string $to, string $sha = 'x'): array
    {
        $tree = [];

        for ($date = CarbonImmutable::parse($from); $date->lte(CarbonImmutable::parse($to)); $date = $date->addDay()) {
            $tree[self::path($date->toDateString())] = $sha;
        }

        return $tree;
    }
}
