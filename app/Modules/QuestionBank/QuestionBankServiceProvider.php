<?php

namespace App\Modules\QuestionBank;

use App\Modules\Communication\Support\NotificationTemplateRegistry;
use App\Modules\QuestionBank\Notifications\PaperSettingNotification;
use App\Modules\QuestionBank\Notifications\PaperSettingUpdateNotification;
use App\Shared\Settings\SettingsRegistry;
use Illuminate\Support\ServiceProvider;

class QuestionBankServiceProvider extends ServiceProvider
{
    public function boot(SettingsRegistry $settings, NotificationTemplateRegistry $templates): void
    {
        $templates->register(PaperSettingNotification::class);
        $templates->register(PaperSettingUpdateNotification::class);

        $settings->register('qbank', 'Question papers', [
            'release_minutes_before' => ['type' => 'int', 'default' => 30, 'rules' => ['integer', 'min:0', 'max:1440'], 'label' => 'Minutes before the exam when a sealed paper can be opened'],
        ]);
    }
}
