<?php

declare(strict_types=1);

namespace BOA\API;

/**
 * ArchivePlanner::plan() が決めた、1 回の run でやること
 *
 * @author shimomo
 */
final readonly class ArchivePlan
{
    /**
     * @param list<non-empty-string> $copy アーカイブにコピーするパス（昇順）
     * @param list<int> $zipYears zip を作る（作り直す）年（昇順）
     * @param list<non-empty-string> $remove 本 API から消すパス（昇順）
     * @param list<int> $pagesRemoveYears アーカイブの Pages から外す年（昇順）。Y−7 年以前で、アーカイブにファイルがある年
     * @param list<int> $missingZipYears 2020〜Y−7 年のうち、アーカイブにファイルも Release の zip もない年（昇順）。失敗の印
     * @param list<int> $incompleteYears zip を作るべきなのに、日がそろっていない年（昇順）。失敗の印。$zipYears には入れない
     */
    public function __construct(
        public array $copy,
        public array $zipYears,
        public array $remove,
        public array $pagesRemoveYears,
        public array $missingZipYears,
        public array $incompleteYears,
    ) {
    }

    /**
     * 作業がないかどうか。$missingZipYears と $incompleteYears は失敗の印で、作業ではないので見ない
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return $this->copy === []
            && $this->zipYears === []
            && $this->remove === []
            && $this->pagesRemoveYears === [];
    }
}
