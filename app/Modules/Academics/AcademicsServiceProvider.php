<?php

namespace App\Modules\Academics;

use App\Modules\Academics\Models\SyllabusDocument;
use App\Modules\Academics\Policies\SyllabusDocumentPolicy;
use App\Shared\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AcademicsServiceProvider extends ServiceProvider
{
    public function boot(SettingsRegistry $settings): void
    {
        Gate::policy(SyllabusDocument::class, SyllabusDocumentPolicy::class);

        $settings->register('academics', 'Academics', [
            'max_weekly_hours' => [
                'type' => 'int',
                'default' => 18,
                'rules' => ['integer', 'min:0', 'max:60'],
                'label' => 'Maximum weekly teaching hours per teacher (0 = no limit; a teacher can have their own limit)',
            ],
            'max_daily_hours' => [
                'type' => 'int',
                'default' => 6,
                'rules' => ['integer', 'min:0', 'max:12'],
                'label' => 'Maximum teaching periods per day per teacher (0 = no limit; a teacher can have their own limit)',
            ],
            'max_credits_per_term' => [
                'type' => 'int',
                'default' => 30,
                'rules' => ['integer', 'min:0', 'max:60'],
                'label' => 'Maximum credits a student can register for in a term (0 = no limit)',
            ],
        ]);
    }
}
