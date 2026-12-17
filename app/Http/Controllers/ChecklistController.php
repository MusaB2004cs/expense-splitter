<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GroupToolsHelpers;
use App\Http\Resources\ChecklistItemResource;
use App\Models\ChecklistItem;
use App\Models\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «مين بيجيب وش؟»: قائمة أغراض مشتركة. العضو يضغط «عليّ»،
 * وبعد ما يشتري يدخل المبلغ ويضيفه للقطّة كمصروف دفعه هو.
 */
class ChecklistController extends Controller
{
    use GroupToolsHelpers;

    public function index(Request $request, Group $group)
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }

        $items = ChecklistItem::where('group_id', $group->id)
            ->with(['creator', 'claimer', 'expense'])
            ->orderBy('id')
            ->get()
            ->each(fn (ChecklistItem $item) => $item->setRelation('group', $group));

        return ChecklistItemResource::collection($items);
    }

    public function store(Request $request, Group $group)
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'note' => 'nullable|string|max:255',
        ]);

        $item = ChecklistItem::create([
            'group_id'   => $group->id,
            'created_by' => $request->user()->id,
            'name'       => $data['name'],
            'note'       => $data['note'] ?? null,
        ]);

        return $this->present($group, $item, 201);
    }

    /** «عليّ» */
    public function claim(Request $request, Group $group, ChecklistItem $item)
    {
        if ($denied = $this->guard($request, $group, $item)) {
            return $denied;
        }

        return DB::transaction(function () use ($request, $group, $item) {
            $item   = $this->lock($item);
            $userId = (int) $request->user()->id;
            if ($item->expense_id) {
                return $this->fail('already_logged', 'انضاف للقطّة من قبل.', 409);
            }
            if ($item->claimed_by && (int) $item->claimed_by !== $userId) {
                return $this->fail('already_claimed', 'أحد سبقك عليه.', 409);
            }

            $item->update(['claimed_by' => $userId]);

            return $this->present($group, $item);
        });
    }

    /** «مو عليّ» */
    public function unclaim(Request $request, Group $group, ChecklistItem $item)
    {
        if ($denied = $this->guard($request, $group, $item)) {
            return $denied;
        }

        return DB::transaction(function () use ($request, $group, $item) {
            $item = $this->lock($item);
            if ($item->expense_id) {
                return $this->fail('already_logged', 'انضاف للقطّة من قبل.', 409);
            }
            if ((int) $item->claimed_by !== (int) $request->user()->id) {
                return $this->fail('not_yours', 'هذا الغرض مو عليك.', 403);
            }

            $item->update(['claimed_by' => null]);

            return $this->present($group, $item);
        });
    }

    /** «أضفه للقطّة»: مصروف باسم اللي أخذ الغرض، بالمبلغ اللي دفعه. */
    public function expense(Request $request, Group $group, ChecklistItem $item)
    {
        if ($denied = $this->guard($request, $group, $item)) {
            return $denied;
        }

        $data = $request->validate(['amount' => $this->amountRules()]);

        return DB::transaction(function () use ($request, $group, $item, $data) {
            $item   = $this->lock($item);
            $userId = (int) $request->user()->id;
            if ($item->expense_id) {
                return $this->fail('already_logged', 'انضاف للقطّة من قبل.', 409);
            }
            if ((int) $item->claimed_by !== $userId) {
                return $this->fail('not_yours', 'هذا الغرض مو عليك.', 403);
            }

            $response = $this->createGroupExpense($request, $group, $item->name, $data['amount'], $userId);
            if ($response->getStatusCode() !== 201) {
                return $response;
            }

            $item->update(['expense_id' => $response->getData(true)['id']]);

            return $this->present($group, $item, 201);
        });
    }

    public function destroy(Request $request, Group $group, ChecklistItem $item)
    {
        if ($denied = $this->guard($request, $group, $item)) {
            return $denied;
        }

        $item->setRelation('group', $group);
        if (! $item->canBeDeletedBy($request->user()->id)) {
            return $this->forbidden();
        }

        $item->delete(); // المصروف (لو انضاف) يبقى في القطّة

        return response()->json(['message' => 'حذفنا الغرض.']);
    }

    private function guard(Request $request, Group $group, ChecklistItem $item): ?JsonResponse
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }
        $this->ensureBelongsToGroup($item, $group);

        return null;
    }

    private function lock(ChecklistItem $item): ChecklistItem
    {
        return ChecklistItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
    }

    private function present(Group $group, ChecklistItem $item, int $status = 200): JsonResponse
    {
        $item->setRelation('group', $group);
        $item->load(['creator', 'claimer', 'expense']);

        return response()->json(new ChecklistItemResource($item), $status);
    }
}
