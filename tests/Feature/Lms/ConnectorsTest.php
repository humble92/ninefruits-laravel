<?php

use App\Domain\Lms\Actions\SyncSection;
use App\Domain\Lms\Connectors\BlackboardConnector;
use App\Domain\Lms\Connectors\BrightspaceConnector;
use App\Domain\Lms\Connectors\CanvasConnector;
use App\Domain\Lms\Connectors\MoodleConnector;
use App\Domain\Lms\Connectors\NullConnector;
use App\Domain\Lms\Connectors\OpenEdxConnector;
use App\Domain\Lms\Connectors\Support\LmsConnectorException;
use App\Domain\Lms\Connectors\Support\PlatformOptions;
use App\Domain\Lms\Enums\LinkStatus;
use App\Domain\Lms\Enums\LmsDriver;
use App\Domain\Lms\Services\ConnectorRegistry;
use App\Models\Lms\LmsCourseLink;
use App\Models\Lms\LmsPlatform;
use App\Models\Lms\LmsUserLink;
use App\Models\Offering\Section;
use App\Models\Person\StudentRecord;
use App\Models\Term\Term;
use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The platform connectors against faked REST APIs (docs/lms-integration-guide.md 4):
 * what each sends for a section and a user, how existing courses and accounts are adopted,
 * roster and score mapping, and the errors the sync log shows.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    $this->term = Term::factory()->published()->between(now()->subMonth()->toDateString(), now()->addMonths(3)->toDateString())->create(['code' => '2026-2']);
    $this->section = Section::factory()->inTerm($this->term)->create(['section_code' => '01']);
    $this->record = StudentRecord::factory()->create(['institutional_email' => 'Kim.Student@Univ.Test']);
    $this->student = User::factory()->create(['person_id' => $this->record->person_id]);
    $this->platformFor = fn (string $driver, array $credentials, array $options = [], string $base = 'https://lms.test') => LmsPlatform::query()->create([
        'code' => strtoupper($driver), 'name' => ['en' => $driver, 'ko' => $driver, 'zh_CN' => $driver], 'driver' => $driver,
        'base_url' => $base, 'credentials' => $credentials, 'options' => $options, 'is_active' => true, 'should_pull_grades' => true,
    ]);
});

it('registers a connector for every driver and keeps the records-only one', function () {
    foreach (LmsDriver::cases() as $driver) {
        expect(ConnectorRegistry::isImplemented($driver))->toBeTrue();
    }

    expect(app(ConnectorRegistry::class)->for(($this->platformFor)('null', [])))->toBeInstanceOf(NullConnector::class)
        ->and(app(ConnectorRegistry::class)->for(($this->platformFor)('canvas', [])))->toBeInstanceOf(CanvasConnector::class);
});

it('reads options as the admin form stores them: flat role keys and text flags', function () {
    $platform = ($this->platformFor)('moodle', [], ['role_student' => '6', 'roles' => ['instructor' => 4], 'course_visible' => 'false', 'create_users' => 'yes', 'publish_courses' => '', 'course_available' => '  ']);

    expect(PlatformOptions::role($platform, 'student', ['student' => 5]))->toBe('6')
        ->and(PlatformOptions::role($platform, 'instructor', []))->toBe('4')
        ->and(PlatformOptions::flag($platform, 'course_visible', true))->toBeFalse()
        ->and(PlatformOptions::flag($platform, 'create_users', false))->toBeTrue()
        ->and(PlatformOptions::flag($platform, 'missing', true))->toBeTrue()
        ->and(PlatformOptions::flag($platform, 'publish_courses', false))->toBeFalse()
        ->and(PlatformOptions::flag($platform, 'course_available', false))->toBeFalse();
});

it('fails with a configuration error before calling a platform without credentials', function () {
    $platform = ($this->platformFor)('moodle', []);

    expect(fn () => app(MoodleConnector::class)->ensureUser($platform, $this->student))->toThrow(LmsConnectorException::class, '[moodle] Credential [token] is missing.');
    Http::assertNothingSent();
});

