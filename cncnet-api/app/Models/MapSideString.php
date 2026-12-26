<?php namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapSideString extends Model {

    /** Sent by the QM client in map_sides, in place of a side, for a map the player vetoed. */
    public const VETOED = -2;

    public $timestamps = false;
	//
    public static function findValue($value)
    {
        if ($value === null)
            return null;

        $v = MapSideString::where('value', '=', $value)->first();
        if ($v === null)
        {
            $v = new MapSideString;
            $v->value = $value;
            $v->save();
        }
        return $v;
    }
}
