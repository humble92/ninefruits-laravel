<?php

namespace App\Domain\Offering\Actions;

use App\Domain\Security\Services\AuditLogger;
use App\Models\Offering\Section;
use App\Models\Offering\Syllabus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileNameNotAllowed;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * The section's instructors (or staff who manage the section) write the syllabus and
 * publish it for students. Changes after publishing stay published.
 */
class UpdateSyllabus
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $content
     */
    public function handle(
        Section $section,
        string $language,
        array $content,
        User $user,
        ?bool $publish = null,
        ?UploadedFile $attachment = null,
        bool $removeAttachment = false,
    ): Syllabus {
        if (! $section->isTaughtBy($user) && ! $section->isManageableBy($user)) {
            throw new AuthorizationException;
        }

        $data = Validator::make(['language' => $language, ...Arr::only($content, ['overview', 'objectives', 'materials', 'policies', 'assessment', 'weekly_plan'])], [
            'language' => ['required', 'string', 'max:16'],
            'overview' => ['nullable', 'string', 'max:5000'],
            'objectives' => ['nullable', 'string', 'max:5000'],
            'materials' => ['nullable', 'string', 'max:5000'],
            'policies' => ['nullable', 'string', 'max:5000'],
            'assessment' => ['array', 'max:20'],
            'assessment.*.item' => ['required', 'string', 'max:255'],
            'assessment.*.weight' => ['nullable', 'numeric', 'between:0,100'],
            'weekly_plan' => ['array', 'max:30'],
            'weekly_plan.*.week' => ['required', 'integer', 'between:1,30'],
            'weekly_plan.*.topic' => ['required', 'string', 'max:500'],
        ])->validate();

        $this->validateAttachment($attachment, $removeAttachment);
        $added = null;

        try {
            return DB::transaction(function () use ($section, $data, $user, $publish, $attachment, $removeAttachment, &$added): Syllabus {
                // Lock the section so concurrent edits also serialize before any syllabus exists.
                Section::query()->lockForUpdate()->findOrFail($section->id);
                $syllabus = Syllabus::query()->firstOrNew(['section_id' => $section->id]);
                $syllabus->fill(['language' => $data['language'], 'content' => Arr::except($data, ['language'])]);
                $syllabus->updated_by_id = $user->id;

                if ($publish !== null) {
                    $syllabus->published_at = $publish ? ($syllabus->published_at ?? CarbonImmutable::now()) : null;
                }

                $syllabus->save();

                if ($attachment !== null || $removeAttachment) {
                    $previous = $syllabus->media()->where('collection_name', Syllabus::ATTACHMENT_COLLECTION)->get();
                    if ($attachment !== null) {
                        $added = $syllabus->addMedia($attachment)->preservingOriginal()->toMediaCollection(Syllabus::ATTACHMENT_COLLECTION);
                    }

                    $syllabus->media()->whereKey($previous->modelKeys())->delete();
                    DB::afterCommit(function () use ($previous): void {
                        foreach ($previous as $media) {
                            rescue(fn () => app(Filesystem::class)->removeAllFiles($media));
                        }
                    });

                    if ($added !== null || $previous->isNotEmpty()) {
                        $this->audit->record('syllabus.attachment_changed', $syllabus, properties: [
                            'previous_media_ids' => $previous->modelKeys(),
                            'media_id' => $added?->id,
                        ], causer: $user);
                    }
                }

                return $syllabus;
            });
        } catch (Throwable $error) {
            if ($added instanceof Media) {
                rescue(fn () => app(Filesystem::class)->removeAllFiles($added));
            }

            if ($error instanceof FileDoesNotExist || $error instanceof FileIsTooBig
                || $error instanceof FileNameNotAllowed || $error instanceof FileUnacceptableForCollection) {
                throw ValidationException::withMessages(['attachment' => __('offering.syllabus.attachment_invalid')]);
            }

            throw $error;
        }
    }

    private function validateAttachment(?UploadedFile $attachment, bool $removeAttachment): void
    {
        if ($attachment === null) {
            return;
        }

        $extension = strtolower($attachment->getClientOriginalExtension());
        if ($removeAttachment || ! $attachment->isValid() || $attachment->getSize() > Syllabus::ATTACHMENT_MAX_KB * 1024
            || ! isset(Syllabus::ATTACHMENT_TYPES[$extension]) || $attachment->getMimeType() !== Syllabus::ATTACHMENT_TYPES[$extension]) {
            throw ValidationException::withMessages(['attachment' => __('offering.syllabus.attachment_invalid')]);
        }
    }
}
