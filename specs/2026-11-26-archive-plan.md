# 過去データのアーカイブ Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 本 API（api の Pages）に当年＋前年だけを残し、アーカイブ（`boatraceopenapi/api-archive`）の Pages に直近 7 年、Releases の zip に全期間を置く仕組みを作る。2026-01-01〜08-07 の旧形式のファイルを取り直したうえで切り替える。

**Architecture:** 何をコピーし、何を zip にし、どこから何を消すかは、PHP の純粋関数（`ArchivePlanner`）が決める（テスト付き）。材料は、2 つのリポジトリの `git ls-tree` と、Release に記録した tree。git・gh・curl の操作は、`bin/archive.sh` が次の順に行う：コピー → Release → 本 API からの削除 → アーカイブの Pages からの削除 → zip の見張り。`.github/workflows/archive.yml` が毎日 1 回起動する。リポジトリ変数 `ARCHIVE_ENABLED` が `true` になるまでは、定期実行では何もしない。旧形式の取り直しは `bin/backfill.sh` の `REFETCH=1` で行い、`RefetchGuard` が前の版より値が減っていないことを確かめる。

**Tech Stack:** PHP 8.5、PHPUnit 13（`#[Test]` 属性）、Psalm（errorLevel 1）、Carbon 3、POSIX sh、GitHub Actions、gh CLI、ZipArchive

**Spec:** `specs/2026-11-26-archive-design.md`（2026年12月01日改訂、コミット 9b44b0c63）

## Global Constraints

- 範囲は、JST の今日の年 Y で決める。
  - 本 API：Y−1 年の 1 月 1 日〜今日。`retentionStart(today)` = 前年の 1 月 1 日（2027-01-15 → 2026-01-01、2026-12-31 → 2025-01-01）。
  - アーカイブの Pages：Y−6 年の 1 月 1 日〜先月末。`archivePagesStart(today)` = 6 年前の 1 月 1 日（2027-06-15 → 2021-01-01）。Y−7 年以前は zip だけ。
  - zip：2020 年〜Y−1 年（データの最初の年は 2020）。
- 1 回の run の順番：コピー → アーカイブへの push → Release → 本 API から消す前の確認 → 本 API からの削除と push → アーカイブの Pages から外す前の確認 → アーカイブからの削除と push → zip の見張り。
- コピーは今までどおり（当月より前の日で、アーカイブにないか中身が違うもの）。本 API に Y−7 年以前の日が残っていれば、それもコピーする。その年は同じ回で zip にしてから、Pages から外す。
- zip を作る（作り直す）年：Y より前で、アーカイブ（コピーの後）にファイルがあり、次のどれかに当てはまる年。
  - 記録した tree がない。
  - 記録した tree が、アーカイブの今の tree と違う。
  - その年のファイルをコピーした。
- zip を作るのは、その年の日数（365 か 366）だけファイルがそろっているときだけ。欠けていれば、何も変えずに失敗で終わり、年を出す。アーカイブにファイルがない年（Pages から外した年）の zip は、作り直さない。
- アーカイブの Pages から外す前に、年ごとに次の 3 つを確かめる。1 つでも満たさない年があれば、何も外さずに失敗で終わる。
  - Release `v1-YYYY` に `v1-YYYY.zip` がある。
  - 記録した tree が、アーカイブの今の `docs/v1/YYYY` の tree と同じ。
  - `https://github.com/boatraceopenapi/api-archive/releases/download/v1-YYYY/v1-YYYY.zip` が、リダイレクトを追った先で 200 か 206 を返す。確かめ方は `Range: bytes=0-0` の GET（HEAD は使わない）。
- 毎回、2020 年〜Y−7 年のうちアーカイブにファイルがない年について、zip と記録した tree がそろっているかを確かめる。欠けていれば、ほかの作業を終えてから失敗で終わる。
- アーカイブの Pages から外したあと、Pages のビルドは待たない。
- データのコミットは、どれも `git -c commit.gpgsign=false` で作る（同期のボットと同じく署名しない）。メッセージは次のとおり。
  - アーカイブへのコピー：`chore: archive JSON files for YYYY-MM`（月ごと）
  - 本 API からの削除：`chore: remove archived JSON files for YYYY-MM`（月ごと）
  - アーカイブからの削除：`chore: remove zipped JSON files for YYYY`（年ごと）
  - 旧形式の取り直し：`chore: refetch JSON files for YYYY-MM`（月ごと）
- 開発のコミット（コードと文書）は、ユーザーの git の設定どおりに署名する。Co-Authored-By などのトレーラーは付けない。
- Release のタグは、最初に作ったときの gh-pages の commit に付けたまま、付け替えない（いまの実装のまま）。
- 旧形式の取り直しは、2026-01-01〜2026-08-07 の 219 日。
  - 旧形式かどうかは、ファイルに `"propeller"` キーがあるかで判断する。
  - 取り直した後に、前の版より値が減っていたら、元に戻して止まる。
- 文書には、年が変わると古くなる記述（対応期間の日付、例の日付）を書かない。文言はユーザーの承認を得てから入れ、6 リポジトリ共通の表記ルール（「本 API」、全角括弧、英数字と和文の間は半角スペース、など）に従う。
- 日付は必ず JST（`Asia/Tokyo`）で決める。ランナーの `date` は UTC なので、日付の計算に使わない。
- Claude はシークレットを扱わない。リポジトリの作成、App の権限、Pages の設定、リポジトリ変数は、ユーザーが行う。push は、ユーザーの OK を取ってから行う。

## Review Focus

1. **Release の zip の URL の確かめ方**
   - GitHub は zip のダウンロードを別のホストへリダイレクトし、その先は HEAD を受け付けないことがある。
   - `check_zip_urls` は、Range 付きの GET でリダイレクトを追い、200 か 206 を成功とすること。
   - → Task 8 の R5 で、実在する公開 Release の asset に同じ curl を送って確かめる。
2. **年明けの最初の回は、1 回で全部をやる**
   - 12 月分のコピー、前年の zip、前々年の本 API からの削除、7 年前のアーカイブからの削除が、この順に 1 回の run に入る。
   - → Task 8 の R1 で、両方のリポジトリの最後の状態と zip の件数を確かめる。2 回目は何もしないことも、R2 で確かめる。
