<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutingEntry extends Model
{
    protected $fillable = ['user_id', 'title', 'amount', 'spent_on', 'client_id'];

    protected function casts(): array
    {
        return ['spent_on' => 'date:Y-m-d'];
    }

    public function toApi(): array
    {
        return [
            'id'       => $this->id,
            'title'    => $this->title,
            'amount'   => (float) $this->amount,
            'spent_on' => $this->spent_on->format('Y-m-d'),
        ];
    }
}
