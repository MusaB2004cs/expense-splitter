<?php

namespace App\Http\Controllers;

use App\Mail\PasswordChangedMail;
use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordResetController extends Controller
{
    // أقل مدة لرد "نسيت كلمة المرور" (بالميكروثانية)، حتى يكون زمن الرد متقارباً سواء كان البريد مسجّلاً أو لا
    private const FORGOT_MIN_DURATION_US = 300_000;

    private const EMAIL_RULES = ['required', 'string', 'email', 'max:255'];

    private const MESSAGES = [
        'email.required'       => 'اكتب الإيميل.',
        'email.string'         => 'اكتب إيميل صحيح.',
        'email.email'          => 'اكتب إيميل صحيح.',
        'email.max'            => 'اكتب إيميل صحيح.',
        'code.required'        => 'اكتب الرمز.',
        'code.string'          => 'الرمز لازم يكون 6 أرقام.',
        'code.regex'           => 'الرمز لازم يكون 6 أرقام.',
        'reset_token.required' => 'الطلب انتهى أو ما عاد صالح، اطلب رمز جديد.',
        'reset_token.string'   => 'الطلب انتهى أو ما عاد صالح، اطلب رمز جديد.',
        'password.required'    => 'اكتب كلمة المرور.',
        'password.string'      => 'كلمة المرور مو صالحة.',
        'password.min'         => 'كلمة المرور لازم تكون 8 خانات على الأقل.',
        'password.regex'       => 'كلمة المرور لازم يكون فيها حروف وأرقام.',
        'password.confirmed'   => 'التأكيد ما يطابق كلمة المرور.',
    ];

    /**
     * نسيت كلمة المرور: طلب رمز
     *
     * يرسل رمزاً من 6 أرقام إلى البريد إذا كان مسجّلاً (صالح 10 دقائق). الرد نفسه دائماً سواء كان البريد مسجّلاً أو لا،
     * حتى لا يمكن معرفة البريد الذي له حساب. الحد: طلب كل 60 ثانية و5 طلبات في الساعة لكل بريد، و5 في الساعة لكل IP.
     * @group Auth
     * @unauthenticated
     */
    public function forgot(Request $request, Timebox $timebox): JsonResponse
    {
        $request->validate(['email' => self::EMAIL_RULES], self::MESSAGES);

        $email = PasswordResetCode::normalizeEmail($request->input('email'));

        $timebox->call(function () use ($email) {
            // رمز جديد = عدّاد محاولات جديد
            RateLimiter::clear(PasswordResetCode::attemptsKeyWithoutCode($email));

            $user = $this->findUser($email);

            if (! $user) {
                return;
            }

            $code = PasswordResetCode::generateCode();

            DB::transaction(function () use ($user, $email, $code) {
                // طلب رمز جديد يُبطل كل الرموز والتوكنات السابقة لهذا المستخدم
                PasswordResetCode::where('user_id', $user->id)->delete();

                PasswordResetCode::create([
                    'user_id'    => $user->id,
                    'email'      => $email,
                    'code_hash'  => PasswordResetCode::hashCode($email, $code),
                    'expires_at' => now()->addMinutes(PasswordResetCode::CODE_TTL_MINUTES),
                ]);
            });

            // الرسالة ShouldQueue. مع طابور فعلي (database / redis…) الإرسال مجرد إدراج سريع في الطابور هنا داخل
            // الـ timebox، فيتساوى زمن الرد للحساب الموجود وغير الموجود على أي خادم PHP. بدون طابور (sync) تُرسل
            // مباشرة، فتؤجَّل لما بعد الرد حتى لا يظهر زمن الاتصال بخادم البريد.
            $mail = new PasswordResetCodeMail($code, $user->name);

            if ($this->queueIsSync()) {
                defer(fn () => Mail::to($user)->send($mail));

                return;
            }

            try {
                Mail::to($user)->send($mail);
            } catch (Throwable $e) {
                report($e); // الرد نفسه في كل الأحوال؛ الخطأ يُسجَّل للمشرف (حمولة الطابور مشفّرة، فلا يظهر الرمز)
            }
        }, self::FORGOT_MIN_DURATION_US);

        return response()->json([
            'message'    => 'إذا كان الإيميل مسجّل عندنا، بيوصلك رمز من 6 أرقام.',
            'expires_in' => PasswordResetCode::CODE_TTL_MINUTES * 60,
        ]);
    }

    /**
     * نسيت كلمة المرور: التحقق من الرمز
     *
     * إذا كان الرمز صحيحاً يرجع reset_token صالحاً 15 دقيقة ولمرة واحدة. الرمز الخاطئ يرجع 422 مع attempts_left،
     * وبعد 5 محاولات خاطئة يُبطل الرمز ويلزم طلب رمز جديد.
     * @group Auth
     * @unauthenticated
     */
    public function verifyCode(Request $request): JsonResponse
    {
        // نقبل الأرقام العربية (٠-٩) والفارسية أيضاً
        if (is_string($request->input('code'))) {
            $request->merge(['code' => $this->toAsciiDigits($request->input('code'))]);
        }

        $request->validate([
            'email' => self::EMAIL_RULES,
            'code'  => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ], self::MESSAGES);

        $email = PasswordResetCode::normalizeEmail($request->input('email'));

        $resetCode = PasswordResetCode::where('email', $email)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        // لا يوجد رمز صالح (بريد غير مسجّل، أو الرمز انتهى أو استُخدم): نفس رد الرمز الخاطئ بعدّاد خاص به،
        // حتى لا يكشف هذا المسار أي بريد له حساب
        if (! $resetCode) {
            $hits = RateLimiter::hit(
                PasswordResetCode::attemptsKeyWithoutCode($email),
                PasswordResetCode::CODE_TTL_MINUTES * 60,
            );

            return $this->invalidCode(PasswordResetCode::MAX_ATTEMPTS - $hits);
        }

        // حجز المحاولة ذرياً قبل المقارنة، فلا تتجاوز الطلبات المتوازية الحد
        $claimed = PasswordResetCode::whereKey($resetCode->id)
            ->whereNull('used_at')
            ->where('attempts', '<', PasswordResetCode::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($claimed === 0) {
            return $this->invalidCode(0);
        }

        if (! hash_equals($resetCode->code_hash, PasswordResetCode::hashCode($email, $request->input('code')))) {
            $attempts = PasswordResetCode::whereKey($resetCode->id)->value('attempts') ?? PasswordResetCode::MAX_ATTEMPTS;

            return $this->invalidCode(PasswordResetCode::MAX_ATTEMPTS - $attempts);
        }

        $token = Str::random(64);

        $marked = PasswordResetCode::whereKey($resetCode->id)
            ->whereNull('used_at')
            ->update([
                'used_at'                => now(),
                'reset_token_hash'       => PasswordResetCode::hashToken($token),
                'reset_token_expires_at' => now()->addMinutes(PasswordResetCode::TOKEN_TTL_MINUTES),
            ]);

        // طلب متزامن استخدم نفس الرمز قبلنا
        if ($marked === 0) {
            return $this->invalidCode(0);
        }

        return response()->json([
            'message'     => 'الرمز صحيح، اختر كلمة مرور جديدة.',
            'reset_token' => $token,
            'expires_in'  => PasswordResetCode::TOKEN_TTL_MINUTES * 60,
        ]);
    }

    /**
     * نسيت كلمة المرور: تعيين كلمة مرور جديدة
     *
     * يغيّر كلمة المرور باستخدام reset_token، ويسجّل خروج المستخدم من كل الأجهزة (يحذف كل توكنات الدخول).
     * لا يسجّل الدخول تلقائياً: يدخل المستخدم بكلمة المرور الجديدة.
     * @group Auth
     * @unauthenticated
     */
    public function reset(Request $request): JsonResponse
    {
        $request->validate([
            'email'       => self::EMAIL_RULES,
            'reset_token' => ['required', 'string'],
            'password'    => ['required', 'string', 'min:8', 'regex:/\pL/u', 'regex:/\pN/u', 'confirmed'],
        ], self::MESSAGES);

        $email = PasswordResetCode::normalizeEmail($request->input('email'));
        $user = $this->findUser($email);

        $resetCode = $user
            ? PasswordResetCode::where('user_id', $user->id)
                ->whereNotNull('reset_token_hash')
                ->whereNull('reset_token_used_at')
                ->where('reset_token_expires_at', '>', now())
                ->latest('id')
                ->first()
            : null;

        if (! $resetCode || ! hash_equals($resetCode->reset_token_hash, PasswordResetCode::hashToken($request->input('reset_token')))) {
            return $this->invalidToken();
        }

        // يُفحص بعد التأكد من التوكن فقط، حتى لا يصير هذا الرد وسيلة لتخمين كلمة المرور الحالية
        if (Hash::check($request->input('password'), $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['هذي نفس كلمة المرور الحالية، اختر وحدة جديدة.'],
            ]);
        }

        $changed = DB::transaction(function () use ($resetCode, $user, $request) {
            // استهلاك التوكن ذرياً: طلبان متزامنان بنفس التوكن لا ينجحان معاً
            $consumed = PasswordResetCode::whereKey($resetCode->id)
                ->whereNull('reset_token_used_at')
                ->update(['reset_token_used_at' => now()]);

            if ($consumed === 0) {
                return false;
            }

            $user->forceFill([
                'password'       => Hash::make($request->input('password')),
                'remember_token' => Str::random(60),
            ])->save();

            // تسجيل الخروج من كل الأجهزة
            $user->tokens()->delete();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            PasswordResetCode::where('user_id', $user->id)->delete();

            return true;
        });

        if (! $changed) {
            return $this->invalidToken();
        }

        event(new PasswordReset($user));

        $mail = new PasswordChangedMail($user->name);
        defer(fn () => Mail::to($user)->send($mail));

        return response()->json([
            'message' => 'تغيّرت كلمة المرور، سجّل دخولك بالجديدة.',
        ]);
    }

    // نفس مطابقة تسجيل الدخول (بدون فرق بين الأحرف الكبيرة والصغيرة) على أي قاعدة بيانات
    private function findUser(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [$email])->first();
    }

    // هل الطابور الافتراضي ينفّذ المهام فوراً داخل الطلب (sync، بدون worker)؟
    private function queueIsSync(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver', 'sync') === 'sync';
    }

    private function invalidCode(int $attemptsLeft): JsonResponse
    {
        $attemptsLeft = max(0, $attemptsLeft);

        $message = $attemptsLeft > 0
            ? 'الرمز غلط أو انتهى.'
            : 'الرمز غلط أو انتهى، اطلب رمز جديد.';

        return response()->json([
            'message'       => $message,
            'errors'        => ['code' => [$message]],
            'attempts_left' => $attemptsLeft,
        ], 422);
    }

    private function invalidToken(): JsonResponse
    {
        $message = 'الطلب انتهى أو ما عاد صالح، اطلب رمز جديد.';

        return response()->json([
            'message' => $message,
            'errors'  => ['reset_token' => [$message]],
        ], 422);
    }

    private function toAsciiDigits(string $value): string
    {
        $value = strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return preg_replace('/\s+/u', '', $value) ?? $value;
    }
}
