# 過去データのアーカイブ Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 本 API（api の Pages）に直近 12 か月分だけを残し、全期間を新しい `boatraceopenapi/api-archive`（Pages と Releases の zip）で公開する仕組みを作り、backfill の完了後に切り替える。

**Architecture:** 何をコピーし、何を zip にし、何を消すかの判断は、PHP の純粋関数（`ArchivePlanner`）が 2 つのリポジトリの `git ls-tree` を比べて決める（テスト付き）。git・gh・curl の操作は `bin/archive.sh` が順に行う（コピー → push → Release → 確認 → 削除）。`.github/workflows/archive.yml` がそれを毎日 1 回起動する。リポジトリ変数 `ARCHIVE_ENABLED` が `true` になるまでは、定期実行では何もしない。

**Tech Stack:** PHP 8.5、PHPUnit 13（`#[Test]` 属性）、Psalm（errorLevel 1）、Carbon 3、POSIX sh、GitHub Actions、gh CLI、ZipArchive

**Spec:** `specs/2026-11-26-archive-design.md`

## Global Constraints

- 本 API に残す範囲は「当月＋その前の 12 か月」。`retentionStart(today)` = 当月の 1 日から 12 か月前の 1 日（例: 2027-01-15 → 2026-01-01）。
- アーカイブにコピーするのは、当月の 1 日より前の日付のファイル。中身（blob ハッシュ）が違うか、まだないものだけをコピーする。
- 対象は `docs/v1/YYYY/YYYYMMDD.json` だけ。today.json・*.md・index.html・llms.txt には触れない。
- JSON は手を加えず、バイト単位でそのままコピーする。
- アーカイブ: リポジトリは `boatraceopenapi/api-archive`。gh-pages ブランチの `/docs` を legacy 方式で公開し、`docs/.nojekyll` を置く。URL は `https://boatraceopenapi.github.io/api-archive/v1/YYYY/YYYYMMDD.json`。
- Releases: タグとタイトルは `v1-YYYY`、添付は `v1-YYYY.zip`（中身は `YYYY/YYYYMMDD.json`）。本文は `YYYY年01月01日〜YYYY年12月31日の JSON（N 日分）。作成日: YYYY年MM月DD日`。zip にするのは当年より前の年だけ。
  - 本文の末尾に、zip にした `docs/v1/YYYY` の tree ハッシュを `<!-- tree: … -->`（画面には出ない）で残す。記録がない、zip がない、またはアーカイブの今の tree と違う年は作り直す（最終レビューで追加）。
- 本 API から消すのは、次の 2 つを満たしたファイルだけ。
  - アーカイブの HEAD に、同じ blob ハッシュのファイルがある。
  - アーカイブの Pages で HTTP 200 が返る。
  - 1 つでも満たさなければ、何も消さずに失敗で終わる。
- コミットは月ごとに分ける。メッセージはアーカイブ側が `chore: archive JSON files for YYYY-MM`、本 API 側が `chore: remove archived JSON files for YYYY-MM`。どちらも `git -c commit.gpgsign=false` で作る（同期のボットと同じく署名しない）。
- 何度流しても同じ結果になる。やることがなければ、コミットを作らずに終わる。
- 日付は必ず JST（`Asia/Tokyo`）で決める。ランナーの `date` は UTC なので、日付の計算に使わない。
- ワークフローの cron は `0 18 * * *`。workflow_dispatch も受け付ける。concurrency のグループは `archive`（ブランチで分けない）にし、`sync-${{ github.ref }}` は使わない。起動は gh-pages からだけ受け付ける（最終レビューで追加）。
- 本 API への push には App のトークンを使う（GITHUB_TOKEN で push すると Deploy Pages が起動しない）。
  - App は sync.yml と同じ `boatraceopenapi`（`vars.APP_CLIENT_ID` / `secrets.APP_PRIVATE_KEY`）。
  - 組織の全リポジトリにインストールされているので、api-archive にも自動で入る。
  - 今の権限は actions・contents の write と metadata の read だけ。Pages のビルドの状態を読んだり作り直しを頼んだりするために、Pages の Read and write を足す（Task 7）。
- api の git 履歴は書き換えない。約 10 分間隔の同期のコミットにも手を加えない。
- README・docs の文言は、6 リポジトリ共通の表記ルールに従う（「本 API」、全角括弧、英数字と和文の間は半角スペース、日付はスペースなしなど）。文言はユーザーの承認を得てから入れる。
- Claude はシークレットを扱わない。リポジトリの作成、App の権限の変更、Pages の設定、リポジトリ変数の設定は、ユーザーが行うか、ユーザーの明示的な許可を得て行う。

