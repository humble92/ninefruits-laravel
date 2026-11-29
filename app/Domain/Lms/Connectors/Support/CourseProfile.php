<?php

namespace App\Domain\Lms\Connectors\Support;

use App\Models\Lms\LmsPlatform;
use App\Models\Offering\Section;
use Carbon\CarbonImmutable;

/**
 * What every connector sends for a section, so the four platforms name courses the same
 * way: the stable external id (`{prefix}S{section id}`, the idempotency key), the code
 * `{term}-{course}-{section}`, the title in the platform locale and the session dates.
 */
final readonly class CourseProfile
{
    public function __construct(
        public string $externalId,
        public string $code,
        public string $title,
        public string $termCode,
        public string $courseCode,
        public string $sectionCode,
        public ?CarbonImmutable $startsOn,
        public ?CarbonImmutable $endsOn,
    ) {}

    public static function of(LmsPlatform $platform, Section $section): self
    {
        $section->loadMissing(['term', 'session', 'course', 'version']);
        $locale = PlatformOptions::locale($platform);
        $titles = $section->version->translationsFor('title');
        $title = $titles[$locale] ?? $titles['en'] ?? (string) (reset($titles) ?: $section->course->code);

        return new self(
            externalId: PlatformOptions::idPrefix($platform).'S'.$section->id,
            code: "{$section->term->code}-{$section->course->code}-{$section->section_code}",
            title: "{$title} ({$section->section_code})",
            termCode: $section->term->code,
            courseCode: $section->course->code,
            sectionCode: $section->section_code,
            startsOn: $section->session->start_date ?? $section->term->start_date,
            endsOn: $section->session->end_date ?? $section->term->end_date,
        );
    }
}
