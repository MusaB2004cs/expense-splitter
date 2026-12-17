<?php

use App\Models\PasswordResetCode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// حذف رموز استعادة كلمة المرور المنتهية كل ساعة
// (يعمل مع المجدول: محلياً php artisan schedule:work، وفي الإنتاج cron يشغّل php artisan schedule:run كل دقيقة)
Schedule::command('model:prune', ['--model' => [PasswordResetCode::class]])->hourly();
