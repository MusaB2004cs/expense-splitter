<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Poll extends Model
{
    protected $fillable = ['group_id', 'created_by', 'title', 'closed_at', 'winner_option_id', 'decided_by_draw', 'expense_id'];

    protected function casts(): array
    {
        return [
            'closed_at'       => 'datetime',
            'decided_by_draw' => 'boolean',
        ];
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function options()
    {
        return $this->hasMany(PollOption::class)->orderBy('id');
    }

    public function votes()
    {
        return $this->hasMany(PollVote::class);
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /** صاحب التصويت أو صاحب القطّة: يقفل ويقرّع ويحذف */
    public function canBeManagedBy(int $userId): bool
    {
        return $userId === (int) $this->created_by || $userId === (int) $this->group->created_by;
    }

    /**
     * الخيارات اللي في الصدارة (أكثر أصوات). لو محد صوّت فكلها متعادلة.
     * خيار واحد = فايز واضح، أكثر من واحد = تعادل يحتاج قرعة.
     */
    public function drawPool(): array
    {
        $this->loadMissing('options.votes');
        $counts = $this->options->mapWithKeys(fn ($o) => [$o->id => $o->votes->count()]);
        if ($counts->isEmpty()) {
            return [];
        }
        $max = $counts->max();
        $pool = $counts->filter(fn ($c) => $c === $max)->keys()->all();

        return count($pool) > 1 ? $pool : [];
    }

    /** الفايز الواضح (لو فيه) */
    public function leaderId(): ?int
    {
        $this->loadMissing('options.votes');
        if ($this->options->isEmpty() || $this->drawPool()) {
            return null;
        }

        return $this->options->sortByDesc(fn ($o) => $o->votes->count())->first()->id;
    }
}
