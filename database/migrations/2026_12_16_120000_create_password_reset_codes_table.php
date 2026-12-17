<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * رموز استعادة كلمة المرور (6 أرقام) وتوكن الاستعادة الذي يُعطى بعد التحقق من الرمز.
     * الرمز والتوكن يُخزَّنان كـ HMAC فقط، ولا يُخزَّن أي منهما كنص صريح.
     *
     * أعمدة الوقت من نوع DATETIME وليست TIMESTAMP: في MariaDB/MySQL القديمة يأخذ أول عمود TIMESTAMP
     * غير nullable تلقائياً ON UPDATE CURRENT_TIMESTAMP، فيتغيّر expires_at مع كل محاولة خاطئة.
     */
    public function up(): void
    {
        Schema::create('password_reset_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email')->index();
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at')->index();
            $table->dateTime('used_at')->nullable();
            $table->string('reset_token_hash', 64)->nullable()->unique();
            $table->dateTime('reset_token_expires_at')->nullable();
            $table->dateTime('reset_token_used_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('password_reset_codes');
    }
};
