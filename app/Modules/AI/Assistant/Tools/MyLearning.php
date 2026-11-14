<?php

namespace App\Modules\AI\Assistant\Tools;

use App\Models\User;
use App\Modules\Learning\Services\LearningProfile;

class MyLearning extends StudentTool
{
    public function __construct(private LearningProfile $profile) {}

    public function name(): string
    {
        return 'my_learning';
    }

    public function description(): string
    {
        return "The student's learning pathway: score per course outcome (CO) vs class average this semester, weak outcomes to work on, and career-track fit.";
    }

    public function run(User $user, array $arguments): array
    {
        $student = $this->student($user);

        if ($student === null) {
            return [];
        }

        $profile = $this->profile->for($student);

        return [
            'courses' => collect($profile['courses'])->map(fn (array $c) => ['course' => $c['code'].' '.$c['title'], 'overall' => $c['overall'], 'attendance' => $c['attendance'], 'outcomes' => collect($c['outcomes'])->map(fn (array $o) => "{$o['code']}: {$o['score']}% (class {$o['class_average']}%) {$o['level']}")->all()])->all(),
            'weak_outcomes' => collect($profile['weak_outcomes'])->map(fn (array $o) => "{$o['course']} {$o['code']}: {$o['description']}")->all(),
            'career_goal' => $profile['goal'],
            'track_fit' => collect($profile['tracks'])->map(fn (array $t) => "{$t['label']}: ".($t['fit'] ?? 'not enough data'))->all(),
        ];
    }
}
