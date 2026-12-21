<?php

declare(strict_types=1);

namespace BOA\API;

/**
 * 取り直した日のファイルが、前の版にあった値を失っていないかを調べる。
 *
 * @author shimomo
 */
final class RefetchGuard
{
    private const float TOLERANCE = 1e-9;

    /**
     * 前の版の null でない値が、後の版で消えたか変わっていれば、1 件につき 1 行を返す。
     * 後の版で増えたキーは見ない。
     *
     * @param array $old
     * @param array $new
     * @return list<string>
     */
    public static function lostValues(array $old, array $new): array
    {
        $lines = [];

        self::compareArray($old, $new, [], $lines);

        return $lines;
    }

    /**
     * @param array $old
     * @param array $new
     * @param list<int|string> $keys
     * @param list<string> $lines
     * @return void
     *
     * @psalm-suppress MixedAssignment 値の型は JSON の中身しだいで、ここでは決められない
     */
    private static function compareArray(array $old, array $new, array $keys, array &$lines): void
    {
        if (count($keys) >= 2 && $keys[count($keys) - 2] === 'result' && $keys[count($keys) - 1] === 'payouts') {
            self::comparePayouts($old, $new, $keys, $lines);

            return;
        }

        foreach ($old as $key => $oldValue) {
            if ($oldValue === null) {
                continue;
            }

            $path = [...$keys, $key];
            $exists = array_key_exists($key, $new);
            $newValue = $exists ? $new[$key] : null;

            if (is_array($oldValue)) {
                if (is_array($newValue)) {
                    self::compareArray($oldValue, $newValue, $path, $lines);
                } elseif ($oldValue !== []) {
                    $lines[] = self::join($path) . ': missing';
                }

                continue;
            }

            if ($exists && self::same($oldValue, $newValue)) {
                continue;
            }

            $after = $exists ? self::encode($newValue) : 'missing';
            $lines[] = self::join($path) . ': ' . self::encode($oldValue) . ' -> ' . $after;
        }
    }

    /**
     * 賭式ごとに、金額のある行の「組番と金額」が後の版にあるかを見る。
     * 旧形式は払戻のない組番の金額を 0 で持っていたので、null と 0 の行は見ない。
     *
     * @param array $old
     * @param array $new
     * @param list<int|string> $keys
     * @param list<string> $lines
     * @return void
     *
     * @psalm-suppress MixedAssignment 値の型は JSON の中身しだいで、ここでは決められない
     */
    private static function comparePayouts(array $old, array $new, array $keys, array &$lines): void
    {
        foreach ($old as $type => $oldRows) {
            if (!is_array($oldRows)) {
                continue;
            }

            $newRows = isset($new[$type]) && is_array($new[$type]) ? $new[$type] : [];

            foreach ($oldRows as $oldRow) {
                if (!is_array($oldRow)) {
                    continue;
                }

                $amount = $oldRow['amount'] ?? null;

                if ($amount === null || $amount === 0 || $amount === 0.0) {
                    continue;
                }

                $found = false;

                foreach ($newRows as $newRow) {
                    if (
                        is_array($newRow)
                        && ($newRow['combination'] ?? null) === ($oldRow['combination'] ?? null)
                        && self::same($amount, $newRow['amount'] ?? null)
                    ) {
                        $found = true;

                        break;
                    }
                }

                if (!$found) {
                    $combination = is_scalar($oldRow['combination'] ?? null) ? (string) $oldRow['combination'] : '';
                    $amountText = is_scalar($amount) ? (string) $amount : '';
                    $lines[] = self::join([...$keys, $type]) . ": {$combination}={$amountText} missing";
                }
            }
        }
    }

    /**
     * @param mixed $old
     * @param mixed $new
     * @return bool
     */
    private static function same(mixed $old, mixed $new): bool
    {
        if (is_int($old) || is_float($old)) {
            return (is_int($new) || is_float($new)) && abs((float) $old - (float) $new) <= self::TOLERANCE;
        }

        return $old === $new;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function encode(mixed $value): string
    {
        $json = json_encode($value);

        return $json === false ? 'null' : $json;
    }

    /**
     * @param list<int|string> $keys
     * @return string
     */
    private static function join(array $keys): string
    {
        return implode('.', $keys);
    }
}
