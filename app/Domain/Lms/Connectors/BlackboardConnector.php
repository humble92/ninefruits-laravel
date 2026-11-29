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
 * Blackboard Learn (SaaS, Original and Ultra courses) through its public REST API
 * (docs/lms-integration-guide.md 4.4). Credentials `key` and `secret` of an application
 * registered on the Anthology developer portal and added as a REST API integration in
 * Learn. Options: `data_source_id` (e.g. `externalId:SIS.NINEFRUITS`), `term_id`,
 * `course_available` (default true), `role_instructor`/`role_student` (course role ids,
 * default Instructor / Student), plus the common ones.
 *
 * Courses and users are addressed by `externalId:` (the idempotency key); existing accounts
 * are adopted by user name. The final score is the gradebook's external grade column.
 */
class BlackboardConnector implements LmsConnector
{
    private const string DRIVER = 'blackboard';

    private const array ROLES = ['instructor' => 'Instructor', 'student' => 'Student'];

    private const string API = '/learn/api/public';

    public function __construct(private readonly HttpFactory $http, private readonly OAuthTokens $tokens) {}

    public function ensureCourse(LmsPlatform $platform, Section $section): array
    {
        $course = CourseProfile::of($platform, $section);
        $response = $this->send($platform, 'get', '/v3/courses/externalId:'.rawurlencode($course->externalId), 'course lookup', allow: [404]);

        if ($response->status() === 404) {
            $response = $this->send($platform, 'post', '/v3/courses', 'course create', array_filter([
                'externalId' => $course->externalId,
                'courseId' => Str::limit($course->code, 100, ''),
                'name' => Str::limit($course->title, 333, ''),
                'dataSourceId' => PlatformOptions::option($platform, 'data_source_id'),
                'termId' => PlatformOptions::option($platform, 'term_id'),
                'availability' => ['available' => PlatformOptions::flag($platform, 'course_available', true) ? 'Yes' : 'No'],
            ], fn ($value) => $value !== null));
        }

        $id = (string) $response->json('id');

        return ['id' => $id, 'url' => $response->json('externalAccessUrl') ?? PlatformOptions::baseUrl($platform)."/ultra/courses/{$id}/outline"];
    }

    public function ensureUser(LmsPlatform $platform, User $user): string
    {
        $profile = UserProfile::of($platform, $user);

        foreach (['externalId' => $profile->externalId, 'userName' => $profile->username] as $prefix => $value) {
            $response = $this->send($platform, 'get', "/v1/users/{$prefix}:".rawurlencode($value), 'user lookup', allow: [404]);

            if ($response->successful()) {
                return (string) $response->json('id');
            }
        }

        $response = $this->send($platform, 'post', '/v1/users', 'user create', array_filter([
            'externalId' => $profile->externalId,
            'userName' => $profile->username,
            // Required by the API; people sign in through the institution's SSO or reset it.
            'password' => Str::password(32),
            'dataSourceId' => PlatformOptions::option($platform, 'data_source_id'),
            'name' => ['given' => $profile->givenName, 'family' => $profile->familyName],
            'contact' => ['email' => $profile->email],
            'availability' => ['available' => 'Yes'],
        ], fn ($value) => $value !== null));

        return (string) $response->json('id');
    }

    public function enroll(LmsPlatform $platform, string $courseId, string $userId, string $role): void
    {
        $path = '/v1/courses/'.rawurlencode($courseId).'/users/'.rawurlencode($userId);
        $body = array_filter([
            'courseRoleId' => PlatformOptions::role($platform, $role, self::ROLES),
            'dataSourceId' => PlatformOptions::option($platform, 'data_source_id'),
            'availability' => ['available' => 'Yes'],
        ], fn ($value) => $value !== null);

        // PUT creates the membership; an existing one (409) is updated to the role.
        if ($this->send($platform, 'put', $path, 'membership create', $body, allow: [409])->status() === 409) {
            unset($body['dataSourceId']);
            $this->send($platform, 'patch', $path, 'membership update', $body);
        }
    }

    public function unenroll(LmsPlatform $platform, string $courseId, string $userId): void
    {
        $this->send($platform, 'delete', '/v1/courses/'.rawurlencode($courseId).'/users/'.rawurlencode($userId), 'membership delete', allow: [404]);
    }

    public function members(LmsPlatform $platform, string $courseId): array
    {
        $members = [];

        foreach ($this->pages($platform, '/v1/courses/'.rawurlencode($courseId).'/users', ['fields' => 'userId,courseRoleId'], 'membership list') as $membership) {
            $members[(string) $membership['userId']] = PlatformOptions::contractRole($platform, (string) $membership['courseRoleId'], self::ROLES);
        }

        return $members;
    }

    public function finalScores(LmsPlatform $platform, string $courseId): array
    {
        $course = '/v2/courses/'.rawurlencode($courseId).'/gradebook/columns';
        $column = collect($this->pages($platform, $course, ['fields' => 'id,externalGrade,score'], 'gradebook columns'))->firstWhere('externalGrade', true);

        if ($column === null) {
            return [];
        }

        $possible = (float) ($column['score']['possible'] ?? 0);
        $scores = [];

        // displayGrade is what the gradebook shows (an override included); the top-level score is only the override.
        foreach ($this->pages($platform, "{$course}/".rawurlencode((string) $column['id']).'/users', ['fields' => 'userId,displayGrade'], 'gradebook grades') as $grade) {
            if (is_numeric($grade['displayGrade']['score'] ?? null) && $possible > 0) {
                $scores[(string) $grade['userId']] = round((float) $grade['displayGrade']['score'] / $possible * 100, 2);
            }
        }

        return $scores;
    }

    /**
     * Every result of a paged list (`paging.nextPage` is a path with its query).
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(LmsPlatform $platform, string $path, array $query, string $step): array
    {
        $results = [];
        $response = $this->send($platform, 'get', $path, $step, ['limit' => 200, ...$query]);

        while (true) {
            array_push($results, ...($response->json('results') ?? []));
            $next = $response->json('paging.nextPage');

            if (! is_string($next) || $next === '') {
                return $results;
            }

            $response = $this->send($platform, 'get', Str::after($next, self::API), $step);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow  statuses that are answers, not failures
     */
    private function send(LmsPlatform $platform, string $method, string $path, string $step, array $data = [], array $allow = []): Response
    {
        $base = PlatformOptions::baseUrl($platform);
        $tokenUrl = $base.self::API.'/v1/oauth2/token';
        $token = $this->tokens->clientCredentials($platform, $tokenUrl, [], [PlatformOptions::credential($platform, 'key'), PlatformOptions::credential($platform, 'secret')]);
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->acceptJson()->withToken($token)
            ->send(strtoupper($method), $base.self::API.$path, $method === 'get' ? ($data === [] ? [] : ['query' => $data]) : ($data === [] ? [] : ['json' => $data]));

        if ($response->status() === 401) {
            $this->tokens->forget($platform, $tokenUrl);
        }

        if ($response->failed() && ! in_array($response->status(), $allow, true)) {
            throw LmsConnectorException::request(self::DRIVER, $step, $response);
        }

        return $response;
    }
}
