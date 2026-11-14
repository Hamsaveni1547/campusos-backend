<?php

namespace App\Modules\Mentoring;

use App\Modules\Mentoring\Console\ScoreStudentRisk;
use Illuminate\Support\ServiceProvider;

class MentoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ScoreStudentRisk::class]);
        }
    }
}
