<?php

namespace App\Http\Controllers;

use App\Models\LedgerEntry;
use App\Models\OutingEntry;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * أدوات شخصية لكل مستخدم (مو مرتبطة بقطّة):
 *   «دفتر الذمة»: مين لك عنده فلوس ومين لك عليه، مع حالة «باقي / خالص».
 *   «مصاريف طلعاتي هالشهر»: مصاريف الطلعات + حصته من مصاريف القطّات، مع ميزانية شهرية اختيارية.
 * وفيه sync لنقل بيانات الضيف من جهازه لحسابه بعد ما يسجّل.
 */
class PersonalToolsController extends Controller
{
    private const MAX_AMOUNT = 99999999.99;

    /* ---------------- دفتر الذمة ---------------- */

    public function ledgerIndex(Request $request)
    {
        $entries = LedgerEntry::where('user_id', $request->user()->id)
            ->orderByRaw('settled_at is not null') // الباقي أول
            ->latest('id')
            ->get();

        return response()->json(['data' => $entries->map->toApi()->values()]);
    }

    public function ledgerStore(Request $request)
    {
        $data = $request->validate($this->ledgerRules());

        $entry = LedgerEntry::create([
            'user_id'     => $request->user()->id,
            'direction'   => $data['direction'],
            'person_name' => $data['person_name'],
            'amount'      => $data['amount'],
            'note'        => $data['note'] ?? null,
        ]);

        return response()->json($entry->toApi(), 201);
    }

    /** يبدّل الحالة بين «باقي» و«خالص». */
    public function ledgerUpdate(Request $request, LedgerEntry $entry)
    {
        if ($denied = $this->ensureOwner($request, $entry)) {
            return $denied;
        }

        $data = $request->validate(['settled' => 'required|boolean']);
        $entry->update(['settled_at' => $data['settled'] ? ($entry->settled_at ?? now()) : null]);

        return response()->json($entry->toApi());
    }

    public function ledgerDestroy(Request $request, LedgerEntry $entry)
    {
        if ($denied = $this->ensureOwner($request, $entry)) {
            return $denied;
        }

        $entry->delete();

        return response()->json(['message' => 'حذفناها من الدفتر.']);
    }

    /* ---------------- مصاريف طلعاتي ---------------- */

    /**
     * ملخص شهر: مصاريف الطلعات المسجّلة + حصة المستخدم من مصاريف قطّاته، ومقارنة بالشهر اللي قبله.
     * month بصيغة YYYY-MM حسب تقويم جهاز المستخدم، و tz_offset = Date#getTimezoneOffset() بالدقائق
     * عشان حدود الشهر لمصاريف القطّات (created_at بتوقيت UTC) تطابق شهره المحلي.
     */
    public function outingsSummary(Request $request)
    {
        $data = $request->validate([
            'month'     => ['required', 'date_format:Y-m'],
            'tz_offset' => ['nullable', 'integer', 'between:-840,840'],
        ]);

        $user   = $request->user();
        $offset = (int) ($data['tz_offset'] ?? 0);
        $month  = CarbonImmutable::createFromFormat('!Y-m', $data['month'], 'UTC');
        $prev   = $month->subMonthNoOverflow();

        $entries = OutingEntry::where('user_id', $user->id)
            ->where('spent_on', '>=', $month->format('Y-m-d'))
            ->where('spent_on', '<', $month->addMonthNoOverflow()->format('Y-m-d'))
            ->orderByDesc('spent_on')
            ->latest('id')
            ->get();

        return response()->json([
            'month'      => $month->format('Y-m'),
            'budget'     => $user->monthly_outing_budget !== null ? (float) $user->monthly_outing_budget : null,
            'entries'    => $entries->map->toApi()->values(),
            'this_month' => $this->monthTotals($user->id, $month, $offset),
            'last_month' => $this->monthTotals($user->id, $prev, $offset),
        ]);
    }

    public function outingsStore(Request $request)
    {
        $data = $request->validate($this->outingRules());

        $entry = OutingEntry::create([
            'user_id'  => $request->user()->id,
            'title'    => $data['title'],
            'amount'   => $data['amount'],
            'spent_on' => $data['spent_on'],
        ]);

        return response()->json($entry->toApi(), 201);
    }

    public function outingsDestroy(Request $request, OutingEntry $entry)
    {
        if ($denied = $this->ensureOwner($request, $entry)) {
            return $denied;
        }

        $entry->delete();

        return response()->json(['message' => 'حذفناها.']);
    }

    /** يحدد الميزانية الشهرية، أو يشيلها لو amount = null. */
    public function budgetUpdate(Request $request)
    {
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:1', 'max:' . self::MAX_AMOUNT]]);

        $user = $request->user();
        $user->forceFill(['monthly_outing_budget' => $data['amount'] ?? null])->save();

        return response()->json(['budget' => $user->monthly_outing_budget !== null ? (float) $user->monthly_outing_budget : null]);
    }

    /* ---------------- نقل بيانات الضيف ---------------- */