it('provisions Moodle courses, users, enrolments and reads members and course totals', function () {
    $calls = [];
    Http::fake(['https://lms.test/webservice/rest/server.php' => function (Request $request) use (&$calls) {
        $calls[] = $function = $request['wsfunction'];

        return Http::response(match ($function) {
            'core_course_get_courses_by_field' => ['courses' => $request['field'] === 'shortname' ? [['id' => 99, 'idnumber' => 'OTHER']] : []],
            'core_course_create_courses' => [['id' => 42, 'shortname' => 'x']],
            'core_user_get_users_by_field' => $request['field'] === 'email' ? [['id' => 7]] : [],
            'enrol_manual_enrol_users', 'enrol_manual_unenrol_users' => null,
            'core_enrol_get_enrolled_users' => [['id' => 7, 'roles' => [['roleid' => 5]]], ['id' => 8, 'roles' => [['roleid' => 5], ['roleid' => 3]]]],
            'gradereport_user_get_grade_items' => ['usergrades' => [
                ['userid' => 7, 'gradeitems' => [['itemtype' => 'mod', 'graderaw' => 3], ['itemtype' => 'course', 'graderaw' => 45, 'grademin' => 0, 'grademax' => 50]]],
                ['userid' => 8, 'gradeitems' => [['itemtype' => 'course', 'graderaw' => null, 'grademin' => 0, 'grademax' => 100]]],
            ]],
        });
    }]);
    $platform = ($this->platformFor)('moodle', ['token' => 'ws-token'], ['category_id' => 4]);
    $connector = app(MoodleConnector::class);

    // A course with the same shortname owned by another system is not adopted.
    expect($connector->ensureCourse($platform, $this->section))->toBe(['id' => '42', 'url' => 'https://lms.test/course/view.php?id=42'])
        // The account with the institutional email already exists.
        ->and($connector->ensureUser($platform, $this->student))->toBe('7');
    $connector->enroll($platform, '42', '7', 'student');
    $connector->unenroll($platform, '42', '7');

    expect($connector->members($platform, '42'))->toBe(['7' => 'student', '8' => 'instructor'])
        ->and($connector->finalScores($platform, '42'))->toBe(['7' => 90.0]);

    Http::assertSent(fn (Request $request) => $request['wsfunction'] === 'core_course_create_courses'
        && $request['wstoken'] === 'ws-token'
        && $request['courses'][0]['shortname'] === "2026-2-{$this->section->course->code}-01"
        && $request['courses'][0]['idnumber'] === "NF-S{$this->section->id}"
        && (int) $request['courses'][0]['categoryid'] === 4);
    Http::assertSent(fn (Request $request) => $request['wsfunction'] === 'core_user_get_users_by_field' && $request['field'] === 'email' && $request['values'] === ['kim.student@univ.test']);
    Http::assertSent(fn (Request $request) => $request['wsfunction'] === 'enrol_manual_enrol_users' && $request['enrolments'][0] == ['roleid' => 5, 'userid' => 7, 'courseid' => 42]);
});

it('creates a Moodle account and reports web service errors', function () {
    Http::fake(['https://lms.test/webservice/rest/server.php' => function (Request $request) {
        return Http::response(match ($request['wsfunction']) {
            'core_user_get_users_by_field' => [],
            'core_user_create_users' => [['id' => 11, 'username' => 'x']],
            default => ['exception' => 'webservice_access_exception', 'errorcode' => 'accessexception', 'message' => 'Access control exception'],
        });
    }]);
    $platform = ($this->platformFor)('moodle', ['token' => 't'], ['user_auth' => 'oidc']);
    $connector = app(MoodleConnector::class);

    expect($connector->ensureUser($platform, $this->student))->toBe('11')
        ->and(fn () => $connector->members($platform, '1'))->toThrow(LmsConnectorException::class, '[moodle] core_enrol_get_enrolled_users failed: accessexception: Access control exception');
    Http::assertSent(fn (Request $request) => $request['wsfunction'] === 'core_user_create_users'
        && $request['users'][0]['auth'] === 'oidc' && ! isset($request['users'][0]['createpassword'])
        && $request['users'][0]['username'] === 'kim.student@univ.test' && $request['users'][0]['idnumber'] === "NF-U{$this->student->id}");
});

