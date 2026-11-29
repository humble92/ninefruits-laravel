<?php

namespace App\Domain\Lms\Connectors;

use App\Domain\Lms\Connectors\Support\CourseProfile;
use App\Domain\Lms\Connectors\Support\LmsConnectorException;
use App\Domain\Lms\Connectors\Support\OAuthTokens;
use App\Domain\Lms\Connectors\Support\PlatformOptions;
use App\Domain\Lms\Connectors\Support\UserProfile;
use App\Domain\Lms\Contracts\LmsConnector;
use App\Models\Lms\LmsPlatform;
use App\Models\Offering\Section;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Open edX (Teak and later) through the LMS and Studio REST APIs
 * (docs/lms-integration-guide.md 4.2). Base URL is the LMS root. Credentials `client_id`
 * and `client_secret` of a client credentials OAuth application whose user is global staff.
 * Options: `org` (required, the course key organization), `studio_url` (required, the CMS
 * root), `learning_url` (the learning MFE root, for course links), `enrollment_mode`
 * (default audit), `create_users` (default true), plus the common ones.
 *
 * The course key is `course-v1:{org}+{course code}+{term code}_{section code}`; users are
 * matched by email and identified by username. Instructors are enrolled and added to the
 * course team with the instructor role.
 */
class OpenEdxConnector implements LmsConnector
{
    private const string DRIVER = 'openedx';

    public function __construct(private readonly HttpFactory $http, private readonly OAuthTokens $tokens) {}

    public function ensureCourse(LmsPlatform $platform, Section $section): array
    {
        $course = CourseProfile::of($platform, $section);
        $org = self::keyPart(PlatformOptions::requiredOption($platform, 'org'));
        $number = self::keyPart($course->courseCode);
        $run = self::keyPart("{$course->termCode}_{$course->sectionCode}");
        $key = "course-v1:{$org}+{$number}+{$run}";
        $studio = rtrim(PlatformOptions::requiredOption($platform, 'studio_url'), '/');

        if ($this->send($platform, 'get', "{$studio}/api/v1/course_runs/{$key}/", 'course run lookup', allow: [404])->status() === 404) {
            $this->send($platform, 'post', "{$studio}/api/v1/course_runs/", 'course run create', [
                'org' => $org,
                'number' => $number,
                'run' => $run,
                'title' => $course->title,
                'pacing_type' => 'instructor_paced',
                'schedule' => array_filter([
                    'start' => $course->startsOn?->startOfDay()->utc()->toIso8601ZuluString(),
                    'end' => $course->endsOn?->endOfDay()->utc()->toIso8601ZuluString(),
                ]),
                'team' => [],
            ]);
        }

        $learning = PlatformOptions::option($platform, 'learning_url');

        return ['id' => $key, 'url' => $learning !== null ? rtrim((string) $learning, '/')."/learning/course/{$key}/home" : PlatformOptions::baseUrl($platform)."/courses/{$key}/"];
    }

    public function ensureUser(LmsPlatform $platform, User $user): string
    {
        $profile = UserProfile::of($platform, $user);
        $base = PlatformOptions::baseUrl($platform);
        $found = $this->send($platform, 'get', "{$base}/api/user/v1/accounts", 'account lookup', ['email' => $profile->email], allow: [404])->json();
        $username = is_array($found) ? ($found[0]['username'] ?? $found['username'] ?? null) : null;

        if (is_string($username) && $username !== '') {
            return $username;
        }

        if (! PlatformOptions::flag($platform, 'create_users', true)) {
            throw LmsConnectorException::platform(self::DRIVER, 'account lookup', "no account with the user's email; create_users is off");
        }

        $username = self::username($profile, $user);
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->asForm()->acceptJson()->post("{$base}/api/user/v1/account/registration/", [
            'email' => $profile->email,
            'name' => trim("{$profile->givenName} {$profile->familyName}"),
            'username' => $username,
            // Never told to anyone: people sign in through the institution's SSO or reset it.
            'password' => Str::password(32),
            'honor_code' => 'true',
            'terms_of_service' => 'true',
        ]);

        if ($response->failed()) {
            throw LmsConnectorException::request(self::DRIVER, 'account registration', $response, mb_substr($response->body(), 0, 300));
        }

        return $username;
    }

    public function enroll(LmsPlatform $platform, string $courseId, string $userId, string $role): void
    {
        $this->enrollment($platform, $courseId, $userId, true);

        if ($role === 'instructor') {
            // A partial update adds to the team and keeps the existing members.
            $studio = rtrim(PlatformOptions::requiredOption($platform, 'studio_url'), '/');
            $this->send($platform, 'patch', "{$studio}/api/v1/course_runs/{$courseId}/", 'course team update', ['team' => [['user' => $userId, 'role' => 'instructor']]]);
        }
    }