3. **Pages から外した年の日が、1 日だけアーカイブに入る**
   - 例：本 API に誤って取り直した日が、コピーされる。
   - その年の zip を作り直して中身を減らすのではなく、何も変えずに止まること。
   - → Task 6 の `planRefusesToZipIncompleteYear` と、Task 8 の R4。
4. **Pages から外した年の zip が、後で消える**
   - ほかの作業は進め、最後に年を出して失敗すること。
   - → Task 6 の `planListsRemovedYearsWithoutZip` と、Task 8 の R3。
5. **取り直しで、直前情報や結果を空で上書きする**（403 などで、一部の取得だけが失敗したとき）
   - 元に戻して止まること。
   - → Task 9 の `RefetchGuardTest` と、Task 11 の 1 日だけの試し。

## 実装済みのタスク

11/28 に、12 か月の設計で実装した。feat/archive の次のコミットに入っている。手順の詳細は、この手順書の前の版（コミット b60d2561e）にある。

| Task | コミット | 中身 |
|---|---|---|
| 1 | 55552a900 | `Synchronizer::setDocsDirectory()`。`resolvePath()` を public にした。`bin/sync-range.php` の `DOCS_DIR` |
| 2 | bce475bd6 | `ArchivePlanner`（`parseTree`・`retentionStart`・`plan`・`unverifiedRemovals`）と `ArchivePlan` |
| 3 | fa07ab84c | `ArchiveZipper::create(string $versionDirectory, int $year, string $zipPath): int` |
| 4 | f2b6c7052 | `bin/archive.sh`・`bin/archive-plan.php`・`bin/archive-verify.php`・`bin/archive-zip.php` |
| 5 | 6a2b81ad2 | `.github/workflows/archive.yml`。keepalive.yml に 1 行 |
| — | 6c4820ddb | 最終レビューの修正（Release の本文に tree を記録、`parseYearTrees()`、gh-pages からの起動だけ受け付ける、など） |

これからのタスクが使う、いまの形：
- `ArchivePlanner::plan(CarbonImmutable $today, array $apiTree, array $archiveTree, array $releaseTrees, array $archiveYearTrees): ArchivePlan`
  - `$releaseTrees`：`array<int, string>`。Release がある年 => 記録した tree（zip がない、または記録がなければ `''`）
  - `$archiveYearTrees`：`array<int, string>`。`parseYearTrees()` の結果
- `bin/archive.sh` の環境変数は、ファイルの先頭のコメントのとおり（`ARCHIVE_DIR`・`API_DIR`・`DRY_RUN`・`PUSH`・`TODAY`・`RELEASES`・`PAGES_WAIT_SECONDS`・`HTTP_RETRY_SECONDS`・`WORK_DIR`・`PHP` など）。
- 作業場所は worktree `.claude/worktrees/feat-archive`。docs/v1 の年のフォルダを除いた sparse checkout で、`composer install` は済んでいる。
- テストは `vendor/bin/phpunit`、型の検査は `vendor/bin/psalm --no-progress`。12/01 の時点で、テストは 48 件 PASS、Psalm のエラーは 0。

---

### Task 6: ArchivePlanner を新しい範囲にする

**Files:**
- Modify: `src/ArchivePlanner.php`
- Modify: `src/ArchivePlan.php`
- Modify: `bin/sync-range.php`（19 行目のコメントだけ）
- Test: `tests/ArchivePlannerTest.php`

**Interfaces:**
- Produces:
  - `ArchivePlan::__construct(array $copy, array $zipYears, array $remove, array $pagesRemoveYears, array $missingZipYears, array $incompleteYears)`
    - どれも昇順。パスは `list<non-empty-string>`、年は `list<int>`。
    - `$pagesRemoveYears`：アーカイブ（コピーの後）にファイルがある、Y−7 年以前の年
    - `$missingZipYears`：2020〜Y−7 年のうち、アーカイブ（コピーの後）にファイルがなく、`$releaseTrees[$year] ?? ''` が `''` の年
    - `$incompleteYears`：zip を作るべきなのに、日がそろっていない年（`$zipYears` には入れない）
  - `ArchivePlan::isEmpty()`：`$copy`・`$zipYears`・`$remove`・`$pagesRemoveYears` がすべて空なら true。残りの 2 つは失敗の印で、作業ではない。
  - `ArchivePlanner::retentionStart(CarbonImmutable $today): CarbonImmutable`：前年の 1 月 1 日
  - `ArchivePlanner::archivePagesStart(CarbonImmutable $today): CarbonImmutable`：6 年前の 1 月 1 日
  - `plan()` の引数は変えない。

- [ ] **Step 1: テストを直し、足す**

zip の年の判定に「全日そろっている」が入るので、zip を期待している次の 5 つは、`self::days()` でその年を丸ごと入れる形に直す。
- `planZipsFinishedYearsWithoutRelease`
  - 両方の tree を `days('2024-01-01', '2026-12-01')` にする。
  - 期待は `[2025]` のまま。
- `planRezipsReleasedYearWhenItsFileIsCopied`
  - アーカイブを `days('2025-01-01', '2025-12-31')` にし、2025-06-01 だけ `'old'` にする。本 API は `[2025-06-01 => 'new']`。
- `planRezipsYearWhenReleaseTreeDiffersFromArchive`
  - アーカイブを `days('2024-01-01', '2024-12-31')` にする。
- `planRezipsYearWhoseReleaseHasNoRecordedTree`
  - 両方を `days('2024-01-01', '2024-12-31')` にする。
- `planRezipsAfterAFailedReleaseUpload`
  - アーカイブを `days('2026-01-01', '2026-12-31')` にし、2026-05-10 を `'old'`（2 回目は `'new'`）にする。

範囲が変わるので、次のテストを直す。
- `retentionStartIsFirstDayTwelveMonthsBeforeCurrentMonth` は、名前を `retentionStartIsJanuaryFirstOfPreviousYear` に変える。期待は次の 4 つ。
  - 2027-01-15 → 2026-01-01
  - 2026-12-31 → 2025-01-01
  - 2026-03-01 → 2025-01-01
  - 2027-01-01 → 2026-01-01
