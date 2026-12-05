<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\CursorPaginationWithoutTiebreakerAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CursorPaginationTest\LogEntry;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(CursorPaginationWithoutTiebreakerAnalyzer::class)]
final class CursorPaginationWithoutTiebreakerAnalyzerTest extends TestCase
{
    private const int PAGE_SIZE = 50;

    private EntityManager $entityManager;

    private CursorPaginationWithoutTiebreakerAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $this->analyzer = new CursorPaginationWithoutTiebreakerAnalyzer(
            $this->entityManager,
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );
    }

    #[Test]
    public function a_cursor_on_a_date_alone_skips_rows_sharing_the_same_date(): void
    {
        $issues = $this->analyze($this->page()->andWhere('l.createdAt < :last')->orderBy('l.createdAt', 'DESC'));

        self::assertCount(1, $issues);
        self::assertSame(IssueType::CURSOR_PAGINATION_WITHOUT_TIEBREAKER->value, $issues[0]->getType());
        self::assertStringContainsString('cp_log_entry.createdAt', $issues[0]->getTitle());

        $code = $issues[0]->getSuggestion()?->getCode() ?? '';
        self::assertStringContainsString("addOrderBy('l.id', 'DESC')", $code);
        self::assertStringContainsString('l.createdAt = :lastCreatedAt AND l.id &lt; :lastId', $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sortsThatIdentifyARow(): iterable
    {
        yield 'the date, then the id' => ['l.createdAt DESC, l.id DESC'];
        yield 'the id alone' => ['l.id DESC'];
        yield 'a unique column' => ['l.reference ASC'];
        yield 'every column of a unique constraint' => ['l.channel ASC, l.sequence ASC'];
    }

    #[Test]
    #[DataProvider('sortsThatIdentifyARow')]
    public function a_sort_that_identifies_a_row_is_a_safe_cursor(string $orderBy): void
    {
        $first = strtok($orderBy, ' ');
        $qb = $this->page()->andWhere(sprintf('%s > :last', $first));
        foreach (explode(', ', $orderBy) as $item) {
            [$field, $direction] = explode(' ', $item);
            $qb->addOrderBy($field, $direction);
        }

        self::assertCount(0, $this->analyze($qb));
    }

    #[Test]
    public function part_of_a_unique_constraint_does_not_identify_a_row(): void
    {
        $issues = $this->analyze($this->page()->andWhere('l.channel > :last')->orderBy('l.channel', 'ASC'));

        self::assertCount(1, $issues);
    }

    #[Test]
    public function a_date_sort_without_a_cursor_condition_is_not_cursor_pagination(): void
    {
        self::assertCount(0, $this->analyze($this->page()->andWhere('l.channel = :channel')->orderBy('l.createdAt', 'DESC')));
    }

    #[Test]
    public function an_offset_page_is_left_to_the_offset_analyzers(): void
    {
        $qb = $this->page()->andWhere('l.createdAt < :last')->orderBy('l.createdAt', 'DESC')->setFirstResult(self::PAGE_SIZE);

        self::assertCount(0, $this->analyze($qb));
    }

    #[Test]
    public function a_query_without_limit_is_not_a_page(): void
    {
        $qb = $this->page()->andWhere('l.createdAt < :last')->orderBy('l.createdAt', 'DESC')->setMaxResults(null);

        self::assertCount(0, $this->analyze($qb));
    }

    private function page(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('l')
            ->from(LogEntry::class, 'l')
            ->setMaxResults(self::PAGE_SIZE);
    }

    /**
     * @return list<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyze(QueryBuilder $qb): array
    {
        $sql = $qb->getQuery()->getSQL();
        self::assertIsString($sql);

        return array_values($this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql)->build())->toArray());
    }
}
