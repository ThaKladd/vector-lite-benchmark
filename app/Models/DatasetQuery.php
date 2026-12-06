<?php

namespace App\Models;

use App\Benchmark\Support\Vec;
use Illuminate\Database\Eloquent\Model;

/**
 * A search query (AG News test split), embedded with the query prefix.
 *
 * @property int $id
 * @property int $label
 * @property string $text
 * @property string|null $embedding packed float32
 */
class DatasetQuery extends Model
{
    protected $connection = 'sqlite';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    /** @return list<float> */
    public function vector(): array
    {
        return Vec::unpack((string) $this->embedding);
    }
}