## Review Focus

1. **JST の日付の境目**：UTC の 18:00〜23:59 に動く回は、JST ではもう翌日。月が替わる晩も、JST の日付で範囲を決めること → Task 4 のリハーサルで、`TODAY` を指定しない回の範囲が JST の今日に基づいていることを確認する。
2. **アーカイブの Pages のビルドが失敗している、または終わっていない**：本 API から何も消さずに失敗で終わること → Task 4 で、届かない URL を指定したときに削除のコミットが 0 件であることを確認する。
3. **本 API への push が、sync-upcoming の push と競合する**：pull --rebase してやり直し、同期のコミットを失わないこと → Task 4 の `push_with_retry` で扱う。Task 8 で、切り替えの run の前後で同期のコミットが続いていることを確認する。
4. **毎日の回で、やることがない**：コミットも Release も作らずに終わること → Task 2 の `planIsEmptyWhenEverythingIsUpToDate` と、Task 4 のリハーサルの 2 回目で確認する。
5. **起動されなかった月がある、または前回の run が途中で失敗した**：次の回で、溜まった分をまとめて片付けること → Task 2 の `planCatchesUpAfterMissedMonths` と `planRemovesWithoutCopyWhenArchiveIsAlreadyUpToDate` で確認する。

---

### Task 1: sync-range.php の出力先を切り替えられるようにする

範囲より古い日を取り直すとき、アーカイブの docs に直接書き込むために使う。

**Files:**
- Modify: `src/Synchronizer.php`（`resolvePath` / `resolveTodayPath` の周辺、549〜564 行）
- Modify: `bin/sync-range.php`
- Modify: `bin/backfill.sh`（先頭のコメントだけ）
- Test: `tests/SynchronizerTest.php`

**Interfaces:**
- Produces:
  - `Synchronizer::setDocsDirectory(?string $directory): void`：null を渡すと既定（`__DIR__ . '/../docs'`）に戻る。
  - `Synchronizer::resolvePath(DateTimeInterface $date, string $version): string`：private から public にする。

- [ ] **Step 1: 失敗するテストを書く**

