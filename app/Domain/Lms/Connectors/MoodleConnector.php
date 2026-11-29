<?php

namespace App\Domain\Lms\Connectors;

use App\Domain\Lms\Connectors\Support\CourseProfile;
use App\Domain\Lms\Connectors\Support\LmsConnectorException;
use App\Domain\Lms\Connectors\Support\PlatformOptions;
use App\Domain\Lms\Connectors\Support\UserProfile;
use App\Domain\Lms\Contracts\LmsConnector;
use App\Models\Lms\LmsPlatform;
use App\Models\Offering\Section;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Moodle 4.x/5.x through its REST web services (docs/lms-integration-guide.md 4.1).
 * Credential `token` (a web service token of a service that allows the functions below).
 * Options: `category_id` (default 1), `role_instructor`/`role_student` (role ids, default
 * 3 editingteacher / 5 student), `user_auth` (default manual), `course_visible` (default
 * true), plus the common ones (`id_prefix`, `locale`, `username`, `timeout`).
 *
 * Courses are found by `idnumber` (then adopted by `shortname` when nobody owns it), users
 * by `idnumber` then email. Enrolments use the course's manual enrolment instance.
 */
class MoodleConnector implements LmsConnector
{
    private const string DRIVER = 'moodle';

    private const array ROLES = ['instructor' => 3, 'student' => 5];

    public function __construct(private readonly HttpFactory $http) {}

    public function ensureCourse(LmsPlatform $platform, Section $section): array
    {
        $course = CourseProfile::of($platform, $section);
        $found = $this->findCourse($platform, 'idnumber', $course->externalId)
            ?? $this->findCourse($platform, 'shortname', $course->code, unclaimed: true);

        if ($found !== null) {
            return $this->course($platform, (string) $found['id']);
        }

        $created = $this->call($platform, 'core_course_create_courses', ['courses' => [array_filter([
            'fullname' => $course->title,
            'shortname' => $course->code,
            'idnumber' => $course->externalId,
            'categoryid' => (int) PlatformOptions::option($platform, 'category_id', 1),
            'startdate' => $course->startsOn?->startOfDay()->getTimestamp(),
            'enddate' => $course->endsOn?->endOfDay()->getTimestamp(),
            'visible' => PlatformOptions::flag($platform, 'course_visible', true) ? 1 : 0,
        ], fn ($value) => $value !== null)]]);

        return $this->course($platform, (string) ($created[0]['id'] ?? throw LmsConnectorException::platform(self::DRIVER, 'core_course_create_courses', 'no course id returned')));
    }

    public function ensureUser(LmsPlatform $platform, User $user): string
    {
        $profile = UserProfile::of($platform, $user);

        foreach (['idnumber' => $profile->externalId, 'email' => $profile->email] as $field => $value) {
            $found = $this->call($platform, 'core_user_get_users_by_field', ['field' => $field, 'values' => [$value]]);

            if (isset($found[0]['id'])) {
                return (string) $found[0]['id'];
            }
        }

        $auth = (string) PlatformOptions::option($platform, 'user_auth', 'manual');
        $created = $this->call($platform, 'core_user_create_users', ['users' => [array_filter([
            'username' => mb_strtolower($profile->username),
            'auth' => $auth,
            // Manual accounts get a generated password mailed by Moodle; SSO accounts need none.
            'createpassword' => $auth === 'manual' ? 1 : null,
            'firstname' => $profile->givenName,
            'lastname' => $profile->familyName,
            'email' => $profile->email,
            'idnumber' => $profile->externalId,
        ], fn ($value) => $value !== null)]]);

        return (string) ($created[0]['id'] ?? throw LmsConnectorException::platform(self::DRIVER, 'core_user_create_users', 'no user id returned'));
    }

    public function enroll(LmsPlatform $platform, string $courseId, string $userId, string $role): void
    {
        $this->call($platform, 'enrol_manual_enrol_users', ['enrolments' => [[
            'roleid' => (int) PlatformOptions::role($platform, $role, self::ROLES),
            'userid' => (int) $userId,
            'courseid' => (int) $courseId,
        ]]]);
    }

    public function unenroll(LmsPlatform $platform, string $courseId, string $userId): void
    {
        $this->call($platform, 'enrol_manual_unenrol_users', ['enrolments' => [['userid' => (int) $userId, 'courseid' => (int) $courseId]]]);
    }

    public function members(LmsPlatform $platform, string $courseId): array
    {
        $users = $this->call($platform, 'core_enrol_get_enrolled_users', [
            'courseid' => (int) $courseId,
            'options' => [['name' => 'userfields', 'value' => 'id,roles']],
        ]);
        $members = [];

        foreach (is_array($users) ? $users : [] as $member) {
            $roles = array_map(fn (array $role) => in_array($role['shortname'] ?? null, ['editingteacher', 'teacher'], true) ? 'instructor'
                : PlatformOptions::contractRole($platform, (string) $role['roleid'], self::ROLES), $member['roles'] ?? []);
            $members[(string) $member['id']] = in_array('instructor', $roles, true) ? 'instructor' : ($roles[0] ?? 'student');
        }

        return $members;
    }

    public function finalScores(LmsPlatform $platform, string $courseId): array
    {
        $report = $this->call($platform, 'gradereport_user_get_grade_items', ['courseid' => (int) $courseId]);
        $scores = [];

        foreach ($report['usergrades'] ?? [] as $grades) {
            foreach ($grades['gradeitems'] ?? [] as $item) {
                if (($item['itemtype'] ?? null) !== 'course' || ! is_numeric($item['graderaw'] ?? null)) {
                    continue;
                }

                $min = (float) ($item['grademin'] ?? 0);
                $range = (float) ($item['grademax'] ?? 100) - $min;

                if ($range > 0) {
                    $scores[(string) $grades['userid']] = round(((float) $item['graderaw'] - $min) / $range * 100, 2);
                }
            }
        }

        return $scores;
    }

    /**
     * @return array{id: string, url: string}
     */
    private function course(LmsPlatform $platform, string $id): array
    {
        return ['id' => $id, 'url' => PlatformOptions::baseUrl($platform)."/course/view.php?id={$id}"];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCourse(LmsPlatform $platform, string $field, string $value, bool $unclaimed = false): ?array
    {
        $courses = $this->call($platform, 'core_course_get_courses_by_field', ['field' => $field, 'value' => $value])['courses'] ?? [];

        foreach ($courses as $course) {
            // A course found by shortname is adopted only when it carries no other system's idnumber.
            if (! $unclaimed || ($course['idnumber'] ?? '') === '') {
                return $course;
            }
        }

        return null;
    }

    /**
     * One web service call. Moodle answers errors with HTTP 200 and an `exception` body.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function call(LmsPlatform $platform, string $function, array $parameters): mixed
    {
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->asForm()->acceptJson()
            ->post(PlatformOptions::baseUrl($platform).'/webservice/rest/server.php', [
                'wstoken' => PlatformOptions::credential($platform, 'token'),
                'wsfunction' => $function,
                'moodlewsrestformat' => 'json',
                ...$parameters,
            ]);

        if ($response->failed()) {
            throw LmsConnectorException::request(self::DRIVER, $function, $response);
        }

        $body = $response->json();

        if (is_array($body) && isset($body['exception'])) {
            throw LmsConnectorException::platform(self::DRIVER, $function, trim(($body['errorcode'] ?? '').': '.($body['message'] ?? ''), ': '));
        }

        return $body;
    }
}
