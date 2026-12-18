<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Issue;

use AhmedBhs\DoctrineDoctor\ValueObject\IssueCategory;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;

/**
 * Represents a performance issue detected by Doctrine Doctor.
 * Performance issues are patterns that negatively impact query performance,
 * database efficiency, or application response time.
 */
class PerformanceIssue extends AbstractIssue
{
    public function __construct(array $data)
    {
        parent::__construct(array_merge([
            'type'        => IssueType::PERFORMANCE,
            'title'       => 'Performance Issue',
            'description' => 'Performance can be improved.',
            'severity'    => $data['severity'] ?? 'warning',
        ], $data));
    }

    #[\Override]
    public static function supportedTypes(): array
    {
        return [
            IssueType::PERFORMANCE->value,
            IssueType::SET_MAX_RESULTS_WITH_COLLECTION_JOIN->value,
            IssueType::CARTESIAN_PRODUCT->value,
            IssueType::CARTESIAN_PRODUCT_RISK->value,
            IssueType::UNUSED_EAGER_LOAD->value,
            IssueType::AGGREGATION_WITH_INNER_JOIN->value,
            IssueType::DTO_HYDRATION->value,
            IssueType::FLUSH_IN_LOOP_CODE->value,
            IssueType::COLLECTION_FILTERED_IN_PHP->value,
            IssueType::COLLECTION_COUNTED_IN_PHP->value,
            IssueType::IDENTICAL_QUERY_REPEATED->value,
            IssueType::AGGREGATE_IN_PHP->value,
            IssueType::COLLECTION_DELETE_REINSERT->value,
            IssueType::REDUNDANT_INDEX->value,
            IssueType::LARGE_IN_LIST->value,
            IssueType::ORDER_BY_RANDOM->value,
            IssueType::HAVING_WITHOUT_AGGREGATE->value,
            IssueType::COUNT_INSTEAD_OF_EXISTS->value,
        ];
    }

    public function getCategory(): IssueCategory
    {
        return IssueCategory::PERFORMANCE;
    }
}