```php
protected function tearDown(): void
{
    Synchronizer::setDocsDirectory(null);
}

#[Test]
public function resolvePathUsesRepositoryDocsByDefault(): void
{
    $path = Synchronizer::resolvePath(new DateTimeImmutable('2020-01-01'), 'v1');

    $this->assertStringEndsWith('/docs/v1/2020/20200101.json', $path);
    $this->assertSame(realpath(__DIR__ . '/../docs'), realpath(dirname($path, 3)));
}

#[Test]
public function resolvePathUsesOverriddenDocsDirectory(): void
{
    Synchronizer::setDocsDirectory('/tmp/api-archive/docs');

    $this->assertSame(
        '/tmp/api-archive/docs/v1/2020/20200101.json',
        Synchronizer::resolvePath(new DateTimeImmutable('2020-01-01'), 'v1'),
    );
}
```

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit --filter resolvePath`
Expected: FAIL（`setDocsDirectory` がない、または `resolvePath` が private）

- [ ] **Step 3: `src/Synchronizer.php` を実装する**
  - `private static ?string $docsDirectory = null;` と `setDocsDirectory()` を足す。
  - `resolvePath()` と `resolveTodayPath()` は、`self::$docsDirectory ?? __DIR__ . '/../docs'` を基準にする。
  - 末尾のスラッシュは `rtrim($directory, '/')` で落とす。

- [ ] **Step 4: テストを通し、Psalm も通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 5: `bin/sync-range.php` に環境変数 `DOCS_DIR` を足す**
  - `MIN_CALL_INTERVAL_SECONDS` と同じ形で読む。
  - 指定されていて、既存のディレクトリでなければ、`DOCS_DIR は既存のディレクトリを指定してください（{$value} が指定されました）。` と出して `exit(1)` する。
  - 指定されていれば、`Synchronizer::setDocsDirectory(realpath(...))` を呼ぶ。
  - 「対象期間: …」の行に `/ 出力先 {path}` を足す。中断したときの再開コマンドにも `DOCS_DIR=…` を付ける。
  - 使い方のコメントにも書き足す。

- [ ] **Step 6: 手で動きを確かめる**

Run: `DOCS_DIR=/nonexistent php bin/sync-range.php 2020-01-01 2020-01-01; echo $?`
Expected: 上のメッセージが出て、`1` が返る（取得は始まらない）

- [ ] **Step 7: `bin/backfill.sh` の先頭のコメントに注意書きを足す**
  - 「⚠️ アーカイブに切り替えた後は、本 API に向けて流さない。範囲外の日は Archive ワークフローが翌日に消す。古い日を取り直すときは、`DOCS_DIR` でアーカイブの docs を指して `bin/sync-range.php` を使う。」

- [ ] **Step 8: コミット**

```bash
git add src/Synchronizer.php bin/sync-range.php bin/backfill.sh tests/SynchronizerTest.php
git commit -m "feat: let sync-range.php write into another docs directory"
```

---

### Task 2: ArchivePlanner（何をコピーし、何を zip にし、何を消すかを決める）

**Files:**
- Create: `src/ArchivePlanner.php`
- Create: `src/ArchivePlan.php`
- Test: `tests/ArchivePlannerTest.php`

**Interfaces:**
- Produces:
  - `final readonly class ArchivePlan`
    - `__construct(public array $copy, public array $zipYears, public array $remove)`
    - `$copy` と `$remove` は `list<non-empty-string>`（パス、昇順）、`$zipYears` は `list<int>`（昇順）
    - `isEmpty(): bool`
  - `ArchivePlanner::parseTree(string $lsTreeOutput): array<non-empty-string, non-empty-string>`
    - `git ls-tree -r HEAD -- docs/v1` の出力から、`docs/v1/YYYY/YYYYMMDD.json` だけを「パス => blob ハッシュ」で返す。
  - `ArchivePlanner::retentionStart(CarbonImmutable $today): CarbonImmutable`
  - `ArchivePlanner::plan(CarbonImmutable $today, array $apiTree, array $archiveTree, list<int> $releasedYears): ArchivePlan`
  - `ArchivePlanner::unverifiedRemovals(list<string> $remove, array $apiTree, array $archiveTree): list<string>`
    - アーカイブにないもの、または blob ハッシュが違うものを返す。

**plan() の決め方**（テストで決まらない部分）
- **copy**：apiTree のうち、日付が `$today->startOfMonth()` より前で、`$archiveTree[$path] !== $apiTree[$path]` のもの。
- **remove**：apiTree のうち、日付が `retentionStart($today)` より前のもの。
- **zipYears**：年 Y が当年より前で、コピーした後のアーカイブ（archiveTree ∪ copy）に Y のファイルがあり、次のどちらかを満たすもの。
  - Y が `$releasedYears` にない。
  - copy に Y のファイルがある。

- [ ] **Step 1: 失敗するテストを書く**（`tests/ArchivePlannerTest.php`）

各テストのパスは `docs/v1/YYYY/YYYYMMDD.json`、ハッシュは `'a'`・`'b'` のような短い文字列でよい。

- `parseTreeKeepsOnlyDailyJsonFiles`
  - 入力：`100644 blob aaa\tdocs/v1/2025/20250101.json`・`…\tdocs/v1/today.json`・`…\tdocs/v1/codes.md`・`…\tdocs/v1/2025/README.md` の 4 行。
  - `['docs/v1/2025/20250101.json' => 'aaa']` だけが返る。
- `retentionStartIsFirstDayTwelveMonthsBeforeCurrentMonth`
  - 2027-01-15 → 2026-01-01
  - 2026-12-31 → 2025-12-01
  - 2026-03-01 → 2025-03-01
  - 2027-01-01 → 2026-01-01
- `planCopiesOnlyConfirmedMonths`
  - today 2026-12-01、apiTree に 20261130 と 20261201、archiveTree は空。
  - copy は 20261130 だけ。
- `planCopiesFilesWhoseContentDiffers`
  - archiveTree に 20251001 が `'old'` で、apiTree では `'new'`。もう 1 つの 20251002 は両方 `'x'`。
  - copy は 20251001 だけ。
- `planRemovesOnlyDaysBeforeRetentionStart`
  - today 2027-01-01、apiTree に 20251231 と 20260101。
  - remove は 20251231 だけ。
- `planZipsFinishedYearsWithoutRelease`
  - today 2026-12-01。archiveTree に 2024・2025・2026 のファイル（どれも apiTree と同じ）、releasedYears は `[2024]`。
  - zipYears は `[2025]`（2026 は含まない）。
- `planRezipsReleasedYearWhenItsFileIsCopied`
  - releasedYears `[2025]`、copy に 2025 年のファイルが 1 つ入る状況。
  - zipYears は `[2025]`。
- `planIsEmptyWhenEverythingIsUpToDate`
  - today 2026-12-15。apiTree は 2025-12〜2026-12、archiveTree は 2020-01〜2026-11 で、重なる分は同じハッシュ。releasedYears は `[2020, …, 2025]`。
  - `isEmpty()` が true。
- `planCatchesUpAfterMissedMonths`
  - today 2027-03-10。apiTree は 2025-12-01〜2027-03-10、archiveTree は 2026-12-31 まで（同じハッシュ）、releasedYears は 2025 まで。
  - copy は 2027-01・2027-02 の全部。
  - remove は 2026-03-01 より前の全部。
  - zipYears は `[2026]`。
- `planRemovesWithoutCopyWhenArchiveIsAlreadyUpToDate`
  - 前回の run がコピーの後で失敗した状況。
  - copy は空、remove は空でない。
- `unverifiedRemovalsListsMissingOrDifferentBlobs`
  - remove が 3 件で、アーカイブ側は「同じ」「違う」「ない」。
  - 後の 2 件だけが返る。

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/ArchivePlannerTest.php`
Expected: FAIL（クラスがない）