    public function unenroll(LmsPlatform $platform, string $courseId, string $userId): void
    {
        $this->enrollment($platform, $courseId, $userId, false);
    }

    public function members(LmsPlatform $platform, string $courseId): array
    {
        $studio = rtrim(PlatformOptions::requiredOption($platform, 'studio_url'), '/');
        $team = [];

        foreach ($this->send($platform, 'get', "{$studio}/api/v1/course_runs/{$courseId}/", 'course run lookup')->json('team') ?? [] as $member) {
            if (in_array($member['role'] ?? null, ['instructor', 'staff'], true)) {
                $team[] = $member['user'] ?? null;
            }
        }
        $members = [];

        foreach ($this->pages($platform, PlatformOptions::baseUrl($platform).'/api/enrollment/v1/enrollments/', ['course_id' => $courseId], 'enrollment list') as $enrollment) {
            if (($enrollment['is_active'] ?? true) && isset($enrollment['user'])) {
                $members[(string) $enrollment['user']] = in_array($enrollment['user'], $team, true) ? 'instructor' : 'student';
            }
        }

        return $members;
    }

    public function finalScores(LmsPlatform $platform, string $courseId): array
    {
        $scores = [];

        foreach ($this->pages($platform, PlatformOptions::baseUrl($platform)."/api/grades/v1/courses/{$courseId}/", [], 'course grades') as $grade) {
            if (isset($grade['username']) && is_numeric($grade['percent'] ?? null)) {
                $scores[(string) $grade['username']] = round((float) $grade['percent'] * 100, 2);
            }
        }

        return $scores;
    }

    private function enrollment(LmsPlatform $platform, string $courseId, string $username, bool $active): void
    {
        $this->send($platform, 'post', PlatformOptions::baseUrl($platform).'/api/enrollment/v1/enrollment', $active ? 'enrollment' : 'unenrollment', [
            'user' => $username,
            'mode' => (string) PlatformOptions::option($platform, 'enrollment_mode', 'audit'),
            'is_active' => $active,
            'course_details' => ['course_id' => $courseId],
        ]);
    }

    /**
     * Every result of a paged list (`next` is an absolute URL, or null on the last page).
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(LmsPlatform $platform, string $url, array $query, string $step): array
    {
        $results = [];
        $response = $this->send($platform, 'get', $url, $step, ['page_size' => 100, ...$query]);

        while (true) {
            $body = $response->json();
            array_push($results, ...(array_is_list($body ?? []) ? ($body ?? []) : ($body['results'] ?? [])));
            $next = is_array($body) && ! array_is_list($body) ? ($body['next'] ?? null) : null;

            if (! is_string($next) || $next === '') {
                return $results;
            }

            $response = $this->send($platform, 'get', $next, $step);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     */
    private function send(LmsPlatform $platform, string $method, string $url, string $step, array $data = [], array $allow = []): Response
    {
        $tokenUrl = PlatformOptions::baseUrl($platform).'/oauth2/access_token';
        $token = $this->tokens->clientCredentials($platform, $tokenUrl, [
            'client_id' => PlatformOptions::credential($platform, 'client_id'),
            'client_secret' => PlatformOptions::credential($platform, 'client_secret'),
            'token_type' => 'jwt',
        ]);
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->acceptJson()->withToken($token, 'JWT')
            ->send(strtoupper($method), $url, $method === 'get' ? ($data === [] ? [] : ['query' => $data]) : ['json' => $data]);

        if ($response->status() === 401) {
            $this->tokens->forget($platform, $tokenUrl);
        }

        if ($response->failed() && ! in_array($response->status(), $allow, true)) {
            throw LmsConnectorException::request(self::DRIVER, $step, $response);
        }

        return $response;
    }

    /**
     * Course key parts allow letters, digits and `_ - .`.
     */
    private static function keyPart(string $value): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_.\-]+/', '_', $value), '_');
    }

    /**
     * 2 to 30 characters of letters, digits, `_` and `-`: the email's local part and the user id, unique per user.
     */
    private static function username(UserProfile $profile, User $user): string
    {
        $local = (string) preg_replace('/[^A-Za-z0-9_\-]+/', '_', Str::before($profile->username, '@'));

        return mb_substr(trim($local, '_-') ?: 'user', 0, 30 - strlen("_{$user->id}"))."_{$user->id}";
    }
}
