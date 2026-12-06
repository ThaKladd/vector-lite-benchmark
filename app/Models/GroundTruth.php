<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Exact nearest neighbours (best first) for one query or document at one corpus size.
 *
 * @property int $size
 * @property string $kind search|filtered|similar
 * @property int $subject_id
 * @property list<int> $ids
 */
class GroundTruth extends Model
{
    protected $connection = 'sqlite';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ids' => 'array'];
    }
}
