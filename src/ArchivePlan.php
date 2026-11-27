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
     */
    public function __construct(
        public array $copy,
        public array $zipYears,
        public array $remove,
    ) {
    }

    /**
     * @return bool
     */
    public function isEmpty(): bool
    {
        return $this->copy === [] && $this->zipYears === [] && $this->remove === [];
    }
}
