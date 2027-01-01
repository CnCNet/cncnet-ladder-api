<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A poll's copy of one pool map, as it was when the poll was opened. */
class MapPollMap extends Model
{
    public $timestamps = false;

    protected $fillable = ['map_poll_id', 'qm_map_id', 'bit_idx', 'name', 'image_path'];

    protected $casts = [
        'qm_map_id' => 'integer',
        'bit_idx' => 'integer',
        'games_played' => 'integer',
        'vetoes' => 'integer',
    ];

    public function imageUrl(): ?string
    {
        $map = new Map();
        $map->image_path = $this->image_path;

        return $map->getMapPath();
    }
}
