<?php

namespace App\Models;

use App\Benchmark\Support\Vec;
use Illuminate\Database\Eloquent\Model;

/**
 * A document of the embedded corpus (AG News train split).
 *
 * @property int $id
 * @property int $label
 * @property string $title
 * @property string $body
 * @property string|null $embedding packed float32
 */
class DatasetDocument extends Model
{
    // Pinned: benchmark workers switch the default connection to vector-lite's database.
    protected $connection = 'sqlite';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    /** @return list<float> */
    public function vector(): array
    {
        return Vec::unpack((string) $this->embedding);
    }

    /**
     * The document as every store receives it.
     *
     * @return array{id: int, label: int, title: string, body: string, vector: list<float>}
     */
    public function toBenchmarkDocument(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'title' => $this->title,
            'body' => $this->body,
            'vector' => $this->vector(),
        ];
    }
}
