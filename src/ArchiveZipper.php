<?php

declare(strict_types=1);

namespace BOA\API;

use RuntimeException;
use ZipArchive;

/**
 * アーカイブの Releases に添付する、年ごとの zip（v1-YYYY.zip）を作る
 *
 * @author shimomo
 */
final class ArchiveZipper
{
    /**
     * $versionDirectory（例: …/docs/v1）の $year/*.json を、$year/YYYYMMDD.json という名前で $zipPath に入れる。
     * 既存の $zipPath は置き換える
     *
     * @param non-empty-string $versionDirectory
     * @param int $year
     * @param non-empty-string $zipPath
     * @return positive-int 入れたファイルの数
     * @throws \RuntimeException
     */
    public static function create(string $versionDirectory, int $year, string $zipPath): int
    {
        $files = glob(rtrim($versionDirectory, '/') . "/{$year}/{$year}[0-9][0-9][0-9][0-9].json");

        if ($files === false || $files === []) {
            throw new RuntimeException("No JSON files to zip: {$versionDirectory}/{$year}");
        }

        sort($files);

        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            throw new RuntimeException("Failed to open zip: {$zipPath} (code {$opened})");
        }

        foreach ($files as $file) {
            if (!$zip->addFile($file, "{$year}/" . basename($file))) {
                $zip->close();

                throw new RuntimeException("Failed to add to zip: {$file}");
            }
        }

        if (!$zip->close()) {
            throw new RuntimeException("Failed to write zip: {$zipPath}");
        }

        return count($files);
    }
}
