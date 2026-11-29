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
use Illuminate\Http\Client\Response;

/**
 * Canvas LMS (Instructure) through its REST API (docs/lms-integration-guide.md 4.5).
 * Credential `token` (an access token of an admin account with SIS permissions). Options:
 * `account_id` (default 1, the root account; sub-account for new courses), `publish_courses`
 * (default false), `authentication_provider_id` (logins of new users, e.g. SAML),
 * `unenroll_task` (conclude, the default, keeps the grades; or delete), `role_instructor` /
 * `role_student` (enrollment types, default TeacherEnrollment / StudentEnrollment), plus
 * the common ones.
 *
 * Courses and users are addressed by SIS id (`sis_course_id:`, `sis_user_id:`); existing
 * accounts are adopted by login id. Scores are the enrollment's grade override when set,
 * else its final score (percent).
 */
class CanvasConnector implements LmsConnector
{
    private const string DRIVER = 'canvas';

    private const array ROLES = ['instructor' => 'TeacherEnrollment', 'student' => 'StudentEnrollment'];

    public function __construct(private readonly HttpFactory $http) {}

    public function ensureCourse(LmsPlatform $platform, Section $section): array
    {
        $course = CourseProfile::of($platform, $section);
        $response = $this->send($platform, 'get', '/courses/sis_course_id:'.rawurlencode($course->externalId), 'course lookup', allow: [404]);

        if ($response->status() === 404) {
            $response = $this->send($platform, 'post', '/accounts/'.$this->account($platform).'/courses', 'course create', [
                'course' => array_filter([
                    'name' => $course->title,
                    'course_code' => $course->code,
                    'sis_course_id' => $course->externalId,
                    'start_at' => $course->startsOn?->startOfDay()->utc()->toIso8601ZuluString(),
                    'end_at' => $course->endsOn?->endOfDay()->utc()->toIso8601ZuluString(),
                ]),
                'offer' => PlatformOptions::flag($platform, 'publish_courses', false),
                'enroll_me' => false,
            ]);
        }

        $id = (string) $response->json('id');

        return ['id' => $id, 'url' => PlatformOptions::baseUrl($platform)."/courses/{$id}"];
    }

    public function ensureUser(LmsPlatform $platform, User $user): string
    {
        $profile = UserProfile::of($platform, $user);
        $response = $this->send($platform, 'get', '/users/sis_user_id:'.rawurlencode($profile->externalId), 'user lookup', allow: [404]);

        if ($response->successful()) {
            return (string) $response->json('id');
        }

        $byLogin = $this->send($platform, 'get', '/users/sis_login_id:'.rawurlencode($profile->username), 'user lookup', allow: [404]);

        if ($byLogin->successful()) {
            return (string) $byLogin->json('id');
        }

        return (string) $this->send($platform, 'post', '/accounts/'.$this->account($platform).'/users', 'user create', [
            'user' => ['name' => trim("{$profile->givenName} {$profile->familyName}"), 'sortable_name' => "{$profile->familyName}, {$profile->givenName}", 'skip_registration' => true],
            'pseudonym' => array_filter([
                'unique_id' => $profile->username,
                'sis_user_id' => $profile->externalId,
                'authentication_provider_id' => PlatformOptions::option($platform, 'authentication_provider_id'),
                'send_confirmation' => false,
            ], fn ($value) => $value !== null),
            'communication_channel' => ['type' => 'email', 'address' => $profile->email, 'skip_confirmation' => true],
        ])->json('id');
    }

    public function enroll(LmsPlatform $platform, string $courseId, string $userId, string $role): void
    {
        $this->send($platform, 'post', '/courses/'.rawurlencode($courseId).'/enrollments', 'enrollment', [
            'enrollment' => [
                'user_id' => $userId,
                'type' => PlatformOptions::role($platform, $role, self::ROLES),
                'enrollment_state' => 'active',
                'notify' => false,
            ],
        ]);
    }

    public function unenroll(LmsPlatform $platform, string $courseId, string $userId): void
    {
        $task = PlatformOptions::option($platform, 'unenroll_task', 'conclude') === 'delete' ? 'delete' : 'conclude';

        foreach ($this->enrollments($platform, $courseId, ['user_id' => $userId]) as $enrollment) {
            $this->send($platform, 'delete', '/courses/'.rawurlencode($courseId).'/enrollments/'.$enrollment['id'], 'unenrollment', ['task' => $task], allow: [404]);
        }
    }

    public function members(LmsPlatform $platform, string $courseId): array
    {
        $members = [];

        foreach ($this->enrollments($platform, $courseId) as $enrollment) {
            $role = PlatformOptions::contractRole($platform, (string) ($enrollment['type'] ?? ''), self::ROLES);
            $key = (string) $enrollment['user_id'];
            // One user can hold several enrollments (sections, roles): instructor wins.
            $members[$key] = ($members[$key] ?? null) === 'instructor' ? 'instructor' : $role;
        }

        return $members;
    }

    public function finalScores(LmsPlatform $platform, string $courseId): array
    {
        $scores = [];

        foreach ($this->enrollments($platform, $courseId, ['type[]' => self::ROLES['student']]) as $enrollment) {
            $grades = $enrollment['grades'] ?? [];
            $score = $grades['override_score'] ?? $grades['final_score'] ?? null;

            if (is_numeric($score)) {
                $scores[(string) $enrollment['user_id']] = round((float) $score, 2);
            }
        }

        return $scores;
    }

    /**
     * Active and invited enrollments of the course, every page (`Link: <…>; rel="next"`).
     *
     * @param  array<string, string>  $filter
     * @return list<array<string, mixed>>
     */
    private function enrollments(LmsPlatform $platform, string $courseId, array $filter = []): array
    {
        $query = http_build_query(['per_page' => 100, ...$filter]).'&state[]=active&state[]=invited';
        $url = PlatformOptions::baseUrl($platform).'/api/v1/courses/'.rawurlencode($courseId).'/enrollments?'.$query;
        $results = [];

        while ($url !== null) {
            $response = $this->request($platform, 'get', $url, 'enrollment list');
            array_push($results, ...($response->json() ?? []));
            $url = preg_match('/<([^>]+)>;\s*rel="next"/', $response->header('Link'), $match) === 1 ? $match[1] : null;
        }

        return $results;
    }

    private function account(LmsPlatform $platform): string
    {
        return rawurlencode((string) PlatformOptions::option($platform, 'account_id', 1));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     */
    private function send(LmsPlatform $platform, string $method, string $path, string $step, array $data = [], array $allow = []): Response
    {
        return $this->request($platform, $method, PlatformOptions::baseUrl($platform).'/api/v1'.$path, $step, $data, $allow);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     */
    private function request(LmsPlatform $platform, string $method, string $url, string $step, array $data = [], array $allow = []): Response
    {
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->acceptJson()->withToken(PlatformOptions::credential($platform, 'token'))
            ->send(strtoupper($method), $url, $data === [] ? [] : [in_array($method, ['get', 'delete'], true) ? 'query' : 'json' => $data]);

        if ($response->failed() && ! in_array($response->status(), $allow, true)) {
            $errors = $response->json('errors');
            $detail = is_array($errors) ? mb_substr((string) json_encode($errors, JSON_UNESCAPED_UNICODE), 0, 300) : null;

            throw LmsConnectorException::request(self::DRIVER, $step, $response, $detail);
        }

        return $response;
    }
}
