<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GroupToolsHelpers;
use App\Http\Resources\PollResource;
use App\Models\Group;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «فكّنا من الحيرة»: تصويت سريع داخل القطّة، مع قرعة للتعادل،
 * وتحويل الخيار الفايز لمصروف.
 */
class PollController extends Controller
{
    use GroupToolsHelpers;

    private const MAX_OPTIONS = 20;

    public function index(Request $request, Group $group)
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }

        $polls = Poll::where('group_id', $group->id)
            ->with(['creator', 'options.votes.user'])
            ->orderByRaw('closed_at is null desc') // المفتوحة أول
            ->latest('id')
            ->get()
            ->each(fn (Poll $poll) => $poll->setRelation('group', $group));

        return PollResource::collection($polls);
    }

    public function store(Request $request, Group $group)
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'title'     => 'required|string|max:120',
            'options'   => 'required|array|min:2|max:' . self::MAX_OPTIONS,
            'options.*' => 'required|string|max:80|distinct:ignore_case',
        ]);

        $userId = $request->user()->id;
        $poll = DB::transaction(function () use ($group, $data, $userId) {
            $poll = Poll::create([
                'group_id'   => $group->id,
                'created_by' => $userId,
                'title'      => $data['title'],
            ]);
            foreach ($data['options'] as $label) {
                PollOption::create(['poll_id' => $poll->id, 'added_by' => $userId, 'label' => $label]);
            }

            return $poll;
        });

        return $this->present($group, $poll, 201);
    }

    public function addOption(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        $data = $request->validate(['label' => 'required|string|max:80']);

        return DB::transaction(function () use ($request, $group, $poll, $data) {
            $poll = $this->lock($poll);
            if ($poll->isClosed()) {
                return $this->fail('poll_closed', 'التصويت انقفل.');
            }

            $labels = PollOption::where('poll_id', $poll->id)->pluck('label');
            if ($labels->count() >= self::MAX_OPTIONS) {
                return $this->fail('too_many_options', 'الخيارات كثيرة، ما يمديك تضيف أكثر.');
            }
            $wanted = mb_strtolower($data['label']);
            if ($labels->contains(fn ($label) => mb_strtolower($label) === $wanted)) {
                return $this->fail('duplicate_option', 'هذا الخيار موجود.');
            }

            PollOption::create(['poll_id' => $poll->id, 'added_by' => $request->user()->id, 'label' => $data['label']]);

            return $this->present($group, $poll, 201);
        });
    }

    /** يصوّت أو يغيّر صوته، ولو ضغط نفس الخيار مرة ثانية يشيل صوته. */
    public function vote(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        $data = $request->validate(['option_id' => 'required|integer']);

        return DB::transaction(function () use ($request, $group, $poll, $data) {
            $poll = $this->lock($poll);
            if ($poll->isClosed()) {
                return $this->fail('poll_closed', 'التصويت انقفل.');
            }

            $option = PollOption::where('poll_id', $poll->id)->find($data['option_id']);
            if (! $option) {
                return $this->fail('invalid_option', 'هذا الخيار مو موجود.');
            }

            $userId   = $request->user()->id;
            $existing = PollVote::where('poll_id', $poll->id)->where('user_id', $userId)->first();
            if ($existing && (int) $existing->poll_option_id === (int) $option->id) {
                $existing->delete();
            } elseif ($existing) {
                $existing->update(['poll_option_id' => $option->id]);
            } else {
                PollVote::create(['poll_id' => $poll->id, 'poll_option_id' => $option->id, 'user_id' => $userId]);
            }

            return $this->present($group, $poll);
        });
    }

    /** يقفل التصويت. لو فيه تعادل يبقى بدون فايز لين أحد يقرّع. */
    public function close(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        return DB::transaction(function () use ($request, $group, $poll) {
            $poll = $this->lock($poll, $group);
            if (! $poll->canBeManagedBy($request->user()->id)) {
                return $this->forbidden();
            }
            if ($poll->isClosed()) {
                return $this->fail('poll_closed', 'التصويت مقفول من قبل.');
            }

            $poll->update(['closed_at' => now(), 'winner_option_id' => $poll->leaderId()]);

            return $this->present($group, $poll);
        });
    }

    /** «قرّع لنا»: يختار عشوائياً من الخيارات المتعادلة في الصدارة، ويقفل التصويت. */
    public function draw(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        return DB::transaction(function () use ($request, $group, $poll) {
            $poll = $this->lock($poll, $group);
            if (! $poll->canBeManagedBy($request->user()->id)) {
                return $this->forbidden();
            }
            if ($poll->winner_option_id) {
                return $this->fail('already_decided', 'الخيار محسوم.');
            }

            $pool = $poll->drawPool();
            if (! $pool) {
                return $this->fail('no_tie', 'فيه خيار فايز، ما يحتاج قرعة.');
            }

            $poll->update([
                'closed_at'        => $poll->closed_at ?? now(),
                'winner_option_id' => $pool[random_int(0, count($pool) - 1)],
                'decided_by_draw'  => true,
            ]);

            return $this->present($group, $poll);
        });
    }

    /** يحوّل الخيار الفايز لمصروف في القطّة (مرة وحدة بس). */
    public function expense(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        $data = $request->validate([
            'amount'  => $this->amountRules(),
            'paid_by' => 'required|integer',
        ]);

        return DB::transaction(function () use ($request, $group, $poll, $data) {
            $poll = $this->lock($poll);
            if (! $poll->isClosed() || ! $poll->winner_option_id) {
                return $this->fail('no_winner', 'حدّدوا الفايز أول.');
            }
            if ($poll->expense_id) {
                return $this->fail('already_logged', 'انضاف للقطّة من قبل.', 409);
            }

            $winner   = PollOption::where('poll_id', $poll->id)->findOrFail($poll->winner_option_id);
            $response = $this->createGroupExpense($request, $group, "{$poll->title} — {$winner->label}", $data['amount'], $data['paid_by']);
            if ($response->getStatusCode() !== 201) {
                return $response; // مثلاً اللي دفع مو عضو (422)
            }

            $poll->update(['expense_id' => $response->getData(true)['id']]);

            return $this->present($group, $poll, 201);
        });
    }

    public function destroy(Request $request, Group $group, Poll $poll)
    {
        if ($denied = $this->guard($request, $group, $poll)) {
            return $denied;
        }

        $poll->setRelation('group', $group);
        if (! $poll->canBeManagedBy($request->user()->id)) {
            return $this->forbidden();
        }

        $poll->delete(); // المصروف (لو انضاف) يبقى في القطّة

        return response()->json(['message' => 'حذفنا التصويت.']);
    }

    private function guard(Request $request, Group $group, Poll $poll): ?JsonResponse
    {
        if (! $this->isMember($request, $group)) {
            return $this->forbidden();
        }
        $this->ensureBelongsToGroup($poll, $group);

        return null;
    }

    private function lock(Poll $poll, ?Group $group = null): Poll
    {
        $locked = Poll::whereKey($poll->id)->lockForUpdate()->firstOrFail();
        if ($group) {
            $locked->setRelation('group', $group);
        }

        return $locked;
    }

    private function present(Group $group, Poll $poll, int $status = 200): JsonResponse
    {
        $poll->setRelation('group', $group);
        $poll->load(['creator', 'options.votes.user']);

        return response()->json(new PollResource($poll), $status);
    }
}
