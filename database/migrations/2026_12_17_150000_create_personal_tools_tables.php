<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * أدوات شخصية: «دفتر الذمة» و«مصاريف طلعاتي هالشهر».
     *
     * client_id: معرّف الإدخال لما كان محفوظ في جهاز الضيف (localStorage)، عشان نقل البيانات
     * للحساب يصير مرة وحدة بس حتى لو انعاد الطلب. فريد لكل مستخدم، وفاضي للإدخالات العادية.
     * settled_at من نوع DATETIME (مو TIMESTAMP) لنفس سبب password_reset_codes.
     */
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 12); // owed_to_me = لي عند الناس، i_owe = عليّ للناس
            $table->string('person_name', 80);
            $table->decimal('amount', 10, 2);
            $table->string('note', 160)->nullable();
            $table->dateTime('settled_at')->nullable();
            $table->string('client_id', 40)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_id']);
        });

        Schema::create('outing_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 80);
            $table->decimal('amount', 10, 2);
            $table->date('spent_on')->index();
            $table->string('client_id', 40)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('monthly_outing_budget', 10, 2)->nullable(); // ميزانية الطلعات الشهرية (اختيارية)
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('monthly_outing_budget');
        });
        Schema::dropIfExists('outing_entries');
        Schema::dropIfExists('ledger_entries');
    }
};
