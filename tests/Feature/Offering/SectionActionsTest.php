<?php

use App\Domain\Offering\Actions\AssignSectionInstructor;
use App\Domain\Offering\Actions\CopySections;
use App\Domain\Offering\Actions\CreateSection;
use App\Domain\Offering\Actions\SaveSectionMeeting;
use App\Domain\Offering\Actions\UpdateSection;
use App\Domain\Offering\Actions\UpdateSyllabus;
use App\Domain\Offering\Enums\InstructorRole;
use App\Domain\Offering\Enums\SectionStatus;
use App\Domain\Security\Enums\MfaEnforcement;
use App\Domain\Security\Enums\Permission;
use App\Domain\Security\Enums\ScopeType;
use App\Livewire\Portal\SyllabusEditor;
use App\Models\Curriculum\Course;
use App\Models\Curriculum\CourseVersion;
use App\Models\Facility\Room;
use App\Models\Offering\Section;
use App\Models\Offering\SectionSeatGroup;
use App\Models\Organization\OrgUnit;
use App\Models\Person\Instructor;
use App\Models\Term\Term;
use App\Models\Term\TermSession;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->fall = Term::factory()->published()->between('2026-09-01', '2026-12-20')->create(['code' => '2026-FA']);
    $this->spring = Term::factory()->published()->between('2027-03-02', '2027-06-20')->create(['code' => '2027-SP']);
    $this->course = Course::factory()->withVersion(['effective_start_date' => '2020-03-01', 'effective_end_date' => '2027-02-28', 'credits' => 3])->create();
    CourseVersion::factory()->for($this->course)->between('2027-03-01')->create(['credits' => 4]);
    $this->planner = User::factory()->withPermissions([Permission::SectionsManage])->create(['email' => 'planner@example.test']);
    $this->room = Room::factory()->create(['capacity' => 60]);
    $this->instructor = Instructor::factory()->create();
});

function fallSection(object $test, array $meeting = []): Section
{
    $section = app(CreateSection::class)->handle($test->fall->fullTermSession(), $test->course, ['section_code' => '01', 'capacity' => 40], $test->planner);
    app(AssignSectionInstructor::class)->handle($section, $test->instructor, InstructorRole::Primary, $test->planner);
    app(SaveSectionMeeting::class)->handle($section, ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:15', 'room_id' => $test->room->id, ...$meeting], $test->planner);

    return $section->refresh();
}

it('offers the course version in effect when the session starts, within the planner\'s scope', function () {
    $fallSection = fallSection($this);
    $springSection = app(CreateSection::class)->handle($this->spring->fullTermSession(), $this->course, ['section_code' => '01', 'capacity' => 40], $this->planner);

    expect($fallSection->version->credits)->toBe('3.0')
        ->and($springSection->version->credits)->toBe('4.0');

    $otherUnit = User::factory()->withPermissions([Permission::SectionsManage], ScopeType::OrgUnit, OrgUnit::factory()->create()->id)->create();
    expect(fn () => app(CreateSection::class)->handle($this->spring->fullTermSession(), $this->course, ['section_code' => '02', 'capacity' => 40], $otherUnit))
        ->toThrow(AuthorizationException::class);
});

it('moves meetings with the section to another session', function () {
    $section = fallSection($this);
    $second = TermSession::factory()->within($this->fall, '2026-10-26', '2026-12-20', 'B')->create();

    app(UpdateSection::class)->handle($section, ['term_session_id' => $second->id], $this->planner);

    expect($section->meetings()->first()->start_date->toDateString())->toBe('2026-10-26');
});

it('copies a term into the next as drafts, reporting what it could not keep', function () {
    $section = fallSection($this);
    SectionSeatGroup::query()->create(['section_id' => $section->id, 'name' => ['en' => 'Majors'], 'capacity' => 20, 'releases_at' => '2026-08-28 09:00:00']);
    app(UpdateSyllabus::class)->handle($section, 'en', ['overview' => 'Lists and trees'], $this->planner, publish: true);

    // In spring the room is taken at that time by another course.
    $other = Section::factory()->inTerm($this->spring)->create();
    app(SaveSectionMeeting::class)->handle($other, ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '10:15', 'room_id' => $this->room->id], $this->planner);

    $preview = app(CopySections::class)->handle($this->fall, $this->spring, $this->planner, dryRun: true);
    expect($preview->created)->toBe([$section->label()])
        ->and(Section::query()->where('term_id', $this->spring->id)->count())->toBe(1);

    $report = app(CopySections::class)->handle($this->fall, $this->spring, $this->planner);
    $copy = Section::query()->where('term_id', $this->spring->id)->where('course_id', $this->course->id)->sole();

    expect($copy->status)->toBe(SectionStatus::Draft)
        ->and($copy->version->credits)->toBe('4.0')
        ->and($copy->instructors()->pluck('instructors.id')->all())->toBe([$this->instructor->id])
        ->and($copy->meetings()->first()->room_id)->toBeNull()
        ->and($report->notes[$section->label()])->toHaveCount(1)
        ->and($copy->seatGroups()->first()->releases_at->toDateString())->toBe('2027-02-26') // shifted by the 182 days between the term starts
        ->and($copy->syllabus->published_at)->toBeNull();

    expect(app(CopySections::class)->handle($this->fall, $this->spring, $this->planner)->skipped)->toHaveKey($section->label());
});