- `planIsEmptyWhenEverythingIsUpToDate`
  - 本 API は `days('2025-01-01', '2026-12-15')` にする。アーカイブとほかの引数は今のまま。
  - `isEmpty()` が true。`missingZipYears` と `incompleteYears` は空。
- `planCatchesUpAfterMissedMonths`
  - today は 2027-03-10。本 API は `days('2025-01-01', '2027-03-10')`、アーカイブは `days('2020-01-01', '2026-12-31')`。
  - releaseTrees は `trees(2020, 2025, 't')`、archiveYearTrees は `trees(2020, 2025, 't') + [2026 => 'u']`。
  - 期待：
    - copy は `days('2027-01-01', '2027-02-28')`
    - remove は `days('2025-01-01', '2025-12-31')`
    - zipYears は `[2026]`
    - pagesRemoveYears は `[2020]`
- `planRemovesWithoutCopyWhenArchiveIsAlreadyUpToDate`
  - today は 2027-01-02。本 API は `days('2025-01-01', '2027-01-02')`、アーカイブは `days('2021-01-01', '2026-12-31')`。
  - releaseTrees は `trees(2020, 2026, 't')`、archiveYearTrees は `trees(2021, 2026, 't')`。
  - 期待：
    - copy は空
    - remove は `days('2025-01-01', '2025-12-31')`
    - zipYears・pagesRemoveYears・missingZipYears は空
- `planForInitialCutoverInDecember`
  - today は 2026-12-05、本 API は `days('2020-01-01', '2026-12-05')`。アーカイブと Release はない。
  - 期待：
    - copy は 2,526 件（先頭 2020-01-01、末尾 2026-11-30）
    - remove は 1,827 件（末尾 2024-12-31）
    - zipYears は `[2020, …, 2025]`
    - pagesRemoveYears と missingZipYears は空

次のテストを足す。
- `archivePagesStartIsJanuaryFirstSixYearsBefore`
  - 2027-06-15 → 2021-01-01
  - 2026-12-31 → 2020-01-01
  - 2027-01-01 → 2021-01-01
- `planForInitialCutoverInJanuary`
  - today は 2027-01-05、本 API は `days('2020-01-01', '2027-01-05')`。アーカイブと Release はない。
  - 期待：
    - copy は 2,557 件（末尾 2026-12-31）
    - remove は 2,192 件（末尾 2025-12-31）
    - zipYears は `[2020, …, 2026]`
    - pagesRemoveYears は `[2020]`
- `planRemovesYearsOlderThanSevenFromArchivePages`
  - today は 2027-06-15。本 API とアーカイブは `days('2020-01-01', '2021-12-31')`。
  - releaseTrees と archiveYearTrees は `trees(2020, 2021, 't')`。
  - 期待：pagesRemoveYears は `[2020]`、zipYears は空。
- `planListsRemovedYearsWithoutZip`（Review Focus 4）
  - today は 2028-02-01。本 API は空、アーカイブは `days('2022-01-01', '2027-12-31')`。
  - releaseTrees は `[2020 => ''] + trees(2022, 2027, 't')`（2021 はない）、archiveYearTrees は `trees(2022, 2027, 't')`。
  - 期待：missingZipYears は `[2020, 2021]`、zipYears と pagesRemoveYears は空。
- `planDoesNotRezipYearsRemovedFromArchivePages`
  - today は 2027-06-15。アーカイブは `days('2021-01-01', '2021-12-31')`。
  - releaseTrees は `[2020 => 'old', 2021 => 't']`、archiveYearTrees は `[2021 => 't']`。
  - 期待：zipYears と missingZipYears は空。
- `planRefusesToZipIncompleteYear`（Review Focus 3）
  - today は 2027-06-15。本 API は `[2020-01-05 => 'x']`、アーカイブは `days('2021-01-01', '2026-12-31')`。
  - releaseTrees は `trees(2020, 2026, 't')`、archiveYearTrees は `trees(2021, 2026, 't')`。
  - 期待：copy は `[2020-01-05]`、zipYears は空、incompleteYears は `[2020]`。
