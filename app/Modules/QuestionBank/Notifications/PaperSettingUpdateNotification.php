<?php

namespace App\Modules\QuestionBank\Notifications;

use App\Modules\Communication\Enums\NotificationCategory;
use App\Modules\Communication\Notifications\EventNotification;

/**
 * Progress on a paper-setting request: a setter submitted (to the HOD), or a reminder (to setters still working).
 */
class PaperSettingUpdateNotification extends EventNotification
{
    public static function templateKey(): string
    {
        return 'qbank.paper_setting_update';
    }

    public static function category(): NotificationCategory
    {
        return NotificationCategory::Academic;
    }

    public static function description(): string
    {
        return 'Paper-setting progress: a setter submitted questions, or a reminder before the deadline.';
    }

    public static function placeholders(): array
    {
        return ['app_name', 'name', 'title', 'course', 'message'];
    }

    public static function defaultTemplates(): array
    {
        return [
            'database' => ['subject' => 'Paper setting · {{ course }}', 'body' => '{{ message }}'],
            'mail' => ['subject' => 'Paper setting: {{ title }} ({{ course }})', 'body' => "Hello {{ name }},\n\n{{ message }}\n\nThis request is confidential."],
        ];
    }
}
