<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Support\UploadContentValidator;
use Illuminate\Http\UploadedFile;

trait ValidatesUploadedAttachments
{
    /**
     * Content-based validation: sniffed mime + magic bytes must match
     * the extension family. The old extension-only fallback (a renamed
     * file passing on its name alone) is deliberately gone.
     */
    protected function validateUploadedAttachment(?UploadedFile $file, int $maxKb, array $extensions, string $field = 'file'): void
    {
        UploadContentValidator::validate($file, $maxKb, $extensions, $field);
    }
}