- [ ] **Step 3: `src/ArchivePlan.php` と `src/ArchivePlanner.php` を実装する**
  - パスの日付は、正規表現 `#^docs/v1/(\d{4})/(\d{8})\.json$#` で取り出す。
  - `parseTree` は、`<mode> <type> <sha>\t<path>` の形でない行と、`blob` でない行を無視する。
  - 日付の比較は `Ymd` の文字列で行う。
  - 既存のクラスと同じく、PHPDoc に Psalm の型を書く。

- [ ] **Step 4: テストを通し、Psalm も通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: 全テストが PASS、Psalm のエラーは 0

- [ ] **Step 5: コミット**

```bash
git add src/ArchivePlan.php src/ArchivePlanner.php tests/ArchivePlannerTest.php
git commit -m "feat: add ArchivePlanner to decide what to archive, zip and remove"
```

---

### Task 3: ArchiveZipper（年の zip を作る）

**Files:**
- Create: `src/ArchiveZipper.php`
- Test: `tests/ArchiveZipperTest.php`

**Interfaces:**
- Produces:
  - `ArchiveZipper::create(string $versionDirectory, int $year, string $zipPath): int`
    - `$versionDirectory`（例：`…/docs/v1`）の `$year/*.json` を、`$year/YYYYMMDD.json` という名前で `$zipPath` に入れる。
    - 入れたファイル数を返す。
    - 既存の `$zipPath` は上書きする。
    - 1 件もなければ `RuntimeException` を投げる。

- [ ] **Step 1: 失敗するテストを書く**

```php
#[Test]
public function createZipsOneYearWithYearPrefixedNames(): void
{
    // 一時ディレクトリに v1/2025/20250101.json・20250102.json・v1/2026/20260101.json を作る
    $count = ArchiveZipper::create($versionDir, 2025, $zipPath);

    $this->assertSame(2, $count);
    $zip = new ZipArchive();
    $zip->open($zipPath);
    $names = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
    sort($names);
    $this->assertSame(['2025/20250101.json', '2025/20250102.json'], $names);
    $this->assertSame('{"a":1}', $zip->getFromName('2025/20250101.json'));
}

#[Test]
public function createFailsWhenYearHasNoFiles(): void
{
    $this->expectException(RuntimeException::class);
    ArchiveZipper::create($emptyVersionDir, 2019, $zipPath);
}
```

- [ ] **Step 2: テストが失敗することを確かめる**

Run: `vendor/bin/phpunit tests/ArchiveZipperTest.php`
Expected: FAIL

- [ ] **Step 3: `ZipArchive::CREATE | ZipArchive::OVERWRITE` で実装する**

圧縮は ZipArchive の既定（deflate）でよい。

- [ ] **Step 4: テストを通し、Psalm も通す**

Run: `vendor/bin/phpunit && vendor/bin/psalm --no-progress`
Expected: PASS、Psalm のエラーは 0

- [ ] **Step 5: コミット**

```bash
git add src/ArchiveZipper.php tests/ArchiveZipperTest.php
git commit -m "feat: add ArchiveZipper to build yearly zip files"
```

---

### Task 4: bin/archive.sh と CLI（手元でのリハーサルまで）

**Files:**
- Create: `bin/archive-plan.php`
- Create: `bin/archive-verify.php`
- Create: `bin/archive-zip.php`
- Create: `bin/archive.sh`

