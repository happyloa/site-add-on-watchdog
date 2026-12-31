<?php

use Watchdog\Admin\RiskSorter;
use Watchdog\Models\Risk;

class RiskSorterTest extends TestCase
{
    public function testSortsSemanticVersionsAndPlacesMissingLast(): void
    {
        $risks = [
            new Risk('missing', 'Missing', 'N/A', null, ['Unknown']),
            new Risk('newer', 'Newer', '2.10.0', '3.0.0', ['Update']),
            new Risk('older', 'Older', '2.9.0', '3.0.0', ['Update']),
        ];

        $sorted = (new RiskSorter())->sort($risks, 'local', 'asc');

        self::assertSame(['older', 'newer', 'missing'], array_map(
            static fn (Risk $risk): string => $risk->pluginSlug,
            $sorted
        ));
    }

    public function testSortsByCombinedRiskSignalCount(): void
    {
        $low = new Risk('low', 'Low', '1.0.0', '1.1.0', ['Update']);
        $high = new Risk(
            'high',
            'High',
            '1.0.0',
            '2.0.0',
            ['Update', 'Security'],
            ['vulnerabilities' => [['title' => 'CVE']]]
        );

        $sorted = (new RiskSorter())->sort([$low, $high], 'risk_count', 'desc');

        self::assertSame(['high', 'low'], array_map(
            static fn (Risk $risk): string => $risk->pluginSlug,
            $sorted
        ));
    }

    public function testPriorityPutsSecurityProblemsFirst(): void
    {
        $vulnerable = static fn (string $slug, ?float $score): Risk => new Risk($slug, $slug, '1.0', '1.1', ['x'], [
            'vulnerabilities' => [['title' => 'Issue', 'cvss_score' => $score]],
        ]);
        $closed = static fn (string $slug, string $reason): Risk => new Risk($slug, $slug, '1.0', null, ['x'], [
            'closed' => ['date' => '2026-01-01', 'reason' => $reason, 'reason_text' => $reason],
        ]);
        $sorter = new RiskSorter();
        $sorted = $sorter->sort([
            new Risk('update', 'update', '1.0.0', '1.1.0', ['x']),
            $closed('closed-author', 'author-request'),
            $vulnerable('medium', 5.0),
            new Risk('behind', 'behind', '1.0.0', '1.4.0', ['x', 'y']),
            $closed('closed-security', 'security-issue'),
            $vulnerable('severe', 9.8),
            new Risk('skipped-fix', 'skipped-fix', '1.0', '1.1', ['x', 'y'], ['security_release' => '1.1']),
        ], 'priority', 'desc');

        self::assertSame(
            ['severe', 'medium', 'skipped-fix', 'closed-security', 'behind', 'closed-author', 'update'],
            array_map(static fn (Risk $risk): string => $risk->pluginSlug, $sorted)
        );
        self::assertSame(
            ['security', 'security', 'security', 'security', 'attention', 'attention', 'update'],
            array_map([$sorter, 'level'], $sorted)
        );
    }

    public function testUnknownSortKeyPreservesInputOrder(): void
    {
        $first = new Risk('first', 'First', '1.0.0', null, ['Risk']);
        $second = new Risk('second', 'Second', '1.0.0', null, ['Risk']);

        self::assertSame([$first, $second], (new RiskSorter())->sort([$first, $second], 'unknown', 'asc'));
    }
}
