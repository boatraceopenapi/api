<?php

declare(strict_types=1);

namespace BOA\API\Tests;

use BOA\API\ArchiveZipper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

/**
 * @author shimomo
 */
final class ArchiveZipperTest extends TestCase
{
    /**
     * @var non-empty-string
     */
    private string $tempDir;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/archive_zipper_test_' . bin2hex(random_bytes(8));

        foreach (['/v1/2025', '/v1/2026'] as $directory) {
            if (!mkdir($this->tempDir . $directory, 0755, true) && !is_dir($this->tempDir . $directory)) {
                $this->fail('Failed to create temp dir: ' . $this->tempDir . $directory);
            }
        }

        file_put_contents($this->tempDir . '/v1/2025/20250101.json', '{"a":1}');
        file_put_contents($this->tempDir . '/v1/2025/20250102.json', '{"b":2}');
        file_put_contents($this->tempDir . '/v1/2026/20260101.json', '{"c":3}');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tempDir));

        parent::tearDown();
    }

    /**
     * zip の中は URL と同じ並び（YYYY/YYYYMMDD.json）にする
     *
     * @return void
     */
    #[Test]
    public function createZipsOneYearWithYearPrefixedNames(): void
    {
        $zipPath = $this->tempDir . '/v1-2025.zip';

        $count = ArchiveZipper::create($this->tempDir . '/v1', 2025, $zipPath);

        $this->assertSame(2, $count);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame(2, $zip->numFiles);

        $names = [$zip->getNameIndex(0), $zip->getNameIndex(1)];
        sort($names);

        $this->assertSame(['2025/20250101.json', '2025/20250102.json'], $names);
        $this->assertSame('{"a":1}', $zip->getFromName('2025/20250101.json'));
        $zip->close();
    }

    /**
     * 取り直した年の zip を作り直すときは、前の zip を残さずに置き換える
     *
     * @return void
     */
    #[Test]
    public function createOverwritesExistingZip(): void
    {
        $zipPath = $this->tempDir . '/v1-2025.zip';
        file_put_contents($zipPath, 'not a zip');

        ArchiveZipper::create($this->tempDir . '/v1', 2025, $zipPath);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $this->assertSame(2, $zip->numFiles);
        $zip->close();
    }

    /**
     * @return void
     */
    #[Test]
    public function createFailsWhenYearHasNoFiles(): void
    {
        $this->expectException(RuntimeException::class);

        ArchiveZipper::create($this->tempDir . '/v1', 2019, $this->tempDir . '/v1-2019.zip');
    }
}