**Interfaces:**
- Consumes: Task 2 の `ArchivePlanner` / `ArchivePlan`、Task 3 の `ArchiveZipper::create`
- Produces（Task 5 のワークフローが使う）:
  - `bin/archive.sh`
    - 環境変数 `ARCHIVE_DIR`（必須）
    - `API_DIR`（既定はスクリプトのあるリポジトリのルート）
    - `ARCHIVE_REPO`（既定 `boatraceopenapi/api-archive`）
    - `ARCHIVE_PAGES_URL`（既定 `https://boatraceopenapi.github.io/api-archive`）
    - `DRY_RUN`（既定 0）
    - `PUSH`（既定 1）
    - `TODAY`（YYYY-MM-DD。省略すると JST の今日）
    - `RELEASED_YEARS`（カンマ区切り。未設定なら gh release list から取る。空文字なら「Release はまだない」として扱う。区別には `${RELEASED_YEARS+x}` を使う）
    - `PAGES_WAIT_SECONDS`（既定 1800）
    - `HTTP_RETRY_SECONDS`（既定 900）
    - `WORK_DIR`（既定 mktemp -d）
    - `PHP`（既定 php）
    - 終了コード：0 は成功、またはやることがなかったとき。それ以外は失敗。

**CLI**（どれも `require __DIR__ . '/../vendor/autoload.php'`）
- `php bin/archive-plan.php --api-tree=FILE --archive-tree=FILE --released-years=LIST --out=DIR [--today=YYYY-MM-DD]`
  - `DIR/copy.txt`・`DIR/zip-years.txt`・`DIR/remove.txt` を書く（1 行 1 件、なければ空のファイル）。
  - 標準出力に `today=YYYY-MM-DD retention_start=YYYY-MM-DD copy=N zip_years=Y1,Y2 remove=M` を 1 行出す。
  - `--today` を省略すると `CarbonImmutable::today('Asia/Tokyo')`。
- `php bin/archive-verify.php --api-tree=FILE --archive-tree=FILE --remove=FILE`
  - 全部そろっていれば exit 0。
  - 足りなければ、`unverifiedRemovals` の各パスを出して exit 1。
- `php bin/archive-zip.php VERSION_DIR YEAR ZIP_PATH`
  - `ArchiveZipper::create` を呼んで、件数を出す。

**archive.sh の流れ**（POSIX sh。backfill.sh の書き方に合わせる）
1. 両方の `git ls-tree -r HEAD -- docs/v1` を `WORK_DIR` に書く。
   - `RELEASED_YEARS` がなければ、`gh release list --repo "$ARCHIVE_REPO" --limit 100 --json tagName` のうち `v1-` で始まるものから、年の一覧を作る。
   - archive-plan.php を呼ぶ。
2. `DRY_RUN=1` なら、計画（月ごとの件数と zip の年）を出して終わる。全部空なら `Nothing to do.` を出して終わる。
3. **コピー**：copy.txt を YYYY-MM ごとにまとめる。月ごとに、`cp` → `git -C "$ARCHIVE_DIR" add` → `commit` する（ステージに何もなければ飛ばす）。`PUSH=1` なら最後に `push_with_retry "$ARCHIVE_DIR"` する。
4. **Release**：zip-years.txt の年ごとに、archive-zip.php で `WORK_DIR/v1-YYYY.zip` を作る。`PUSH=1` なら、次のように Release を作る（`PUSH=0` なら zip を作るだけ）。
   - すでにあれば、`gh release upload --clobber` と `gh release edit --notes` で差し替える。
   - なければ、`gh release create v1-YYYY <zip> --repo … --title v1-YYYY --target gh-pages --notes …` で作る。
5. **削除の前の確認**（remove.txt が空でないときだけ）
   - アーカイブの tree を取り直して、archive-verify.php を呼ぶ。
   - `PUSH=1` なら、Pages のビルドを待つ（下の擬似コード）。
   - `ARCHIVE_PAGES_URL` で HTTP を確かめる（下の擬似コード）。
6. **削除**：remove.txt を YYYY-MM ごとに `git -C "$API_DIR" rm -q` → `commit` する。`PUSH=1` なら `push_with_retry "$API_DIR"` する。

```sh
# push が先を越されたら rebase してやり直す（最大 3 回）
push_with_retry() {   # $1 = リポジトリのディレクトリ
    for attempt in 1 2 3; do
        git -C "$1" push -q origin HEAD:gh-pages && return 0
        git -C "$1" -c commit.gpgsign=false pull -q --rebase origin gh-pages || return 1
    done
    return 1
}

# Pages のビルドを待つ：最新のビルドが HEAD のもので status=built になるまで、30 秒おきに見る。
# errored なら POST repos/$ARCHIVE_REPO/pages/builds で作り直しを頼む（最大 2 回）。
# PAGES_WAIT_SECONDS を過ぎたら失敗。
#   gh api "repos/$ARCHIVE_REPO/pages/builds/latest" --jq '[.status, .commit] | @tsv'

# HTTP の確認：まだ確かめられていないパスに curl -fsSI -o /dev/null "$ARCHIVE_PAGES_URL/${path#docs/}"。
# 失敗が残れば 60 秒待ってやり直す。HTTP_RETRY_SECONDS を過ぎたら、残ったパスを出して失敗
# （Pages の CDN は 404 を最大 10 分覚えている）。
```