- `planZipsLeapYearOnlyWithAll366Days`
  - today は 2026-12-01。releaseTrees は `[2024 => 'old']`、archiveYearTrees は `[2024 => 'new']`。
  - アーカイブが `days('2024-01-01', '2024-12-31')` から 2024-02-29 を抜いたものなら、incompleteYears は `[2024]`、zipYears は空。
  - 2024-02-29 を戻すと、zipYears は `[2024]`、incompleteYears は空。

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/ArchivePlannerTest.php`
Expected: FAIL（`archivePagesStart` がない、範囲の期待が違う、など）

- [ ] **Step 3: `src/ArchivePlan.php` と `src/ArchivePlanner.php` を実装する**
  - 定数：`RETENTION_MONTHS` を消し、`RETENTION_YEARS = 1`・`ARCHIVE_PAGES_YEARS = 6`・`FIRST_YEAR = 2020` を private で置く。
  - 年ごとのファイル数は、アーカイブの tree とコピーするパスの和集合で数える。その年の日数とは、`CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'Asia/Tokyo')->daysInYear` で比べる。
  - クラスの PHPDoc の箇条書き（本 API に残す範囲、アーカイブの範囲、zip）を、新しい範囲に書き直す。

- [ ] **Step 4: `bin/sync-range.php` の 19 行目のコメントを直す**

新しい文：「本 API の範囲（前年の 1 月 1 日以降）より古い日を取り直すとき、アーカイブ（api-archive）の docs を指すためのもの。Pages から外した年（zip だけの年）は、その年をまるごとアーカイブの git 履歴から戻してから直す。」

- [ ] **Step 5: テストと Psalm を通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 6: コミット**

```bash
git add src/ArchivePlan.php src/ArchivePlanner.php bin/sync-range.php tests/ArchivePlannerTest.php
git commit -m "feat: keep two years in the API and seven on the archive Pages"
```

---

### Task 7: zip の確かめと、CLI の出力

**Files:**
- Modify: `src/ArchivePlanner.php`
- Modify: `bin/archive-plan.php`
- Create: `bin/archive-verify-zips.php`
- Test: `tests/ArchivePlannerTest.php`

**Interfaces:**
- Consumes: Task 6 の `ArchivePlan` の 6 つのフィールドと、`archivePagesStart()`
- Produces:
  - `ArchivePlanner::parseReleases(string $list): array<int, string>`
    - 入力は `YYYY:TREE` のカンマ区切り。空文字なら空の配列を返す。
    - 形が違う項目があれば、`InvalidArgumentException` を投げる。
  - `ArchivePlanner::unverifiedZipYears(array $years, array $releaseTrees, array $archiveYearTrees): list<int>`
    - 記録した tree がない・空・アーカイブの今の tree と違う年を返す。アーカイブにその年の tree がない年も含める。
  - `bin/archive-plan.php` の変更
    - 出力のファイルに、`pages-remove-years.txt` と `missing-zip-years.txt` を足す（1 行 1 年、なければ空のファイル）。
    - 標準出力は、`today=%s retention_start=%s archive_pages_start=%s copy=%d zip_years=%s remove=%d pages_remove_years=%s missing_zip_years=%s` の 1 行にする（年はカンマ区切り）。
    - `incompleteYears` があれば、ファイルを 1 つも書かずに失敗する。標準エラーに `zip にする年に、欠けている日があります: 2020。その年の全日をアーカイブにそろえてから流してください。` を出し、exit 1。
    - `--releases` の読み取りは `parseReleases()` を使う。`InvalidArgumentException` のときは、今と同じメッセージで失敗する。
  - `php bin/archive-verify-zips.php --releases=LIST --archive-tree=FILE --years=FILE`
    - `--archive-tree` は、`git ls-tree -r -t HEAD -- docs/v1` の出力。
    - そろっていれば、`verified_zips=N` を出して exit 0。
    - そろっていなければ、標準エラーに `zip を確かめられない年があります: 2020 2021` を出して exit 1。
    - 形は `bin/archive-verify.php` に合わせる。

- [ ] **Step 1: 失敗するテストを書く**
  - `parseReleasesReadsYearTreePairs`
    - `parseReleases('2020:abc,2021:')` が `[2020 => 'abc', 2021 => '']`
    - `parseReleases('')` が `[]`
  - `parseReleasesRejectsMalformedItems`：`parseReleases('2020')` が `InvalidArgumentException` を投げる。
  - `unverifiedZipYearsListsMissingOrStaleZips`
    - years は `[2020, 2021, 2022, 2023]`。
    - releaseTrees は `[2020 => 'a', 2021 => '', 2023 => 'old']`。
    - archiveYearTrees は `[2020 => 'a', 2021 => 'b', 2022 => 'c', 2023 => 'new']`。
    - 期待は `[2021, 2022, 2023]`。

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit --filter 'parseReleases|unverifiedZipYears'`
Expected: FAIL（メソッドがない）

- [ ] **Step 3: `ArchivePlanner` に 2 つのメソッドを実装し、`bin/archive-plan.php` を直し、`bin/archive-verify-zips.php` を作る**

- [ ] **Step 4: テストと Psalm を通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 5: CLI を手で確かめる**（`$S` は scratchpad の新しいディレクトリ）

```bash
php -r 'for ($d = new DateTime("2020-01-01"); $d <= new DateTime("2027-01-05"); $d->modify("+1 day")) printf("100644 blob %s\tdocs/v1/%s/%s.json\n", sha1($d->format("Ymd")), $d->format("Y"), $d->format("Ymd"));' > "$S/api.tree"
: > "$S/archive.tree"
php bin/archive-plan.php --api-tree="$S/api.tree" --archive-tree="$S/archive.tree" --releases= --out="$S/plan" --today=2027-01-05
grep -v 'docs/v1/2020/20200105.json' "$S/api.tree" > "$S/api-missing.tree"
php bin/archive-plan.php --api-tree="$S/api-missing.tree" --archive-tree="$S/archive.tree" --releases= --out="$S/plan-missing" --today=2027-01-05; echo "exit=$?"
```

Expected：
- 1 回目の出力は `today=2027-01-05 retention_start=2026-01-01 archive_pages_start=2021-01-01 copy=2557 zip_years=2020,2021,2022,2023,2024,2025,2026 remove=2192 pages_remove_years=2020 missing_zip_years=`。`$S/plan/pages-remove-years.txt` は `2020` の 1 行。
- 2 回目は、上の欠けた日のメッセージ（年は 2020）と `exit=1`。`$S/plan-missing` にはファイルがない。

- [ ] **Step 6: コミット**

```bash
git add src/ArchivePlanner.php bin/archive-plan.php bin/archive-verify-zips.php tests/ArchivePlannerTest.php
git commit -m "feat: verify zips before removing years from the archive Pages"
```

---

### Task 8: archive.sh の手順 7〜9 と、リハーサル

**Files:**
- Modify: `bin/archive.sh`
- Modify: `.github/workflows/archive.yml`（3〜4 行目のコメントだけ）

**Interfaces:**
- Consumes: Task 7 の `bin/archive-plan.php` の出力（ファイルと標準出力）と、`bin/archive-verify-zips.php`
- Produces: 環境変数 `RELEASE_DOWNLOAD_URL`（既定は `https://github.com/$ARCHIVE_REPO/releases/download`）

