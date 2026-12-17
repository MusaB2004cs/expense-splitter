<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** يحتاج group و creator و claimer و expense محمّلة. */
class ChecklistItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'note'       => $this->note,
            'status'     => $this->status(),
            'created_by' => new UserResource($this->creator),
            'claimed_by' => $this->claimer ? new UserResource($this->claimer) : null,
            'expense'    => $this->expense ? ['id' => $this->expense->id, 'amount' => (float) $this->expense->amount] : null,
            'can_delete' => $this->canBeDeletedBy($request->user()->id),
            'created_at' => $this->created_at,
        ];
    }
}
