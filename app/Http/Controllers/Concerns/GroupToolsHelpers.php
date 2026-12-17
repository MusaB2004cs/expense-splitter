<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\ExpenseController;
use App\Models\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * مشترك بين التصويت وقائمة الأغراض: التحقق من العضوية، رسائل الخطأ،
 * وإضافة المصروف عن طريق ExpenseController::store نفسه (بدون نسخ منطق التقسيم).
 */
trait GroupToolsHelpers
{
    protected function isMember(Request $request, Group $group): bool
    {
        return $group->members->contains($request->user()->id);
    }

    protected function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'ما عندك صلاحية.'], 403);
    }

    /** خطأ برمز ثابت (code) عشان الواجهة تعرض رسالتها المترجمة. */
    protected function fail(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }

    protected function ensureBelongsToGroup($model, Group $group): void
    {
        abort_unless((int) $model->group_id === (int) $group->id, 404);
    }

    protected function amountRules(): array
    {
        return ['required', 'numeric', 'min:0.01', 'max:99999999.99'];
    }

    /**
     * ينشئ المصروف عبر ExpenseController::store كما لو أن العضو أضافه بنفسه،
     * فيبقى التحقق والتقسيم بالتساوي على كل الأعضاء بدون أي تغيير.
     */
    protected function createGroupExpense(Request $request, Group $group, string $description, $amount, $paidBy): JsonResponse
    {
        $sub = Request::create("/api/v1/groups/{$group->id}/expenses", 'POST', [
            'description' => mb_substr($description, 0, 255),
            'amount'      => $amount,
            'paid_by'     => $paidBy,
        ]);
        $sub->headers->set('Accept', 'application/json');
        $sub->setUserResolver(fn () => $request->user());

        return app(ExpenseController::class)->store($sub, $group);
    }
}
