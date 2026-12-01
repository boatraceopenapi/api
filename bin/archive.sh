#!/bin/sh
#
# 本 API（api）の docs/v1 のうち確定した月をアーカイブ（api-archive）にコピーし、終わった年の zip を Releases に置き、
# 前年の 1 月 1 日より前の日を本 API から消し、7 年より前の年（今年を Y として Y−7 以前）を、zip を確かめたうえで
# アーカイブの Pages から外す。Archive ワークフロー（.github/workflows/archive.yml）が毎日 1 回呼ぶ。
#
# 何をするかは bin/archive-plan.php が 2 つのリポジトリの git ls-tree を比べて決める。何度流しても同じ結果になり、
# やることがなければ何もせずに終わる。途中で失敗しても、もう一度流せば続きから進む。
# 本 API から消すのは、アーカイブに同じ中身があり、アーカイブの Pages で HTTP 200 が返ることを確かめてからにする。
# アーカイブの Pages から外すのは、その年の zip が Release にあり、アーカイブの今の中身と合っていて、ダウンロードできる
# ことを確かめてからにする。外した年の zip が欠けていたら、最後に知らせて失敗にする。
#
# 使い方:
#
#     ARCHIVE_DIR=../api-archive bin/archive.sh
#
# 環境変数:
#
#     ARCHIVE_DIR           アーカイブの作業ツリー（必須。gh-pages を checkout しておく）
#     API_DIR               本 API の作業ツリー（既定はこのスクリプトのあるリポジトリ）
#     ARCHIVE_REPO          Release を置くリポジトリ（既定 boatraceopenapi/api-archive）
#     ARCHIVE_PAGES_URL     アーカイブの Pages（既定 https://boatraceopenapi.github.io/api-archive）
#     RELEASE_DOWNLOAD_URL  Release の asset のダウンロード元（既定 https://github.com/$ARCHIVE_REPO/releases/download）
#     DRY_RUN               1 なら計画を出すだけで、コミットも push も Release も作らない（既定 0）
#     PUSH                  1（既定）なら push し、Release を作り、Pages のビルドを待ち、外す年の zip がダウンロードできることを確かめる。
#                           0 なら手元でコミットと zip の作成だけをする（リハーサル用。zip の URL は確かめずに、年をアーカイブの Pages から外す）
#     TODAY                 YYYY-MM-DD（JST）。省略すると JST の今日
#     RELEASES              Release 済みの年と、そこに記録した tree の `YYYY:TREE` のカンマ区切り（リハーサル用）。
#                           未設定なら gh api で取る。空なら「Release はまだない」。設定したときは、この回で作った zip も足して使う
#     PAGES_WAIT_SECONDS    Pages のビルドを待つ上限（秒、既定 1800）
#     HTTP_RETRY_SECONDS    HTTP の確認（Pages のファイルと zip の URL）をやり直す上限（秒、既定 900。Pages の CDN は 404 を最大 10 分覚えている）
#     WORK_DIR              作業用のディレクトリ（既定は mktemp -d）
#     PHP                   php のパス（既定 php）
#
# 年の zip の Release の本文には、zip にした docs/v1/YYYY の tree ハッシュを HTML コメント（画面には出ない）で残す。
# 次の回からはこれをアーカイブの今の tree と比べ、違えば作り直す（前回の Release の更新が失敗した年、zip が消えた年、
# アーカイブに直接書き込んだ年も拾える）。
#
# zip だけの年を直すときは、Pages から外した commit（`chore: remove zipped JSON files for YYYY`）の 1 つ前から、
# その年をまるごと戻してから直す。
#
# ⚠️ コミットは同期ワークフロー（boatraceopenapi[bot]）と同じく署名しない。

