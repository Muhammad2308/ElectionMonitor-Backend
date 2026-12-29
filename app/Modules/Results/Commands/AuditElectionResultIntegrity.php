<?php

namespace App\Modules\Results\Commands;

use App\Modules\Results\Models\ElectionResult;
use Illuminate\Console\Command;

class AuditElectionResultIntegrity extends Command
{
    protected $signature = 'results:audit-integrity
                            {--status= : Limit the audit to one status (pending, verified or rejected)}';

    protected $description = 'Report EC08 results whose stored summary figures violate the EC08 invariants';

    public function handle(): int
    {
        $status = $this->option('status');

        if ($status !== null && ! in_array($status, [
            ElectionResult::STATUS_PENDING,
            ElectionResult::STATUS_VERIFIED,
            ElectionResult::STATUS_REJECTED,
        ], true)) {
            $this->error("Unknown status [{$status}]. Use pending, verified or rejected.");

            return self::FAILURE;
        }

        /** @var list<array{0: ElectionResult, 1: list<string>}> $violations */
        $violations = [];

        ElectionResult::query()
            ->with('pollingUnit')
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderBy('id')
            ->chunkById(200, function ($results) use (&$violations): void {
                foreach ($results as $result) {
                    $problems = $result->integrityViolations();
                    if ($problems !== []) {
                        $violations[] = [$result, $problems];
                    }
                }
            });

        if ($violations === []) {
            $this->info('No EC08 integrity violations found.');

            return self::SUCCESS;
        }

        $this->warn(count($violations) . ' EC08 result(s) violate the invariants:');

        $this->table(
            ['ID', 'Status', 'Polling unit', 'Accredited', 'Valid', 'Rejected', 'Cast', 'Problem'],
            array_map(fn (array $entry) => [
                $entry[0]->id,
                $entry[0]->status,
                $entry[0]->pollingUnit?->pu_code ?? '-',
                $entry[0]->accredited_voters ?? '-',
                $entry[0]->total_valid_votes ?? '-',
                $entry[0]->rejected_ballots ?? '-',
                $entry[0]->total_votes_cast ?? '-',
                implode(' ', $entry[1]),
            ], $violations)
        );

        return self::FAILURE;
    }
}