it('lets the section\'s instructors and planners write the syllabus, nobody else', function () {
    $section = fallSection($this);
    $teacher = User::factory()->create(['person_id' => $this->instructor->person_id]);

    app(UpdateSyllabus::class)->handle($section, 'ko', ['overview' => '개요', 'weekly_plan' => [['week' => 1, 'topic' => '소개']]], $teacher, publish: true);

    expect($section->syllabus->published_at)->not->toBeNull()
        ->and(fn () => app(UpdateSyllabus::class)->handle($section, 'ko', [], User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateSyllabus::class)->handle($section, 'ko', ['weekly_plan' => [['week' => 99, 'topic' => 'x']]], $teacher))->toThrow(ValidationException::class);
});

it('copies and checks terms from the command line', function () {
    $section = fallSection($this);
    Room::query()->whereKey($this->room->id)->update(['capacity' => 20]);

    $this->artisan('schedule:check-conflicts', ['term' => '2026-FA'])->expectsOutputToContain('holds 20')->assertExitCode(2);

    $this->artisan('section:copy', ['from-term' => '2026-FA', 'to-term' => '2027-SP'])->assertFailed();
    $this->artisan('section:copy', ['from-term' => '2026-FA', 'to-term' => '2027-SP', '--actor' => 'planner@example.test', '--dry-run' => true])
        ->expectsOutputToContain('Dry run: 1 section(s) copied')->assertSuccessful();
    expect(Section::query()->where('term_id', $this->spring->id)->exists())->toBeFalse();

    $this->artisan('section:copy', ['from-term' => '2026-FA', 'to-term' => '2027-SP', '--actor' => 'planner@example.test'])->assertSuccessful();
    expect(Section::query()->where('term_id', $this->spring->id)->count())->toBe(1);
});

it('allows instructors to attach, publish, replace and remove a private syllabus file', function () {
    setSecuritySettings(['mfa_enforcement' => MfaEnforcement::Disabled]);
    $disk = (string) config('media-library.disk_name');
    Storage::fake($disk);
    $section = fallSection($this);
    $section->forceFill(['status' => SectionStatus::Published])->save();
    $teacher = User::factory()->create(['person_id' => $this->instructor->person_id]);
    $viewer = User::factory()->create();
    $url = route('portal.syllabus.download', $section);
    $detail = route('portal.sections.show', $section);
    $pdf = "%PDF-1.4\n%%EOF\n";

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($viewer)->get(route('portal.syllabus.edit', $section))->assertForbidden();

    Livewire::actingAs($teacher)->test(SyllabusEditor::class, ['section' => $section->fresh()])
        ->set('content', ['overview' => 'Trees and graphs', 'assessment' => [], 'weekly_plan' => []])
        ->set('attachment', UploadedFile::fake()->createWithContent('first.pdf', $pdf))
        ->call('save')->assertHasNoErrors()->assertSee('first.pdf');
    $syllabus = $section->syllabus()->sole();
    expect($syllabus->content['overview'])->toBe('Trees and graphs');
    $first = $syllabus->attachment();
    $this->actingAs($teacher)->get($url)->assertOk()->assertDownload('first.pdf');
    $this->actingAs($viewer)->get($detail)->assertOk()->assertDontSee('first.pdf');
    $this->get($url)->assertNotFound();

    Livewire::actingAs($teacher)->test(SyllabusEditor::class, ['section' => $section->fresh()])
        ->set('published', true)->call('save')->assertHasNoErrors();
    $this->actingAs($viewer)->get($detail)->assertSee('first.pdf')->assertSee('Trees and graphs');
    $this->get($url)->assertDownload('first.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');

    Livewire::actingAs($teacher)->test(SyllabusEditor::class, ['section' => $section->fresh()])
        ->set('attachment', UploadedFile::fake()->createWithContent('invalid.pdf', 'plain text'))
        ->call('save')->assertHasErrors(['attachment']);
    expect($section->syllabus()->sole()->attachment()->id)->toBe($first->id);

    $word = UploadedFile::fake()->create('second.docx');
    $archive = new ZipArchive;
    expect($archive->open($word->getPathname(), ZipArchive::OVERWRITE))->toBeTrue();
    $archive->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $archive->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
    $archive->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>');
    $archive->close();
    // createWithContent reports the actual written size to Livewire's upload flow.
    $word = UploadedFile::fake()->createWithContent('second.docx', file_get_contents($word->getPathname()));
    Livewire::actingAs($teacher)->test(SyllabusEditor::class, ['section' => $section->fresh()])
        ->set('attachment', $word)->call('save')->assertHasNoErrors()->assertSee('second.docx');
    $this->actingAs($viewer)->get($url)->assertDownload('second.docx');
    Storage::disk($disk)->assertMissing($first->getPathRelativeToRoot());

    $section->forceFill(['status' => SectionStatus::Draft])->save();
    $this->actingAs($viewer)->get($url)->assertNotFound();
    $section->forceFill(['status' => SectionStatus::Published])->save();
    Livewire::actingAs($teacher)->test(SyllabusEditor::class, ['section' => $section->fresh()])
        ->set('removeAttachment', true)->call('save')->assertHasNoErrors();
    $this->actingAs($viewer)->get($url)->assertNotFound();
    $this->get($detail)->assertSee('Trees and graphs');
});