- [ ] **Step 1: 3 つの CLI を書き、手で呼んで出力の形を確かめる**

Run:
```bash
git ls-tree -r HEAD -- docs/v1 > "$S/api.tree" && : > "$S/archive.tree"
php bin/archive-plan.php --api-tree="$S/api.tree" --archive-tree="$S/archive.tree" --released-years= --out="$S/plan" --today=2026-11-26
```
（`$S` はスクラッチパッドのディレクトリ）

Expected: `today=2026-11-26 retention_start=2025-11-01 copy=… zip_years=2021,2022,2023,2024,2025 remove=…` が出る。copy は HEAD にある 2026-11-01 より前のファイル数、remove は 2025-11-01 より前のファイル数と一致する（`awk` で数えて比べる）。

- [ ] **Step 2: `bin/archive.sh` を書く**

`set -eu` は使わず、backfill.sh と同じく `|| exit 1` で止める。

- [ ] **Step 3: リハーサルの準備**（本番のリポジトリには何も push しない）

本 API の worktree は、最後にデプロイが成功したコミットで作る。Step 6 では、本 API の Pages を HTTP の確認先に使う。そのため、まだ公開されていない backfill の月が入っていると、その月が 404 になってしまう。

```bash
deployed=$(gh run list --repo boatraceopenapi/api --workflow deploy-pages.yml --status success --limit 1 --json headSha --jq '.[0].headSha')
git worktree add --detach "$S/api-rehearsal" "$deployed"
git init -q -b gh-pages "$S/archive-rehearsal" && mkdir -p "$S/archive-rehearsal/docs" && touch "$S/archive-rehearsal/docs/.nojekyll"
git -C "$S/archive-rehearsal" add docs/.nojekyll && git -C "$S/archive-rehearsal" -c commit.gpgsign=false commit -q -m "chore: initial commit"
```

- [ ] **Step 4: DRY_RUN で計画を出す**

Run: `API_DIR="$S/api-rehearsal" ARCHIVE_DIR="$S/archive-rehearsal" DRY_RUN=1 PUSH=0 RELEASED_YEARS= bin/archive.sh`
Expected：
- 月ごとの件数と zip の年が出て、コミットは 0 件。
- `TODAY` を指定していないので、範囲は JST の今日から決まっている（Review Focus 1）。

- [ ] **Step 5: 届かない URL で、削除が止まることを確かめる**（Review Focus 2）

Run: `API_DIR="$S/api-rehearsal" ARCHIVE_DIR="$S/archive-rehearsal" PUSH=0 RELEASED_YEARS= TODAY=2026-11-26 ARCHIVE_PAGES_URL=https://boatraceopenapi.github.io/api-archive-missing HTTP_RETRY_SECONDS=0 WORK_DIR="$S/work1" bin/archive.sh; echo $?`

Expected：
- 0 以外が返る。
- `git -C "$S/api-rehearsal" log --oneline origin/gh-pages..HEAD` が空（削除のコミットがない）。
- アーカイブ側には、月ごとのコミットがある。

- [ ] **Step 6: 通しで流す**

URL には、今はまだ全部を公開している本 API を代わりに使う。

Run: `API_DIR="$S/api-rehearsal" ARCHIVE_DIR="$S/archive-rehearsal" PUSH=0 RELEASED_YEARS= TODAY=2026-11-26 ARCHIVE_PAGES_URL=https://boatraceopenapi.github.io/api WORK_DIR="$S/work2" bin/archive.sh`

Expected：
- `git -C "$S/archive-rehearsal" ls-files 'docs/v1/*/*.json' | wc -l` が、Step 1 の copy の件数と一致する。
- 本 API 側は、残ったいちばん古いファイルが `docs/v1/2025/20251101.json`。
- 削除のコミットは月ごとにできている。
- `unzip -l "$S/work2/v1-2025.zip"` が `2025/20250101.json`〜`2025/20251231.json` の 365 件。
- 他の年の zip も、ファイル数がアーカイブのその年の件数と一致する。

- [ ] **Step 7: 2 回目は何もしないことを確かめる**（Review Focus 4）

Run: Step 6 と同じ環境変数に `RELEASED_YEARS=2021,2022,2023,2024,2025 WORK_DIR="$S/work3"` を付けて流す。