PHP=${PHP:-php}
ARCHIVE_REPO=${ARCHIVE_REPO:-boatraceopenapi/api-archive}
ARCHIVE_PAGES_URL=${ARCHIVE_PAGES_URL:-https://boatraceopenapi.github.io/api-archive}
RELEASE_DOWNLOAD_URL=${RELEASE_DOWNLOAD_URL:-https://github.com/$ARCHIVE_REPO/releases/download}
DRY_RUN=${DRY_RUN:-0}
PUSH=${PUSH:-1}
PAGES_WAIT_SECONDS=${PAGES_WAIT_SECONDS:-1800}
HTTP_RETRY_SECONDS=${HTTP_RETRY_SECONDS:-900}

script_dir=$(cd "$(dirname "$0")" && pwd) || exit 1
script_root=$(dirname "$script_dir")

API_DIR=$(cd "${API_DIR:-$script_root}" && pwd) || exit 1

if [ -z "${ARCHIVE_DIR:-}" ]; then
    echo "ARCHIVE_DIR を指定してください。"
    exit 1
fi

ARCHIVE_DIR=$(cd "$ARCHIVE_DIR" && pwd) || exit 1

# どちらも、そのディレクトリ自体がリポジトリの最上位であること。本 API の作業ツリーの中にある、まだリポジトリでない
# ディレクトリ（Actions の _archive など）を指すと、git が親の本 API を見つけて、アーカイブ用のコミットを本 API に作ってしまう
for repository in "$API_DIR" "$ARCHIVE_DIR"; do
    toplevel=$(git -C "$repository" rev-parse --show-toplevel 2> /dev/null) || toplevel=""
    toplevel=$( [ -n "$toplevel" ] && cd "$toplevel" && pwd -P )

    if [ "$toplevel" != "$(cd "$repository" && pwd -P)" ]; then
        echo "$repository はリポジトリの最上位ではありません。"
        exit 1
    fi
done

if [ "$(cd "$API_DIR" && pwd -P)" = "$(cd "$ARCHIVE_DIR" && pwd -P)" ]; then
    echo "API_DIR と ARCHIVE_DIR に同じリポジトリが指定されています。"
    exit 1
fi

# zip は作業ツリーから作るので、記録する tree（HEAD）と中身を一致させるため、未コミットの変更があれば止める
if [ -n "$(git -C "$ARCHIVE_DIR" status --porcelain --untracked-files=all -- docs)" ]; then
    echo "$ARCHIVE_DIR の docs に未コミットの変更があります。コミットするか取り消してから流してください。"
    exit 1
fi

WORK_DIR=${WORK_DIR:-$(mktemp -d)} || exit 1
mkdir -p "$WORK_DIR" || exit 1

# この回で作った zip の記録。WORK_DIR を使い回しても前回の tree を拾わないよう、最初に空にする
: > "$WORK_DIR/zipped.txt" || exit 1

# @param $1 リポジトリ
# @param $2 メッセージ
commit() {
    git -C "$1" -c commit.gpgsign=false commit -q -m "$2"
}

# push が先を越されたら（本 API では約 10 分間隔の同期が push している）rebase してやり直す。
#
# @param $1 リポジトリ
push_with_retry() {
    for attempt in 1 2 3; do
        git -C "$1" push -q origin HEAD:gh-pages && return 0
        echo "Push was rejected (attempt $attempt). Rebasing onto origin/gh-pages."
        git -C "$1" -c commit.gpgsign=false pull -q --rebase origin gh-pages || return 1
    done

    return 1
}

# パスの一覧（昇順）から、YYYY-MM を重複なしで出す。
#
# @param $1 パスの一覧のファイル
months_of() {
    sed -E 's#^docs/v1/[0-9]{4}/([0-9]{4})([0-9]{2})[0-9]{2}\.json$#\1-\2#' "$1" | uniq
}

# @param $1 パスの一覧のファイル
# @param $2 YYYY-MM
paths_of_month() {
    grep -E "^docs/v1/${2%-*}/${2%-*}${2#*-}[0-9]{2}\.json$" "$1"
}

# @param $1 パスの一覧のファイル
# @param $2 見出し
print_months() {
    for month in $(months_of "$1"); do
        echo "  $2 $month: $(paths_of_month "$1" "$month" | wc -l | tr -d ' ')"
    done
}

# アーカイブの Pages の最新のビルドが、今の HEAD のもので built になるまで待つ。
# errored なら作り直しを 2 回まで頼む（App に Pages の Read and write が要る）。
wait_for_pages_build() {
    head=$(git -C "$ARCHIVE_DIR" rev-parse HEAD) || return 1
    deadline=$(( $(date +%s) + PAGES_WAIT_SECONDS ))
    rebuilds=0

    while : ; do
        latest=$(gh api "repos/$ARCHIVE_REPO/pages/builds/latest" --jq '.status + " " + .commit') || latest=""
        status=${latest%% *}
        built_commit=${latest#* }

        if [ "$built_commit" = "$head" ]; then
            if [ "$status" = "built" ]; then
                echo "Pages build for $head is done."
                return 0
            fi

            if [ "$status" = "errored" ] && [ "$rebuilds" -lt 2 ]; then
                rebuilds=$((rebuilds + 1))
                echo "Pages build for $head errored. Requesting a rebuild ($rebuilds/2)."
                gh api -X POST "repos/$ARCHIVE_REPO/pages/builds" > /dev/null || return 1
            fi
        fi

        if [ "$(date +%s)" -ge "$deadline" ]; then
            echo "Pages build for $head did not finish within ${PAGES_WAIT_SECONDS}s (latest: ${latest:-unknown})."
            return 1
        fi

        sleep 30
    done
}

# 消す予定のファイルが、アーカイブの Pages で HTTP 200 を返すかを確かめる。
# 初回は 2,000 件を超えるので、curl の並列モードでまとめて HEAD を送る（1 件ずつだと 10 分以上かかる）。
#
# @param $1 パスの一覧のファイル
check_http() {
    pending="$WORK_DIR/http-pending.txt"
    failed="$WORK_DIR/http-failed.txt"
    LC_ALL=C sort -u "$1" > "$pending" || return 1
    deadline=$(( $(date +%s) + HTTP_RETRY_SECONDS ))

    while : ; do
        awk -v base="$ARCHIVE_PAGES_URL" '{ sub(/^docs\//, ""); printf "url = \"%s/%s\"\noutput = \"/dev/null\"\n", base, $0 }' \
            "$pending" > "$WORK_DIR/http-urls.cfg" || return 1

        # HTTP のエラーでは curl は失敗しないので、終了コードではなく 1 件ごとの状態コードで判断する
        curl -s -I --parallel --parallel-max 8 --max-time 30 -K "$WORK_DIR/http-urls.cfg" \
            -w '%{http_code} %{url_effective}\n' > "$WORK_DIR/http-codes.txt" < /dev/null || :

        awk -v base="$ARCHIVE_PAGES_URL/" '$1 == "200" && index($2, base) == 1 { print "docs/" substr($2, length(base) + 1) }' \
            "$WORK_DIR/http-codes.txt" | LC_ALL=C sort -u > "$WORK_DIR/http-ok.txt" || return 1
        LC_ALL=C comm -23 "$pending" "$WORK_DIR/http-ok.txt" > "$failed" || return 1

        if [ ! -s "$failed" ]; then
            echo "All $(wc -l < "$1" | tr -d ' ') files are served by $ARCHIVE_PAGES_URL."
            return 0
        fi

        if [ "$(date +%s)" -ge "$deadline" ]; then
            echo "$(wc -l < "$failed" | tr -d ' ') files are not served by $ARCHIVE_PAGES_URL, e.g.:"
            head -5 "$failed" | sed 's/^/  /'
            return 1
        fi

        echo "$(wc -l < "$failed" | tr -d ' ') files are not served yet. Retrying in 60s."
        mv "$failed" "$pending" || return 1
        sleep 60
    done
}

# Release 済みの年と tree を `YYYY:TREE` のカンマ区切りで出す。
# 下書きは数えない。zip（v1-YYYY.zip）がない Release は、記録がないものとして扱う（アーカイブに年が残っていれば作り直す）。
fetch_releases() {
    gh api "repos/$ARCHIVE_REPO/releases?per_page=100" --jq '[.[]
        | select(.draft | not)
        | select(.tag_name | test("^v1-[0-9]{4}$"))
        | (.tag_name + ".zip") as $zip
        | (.tag_name | ltrimstr("v1-")) + ":" + (
            if any(.assets[]; .name == $zip and .state == "uploaded")
            then (((.body // "") | capture("<!-- tree: (?<t>[0-9a-f]{40}) -->") | .t) // "")
            else "" end)
        ] | join(",")'
}

# 今の Release の状態。RELEASES が設定されていれば（リハーサル）それにこの回で作った zip（zipped.txt）を足し、
# 同じ年は zipped.txt を優先する。未設定なら Release を取り直す。
releases_now() {
    if [ "${RELEASES+x}" != "x" ]; then
        fetch_releases
        return
    fi

    { printf '%s\n' "$RELEASES" | tr ',' '\n'; [ -f "$WORK_DIR/zipped.txt" ] && cat "$WORK_DIR/zipped.txt"; } \
        | awk -F: 'NF { if (!($1 in line)) { order[++count] = $1 }; line[$1] = $0 }
            END { for (i = 1; i <= count; i++) print line[order[i]] }' \
        | paste -sd, -
}

# アーカイブの Pages から外す年の zip が、Release の asset としてダウンロードできるかを確かめる。
# 先頭 1 バイトだけを Range で取り、200 か 206 なら成功とする。失敗した年は 60 秒おきにやり直す。
#
# @param $1 年の一覧のファイル
check_zip_urls() {
    pending="$WORK_DIR/zip-pending.txt"
    ok="$WORK_DIR/zip-ok.txt"
    failed="$WORK_DIR/zip-failed.txt"
    LC_ALL=C sort -u "$1" > "$pending" || return 1
    deadline=$(( $(date +%s) + HTTP_RETRY_SECONDS ))

    while : ; do
        : > "$ok" || return 1

        while read -r year; do
            code=$(curl -sS -L -r 0-0 -o /dev/null --max-time 60 -w '%{http_code}' \
                "$RELEASE_DOWNLOAD_URL/v1-$year/v1-$year.zip" < /dev/null) || code=000

            # 成功の証拠（200 か 206）を残す。書き込みに失敗したら確認できなかったものとして止める
            case "$code" in
                200|206) echo "$year" >> "$ok" || return 1 ;;
            esac
        done < "$pending"

        # 失敗した年は、確かめる年から成功した年を引いて決める（失敗の記録が書けなくても成功とみなさない）
        LC_ALL=C sort -u "$ok" > "$ok.sorted" || return 1
        LC_ALL=C comm -23 "$pending" "$ok.sorted" > "$failed" || return 1

        if [ ! -s "$failed" ]; then
            echo "All zips are downloadable from $RELEASE_DOWNLOAD_URL."
            return 0
        fi

        if [ "$(date +%s)" -ge "$deadline" ]; then
            echo "Zips are not downloadable for: $(paste -sd, "$failed")"
            return 1
        fi

        echo "Zips are not downloadable yet for: $(paste -sd, "$failed"). Retrying in 60s."
        mv "$failed" "$pending" || return 1
        sleep 60
    done
}

# 外した年の zip が欠けていることを知らせる。
report_missing_zips() {
    echo "Zips are missing for years already removed from the archive Pages: $(paste -sd, "$plan/missing-zip-years.txt")"
    echo "Restore the year from the archive's git history (the parent of \"chore: remove zipped JSON files for YYYY\") to rebuild its zip."
}

# --- 計画 ---

git -C "$API_DIR" ls-tree -r HEAD -- docs/v1 > "$WORK_DIR/api.tree" || exit 1
git -C "$ARCHIVE_DIR" ls-tree -r -t HEAD -- docs/v1 > "$WORK_DIR/archive.tree" || exit 1

if [ "${RELEASES+x}" = "x" ]; then
    releases=$RELEASES
else
    releases=$(fetch_releases) || exit 1
fi

summary=$("$PHP" "$script_dir/archive-plan.php" \
    --api-tree="$WORK_DIR/api.tree" \
    --archive-tree="$WORK_DIR/archive.tree" \
    --releases="$releases" \
    --out="$WORK_DIR/plan" \
    ${TODAY:+--today="$TODAY"}) || exit 1

echo "$summary"

plan="$WORK_DIR/plan"
today=$(echo "$summary" | sed -E 's/^today=([0-9-]+) .*/\1/')

missing_zips=0
[ -s "$plan/missing-zip-years.txt" ] && missing_zips=1

if [ ! -s "$plan/copy.txt" ] && [ ! -s "$plan/zip-years.txt" ] && [ ! -s "$plan/remove.txt" ] \
    && [ ! -s "$plan/pages-remove-years.txt" ]; then
    if [ "$missing_zips" = "1" ]; then
        report_missing_zips
        exit 1
    fi

    echo "Nothing to do."
    exit 0
fi

if [ "$DRY_RUN" = "1" ]; then
    print_months "$plan/copy.txt" copy
    print_months "$plan/remove.txt" remove
    [ -s "$plan/zip-years.txt" ] && echo "  zip: $(tr '\n' ' ' < "$plan/zip-years.txt")"
    [ -s "$plan/pages-remove-years.txt" ] && echo "  pages remove: $(tr '\n' ' ' < "$plan/pages-remove-years.txt")"
    [ -s "$plan/missing-zip-years.txt" ] && echo "  missing zips: $(tr '\n' ' ' < "$plan/missing-zip-years.txt")"
    echo "Dry run. Nothing was changed."
    [ "$missing_zips" = "1" ] && exit 1
    exit 0
fi

# --- コピー ---

if [ -s "$plan/copy.txt" ]; then
    for month in $(months_of "$plan/copy.txt"); do
        paths_of_month "$plan/copy.txt" "$month" > "$WORK_DIR/month.txt" || exit 1

        # 作業ツリーではなく HEAD の blob から書き出す（計画に使った中身と必ず一致させる）
        while read -r path; do
            mkdir -p "$ARCHIVE_DIR/$(dirname "$path")" || exit 1
            git -C "$API_DIR" cat-file blob "HEAD:$path" > "$ARCHIVE_DIR/$path" < /dev/null || exit 1
        done < "$WORK_DIR/month.txt"

        xargs git -C "$ARCHIVE_DIR" add -- < "$WORK_DIR/month.txt" || exit 1

        if ! git -C "$ARCHIVE_DIR" diff --cached --quiet; then
            commit "$ARCHIVE_DIR" "chore: archive JSON files for $month" || exit 1
            echo "Archived $month."
        fi
    done

    if [ "$PUSH" = "1" ]; then
        push_with_retry "$ARCHIVE_DIR" || { echo "Push to the archive failed."; exit 1; }
    fi
fi

# --- Release ---

if [ -s "$plan/zip-years.txt" ]; then
    created_on=$(echo "$today" | sed -E 's/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/\1年\2月\3日/')

    while read -r year; do
        zip="$WORK_DIR/v1-$year.zip"
        count=$("$PHP" "$script_dir/archive-zip.php" "$ARCHIVE_DIR/docs/v1" "$year" "$zip" < /dev/null) || exit 1

        # 計画のあとに push がリベースで取り込まれて年の中身が変わっていないか、zip の件数を日数と照らす
        days=$(date -d "$year-12-31" +%j) || exit 1

        if [ "$count" != "$days" ]; then
            echo "v1-$year.zip has $count files, but the year has $days days. Not uploading."
            exit 1
        fi

        tree=$(git -C "$ARCHIVE_DIR" rev-parse "HEAD:docs/v1/$year") || exit 1
        notes="${year}年01月01日〜${year}年12月31日の JSON（${count} 日分）。作成日: ${created_on}

<!-- tree: ${tree} -->"
        echo "Built v1-$year.zip ($count files, tree $tree)."
        echo "$year:$tree" >> "$WORK_DIR/zipped.txt"

        [ "$PUSH" = "1" ] || continue

        if gh release view "v1-$year" --repo "$ARCHIVE_REPO" > /dev/null 2>&1 < /dev/null; then
            gh release upload "v1-$year" "$zip" --repo "$ARCHIVE_REPO" --clobber < /dev/null || exit 1
            gh release edit "v1-$year" --repo "$ARCHIVE_REPO" --draft=false --notes "$notes" > /dev/null < /dev/null || exit 1
            echo "Replaced the zip of v1-$year."
        else
            gh release create "v1-$year" "$zip" --repo "$ARCHIVE_REPO" --title "v1-$year" --target gh-pages \
                --notes "$notes" > /dev/null < /dev/null || exit 1
            echo "Released v1-$year."
        fi
    done < "$plan/zip-years.txt"
fi

# --- 確認と削除 ---

if [ -s "$plan/remove.txt" ]; then
    git -C "$ARCHIVE_DIR" ls-tree -r HEAD -- docs/v1 > "$WORK_DIR/archive-after.tree" || exit 1

    "$PHP" "$script_dir/archive-verify.php" \
        --api-tree="$WORK_DIR/api.tree" \
        --archive-tree="$WORK_DIR/archive-after.tree" \
        --remove="$plan/remove.txt" || { echo "Removal stopped: the archive does not have them."; exit 1; }

    if [ "$PUSH" = "1" ]; then
        wait_for_pages_build || { echo "Removal stopped: the archive is not published."; exit 1; }
    fi

    check_http "$plan/remove.txt" || { echo "Removal stopped: the archive does not serve them."; exit 1; }

    for month in $(months_of "$plan/remove.txt"); do
        paths_of_month "$plan/remove.txt" "$month" > "$WORK_DIR/month.txt" || exit 1
        xargs git -C "$API_DIR" rm -q -- < "$WORK_DIR/month.txt" || exit 1
        commit "$API_DIR" "chore: remove archived JSON files for $month" || exit 1
        echo "Removed $month."
    done

    if [ "$PUSH" = "1" ]; then
        push_with_retry "$API_DIR" || { echo "Push to the API failed."; exit 1; }
    fi
fi

# --- アーカイブの Pages から外す ---

if [ -s "$plan/pages-remove-years.txt" ]; then
    git -C "$ARCHIVE_DIR" ls-tree -r -t HEAD -- docs/v1 > "$WORK_DIR/archive-now.tree" || exit 1
    releases_now_list=$(releases_now) || { echo "Pages removal stopped: the releases could not be read."; exit 1; }

    "$PHP" "$script_dir/archive-verify-zips.php" \
        --releases="$releases_now_list" \
        --archive-tree="$WORK_DIR/archive-now.tree" \
        --years="$plan/pages-remove-years.txt" || { echo "Pages removal stopped: the zips do not match the archive."; exit 1; }

    if [ "$PUSH" = "1" ]; then
        check_zip_urls "$plan/pages-remove-years.txt" || { echo "Pages removal stopped: the zips are not downloadable."; exit 1; }
    fi

    while read -r year; do
        git -C "$ARCHIVE_DIR" rm -r -q -- "docs/v1/$year" < /dev/null || exit 1
        commit "$ARCHIVE_DIR" "chore: remove zipped JSON files for $year" || exit 1
        echo "Removed $year from the archive Pages."
    done < "$plan/pages-remove-years.txt"

    if [ "$PUSH" = "1" ]; then
        push_with_retry "$ARCHIVE_DIR" || { echo "Push to the archive failed."; exit 1; }
    fi
fi

if [ "$missing_zips" = "1" ]; then
    report_missing_zips
    exit 1
fi

echo "Done."
