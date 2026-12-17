<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Support\Str;

class PasswordResetCode extends Model
{
    use MassPrunable;

    // صلاحية الرمز بالدقائق
    public const CODE_TTL_MINUTES = 10;

    // صلاحية توكن الاستعادة بالدقائق (تبدأ من لحظة التحقق من الرمز)
    public const TOKEN_TTL_MINUTES = 15;

    // عدد المحاولات المسموحة للرمز الواحد، وبعدها يُبطل ويلزم طلب رمز جديد
    public const MAX_ATTEMPTS = 5;

    protected $fillable = [
        'user_id',
        'email',
        'code_hash',
        'expires_at',
    ];

    protected $hidden = [
        'code_hash',
        'reset_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'attempts'               => 'integer',
            'expires_at'             => 'datetime',
            'used_at'                => 'datetime',
            'reset_token_expires_at' => 'datetime',
            'reset_token_used_at'    => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // البريد كما يطابقه تسجيل الدخول: بدون مسافات، وبدون فرق بين الأحرف الكبيرة والصغيرة
    public static function normalizeEmail(mixed $email): string
    {
        return is_string($email) ? Str::lower(trim($email)) : '';
    }

    // رمز عشوائي آمن من 6 أرقام (قد يبدأ بصفر)
    public static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function hashCode(string $email, string $code): string
    {
        return static::hmac('code|'.$email.'|'.$code);
    }

    public static function hashToken(string $token): string
    {
        return static::hmac('token|'.$token);
    }

    // مفتاح عدّاد المحاولات لبريد ليس له رمز صالح، حتى يكون الرد مثل رد الرمز الخاطئ تماماً
    // (البريد يدخل الكاش كـ HMAC فقط)
    public static function attemptsKeyWithoutCode(string $email): string
    {
        return 'password-reset-attempts:'.static::hmac('email|'.$email);
    }

    // HMAC-SHA256 بمفتاح التطبيق: لا يمكن تجربة الرموز من قاعدة البيانات وحدها بدون APP_KEY
    protected static function hmac(string $value): string
    {
        $key = (string) config('app.key');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        if ($key === '') {
            throw new MissingAppKeyException;
        }

        return hash_hmac('sha256', 'password-reset|'.$value, $key);
    }

    // للحذف الدوري (model:prune): رموز منتهية لم يعد لها توكن صالح
    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now())
            ->where(fn (Builder $query) => $query
                ->whereNull('reset_token_expires_at')
                ->orWhere('reset_token_expires_at', '<=', now()));
    }
}
