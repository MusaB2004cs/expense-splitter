<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    public const DIRECTIONS = ['owed_to_me', 'i_owe'];

    protected $fillable = ['user_id', 'direction', 'person_name', 'amount', 'note', 'settled_at', 'client_id'];

    protected function casts(): array
    {
        return ['settled_at' => 'datetime'];
    }

    public function toApi(): array
    {
        return [
            'id'          => $this->id,
            'direction'   => $this->direction,
            'person_name' => $this->person_name,
            'amount'      => (float) $this->amount,
            'note'        => $this->note,
            'settled'     => $this->settled_at !== null,
            'created_at'  => $this->created_at,
        ];
    }
}
