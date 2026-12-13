<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FinanceIntegrityAuditService;
use Illuminate\Console\Command;

class FinanceAuditIntegrityCommand extends Command
{
    protected $signature = 'finance:audit-integrity {--json : Output full machine-readable JSON audit payload}';

    protected $description = 'Run read-only financial integrity invariant checks across invoices, payments, allocations, accounts, and reconciliation records';

    public function handle(FinanceIntegrityAuditService $auditService): int
    {
        $report = $auditService->runAudit();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report['issues_count'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->info(sprintf(
            'Finance Integrity Audit [%s] — %d/%d checks passed, %d critical issue(s), %d warning(s)',
            strtoupper((string) $report['status']),
            $report['passed_checks'],
            $report['total_checks'],
            $report['issues_count'],
            $report['warnings_count']
        ));

        foreach ($report['checks'] as $check) {
            $tag = match ($check['status']) {
                'pass' => 'PASS',
                'warning' => 'WARN',
                default => 'FAIL',
            };
            $this->line(sprintf('  [%s] %s (count=%d): %s', $tag, $check['label'], $check['count'], $check['message']));
        }

        return $report['issues_count'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
