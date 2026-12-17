<?php

namespace App\Providers;

use App\Models\PasswordResetCode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePasswordResetRateLimiting();
    }

    // حدود طلبات استعادة كلمة المرور. عند تجاوز الحد: 429 بصيغة JSON مع seconds_remaining
    private function configurePasswordResetRateLimiting(): void
    {
        $tooManyAttempts = function (Request $request, array $headers) {
            $seconds = (int) ($headers['Retry-After'] ?? 60);

            return response()->json([
                'message'           => "محاولات كثيرة، جرّب بعد {$seconds} ثانية.",
                'seconds_remaining' => $seconds,
            ], 429, $headers);
        };

        // طلب كل 60 ثانية و5 في الساعة لكل بريد، و5 في الساعة لكل IP
        RateLimiter::for('password-forgot', function (Request $request) use ($tooManyAttempts) {
            $email = PasswordResetCode::normalizeEmail($request->input('email'));
            $emailKey = $email !== '' ? 'email:'.hash('sha256', $email) : 'ip:'.$request->ip();

            return [
                Limit::perMinute(1)->by('minute|'.$emailKey)->response($tooManyAttempts),
                Limit::perHour(5)->by('hour|'.$emailKey)->response($tooManyAttempts),
                Limit::perHour(5)->by('ip|'.$request->ip())->response($tooManyAttempts),
            ];
        });

        RateLimiter::for('password-verify', fn (Request $request) => Limit::perMinute(10)
            ->by('ip|'.$request->ip())
            ->response($tooManyAttempts));

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)
            ->by('ip|'.$request->ip())
            ->response($tooManyAttempts));
    }
}
