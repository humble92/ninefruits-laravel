<?php

namespace App\Domain\Lms\Connectors;

use App\Domain\Lms\Connectors\Support\BrightspaceKeys;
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
 * D2L Brightspace through the Valence REST API (docs/lms-integration-guide.md 4.3).
 * Credentials `client_id`, `private_key` (RSA PEM) and optionally `key_id`: an OAuth 2.0
 * client credentials app bound to a service user, with the JWKS URL
 * `{app}/lms/{platform code}/jwks.json`. Options: `course_template_id` and `user_role_id`
 * (required, org-specific), `role_instructor`/`role_student` (required course role ids),
 * `semester_id`, `org_unit_type_id` (default 3, course offering), `lp_version` (1.50),
 * `le_version` (1.82), `scope` (default `core:*:*`), `token_url`, plus the common ones.
 *
 * Course offerings are found by their exact code `{term}-{course}-{section}`, users by
 * OrgDefinedId (`{prefix}U{id}`) then user name (the email).
 */
class BrightspaceConnector implements LmsConnector
{
    private const string DRIVER = 'brightspace';

    private const string TOKEN_URL = 'https://auth.brightspace.com/core/connect/token';

    public function __construct(private readonly HttpFactory $http, private readonly OAuthTokens $tokens) {}

    public function ensureCourse(LmsPlatform $platform, Section $section): array
    {
        $course = CourseProfile::of($platform, $section);
        // Codes allow 50 characters and none of \:*?"<>|'#,%&.
        $code = mb_substr((string) preg_replace('/[\\\\:*?"<>|\'#,%&\s]+/', '_', $course->code), 0, 50);
        $found = $this->send($platform, 'get', $this->lp($platform, '/orgstructure/'), 'course lookup', [
            'exactOrgUnitCode' => $code,
            'orgUnitType' => (string) PlatformOptions::option($platform, 'org_unit_type_id', 3),
        ])->json('Items.0.Identifier');

        $id = $found ?? $this->send($platform, 'post', $this->lp($platform, '/courses/'), 'course create', [
            'Name' => mb_substr($course->title, 0, 128),
            'Code' => $code,
            'Path' => '',
            'CourseTemplateId' => (int) PlatformOptions::requiredOption($platform, 'course_template_id'),
            'SemesterId' => ($semester = PlatformOptions::option($platform, 'semester_id')) === null ? null : (int) $semester,
            'StartDate' => $course->startsOn?->startOfDay()->utc()->toIso8601ZuluString(),
            'EndDate' => $course->endsOn?->endOfDay()->utc()->toIso8601ZuluString(),
            'LocaleId' => null,
            'ForceLocale' => false,
            'ShowAddressBook' => false,
            'Description' => ['Content' => '', 'Type' => 'Text'],
            'CanSelfRegister' => false,
        ])->json('Identifier');

        return ['id' => (string) $id, 'url' => PlatformOptions::baseUrl($platform)."/d2l/home/{$id}"];
    }

    public function ensureUser(LmsPlatform $platform, User $user): string
    {
        $profile = UserProfile::of($platform, $user);
        $byId = $this->send($platform, 'get', $this->lp($platform, '/users/'), 'user lookup', ['orgDefinedId' => $profile->externalId], allow: [404]);

        if ($byId->successful() && isset($byId->json()[0]['UserId'])) {
            return (string) $byId->json()[0]['UserId'];
        }

        $byName = $this->send($platform, 'get', $this->lp($platform, '/users/'), 'user lookup', ['userName' => $profile->username], allow: [404]);

        if ($byName->successful() && $byName->json('UserId') !== null) {
            return (string) $byName->json('UserId');
        }

        return (string) $this->send($platform, 'post', $this->lp($platform, '/users/'), 'user create', [
            'OrgDefinedId' => $profile->externalId,
            'FirstName' => $profile->givenName,
            'MiddleName' => '',
            'LastName' => $profile->familyName,
            'ExternalEmail' => $profile->email,
            'UserName' => $profile->username,
            'RoleId' => (int) PlatformOptions::requiredOption($platform, 'user_role_id'),
            'IsActive' => true,
            'SendCreationEmail' => false,
        ])->json('UserId');
    }