**archive.sh の変更**（書き方は今のファイルに合わせる。`set -eu` は使わず、`|| exit 1` で止める）
1. **先頭のコメント**：何をするかを、新しい範囲で書き直す。`RELEASE_DOWNLOAD_URL` を足す。次の 1 行も足す：「zip だけの年を直すときは、Pages から外した commit（`chore: remove zipped JSON files for YYYY`）の 1 つ前から、その年をまるごと戻してから直す」。
2. **`fetch_releases`**：今の `gh api …/releases` の取り出しを、この関数にまとめる。計画には今までどおり使う。
3. **zip の欠けの印**：計画の後、`missing-zip-years.txt` が空でなければ、`missing_zips=1` にしておく。
4. **「Nothing to do.」の条件**：`pages-remove-years.txt` が空であることも条件に足す。やることがなく、`missing_zips=1` なら、手順 8 のメッセージを出して exit 1。
5. **DRY_RUN の出力**：`  pages remove: …` と `  missing zips: …` も出す。`missing_zips=1` なら exit 1、それ以外は exit 0。
6. **Release の手順**：zip を 1 つ作るたびに、`echo "$year:$tree" >> "$WORK_DIR/zipped.txt"` で記録する。
7. **アーカイブの Pages から外す**（本 API からの削除の後、`pages-remove-years.txt` が空でないときだけ）
   - アーカイブの tree を取り直す：`git -C "$ARCHIVE_DIR" ls-tree -r -t HEAD -- docs/v1`
   - `bin/archive-verify-zips.php` で確かめる。`--releases` に渡すのは `releases_now` の結果。
     - `releases_now`：`RELEASES` が設定されていれば（リハーサル）、それと `zipped.txt` を合わせたもの（同じ年は `zipped.txt` を優先）。設定されていなければ `fetch_releases`。
   - `PUSH=1` なら、`check_zip_urls` で URL を確かめる。
     - 年ごとに `curl -sS -L -r 0-0 -o /dev/null --max-time 60 -w '%{http_code}' "$RELEASE_DOWNLOAD_URL/v1-$year/v1-$year.zip"` を送り、200 か 206 なら成功とする。
     - 失敗した年は、60 秒おきに `HTTP_RETRY_SECONDS` までやり直す。
   - 確かめられなければ、`Pages removal stopped: …` を出して exit 1（何も外さない）。
   - 年ごとに `git -C "$ARCHIVE_DIR" rm -r -q -- "docs/v1/$year"` → `commit "$ARCHIVE_DIR" "chore: remove zipped JSON files for $year"` する。
   - `PUSH=1` なら、`push_with_retry "$ARCHIVE_DIR"` する。
8. **最後に zip の欠けを知らせる**：`missing_zips=1` なら、次の 2 行を出して exit 1。
   - `Zips are missing for years already removed from the archive Pages: <年>`
   - `Restore the year from the archive's git history (the parent of "chore: remove zipped JSON files for YYYY") to rebuild its zip.`
9. **archive.yml の 3〜4 行目のコメント**：「前年の 1 月 1 日より前の日を本 API から消し、7 年より前の年をアーカイブの Pages から外す（bin/archive.sh）」にする。

- [ ] **Step 1: 上の変更を入れ、構文を確かめる**

Run: `sh -n bin/archive.sh && echo ok`
Expected: `ok`

- [ ] **Step 2: リハーサル用の小さなリポジトリを作る**（`$S` は scratchpad の新しいディレクトリ。GitHub には何も送らない）

```bash
git init -q -b gh-pages "$S/api-mini" && git init -q -b gh-pages "$S/archive-mini"
php -r '$s = $argv[1]; for ($d = new DateTime("2020-01-01"); $d <= new DateTime("2027-01-05"); $d->modify("+1 day")) { $p = "$s/api-mini/docs/v1/" . $d->format("Y"); is_dir($p) || mkdir($p, 0777, true); file_put_contents("$p/" . $d->format("Ymd") . ".json", json_encode(["date" => $d->format("Y-m-d")])); }' "$S"
git -C "$S/api-mini" add docs && git -C "$S/api-mini" -c commit.gpgsign=false commit -q -m init
mkdir -p "$S/archive-mini/docs" && touch "$S/archive-mini/docs/.nojekyll"
git -C "$S/archive-mini" add docs && git -C "$S/archive-mini" -c commit.gpgsign=false commit -q -m init
python3 -m http.server 8765 --bind 127.0.0.1 --directory "$S/archive-mini/docs"   # 別のプロセスで動かしたままにする
```

以下では、共通の環境変数を `R="API_DIR=$S/api-mini ARCHIVE_DIR=$S/archive-mini PUSH=0 ARCHIVE_PAGES_URL=http://127.0.0.1:8765"` とする。

- [ ] **Step 3: R1 — 空のアーカイブから、年明けの回を通す**（Review Focus 2）

Run: `env $R RELEASES= TODAY=2027-01-05 WORK_DIR="$S/w1" bin/archive.sh; echo "exit=$?"`

Expected：
- 計画の行は、Task 7 の Step 5 の 1 回目と同じ。最後に `exit=0`。
- アーカイブ
  - 最新のコミットが `chore: remove zipped JSON files for 2020`。
  - `git -C "$S/archive-mini" ls-files 'docs/v1/*/*.json' | wc -l` が 2191（2021〜2026 年）で、2020 年のファイルはない。
- zip：`unzip -l "$S/w1/v1-2020.zip" | tail -1` が 366 files、`v1-2026.zip` が 365 files。
- 本 API
  - 残ったいちばん古いファイルが `docs/v1/2026/20260101.json`。
  - `chore: remove archived JSON files for …` のコミットが 72 件（2020-01〜2025-12）。

- [ ] **Step 4: R2 — 2 回目は何もしない**

Run: `env $R RELEASES="$(paste -sd, "$S/w1/zipped.txt")" TODAY=2027-01-05 WORK_DIR="$S/w2" bin/archive.sh; echo "exit=$?"`

Expected: `Nothing to do.` と `exit=0`。どちらのリポジトリにも、新しいコミットはない。

- [ ] **Step 5: R3 — 外した年の zip が消えている**（Review Focus 4）

Run: `env $R RELEASES="$(sed 's/^2020:.*/2020:/' "$S/w1/zipped.txt" | paste -sd,)" TODAY=2027-01-06 WORK_DIR="$S/w3" bin/archive.sh; echo "exit=$?"`

Expected: `Zips are missing … 2020` の 2 行と `exit=1`。新しいコミットはない。

- [ ] **Step 6: R4 — 外した年の日が 1 日だけ戻ってくる**（Review Focus 3）

```bash
git -C "$S/api-mini" checkout -q "$(git -C "$S/api-mini" rev-list --max-parents=0 HEAD)" -- docs/v1/2020/20200105.json
git -C "$S/api-mini" -c commit.gpgsign=false commit -q -m "stray day"
env $R RELEASES="$(paste -sd, "$S/w1/zipped.txt")" TODAY=2027-01-05 WORK_DIR="$S/w4" bin/archive.sh; echo "exit=$?"
```

