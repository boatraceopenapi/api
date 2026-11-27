#!/bin/sh
#
# 本 API（api）の docs/v1 のうち確定した月をアーカイブ（api-archive）にコピーし、終わった年の zip を Releases に置き、
# 直近 12 か月（当月とその前の 12 か月）より前の日を本 API から消す。Archive ワークフロー（.github/workflows/archive.yml）が
# 毎日 1 回呼ぶ。
#
# 何をするかは bin/archive-plan.php が 2 つのリポジトリの git ls-tree を比べて決める。何度流しても同じ結果になり、
# やることがなければ何もせずに終わる。途中で失敗しても、もう一度流せば続きから進む。
# 本 API から消すのは、アーカイブに同じ中身があり、アーカイブの Pages で HTTP 200 が返ることを確かめてからにする。
#
# 使い方:
#
#     ARCHIVE_DIR=../api-archive bin/archive.sh
#
# 環境変数:
#
#     ARCHIVE_DIR         アーカイブの作業ツリー（必須。gh-pages を checkout しておく）
#     API_DIR             本 API の作業ツリー（既定はこのスクリプトのあるリポジトリ）
#     ARCHIVE_REPO        Release を置くリポジトリ（既定 boatraceopenapi/api-archive）
#     ARCHIVE_PAGES_URL   アーカイブの Pages（既定 https://boatraceopenapi.github.io/api-archive）
#     DRY_RUN             1 なら計画を出すだけで、コミットも push も Release も作らない（既定 0）
#     PUSH                1（既定）なら push し、Release を作り、Pages のビルドを待つ。
#                         0 なら手元でコミットと zip の作成だけをする（リハーサル用）
#     TODAY               YYYY-MM-DD（JST）。省略すると JST の今日
#     RELEASES            Release 済みの年と、そこに記録した tree の `YYYY:TREE` のカンマ区切り（リハーサル用）。
#                         未設定なら gh api で取る。空なら「Release はまだない」
#     PAGES_WAIT_SECONDS  Pages のビルドを待つ上限（秒、既定 1800）
#     HTTP_RETRY_SECONDS  HTTP の確認をやり直す上限（秒、既定 900。Pages の CDN は 404 を最大 10 分覚えている）
#     WORK_DIR            作業用のディレクトリ（既定は mktemp -d）
#     PHP                 php のパス（既定 php）
#
# 年の zip の Release の本文には、zip にした docs/v1/YYYY の tree ハッシュを HTML コメント（画面には出ない）で残す。
# 次の回からはこれをアーカイブの今の tree と比べ、違えば作り直す（前回の Release の更新が失敗した年、zip が消えた年、
# アーカイブに直接書き込んだ年も拾える）。
#
# ⚠️ コミットは同期ワークフロー（boatraceopenapi[bot]）と同じく署名しない。

PHP=${PHP:-php}
ARCHIVE_REPO=${ARCHIVE_REPO:-boatraceopenapi/api-archive}
ARCHIVE_PAGES_URL=${ARCHIVE_PAGES_URL:-https://boatraceopenapi.github.io/api-archive}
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

# --- 計画 ---

git -C "$API_DIR" ls-tree -r HEAD -- docs/v1 > "$WORK_DIR/api.tree" || exit 1
git -C "$ARCHIVE_DIR" ls-tree -r -t HEAD -- docs/v1 > "$WORK_DIR/archive.tree" || exit 1

# 下書きは数えない。zip（v1-YYYY.zip）がない Release は、記録がないものとして作り直す
if [ "${RELEASES+x}" = "x" ]; then
    releases=$RELEASES
else
    releases=$(gh api "repos/$ARCHIVE_REPO/releases?per_page=100" --jq '[.[]
        | select(.draft | not)
        | select(.tag_name | test("^v1-[0-9]{4}$"))
        | (.tag_name + ".zip") as $zip
        | (.tag_name | ltrimstr("v1-")) + ":" + (
            if any(.assets[]; .name == $zip and .state == "uploaded")
            then (((.body // "") | capture("<!-- tree: (?<t>[0-9a-f]{40}) -->") | .t) // "")
            else "" end)
        ] | join(",")') || exit 1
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

if [ ! -s "$plan/copy.txt" ] && [ ! -s "$plan/zip-years.txt" ] && [ ! -s "$plan/remove.txt" ]; then
    echo "Nothing to do."
    exit 0
fi

if [ "$DRY_RUN" = "1" ]; then
    print_months "$plan/copy.txt" copy
    print_months "$plan/remove.txt" remove
    [ -s "$plan/zip-years.txt" ] && echo "  zip: $(tr '\n' ' ' < "$plan/zip-years.txt")"
    echo "Dry run. Nothing was changed."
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
        tree=$(git -C "$ARCHIVE_DIR" rev-parse "HEAD:docs/v1/$year") || exit 1
        notes="${year}年01月01日〜${year}年12月31日の JSON（${count} 日分）。作成日: ${created_on}

<!-- tree: ${tree} -->"
        echo "Built v1-$year.zip ($count files, tree $tree)."

        [ "$PUSH" = "1" ] || continue

        if gh release view "v1-$year" --repo "$ARCHIVE_REPO" > /dev/null 2>&1 < /dev/null; then
            gh release upload "v1-$year" "$zip" --repo "$ARCHIVE_REPO" --clobber < /dev/null || exit 1
            gh release edit "v1-$year" --repo "$ARCHIVE_REPO" --notes "$notes" > /dev/null < /dev/null || exit 1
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

echo "Done."
