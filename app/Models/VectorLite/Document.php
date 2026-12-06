<?php

namespace App\Models\VectorLite;

use ThaKladd\VectorLite\Models\VectorModel;

/**
 * The corpus as stored by vector-lite. Lives in database/vectorlite/{size}.sqlite,
 * which benchmark workers make the default connection.
 *
 * @property int $id
 * @property int $label
 * @property string $title
 * @property string $body
 */
class Document extends VectorModel
{
    protected $table = 'documents';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
