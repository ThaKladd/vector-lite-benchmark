<?php

namespace App\Models\VectorLite;

use ThaKladd\VectorLite\Models\VectorModel;

/** vector-lite's cluster model for Document (found by naming convention). */
class DocumentCluster extends VectorModel
{
    protected $table = 'document_clusters';

    protected $guarded = [];
}
