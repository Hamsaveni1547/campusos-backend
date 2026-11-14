<?php

namespace App\Modules\Learning\Authorization;

use App\Shared\Authorization\PermissionProvider;

class LearningPermissions implements PermissionProvider
{
    public const PathwayUse = 'learning.pathway.use';

    public const InsightsView = 'learning.insights.view';

    public static function module(): string
    {
        return 'learning';
    }

    public static function permissions(): array
    {
        return [
            self::PathwayUse => ['description' => 'Use my learning pathway: strengths by course outcome, study plans, quick quizzes, career track'],
            self::InsightsView => ['description' => 'See learning pathways of students you teach or mentor, and weak outcomes of your classes'],
        ];
    }
}