    public function enroll(LmsPlatform $platform, string $courseId, string $userId, string $role): void
    {
        // Enrolling again replaces the role; Brightspace keeps one enrollment per user and org unit.
        $this->send($platform, 'post', $this->lp($platform, '/enrollments/'), 'enrollment', [
            'OrgUnitId' => (int) $courseId,
            'UserId' => (int) $userId,
            'RoleId' => (int) PlatformOptions::role($platform, $role, []),
        ]);
    }

    public function unenroll(LmsPlatform $platform, string $courseId, string $userId): void
    {
        $this->send($platform, 'delete', $this->lp($platform, "/enrollments/orgUnits/{$courseId}/users/{$userId}"), 'unenrollment', allow: [404]);
    }

    public function members(LmsPlatform $platform, string $courseId): array
    {
        $members = [];
        $bookmark = null;

        do {
            $page = $this->send($platform, 'get', $this->lp($platform, "/enrollments/orgUnits/{$courseId}/users/"), 'enrollment list', array_filter(['bookmark' => $bookmark]))->json();

            foreach ($page['Items'] ?? [] as $item) {
                $members[(string) $item['User']['Identifier']] = PlatformOptions::contractRole($platform, (string) ($item['Role']['Id'] ?? ''), []);
            }

            $bookmark = ($page['PagingInfo']['HasMoreItems'] ?? false) ? ($page['PagingInfo']['Bookmark'] ?? null) : null;
        } while ($bookmark !== null && $bookmark !== '');

        return $members;
    }

    public function finalScores(LmsPlatform $platform, string $courseId): array
    {
        $scores = [];
        $url = PlatformOptions::baseUrl($platform).'/d2l/api/le/'.PlatformOptions::option($platform, 'le_version', '1.82')."/{$courseId}/grades/final/values/";

        while ($url !== null) {
            $page = $this->send($platform, 'get', $url, 'final grades')->json();

            foreach ($page['Objects'] ?? [] as $value) {
                $grade = $value['GradeValue'] ?? null;

                if (is_numeric($grade['PointsNumerator'] ?? null) && (float) ($grade['PointsDenominator'] ?? 0) > 0) {
                    $scores[(string) $value['User']['Identifier']] = round((float) $grade['PointsNumerator'] / (float) $grade['PointsDenominator'] * 100, 2);
                }
            }

            $url = is_string($page['Next'] ?? null) && $page['Next'] !== '' ? $page['Next'] : null;
        }

        return $scores;
    }

    private function lp(LmsPlatform $platform, string $path): string
    {
        return PlatformOptions::baseUrl($platform).'/d2l/api/lp/'.PlatformOptions::option($platform, 'lp_version', '1.50').$path;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     */
    private function send(LmsPlatform $platform, string $method, string $url, string $step, array $data = [], array $allow = []): Response
    {
        $tokenUrl = (string) PlatformOptions::option($platform, 'token_url', self::TOKEN_URL);
        $token = $this->tokens->clientCredentials($platform, $tokenUrl, [
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => BrightspaceKeys::assertion($platform, $tokenUrl),
            'scope' => (string) PlatformOptions::option($platform, 'scope', 'core:*:*'),
        ]);
        $response = $this->http->timeout(PlatformOptions::timeout($platform))->acceptJson()->withToken($token)
            ->send(strtoupper($method), $url, $method === 'get' ? ($data === [] ? [] : ['query' => $data]) : ($data === [] ? [] : ['json' => $data]));

        if ($response->status() === 401) {
            $this->tokens->forget($platform, $tokenUrl);
        }

        if ($response->failed() && ! in_array($response->status(), $allow, true)) {
            throw LmsConnectorException::request(self::DRIVER, $step, $response, Str::limit(trim(strip_tags($response->body())), 300, ''));
        }

        return $response;
    }
}