Expected：
- 欠けた日のメッセージ（年は 2020）と `exit=1`。
- アーカイブには、新しいコミットがない。

- [ ] **Step 7: R5 — Release の asset に、check_zip_urls と同じ curl を送る**（Review Focus 1）

Run: `curl -sS -L -r 0-0 -o /dev/null --max-time 60 -w '%{http_code}\n' https://github.com/composer/composer/releases/download/2.8.4/composer.phar`

Expected: `206` か `200`

- [ ] **Step 8: 後片付け**

HTTP サーバーを止め、`$S` を消す。

- [ ] **Step 9: テストと Psalm を通し、コミットする**

```bash
vendor/bin/phpunit && vendor/bin/psalm --no-progress
git add bin/archive.sh .github/workflows/archive.yml
git commit -m "feat: remove zipped years from the archive Pages and watch their zips"
```

---

### Task 9: RefetchGuard と、backfill.sh の REFETCH

**Files:**
- Create: `src/RefetchGuard.php`
- Create: `bin/check-refetch.php`
- Modify: `bin/backfill.sh`
- Test: `tests/RefetchGuardTest.php`

**Interfaces:**
- Produces:
  - `RefetchGuard::lostValues(array $old, array $new): list<string>`
    - `$old` の null でない値（文字列・数値・真偽値）が、`$new` の同じ場所で消えたか変わっていれば、1 件につき 1 行を返す。
    - パスはキーを `.` でつなぐ（例：`programs.stadiums.1.races.3.result.racers.2.place_number`）。
    - 行の形は 3 種類。
      - 値：`<パス>: <前> -> <後>`。前と後は `json_encode`。値がなければ `missing`。
      - 配列ごとないとき：`<パス>: missing`
      - 払戻：`<パス>.<賭式>: <組番>=<金額> missing`
    - 数値は、差が 1e-9 までなら同じとみなす（`20` と `20.0`）。
    - `result.payouts` は賭式ごとに比べる。前の版で金額が null でも 0 でもない行について、その「組番と金額」が後の版にあるかを見る。旧形式は、払戻のない組番の金額を 0 で持っていたため。
  - `php bin/check-refetch.php OLD_JSON NEW_JSON`
    - 減っていなければ、`ok` を出して exit 0。
    - 減っていれば、標準エラーに `Lost values (N):` と最初の 20 行を出して exit 1。
    - 読み込みは `Storage::load()` を使う。
  - `bin/backfill.sh` の環境変数 `REFETCH`（既定 0）
    - 1 なら、HEAD にある日でも、作業ツリーのファイルに `"propeller"` がなければ取り直す（旧形式だけを取り直す）。HEAD にない日なら、取得せずに止まる（範囲の指定の間違い）。
    - 取り直したら、`git show "HEAD:$path"` を一時ファイルに出し、`bin/check-refetch.php` で比べる。
    - 減っていたら、`git checkout -q HEAD -- "$path"` で戻し、`REFETCH: $path lost values; restored it from HEAD.` を出して exit 1。
    - コミットメッセージは `chore: refetch JSON files for YYYY-MM`。

- [ ] **Step 1: 失敗するテストを書く**（`tests/RefetchGuardTest.php`）

材料は、1 場・1 レースの小さな配列（`programs.stadiums.1.races.1`）にする。前の版は、結果の 1 号艇の `place_number` が 2、単勝が `[{'combination': '1', 'amount': 120}]`、直前情報の 1 号艇の `exhibition_time` が 6.8。
- `lostValuesIsEmptyWhenNewOnlyAddsKeys`
  - 後の版は、前の版に `propeller: null`・`parts: []`・`remarks: null`・`refunds: []`・払戻の `label: null` を足しただけ。
  - 期待は `[]`。
- `lostValuesReportsValueThatBecameNull`
  - 後の版で `place_number` が null。
  - 期待は `['programs.stadiums.1.races.1.result.racers.1.place_number: 2 -> null']`。
- `lostValuesReportsMissingRace`
  - 前の版にはレース 1 と 2 があり、後の版はレース 1 だけ。
  - 期待は `['programs.stadiums.1.races.2: missing']`。
- `lostValuesAllowsZeroPayoutAmountToBecomeNull`
  - 前の版の複勝が `[{'4', 380}, {'6', 0}]`、後の版が `[{'4', 380}, {'6', null}]`。
  - 期待は `[]`。
- `lostValuesReportsLostPayout`
  - 前の版の 3 連単が `[{'1-2-3', 1230}]`、後の版が `[]`。
  - 期待は `['programs.stadiums.1.races.1.result.payouts.trifecta: 1-2-3=1230 missing']`。