    /**
     * ينقل بيانات «دفتر الذمة» و«مصاريف طلعاتي» من جهاز الضيف لحسابه.
     * كل إدخال له client_id، فلو انعاد الطلب ما يتكرر شي. الميزانية تنحط بس لو ما عنده وحدة.
     */
    public function sync(Request $request)
    {
        $data = $request->validate([
            'ledger'                 => ['array', 'max:500'],
            'ledger.*.client_id'     => ['required', 'string', 'max:40'],
            'ledger.*.direction'     => ['required', Rule::in(LedgerEntry::DIRECTIONS)],
            'ledger.*.person_name'   => ['required', 'string', 'max:80'],
            'ledger.*.amount'        => ['required', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'ledger.*.note'          => ['nullable', 'string', 'max:160'],
            'ledger.*.settled'       => ['boolean'],
            'outings'                => ['array', 'max:1000'],
            'outings.*.client_id'    => ['required', 'string', 'max:40'],
            'outings.*.title'        => ['required', 'string', 'max:80'],
            'outings.*.amount'       => ['required', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'outings.*.spent_on'     => ['required', 'date_format:Y-m-d'],
            'budget'                 => ['nullable', 'numeric', 'min:1', 'max:' . self::MAX_AMOUNT],
        ]);

        $user   = $request->user();
        $counts = ['ledger' => 0, 'outings' => 0, 'budget' => false];

        DB::transaction(function () use ($user, $data, &$counts) {
            foreach ($data['ledger'] ?? [] as $row) {
                $entry = LedgerEntry::firstOrCreate(
                    ['user_id' => $user->id, 'client_id' => $row['client_id']],
                    [
                        'direction'   => $row['direction'],
                        'person_name' => $row['person_name'],
                        'amount'      => $row['amount'],
                        'note'        => $row['note'] ?? null,
                        'settled_at'  => ! empty($row['settled']) ? now() : null,
                    ]
                );
                $counts['ledger'] += $entry->wasRecentlyCreated ? 1 : 0;
            }

            foreach ($data['outings'] ?? [] as $row) {
                $entry = OutingEntry::firstOrCreate(
                    ['user_id' => $user->id, 'client_id' => $row['client_id']],
                    ['title' => $row['title'], 'amount' => $row['amount'], 'spent_on' => $row['spent_on']]
                );
                $counts['outings'] += $entry->wasRecentlyCreated ? 1 : 0;
            }

            if (isset($data['budget']) && $user->monthly_outing_budget === null) {
                $user->forceFill(['monthly_outing_budget' => $data['budget']])->save();
                $counts['budget'] = true;
            }
        });

        return response()->json(['added' => $counts]);
    }

    /* ---------------- مساعدات ---------------- */

    private function ledgerRules(): array
    {
        return [
            'direction'   => ['required', Rule::in(LedgerEntry::DIRECTIONS)],
            'person_name' => ['required', 'string', 'max:80'],
            'amount'      => ['required', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'note'        => ['nullable', 'string', 'max:160'],
        ];
    }

    private function outingRules(): array
    {
        return [
            'title'    => ['required', 'string', 'max:80'],
            'amount'   => ['required', 'numeric', 'min:0.01', 'max:' . self::MAX_AMOUNT],
            'spent_on' => ['required', 'date_format:Y-m-d'],
        ];
    }

    private function ensureOwner(Request $request, $entry): ?JsonResponse
    {
        abort_unless((int) $entry->user_id === (int) $request->user()->id, 404); // ما نكشف إنها موجودة

        return null;
    }

    /** مصاريف الطلعات المسجّلة + حصته من مصاريف القطّات في شهر واحد. */
    private function monthTotals(int $userId, CarbonImmutable $month, int $offsetMinutes): array
    {
        $personal = (float) OutingEntry::where('user_id', $userId)
            ->where('spent_on', '>=', $month->format('Y-m-d'))
            ->where('spent_on', '<', $month->addMonthNoOverflow()->format('Y-m-d'))
            ->sum('amount');

        // بداية ونهاية الشهر المحلي بتوقيت UTC (getTimezoneOffset = UTC - المحلي)
        $start = $month->addMinutes($offsetMinutes);
        $end   = $month->addMonthNoOverflow()->addMinutes($offsetMinutes);

        // حصة المستخدم من مصاريف كل قطّة في هذا الشهر
        $byQatta = DB::table('expense_shares')
            ->join('expenses', 'expenses.id', '=', 'expense_shares.expense_id')
            ->join('groups', 'groups.id', '=', 'expenses.group_id')
            ->where('expense_shares.user_id', $userId)
            ->where('expenses.created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('expenses.created_at', '<', $end->format('Y-m-d H:i:s'))
            ->groupBy('groups.id', 'groups.name')
            ->selectRaw('groups.id as group_id, groups.name as name, SUM(expense_shares.share_amount) as share, COUNT(*) as expenses')
            ->orderByDesc('share')
            ->get()
            ->map(fn ($r) => [
                'group_id' => (int) $r->group_id,
                'name'     => $r->name,
                'share'    => round((float) $r->share, 2),
                'expenses' => (int) $r->expenses,
            ])
            ->values();
        $groups = (float) $byQatta->sum('share');

        return [
            'personal' => round($personal, 2),
            'groups'   => round($groups, 2),
            'total'    => round($personal + $groups, 2),
            'qattat'   => $byQatta->count(),
            'by_qatta' => $byQatta,
        ];
    }
}
