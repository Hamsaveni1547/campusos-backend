<?php

namespace App\Modules\QuestionBank\Notifications;

use App\Modules\Communication\Enums\NotificationCategory;
use App\Modules\Communication\Notifications\EventNotification;

/**
 * Intimation to a faculty member chosen to set questions for a paper.
 */
class PaperSettingNotification extends EventNotification
{
    public static function templateKey(): string
    {
        return 'qbank.paper_setting';
    }

    public static function category(): NotificationCategory
    {
        return NotificationCategory::Academic;
    }

    public static function description(): string
    {
        return 'Sent to faculty chosen to set questions for a question paper.';
    }

    public static function placeholders(): array
    {
        return ['app_name', 'name', 'title', 'course', 'deadline', 'by'];
    }

    public static function defaultTemplates(): array
    {
        return [
            'database' => ['subject' => 'Paper setting: {{ course }}', 'body' => '{{ by }} has asked you to set questions for "{{ title }}" ({{ course }}) by {{ deadline }}.'],
            'mail' => ['subject' => 'Please set questions for {{ course }} by {{ deadline }}', 'body' => "Hello {{ name }},\n\n{{ by }} has chosen you as a paper setter for \"{{ title }}\" ({{ course }}).\n\nAdd your questions unit-wise with marks, course outcome and weightage, and submit them by {{ deadline }}.\n\nThis request is confidential."],
        ];
    }
}
