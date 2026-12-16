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

class MissingIndexIssue extends AbstractIssue
{
    public function __construct(array $data)
    {
        parent::__construct(array_merge([
            'type'        => IssueType::MISSING_INDEX,
            'title'       => 'Missing Index Detected',
            'description' => sprintf(
                'A query on table <code>%s</code> scanned %d rows without a usable index. The scan cost grows with the table size.',
                htmlspecialchars((string) ($data['table'] ?? 'N/A'), ENT_NOQUOTES),
                $data['rows_scanned'] ?? 0,
            ),
            'severity' => $data['severity'] ?? 'warning',
        ], $data));
    }

    #[\Override]
    public static function supportedTypes(): array
    {
        return [
            IssueType::MISSING_INDEX->value,
        ];
    }

    public function getCategory(): IssueCategory
    {
        return IssueCategory::PERFORMANCE;
    }
}