Expected：`Nothing to do.` が出て exit 0。どちらのリポジトリにも、新しいコミットはない。

- [ ] **Step 8: 後片付け**

Run: `git worktree remove --force "$S/api-rehearsal"`

- [ ] **Step 9: コミット**

```bash
git add bin/archive-plan.php bin/archive-verify.php bin/archive-zip.php bin/archive.sh
git commit -m "feat: add bin/archive.sh to move old JSON files into api-archive"
```

---

### Task 5: Archive ワークフロー

**Files:**
- Create: `.github/workflows/archive.yml`
- Modify: `.github/workflows/keepalive.yml`（`gh workflow enable archive.yml` を足す）

**Interfaces:**
- Consumes: Task 4 の `bin/archive.sh` と環境変数

**決めてあること**
- `on`：`schedule`（`0 18 * * *`）と `workflow_dispatch`（入力 `dry_run`、boolean、既定 true、説明は「計画を出すだけで、push も Release も削除もしない」）。
- `concurrency`：グループは `archive-${{ github.ref }}`、`cancel-in-progress: false`。
- ジョブの `if`：`${{ github.event_name == 'workflow_dispatch' || vars.ARCHIVE_ENABLED == 'true' }}`。`timeout-minutes: 120`。`permissions: contents: read`。
- 環境変数：`DRY_RUN: ${{ github.event_name == 'workflow_dispatch' && inputs.dry_run && '1' || '0' }}`
- 手順：
  1. `actions/create-github-app-token@v3`（`client-id: ${{ vars.APP_CLIENT_ID }}`、`private-key: ${{ secrets.APP_PRIVATE_KEY }}`、`owner: ${{ github.repository_owner }}`、`repositories` は `api` と `api-archive`）
  2. `shivammathur/setup-php@v2`（PHP 8.5、`extensions: zip`）
  3. `actions/checkout@v7` で api を取る（App のトークン）。
  4. `actions/checkout@v7` で `boatraceopenapi/api-archive` を `path: _archive`、`ref: gh-pages` で取る（App のトークン）。
  5. `composer install --no-dev --prefer-dist --no-interaction --no-progress`
  6. git の名前とメールを、sync.yml と同じく `<app-slug>[bot]` にする。
  7. `bin/archive.sh` を実行する（`ARCHIVE_DIR: _archive`、`GH_TOKEN` は App のトークン）。

- [ ] **Step 1: archive.yml を書き、keepalive.yml に 1 行足す**

- [ ] **Step 2: YAML として読めること、決めてある値が入っていることを確かめる**

Run: `python3 -I -c "import yaml,sys; w=yaml.safe_load(open('.github/workflows/archive.yml')); print(w[True]['schedule'], w['concurrency'])"`

Expected：`[{'cron': '0 18 * * *'}] {'group': 'archive-${{ github.ref }}', 'cancel-in-progress': False}`

（PyYAML は `on` を True として読む）

- [ ] **Step 3: コミット**

```bash
git add .github/workflows/archive.yml .github/workflows/keepalive.yml
git commit -m "ci: add the Archive workflow (disabled until ARCHIVE_ENABLED is true)"
```

- [ ] **Step 4: gh-pages への取り込みをユーザーに確認する**

Task 1〜5 を gh-pages に入れる。`ARCHIVE_ENABLED` が未設定のうちは、定期実行は skipped になるので、入れても何も起きない。取り込みの方法（PR か直接か）はユーザーが決める。

---

### Task 6: 文書の下書きと承認

**Files**（下書きの段階では push しない。公開は Task 8）:
- Modify: `README.md`（対応期間・エンドポイント・アーカイブへの案内、archive ワークフローのバッジ）
- Modify: `docs/index.html`（596 行目の `2026年01月01日以降` と、その周り）
- Modify: `docs/llms.txt`（「取得方法」にアーカイブと zip を足し、過去分をまとめて取り込むときは zip を案内する）
- Modify: `../boatraceopenapi.github.io/docs/index.html`（`docs/index.html` と同じ修正）
- Modify: `../api-mirror/README.md`（ミラーも直近 12 か月分になる旨）
- Create: `../api-archive/README.md`、`../api-archive/docs/llms.txt`（エンドポイント、Releases の取り方、仕様は本 API の schema.md・codes.md へリンク、ライセンスの節は本 API と同じ文）

- [ ] **Step 1: 下書きを作る**

表記ルールは Global Constraints を参照。ライセンスの節と注意事項は、本 API の文言をそのまま使う。

