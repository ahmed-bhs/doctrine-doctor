<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\AiMate\Capability;

use AhmedBhs\DoctrineDoctor\AiMate\DoctrineDoctorMcpSanitizer;
use AhmedBhs\DoctrineDoctor\AiMate\PendingAnalysisRunnerInterface;
use AhmedBhs\DoctrineDoctor\Collector\AnalysisResultStore;
use AhmedBhs\DoctrineDoctor\Collector\DoctrineDoctorDataCollector;
use Mcp\Capability\Attribute\McpTool;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;
use function implode;
use function sprintf;

final readonly class DoctrineDoctorIssuesTool
{
    private const string DESCRIPTION = 'List Doctrine ORM issues detected by Doctrine Doctor for a single Symfony '
        . 'Profiler request (one captured HTTP request). Covers runtime performance '
        . '(N+1 queries, slow queries, missing indexes, excessive hydration), security '
        . '(DQL/SQL injection, sensitive data exposure), integrity (cascade, mapping, '
        . 'embeddables, type mismatches), and configuration. If no token is provided, '
        . 'uses the latest profiler request. Filter by category (performance, security, '
        . 'integrity, configuration) or severity (critical, warning, info).';

    public function __construct(
        private ProfilerDataProvider $dataProvider,
        private DoctrineDoctorMcpSanitizer $sanitizer,
        private ?PendingAnalysisRunnerInterface $pendingAnalysisRunner = null,
        private ?AnalysisResultStore $resultStore = null,
    ) {
    }

    // MateTool: Mate 0.13 and later. McpTool: Mate 0.12 and earlier (mcp/sdk).
    /**
     * @return array<string, mixed>
     */
    #[MateTool(
        name: 'doctrine-doctor-issues',
        title: 'Doctrine Doctor issues',
        description: self::DESCRIPTION,
    )]
    #[McpTool('doctrine-doctor-issues', self::DESCRIPTION)]
    public function getIssues(
        ?string $token = null,
        ?string $category = null,
        ?string $severity = null,
        int $limit = 20,
        bool $includeQueries = false,
    ): array {
        $collector = $this->getCollector($token);

        if (!$collector instanceof DoctrineDoctorDataCollector) {
            return $collector;
        }

        $collector->resolvePendingAnalysis($this->resultStore);

        if ($collector->isAnalysisPending()) {
            $collector = $this->runPendingAnalysis($token ?? $this->getLatestToken(), $collector);

            if ($collector->isAnalysisPending()) {
                return [
                    'analysis_pending' => true,
                    'hint' => sprintf(
                        'The queries of this request have not been analyzed yet. Open the request in the Symfony profiler, '
                        . 'or run "bin/console doctrine:doctor:analyze-profile %s", then call this tool again.',
                        $token ?? $this->getLatestToken(),
                    ),
                    'stats' => $collector->getStats(),
                    'issues' => [],
                ];
            }
        }

        return [
            'stats' => $collector->getStats(),
            'issues' => $this->sanitizer->sanitizeIssues(
                array_values($collector->getIssues()),
                category: $category,
                severity: $severity,
                limit: $limit,
                includeQueries: $includeQueries,
            ),
        ];
    }

    /**
     * Analyze the profile in the application, then read the stored result.
     */
    private function runPendingAnalysis(?string $token, DoctrineDoctorDataCollector $collector): DoctrineDoctorDataCollector
    {
        if (null === $token || null === $this->pendingAnalysisRunner || !$this->pendingAnalysisRunner->run($token)) {
            return $collector;
        }

        $collector->resolvePendingAnalysis($this->resultStore);

        return $collector;
    }

    private function getLatestToken(): ?string
    {
        return $this->dataProvider->getLatestProfile()?->getToken();
    }

    /**
     * @return DoctrineDoctorDataCollector|array<string, mixed>
     */
    private function getCollector(?string $token): DoctrineDoctorDataCollector|array
    {
        if (null === $token) {
            $latest = $this->dataProvider->getLatestProfile();

            if (null === $latest) {
                return ['error' => 'No profiler profiles found'];
            }

            $token = $latest->getToken();
        }

        $profileData = $this->dataProvider->findProfile($token);

        if (null === $profileData) {
            return ['error' => sprintf('Profile not found for token: %s', $token)];
        }

        $collectors = $profileData->getProfile()->getCollectors();

        foreach ($collectors as $collector) {
            if (
                'doctrine_doctor' === $collector->getName()
                && $collector instanceof DoctrineDoctorDataCollector
            ) {
                return $collector;
            }
        }

        return [
            'error' => sprintf(
                'doctrine_doctor collector not found in profile %s. Available collectors: %s',
                $token,
                implode(', ', array_map(
                    static fn (DataCollectorInterface $collector): string => $collector->getName(),
                    $collectors,
                )),
            ),
        ];
    }
}
