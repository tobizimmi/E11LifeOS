<?php

namespace App\Models;

use App\Models\Concerns\HoldsHealthFile;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * A further file of a finding, for example its second page or a letter that came later.
 */
#[Fillable(['user_id', 'health_document_id', 'path', 'original_name', 'mime_type', 'size'])]
#[Hidden(['path'])]
class HealthDocumentFile extends Model
{
    use HoldsHealthFile;

    protected function casts(): array
    {
        return ['original_name' => 'encrypted', 'size' => 'integer'];
    }
}
