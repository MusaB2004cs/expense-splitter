<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChecklistItem extends Model
{
    protected $fillable = ['group_id', 'created_by', 'name', 'note', 'claimed_by', 'expense_id'];

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function claimer()
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    /** open = محد أخذه، claimed = على أحد، bought = انضاف للقطّة */
    public function status(): string
    {
        if ($this->expense_id) {
            return 'bought';
        }

        return $this->claimed_by ? 'claimed' : 'open';
    }

    /** صاحب الغرض أو صاحب القطّة */
    public function canBeDeletedBy(int $userId): bool
    {
        return $userId === (int) $this->created_by || $userId === (int) $this->group->created_by;
    }
}