it('provisions Blackboard Learn courses, users and memberships with a cached token', function () {
    Http::fake([
        'https://bb.test/learn/api/public/v1/oauth2/token' => Http::response(['access_token' => 'bb-token', 'expires_in' => 3600]),
        'https://bb.test/learn/api/public/v3/courses/externalId:*' => Http::response(['status' => 404], 404),
        'https://bb.test/learn/api/public/v3/courses' => Http::response(['id' => '_12_1', 'courseId' => 'x', 'externalAccessUrl' => 'https://bb.test/ultra/courses/_12_1/cl/outline'], 201),
        'https://bb.test/learn/api/public/v1/users/externalId*' => Http::response(['status' => 404], 404),
        'https://bb.test/learn/api/public/v1/users/userName*' => Http::response(['id' => '_5_1']),
        'https://bb.test/learn/api/public/v1/courses/_12_1/users/_5_1' => Http::sequence()->push(['status' => 409], 409)->push(['userId' => '_5_1'])->push([], 204),
        'https://bb.test/learn/api/public/v1/courses/_12_1/users?*' => Http::sequence()
            ->push(['results' => [['userId' => '_5_1', 'courseRoleId' => 'Student']], 'paging' => ['nextPage' => '/learn/api/public/v1/courses/_12_1/users?offset=1&limit=1']])
            ->push(['results' => [['userId' => '_6_1', 'courseRoleId' => 'Instructor']]]),
        'https://bb.test/learn/api/public/v2/courses/_12_1/gradebook/columns?*' => Http::response(['results' => [['id' => '_1_1', 'externalGrade' => false], ['id' => '_2_1', 'externalGrade' => true, 'score' => ['possible' => 200]]]]),
        'https://bb.test/learn/api/public/v2/courses/_12_1/gradebook/columns/_2_1/users*' => Http::response(['results' => [['userId' => '_5_1', 'score' => 120, 'displayGrade' => ['score' => 150]], ['userId' => '_6_1']]]),
    ]);
    $platform = ($this->platformFor)('blackboard', ['key' => 'app-key', 'secret' => 'app-secret'], ['data_source_id' => 'externalId:SIS'], 'https://bb.test');
    $connector = app(BlackboardConnector::class);

    expect($connector->ensureCourse($platform, $this->section))->toBe(['id' => '_12_1', 'url' => 'https://bb.test/ultra/courses/_12_1/cl/outline'])
        ->and($connector->ensureUser($platform, $this->student))->toBe('_5_1');
    // The membership exists already: it is updated instead.
    $connector->enroll($platform, '_12_1', '_5_1', 'instructor');
    $connector->unenroll($platform, '_12_1', '_5_1');

    expect($connector->members($platform, '_12_1'))->toBe(['_5_1' => 'student', '_6_1' => 'instructor'])
        ->and($connector->finalScores($platform, '_12_1'))->toBe(['_5_1' => 75.0]);

    // One token for all calls (cached).
    Http::assertSentCount(12);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth2/token') && $request->hasHeader('Authorization', 'Basic '.base64_encode('app-key:app-secret')));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://bb.test/learn/api/public/v3/courses' && $request['externalId'] === "NF-S{$this->section->id}" && $request['dataSourceId'] === 'externalId:SIS' && $request->hasHeader('Authorization', 'Bearer bb-token'));
    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['courseRoleId'] === 'Instructor');
});

it('links a section through the registry with a real driver', function () {
    Http::fake(['https://lms.test/webservice/rest/server.php' => fn (Request $request) => Http::response(match ($request['wsfunction']) {
        'core_course_get_courses_by_field' => ['courses' => [['id' => 5, 'idnumber' => "NF-S{$this->section->id}"]]],
        default => null,
    })]);
    $platform = ($this->platformFor)('moodle', ['token' => 't']);

    app(SyncSection::class)->handle($platform, $this->section);

    expect(LmsCourseLink::query()->where('section_id', $this->section->id)->sole())->status->toBe(LinkStatus::Linked)->external_course_id->toBe('5')
        ->and(LmsUserLink::query()->count())->toBe(0);
});

