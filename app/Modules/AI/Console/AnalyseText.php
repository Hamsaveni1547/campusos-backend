<?php

namespace App\Modules\AI\Console;

use App\Modules\AI\Services\AiGateway;
use App\Modules\AI\Services\TextAnalytics;
use App\Modules\Institution\Models\Institution;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Console\Command;
use Throwable;

/**
 * Nightly: tags new feedback comments and complaints with sentiment, language and topics.
 */
class AnalyseText extends Command
{
    protected $signature = 'ai:analyse-text {--max=200 : Most texts per college per run}';

    protected $description = 'Tag new feedback comments and complaints with sentiment and topics';

    public function handle(CurrentInstitution $currentInstitution): int
    {
        $total = 0;

        Institution::query()->each(function (Institution $institution) use ($currentInstitution, &$total): void {
            $currentInstitution->runAs($institution, function () use (&$total): void {
                if (! app(AiGateway::class)->enabled('feedback')) {
                    return;
                }

                try {
                    $total += app(TextAnalytics::class)->analysePending(null, (int) $this->option('max'));
                } catch (Throwable $e) {
                    $this->warn($e->getMessage());
                }
            });
        });

        $this->info("Tagged {$total} text(s).");

        return self::SUCCESS;
    }
}