- `lostValuesTreatsIntAndFloatAsEqual`
  - 直前情報の `air_temperature` が、前の版は `20`、後の版は `20.0`。
  - 期待は `[]`。

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/RefetchGuardTest.php`
Expected: FAIL（クラスがない）

- [ ] **Step 3: `src/RefetchGuard.php` と `bin/check-refetch.php` を実装する**

既存のクラスと同じく、PHPDoc に Psalm の型を書く。

- [ ] **Step 4: テストと Psalm を通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 5: check-refetch.php を手で確かめる**

```bash
cp docs/v1/today.json "$S/old.json"
php -r '$d = json_decode(file_get_contents($argv[1]), true); foreach ($d["programs"]["stadiums"] as &$s) { foreach ($s["races"] as &$r) { $r["result"] = new stdClass(); break 2; } } file_put_contents($argv[2], json_encode($d));' "$S/old.json" "$S/new.json"
php bin/check-refetch.php "$S/old.json" "$S/old.json"; echo "exit=$?"
php bin/check-refetch.php "$S/old.json" "$S/new.json"; echo "exit=$?"
```

Expected：
- 1 回目は `ok` と `exit=0`。
- 2 回目は `Lost values (N):` と `result` の下のパスの行が出て、`exit=1`（today.json の最初のレースに結果が入っていれば。入っていなければ、結果の入ったレースを選んで消す）。

- [ ] **Step 6: `bin/backfill.sh` に REFETCH を入れる**
  - 先頭のコメントに、`REFETCH` の説明を足す。HEAD にある日しか取り直さないので、切り替えた後も本 API に向けて使えることも書く。
  - 同じく先頭のコメントの、26 行目の「範囲（直近 12 か月）」を「範囲（前年の 1 月 1 日以降）」に直す。

Run: `sh -n bin/backfill.sh && echo ok`
Expected: `ok`（取得を伴う動きは、Task 11 の 1 日だけの試しで確かめる）

- [ ] **Step 7: コミット**

```bash
git add src/RefetchGuard.php bin/check-refetch.php bin/backfill.sh tests/RefetchGuardTest.php
git commit -m "feat: add REFETCH to backfill.sh to bring old-format files up to date"
```

---

### Task 10: gh-pages への取り込み

`ARCHIVE_ENABLED` が未設定のうちは、定期実行は skipped になる。そのため、取り込んでも何も起きない。Task 11 の取り直しと、Task 13 の DRY_RUN（gh-pages からの起動だけを受け付ける）の前に入れる。

- [ ] **Step 1: 全体のテストと Psalm を通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 2: 取り込みの方法（PR か直接か）と、push してよいかをユーザーに確かめる**

- [ ] **Step 3: 決まった方法で gh-pages に入れる**

Expected：
- push の後の Deploy Pages が成功している。
- 次の 18:00 UTC の後、`gh run list --repo boatraceopenapi/api --workflow archive.yml --limit 1` が skipped になっている。

---

### Task 11: 2026-01-01〜08-07 の取り直し

**Files:** データだけ。`../api-backfill`（ブランチ `backfill`）の `docs/v1/2026/20260101.json`〜`20260807.json`（219 ファイル）。

- [ ] **Step 1: api-backfill を新しくする**

Run: `git -C ../api-backfill pull -q --rebase origin gh-pages && (cd ../api-backfill && composer install -q) && grep -c REFETCH ../api-backfill/bin/backfill.sh`
Expected: 1 以上の数が出る。

- [ ] **Step 2: 1 日だけ試す**（Review Focus 5。日中帯 07:15〜23:15 の外で動かす）

Run: `cd ../api-backfill && REFETCH=1 PUSH=0 bin/backfill.sh 2026-08-07 2026-08-07`

Expected：
- `Completed 2026-08-07 .. 2026-08-07.` が出る。
- コミット `chore: refetch JSON files for 2026-08` が 1 つできる（`git show --stat HEAD` で 1 ファイル）。
- そのファイルに、`"propeller"`・`"refunds"`・`"label"` がある。

- [ ] **Step 3: 全体を流す**（約 2 晩。日中帯は自動で寝る）

Run: `cd ../api-backfill && nohup env REFETCH=1 PUSH=0 bin/backfill.sh 2026-01-01 2026-08-07 > refetch.log 2>&1 &`

Expected：
- `refetch.log` の最後が `Completed 2026-01-01 .. 2026-08-07.`。
- 2026-01〜07 のコミットが 1 つずつと、2026-08 の 2 つ目のコミットができる。

- [ ] **Step 4: 形式を確かめる**

219 ファイルのすべてに `"propeller"`・`"refunds"`・`"label"` があり、`"is_special"` が 1 つもないことを確かめる（`grep -L` と `grep -l` で数える）。

- [ ] **Step 5: himekagetsu の DB と全項目を比べる**

12/01 の精査のスクリプトを使う。scratchpad の `backfill-audit/` にある `export_db.php` と `compare_db.py` で、`2026-01-01 2026-08-07` を書き出して比べる。scratchpad が消えていたら、メモリの `backfill-audit-2026-12` の説明どおりに作り直す。

Expected: 63 項目のどれも差が 0 件

- [ ] **Step 6: ユーザーの OK を取ってから push する**

Run: `git pull -q --rebase origin gh-pages && git push -q origin HEAD:gh-pages`

- [ ] **Step 7: 公開を確かめる**

Expected：
- push の後の Deploy Pages が成功している。
- `curl -sS https://boatraceopenapi.github.io/api/v1/2026/20260315.json | grep -c '"propeller"'` が 1 以上。

---

### Task 12: 文書の下書きと承認

**Files**（切り替え（Task 14）まで push しない）:
- api：ブランチ `docs/archive-range`（Task 10 の後の gh-pages から作る）
  - `README.md`
  - `docs/index.html`
  - `docs/v1/schema.md`
  - `docs/v1/example.md`
  - `docs/llms.txt`
- `../boatraceopenapi.github.io/docs/index.html`（ブランチ `docs/archive-range`）
- `../api-mirror/README.md`（ブランチ `docs/archive-range`）
- api-archive の `README.md` と `docs/llms.txt`：Task 13 でリポジトリができるまで、scratchpad に置く。

**直す場所**（今の記述）
- `README.md`
  - 47 行目：`対応期間: **2026年01月01日以降**`
  - 75 行目：`2026年05月01日のデータ: …`
- `docs/index.html`
  - 596 行目：`<span class="period">2026年01月01日以降</span>`
  - 619〜620 行目：2026年05月01日のサンプル
- `docs/v1/schema.md`
  - 3 行目：`> 📅 対応期間: 2026年01月01日以降`
  - 「フィールドの有無がファイルによって違う」の節：Task 11 の後は全ファイルにキーがそろうので、書き直す。
- `docs/v1/example.md`
  - 6 行目の URL
  - サンプルコードの日付 `20260501`：14・41・214・290・338・395・454 行目
- `docs/llms.txt`：api-archive と zip の取り方を足す。過去分をまとめて取り込むときは、zip を案内する。

**下書きの決まり**
- 対応期間は「前年の 1 月 1 日以降」のように、年を書かずに表す。それより前は、api-archive（直近 7 年）と Releases の zip（全期間）を案内する。
- 例は、年が変わっても 404 にならない形にする。案は次の 2 つで、ユーザーに確かめる。
  - サンプルのリンクは today.json にする。
  - サンプルコードは、前日（JST）の日付を計算する形にして、`YYYY/YYYYMMDD` の URL の形は残す。
