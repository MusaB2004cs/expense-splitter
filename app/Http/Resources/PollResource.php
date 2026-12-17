<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** يحتاج options.votes.user و creator و group محمّلة. */
class PollResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $userId  = $request->user()->id;
        $options = $this->options;
        $myVote  = $options->first(fn ($o) => $o->votes->contains('user_id', $userId));

        return [
            'id'                => $this->id,
            'title'             => $this->title,
            'created_by'        => new UserResource($this->creator),
            'closed'            => $this->isClosed(),
            'closed_at'         => $this->closed_at,
            'winner_option_id'  => $this->winner_option_id,
            'decided_by_draw'   => (bool) $this->decided_by_draw,
            'expense_id'        => $this->expense_id,
            'total_votes'       => $options->sum(fn ($o) => $o->votes->count()),
            // الخيارات اللي تدخل القرعة: متعادلة في الصدارة، أو كلها لو محد صوّت. فاضية لو فيه فايز واضح.
            'tied_option_ids'   => $this->winner_option_id ? [] : $this->drawPool(),
            'my_vote_option_id' => $myVote?->id,
            'can_manage'        => $this->canBeManagedBy($userId),
            'options'           => $options->map(fn ($o) => [
                'id'       => $o->id,
                'label'    => $o->label,
                'votes'    => $o->votes->count(),
                'voters'   => $o->votes->map(fn ($v) => ['id' => $v->user->id, 'name' => $v->user->name])->values(),
                'added_by' => $o->added_by,
            ])->values(),
            'created_at'        => $this->created_at,
        ];
    }
}
