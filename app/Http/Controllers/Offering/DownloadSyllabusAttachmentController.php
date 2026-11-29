<?php

namespace App\Http\Controllers\Offering;

use App\Domain\Offering\Enums\SectionStatus;
use App\Models\Offering\Section;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadSyllabusAttachmentController
{
    public function __invoke(Section $section): StreamedResponse
    {
        $syllabus = $section->syllabus ?? abort(404);
        abort_unless(
            Gate::allows('editSyllabus', $section) || ($section->status === SectionStatus::Published && $syllabus->published_at !== null),
            404,
        );
        $media = $syllabus->attachment() ?? abort(404);

        return response()->streamDownload(function () use ($media) {
            $stream = $media->stream();
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $media->file_name, [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
