<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Support\UploadContentValidator;
use Illuminate\Http\UploadedFile;

trait ValidatesFeedbackAttachments
{
    protected function validateFeedbackFile(?UploadedFile $file, int $maxKb, array $extensions, int $index = 0): void
    {
        UploadContentValidator::validate(
            $file,
            $maxKb,
            $extensions,
            $index > 0 ? "files.{$index}" : 'file',
        );
    }
}
