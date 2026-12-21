<?php

declare(strict_types=1);

namespace BOA\API;

/**
 * @author shimomo
 */
final class ActionsLogger
{
    /**
     * @param non-empty-string $title
     * @return void
     */
    public static function startGroup(string $title): void
    {
        echo '::group::' . self::escape($title) . PHP_EOL;
    }

    /**
     * @return void
     */
    public static function endGroup(): void
    {
        echo '::endgroup::' . PHP_EOL;
    }

    /**
     * @param non-empty-string $message
     * @return void
     */
    public static function info(string $message): void
    {
        echo $message . PHP_EOL;
    }

    /**
     * @param non-empty-string $message
     * @return void
     */
    public static function notice(string $message): void
    {
        echo '::notice::' . self::escape($message) . PHP_EOL;
    }

    /**
     * 出力は GitHub Actions のログで、HTML ではない。Psalm 7 は echo を HTML の出口とみなし、例外のメッセージを
     * 外から来た値として TaintedHtml・TaintedTextWithQuotes を出すので抑える（メッセージは escape() で整えている）
     *
     * @param non-empty-string $message
     * @return void
     * @psalm-suppress TaintedHtml, TaintedTextWithQuotes
     */
    public static function warning(string $message): void
    {
        echo '::warning::' . self::escape($message) . PHP_EOL;
    }

    /**
     * 出力は GitHub Actions のログで、HTML ではない。Psalm 7 は echo を HTML の出口とみなし、例外のメッセージを
     * 外から来た値として TaintedHtml・TaintedTextWithQuotes を出すので抑える（メッセージは escape() で整えている）
     *
     * @param non-empty-string $message
     * @return void
     * @psalm-suppress TaintedHtml, TaintedTextWithQuotes
     */
    public static function error(string $message): void
    {
        echo '::error::' . self::escape($message) . PHP_EOL;
    }

    /**
     * ワークフローのコマンドの値を、GitHub の決まりどおりにエスケープする（`%` → `%25`、CR → `%0D`、LF → `%0A`）。
     * しないと、改行を含むメッセージは注釈が1行目で切れる
     *
     * @param non-empty-string $value
     * @return string
     */
    private static function escape(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }
}