- `api-mirror` の README：ミラーも本 API と同じ範囲になる旨。
- api-archive の README・llms.txt に書くこと。
  - Pages は直近 7 年（当年と前 6 年）、全期間は Releases の zip。どちらも年を書かずに表す。
  - URL の形と、zip の取り方。
  - 仕様は、本 API の schema.md・codes.md へリンクする。
  - ライセンスの節は、本 API と同じ文。
- README にワークフローのバッジが並んでいれば、Archive のバッジを足す。

- [ ] **Step 1: 各ブランチに下書きを作る**

- [ ] **Step 2: 差分をユーザーに見せ、文言を決めてもらう**

新しい表記ゆれが出たときは、勝手に寄せない。場所と案を出して聞く。

- [ ] **Step 3: 承認された文言で、各ブランチにコミットする**

署名し、トレーラーは付けない。push はしない。

---

### Task 13: api-archive の用意と DRY_RUN

- [ ] **Step 1: ユーザーに次の作業を頼む**（Claude は行わない、またはユーザーの許可を得て行う）
  1. `boatraceopenapi/api-archive` を public で作り、既定のブランチを gh-pages にする。
  2. 最初のコミットを push する。中身は次の 4 つ。
     - `LICENSE`（本 API と同じ MIT）
     - `README.md`（Task 12 で承認されたもの）
     - `docs/.nojekyll`
     - `docs/llms.txt`（Task 12 で承認されたもの）
  3. App `boatraceopenapi` の権限に、Pages の Read and write を足して、組織で承認する（インストール先は全リポジトリなので、追加はいらない）。
  4. Pages を legacy 方式（gh-pages の `/docs`）にする。

     `gh api -X POST repos/boatraceopenapi/api-archive/pages -f build_type=legacy -f 'source[branch]=gh-pages' -f 'source[path]=/docs'`

- [ ] **Step 2: Pages が公開されたことを確かめる**

Run: `curl -sS -o /dev/null -w '%{http_code}\n' https://boatraceopenapi.github.io/api-archive/llms.txt`
Expected: `200`

- [ ] **Step 3: DRY_RUN で起動する**

Run: `gh workflow run archive.yml --repo boatraceopenapi/api -f dry_run=true` の後、`gh run watch`

Expected：
- run が成功する。
- 12 月中なら、ログに `retention_start=2025-01-01 archive_pages_start=2020-01-01 copy=2526 zip_years=2020,2021,2022,2023,2024,2025 remove=1827 pages_remove_years= missing_zip_years=` が出る。
- api にも api-archive にも、コミットがない。
- 失敗したら、App の権限（contents と Pages）と、トークンの `repositories` を見直す。

---

### Task 14: 切り替え

- [ ] **Step 1: 前提がそろっていることを確かめる**
  - Task 10 の取り込みが済んでいる。
  - Task 13 が済んでいる。
  - Task 12 の文言が承認されている。
  - Task 11 の取り直しが済んでいる（ユーザーが「先に切り替える」と決めた場合は除く）。

- [ ] **Step 2: DRY_RUN でもう一度計画を見る**（Task 13 の Step 3 と同じ）

Expected：
- 12 月中なら、Task 13 と同じ行になる。
- 1 月以降にずれたなら、`retention_start=2026-01-01 archive_pages_start=2021-01-01 copy=2557 zip_years=2020,2021,2022,2023,2024,2025,2026 remove=2192 pages_remove_years=2020 missing_zip_years=` になる。
- 数がずれていたら、ここで止めてユーザーと見直す。

- [ ] **Step 3: ユーザーにリポジトリ変数を設定してもらう**

`gh variable set ARCHIVE_ENABLED --body true --repo boatraceopenapi/api`

- [ ] **Step 4: 本番で起動する**

Run: `gh workflow run archive.yml --repo boatraceopenapi/api -f dry_run=false` の後、`gh run watch`

Expected: run が成功する（Pages のビルドを待つので、30〜60 分かかる見込み）。

- [ ] **Step 5: 結果を確かめる**
  - `gh release list --repo boatraceopenapi/api-archive` に、`v1-2020`〜`v1-2025` がある（1 月以降なら `v1-2026` も）。
  - `curl -sSI https://boatraceopenapi.github.io/api-archive/v1/2021/20210101.json` が 200 を返す。
  - 次の Deploy Pages が成功した後、本 API が次のとおりになる。
    - 12 月中なら、`v1/2024/20241231.json` が 404、`v1/2025/20250101.json` が 200。
    - 1 月以降なら、`v1/2025/20251231.json` が 404、`v1/2026/20260101.json` が 200。
  - サイズ（`git ls-tree -r -l origin/gh-pages -- docs/v1 | awk '{s+=$4} END {print s/2^30}'`。アーカイブも同じ形で測る）
    - 本 API の `docs/v1` が約 1.0 GiB 以下。
    - アーカイブの `docs/v1` が約 3.4 GiB 以下。
  - run の間も、sync-upcoming のコミットが途切れていない（`git log --since`）。

- [ ] **Step 6: Task 12 の文書を公開する**

push の前にユーザーの OK を取る。
- api：`docs/archive-range` を gh-pages に入れる。
- boatraceopenapi.github.io と api-mirror：それぞれの `docs/archive-range` を push する。

- [ ] **Step 7: 翌日の回を確かめる**

定期実行の run が、`Nothing to do.` で終わっている。

- [ ] **Step 8: 数日間、時間を見る**
  - 本 API の Deploy Pages のジョブが、1〜1.5 分に収まっている。
  - アーカイブの Pages のビルドの時間。
  - 結果は、メモリの `pages-deploy-failures-vs-size` に書き足す。

- [ ] **Step 9: 2027 年 1 月の最初の回を確かめる**
  - 12 月分がアーカイブにコピーされ、`v1-2026` ができている。
  - 本 API のいちばん古い日が、2026-01-01 になっている。
  - アーカイブから 2020 年が外れている（ビルドの後、`v1/2020/20200101.json` が 404）。
  - `v1-2020.zip` がダウンロードできる。