- [ ] **Step 2: 差分をユーザーに見せて、文言を決めてもらう**

新しい表記ゆれが出たときは、勝手に寄せない。場所と案を出して聞く。

- [ ] **Step 3: 承認された文言で下書きを確定する**

まだ公開しない。

---

### Task 7: api-archive の用意と DRY_RUN

**Files:**
- Create（新しいリポジトリ）: `LICENSE`（本 API と同じ MIT）、`README.md`、`docs/.nojekyll`、`docs/llms.txt`（Task 6 で承認されたもの）

- [ ] **Step 1: ユーザーに次の作業を頼む**（Claude は行わない、またはユーザーの許可を得て行う）
  1. `boatraceopenapi/api-archive` を public で作り、既定のブランチを gh-pages にする。
  2. 上の 4 つのファイルで最初のコミットを push する。
  3. App `boatraceopenapi` の権限に Pages の Read and write を足し、組織で承認する。インストール先は「全リポジトリ」なので、api-archive の追加はいらない。
  4. Pages を legacy 方式（gh-pages の `/docs`）にする。

     `gh api -X POST repos/boatraceopenapi/api-archive/pages -f build_type=legacy -f 'source[branch]=gh-pages' -f 'source[path]=/docs'`

- [ ] **Step 2: Pages が公開されたことを確かめる**

Run: `curl -sS -o /dev/null -w '%{http_code}\n' https://boatraceopenapi.github.io/api-archive/llms.txt`
Expected: `200`

- [ ] **Step 3: DRY_RUN で起動する**

Run: `gh workflow run archive.yml --repo boatraceopenapi/api -f dry_run=true`。その後、`gh run watch` で終わるのを待つ。

Expected：
- run が成功し、ログに `today=… retention_start=… copy=… zip_years=… remove=…` が出る。
- api にも api-archive にもコミットがない。
- 失敗したら、App の権限（contents と Pages）と、トークンの `repositories` を見直す。

---

### Task 8: 切り替え（backfill が終わってから）

- [ ] **Step 1: backfill が終わったことを確かめる**

Run: `tail -3 ../api-backfill/backfill.log && git fetch -q origin gh-pages && git ls-tree -r origin/gh-pages -- docs/v1/2020 | wc -l`

Expected：`Completed 2020-01-01 ..` が出て、2020 年のファイルが `366` 件ある。

- [ ] **Step 2: DRY_RUN でもう一度計画を見る**（Task 7 の Step 3 と同じ）

Expected（12 月中に切り替える場合）：
- `retention_start` が前年の 12 月 1 日（2026 年 12 月なら `2025-12-01`）。
- copy が「当月の 1 日より前」のファイル数（2026-12 なら 2020-01-01〜2026-11-30 の 2,526 件）。
- remove が「retention_start より前」のファイル数（同じく 2,161 件）。
- zip_years が `2020,…,2025`。
- 数がずれていたら、ここで止めてユーザーと見直す。

- [ ] **Step 3: ユーザーにリポジトリ変数を設定してもらう**

`gh variable set ARCHIVE_ENABLED --body true --repo boatraceopenapi/api`

- [ ] **Step 4: 本番で起動する**

Run: `gh workflow run archive.yml --repo boatraceopenapi/api -f dry_run=false` の後、`gh run watch`。

Expected：run が成功する（Pages のビルドを待つので、30〜60 分かかる見込み）。

- [ ] **Step 5: 結果を確かめる**

- `gh release list --repo boatraceopenapi/api-archive` に、`v1-2020`〜`v1-2025` がある。
- `curl -sSI https://boatraceopenapi.github.io/api-archive/v1/2020/20200101.json` が 200 を返す。
- 次の Deploy Pages が成功した後、`curl -sSI https://boatraceopenapi.github.io/api/v1/2020/20200101.json` が 404 を返す。
- 本 API の `docs/v1` が約 0.57 GB 以下（`du -sb`）。
- run の間も、sync-upcoming のコミットが途切れていない（`git log --since` で確認。Review Focus 3）。

- [ ] **Step 6: Task 6 の文書を公開する**

api、boatraceopenapi.github.io、api-mirror に、それぞれのコミットとして push する（push の前にユーザーの OK を取る）。

- [ ] **Step 7: 翌日の回を確かめる**

定期実行の run が `Nothing to do.` で終わっている。

- [ ] **Step 8: 数日間、Deploy Pages の失敗率を見る**

11/18 以前の水準（ほぼ 0%）に戻らなければ、サイズ以外の原因を別に調べる（spec の「リスク」）。結果はメモリの `pages-deploy-failures-vs-size` に書き足す。