it('provisions Open edX course runs, accounts, enrollments and the course team', function () {
    $key = "course-v1:UNIV+{$this->section->course->code}+2026-2_01";
    Http::fake([
        'https://edx.test/oauth2/access_token' => Http::response(['access_token' => 'edx-jwt', 'expires_in' => 3600]),
        "https://studio.edx.test/api/v1/course_runs/{$key}/" => Http::sequence()->push(['detail' => 'Not found.'], 404)->push([])->push(['team' => [['user' => 'lee', 'role' => 'instructor']]]),
        'https://studio.edx.test/api/v1/course_runs/' => Http::response(['id' => $key], 201),
        'https://edx.test/api/user/v1/accounts*' => Http::response([]),
        'https://edx.test/api/user/v1/account/registration/' => Http::response(['success' => true]),
        'https://edx.test/api/enrollment/v1/enrollment' => Http::response(['is_active' => true]),
        'https://edx.test/api/enrollment/v1/enrollments/*' => fn (Request $request) => Http::response(($request->data()['cursor'] ?? null) === 'abc'
            ? ['next' => null, 'results' => [['user' => 'lee', 'is_active' => true], ['user' => 'gone', 'is_active' => false]]]
            : ['next' => 'https://edx.test/api/enrollment/v1/enrollments/?course_id=x&cursor=abc', 'results' => [['user' => 'kim_student_'.$this->student->id, 'is_active' => true]]]),
        "https://edx.test/api/grades/v1/courses/{$key}/*" => Http::response(['next' => null, 'results' => [['username' => 'lee', 'percent' => null], ['username' => 'kim', 'percent' => 0.873]]]),
    ]);
    $platform = ($this->platformFor)('openedx', ['client_id' => 'cid', 'client_secret' => 'cs'], ['org' => 'UNIV', 'studio_url' => 'https://studio.edx.test'], 'https://edx.test');
    $connector = app(OpenEdxConnector::class);

    expect($connector->ensureCourse($platform, $this->section))->toBe(['id' => $key, 'url' => "https://edx.test/courses/{$key}/"])
        ->and($username = $connector->ensureUser($platform, $this->student))->toBe('kim_student_'.$this->student->id);
    $connector->enroll($platform, $key, 'lee', 'instructor');
    $connector->unenroll($platform, $key, $username);

    expect($connector->members($platform, $key))->toBe([$username => 'student', 'lee' => 'instructor'])
        ->and($connector->finalScores($platform, $key))->toBe(['kim' => 87.3]);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://studio.edx.test/api/v1/course_runs/' && $request['org'] === 'UNIV' && $request['run'] === '2026-2_01' && $request->hasHeader('Authorization', 'JWT edx-jwt'));
    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['team'] === [['user' => 'lee', 'role' => 'instructor']]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/enrollment') && $request['is_active'] === false && $request['course_details'] === ['course_id' => $key]);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth2/access_token') && $request['token_type'] === 'jwt');
});

it('signs Brightspace client assertions with the platform key and publishes the public key', function () {
    $pem = '';
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    // Pasted on one line, as the admin form's key/value row takes it.
    $platform = ($this->platformFor)('brightspace', ['client_id' => 'd2l-client', 'private_key' => str_replace("\n", ' ', $pem), 'key_id' => 'k1'], [
        'course_template_id' => 6606, 'user_role_id' => 110, 'roles' => ['instructor' => 109, 'student' => 110],
    ], 'https://d2l.test');
    $jwks = $this->get('/lms/BRIGHTSPACE/jwks.json')->assertOk()->assertJsonPath('keys.0.kid', 'k1')->json();
    $this->get('/lms/NOPE/jwks.json')->assertNotFound();

    $lp = 'https://d2l.test/d2l/api/lp/1.50';
    Http::fake([
        'https://auth.brightspace.com/core/connect/token' => Http::response(['access_token' => 'd2l-token', 'expires_in' => 3600]),
        "{$lp}/orgstructure/*" => Http::response(['PagingInfo' => ['Bookmark' => null, 'HasMoreItems' => false], 'Items' => []]),
        "{$lp}/courses/" => Http::response(['Identifier' => 8123]),
        "{$lp}/users/?orgDefinedId=*" => Http::response([], 404),
        "{$lp}/users/?userName=*" => Http::response([], 404),
        "{$lp}/users/" => Http::response(['UserId' => 345]),
        "{$lp}/enrollments/" => Http::response(['OrgUnitId' => 8123]),
        "{$lp}/enrollments/orgUnits/8123/users/345" => Http::response([]),
        "{$lp}/enrollments/orgUnits/8123/users/*" => fn (Request $request) => Http::response(($request->data()['bookmark'] ?? null) === null
            ? ['PagingInfo' => ['Bookmark' => '345', 'HasMoreItems' => true], 'Items' => [['User' => ['Identifier' => '345'], 'Role' => ['Id' => 110]]]]
            : ['PagingInfo' => ['Bookmark' => null, 'HasMoreItems' => false], 'Items' => [['User' => ['Identifier' => '400'], 'Role' => ['Id' => 109]]]]),
        'https://d2l.test/d2l/api/le/1.82/8123/grades/final/values/' => Http::response(['Next' => null, 'Objects' => [
            ['User' => ['Identifier' => '345'], 'GradeValue' => ['PointsNumerator' => 41, 'PointsDenominator' => 50]],
            ['User' => ['Identifier' => '400'], 'GradeValue' => null],
        ]]),
    ]);
    $connector = app(BrightspaceConnector::class);

    expect($connector->ensureCourse($platform, $this->section))->toBe(['id' => '8123', 'url' => 'https://d2l.test/d2l/home/8123'])
        ->and($connector->ensureUser($platform, $this->student))->toBe('345');
    $connector->enroll($platform, '8123', '345', 'student');
    $connector->unenroll($platform, '8123', '345');
    expect($connector->members($platform, '8123'))->toBe(['345' => 'student', '400' => 'instructor'])
        ->and($connector->finalScores($platform, '8123'))->toBe(['345' => 82.0]);

    Http::assertSent(function (Request $request) use ($jwks) {
        if ($request->url() !== 'https://auth.brightspace.com/core/connect/token') {
            return false;
        }
        $claims = JWT::decode($request['client_assertion'], JWK::parseKeySet($jwks));

        return $claims->iss === 'd2l-client' && $claims->aud === 'https://auth.brightspace.com/core/connect/token' && $request['grant_type'] === 'client_credentials';
    });
    Http::assertSent(fn (Request $request) => $request->url() === "{$lp}/courses/" && $request['Code'] === "2026-2-{$this->section->course->code}-01" && $request['CourseTemplateId'] === 6606);
    Http::assertSent(fn (Request $request) => $request->url() === "{$lp}/users/" && $request['OrgDefinedId'] === "NF-U{$this->student->id}" && $request['UserName'] === 'kim.student@univ.test');
    Http::assertSent(fn (Request $request) => $request->url() === "{$lp}/enrollments/" && $request['RoleId'] === 110);
    // Course role ids are org-specific: there is no default.
    $platform->forceFill(['options' => []])->save();
    expect(fn () => $connector->enroll($platform, '1', '2', 'student'))
        ->toThrow(LmsConnectorException::class, 'Option [role_student] is missing.');
});

it('provisions Canvas courses, users and enrollments by SIS id and reads scores', function () {
    $api = 'https://canvas.test/api/v1';
    Http::fake([
        "{$api}/courses/sis_course_id:*" => Http::response(['errors' => [['message' => 'The specified resource does not exist.']]], 404),
        "{$api}/accounts/3/courses" => Http::response(['id' => 501]),
        "{$api}/users/sis_user_id:*" => Http::response([], 404),
        "{$api}/users/sis_login_id:*" => Http::response([], 404),
        "{$api}/accounts/3/users" => Http::response(['id' => 77]),
        "{$api}/courses/501/enrollments" => Http::response(['id' => 9001]),
        "{$api}/courses/501/enrollments/9001*" => Http::response(['id' => 9001]),
        "{$api}/courses/501/enrollments?*" => function (Request $request) use ($api) {
            if (isset($request->data()['user_id'])) {
                return Http::response([['id' => 9001, 'user_id' => 77, 'type' => 'StudentEnrollment']]);
            }
            if (isset($request->data()['page'])) {
                return Http::response([['id' => 9003, 'user_id' => 80, 'type' => 'TeacherEnrollment'], ['id' => 9004, 'user_id' => 80, 'type' => 'StudentEnrollment']]);
            }

            return Http::response([
                ['id' => 9001, 'user_id' => 77, 'type' => 'StudentEnrollment', 'grades' => ['final_score' => 81.5]],
                ['id' => 9002, 'user_id' => 78, 'type' => 'StudentEnrollment', 'grades' => ['final_score' => 70, 'override_score' => 90]],
            ], 200, ['Link' => "<{$api}/courses/501/enrollments?page=2&per_page=100>; rel=\"next\", <{$api}/courses/501/enrollments?page=1>; rel=\"first\""]);
        },
    ]);
    $platform = ($this->platformFor)('canvas', ['token' => 'canvas-token'], ['account_id' => 3, 'authentication_provider_id' => 'saml'], 'https://canvas.test');
    $connector = app(CanvasConnector::class);

    expect($connector->ensureCourse($platform, $this->section))->toBe(['id' => '501', 'url' => 'https://canvas.test/courses/501'])
        ->and($connector->ensureUser($platform, $this->student))->toBe('77');
    $connector->enroll($platform, '501', '77', 'student');
    $connector->unenroll($platform, '501', '77');

    expect($connector->members($platform, '501'))->toBe(['77' => 'student', '78' => 'student', '80' => 'instructor'])
        ->and($connector->finalScores($platform, '501'))->toMatchArray(['77' => 81.5, '78' => 90.0]);
    Http::assertSent(fn (Request $request) => $request->url() === "{$api}/accounts/3/courses" && $request['course']['sis_course_id'] === "NF-S{$this->section->id}" && $request->hasHeader('Authorization', 'Bearer canvas-token'));
    Http::assertSent(fn (Request $request) => $request->url() === "{$api}/accounts/3/users" && $request['pseudonym']['unique_id'] === 'kim.student@univ.test' && $request['pseudonym']['authentication_provider_id'] === 'saml');
    Http::assertSent(fn (Request $request) => $request->url() === "{$api}/courses/501/enrollments" && $request['enrollment']['type'] === 'StudentEnrollment');
    // Concluded, not deleted: the grades stay on the platform.
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->data()['task'] === 'conclude');
});
