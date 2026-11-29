# 0018. 실제 LMS 커넥터: Moodle, Open edX, D2L Brightspace, Blackboard Learn, Canvas

- 상태: 채택 (2026-11-29)
- 관련: [0017 LMS 연동 기반](0017-lms-integration.md), [LMS 연동 가이드](../../docs/lms-integration-guide.md), [관리자 매뉴얼 28장](../../docs/manual/ko/admin/28-lms-integration.md)

## 배경

0017은 커넥터 인터페이스(`LmsConnector`)와 기록용 `null` 드라이버만 두었다. 이번에는 Moodle, Open edX, D2L Brightspace, Blackboard Learn, Canvas LMS를 실제로 붙인다. 먼저 다섯 플랫폼을 하나의 표준으로 붙일 수 있는지 조사했다.

## 조사: 공통 프로토콜이 있는가

인터페이스는 **학사 시스템이 LMS로 밀어 넣는**(push) 방식이다. 강좌·사용자를 만들고, 등록·해제하고, 명단과 최종 점수를 읽는다.

| 표준 | 무엇을 하나 | 다섯 플랫폼 지원 | 판단 |
|---|---|---|---|
| 1EdTech LTI 1.3 / LTI Advantage (NRPS, AGS) | LMS 안에서 외부 도구를 실행하고, 도구가 이미 있는 강좌의 명단을 읽고 성적 칸에 점수를 쓴다 | 다섯 곳 모두 지원 | 강좌·사용자·등록을 **만들 수 없다**. 학사 → LMS 프로비저닝에 쓸 수 없다 |
| 1EdTech OneRoster 1.1/1.2 (REST, CSV) | 명단 교환. 학사 시스템이 **제공자(서버)**가 되고 LMS가 주기적으로 가져간다(pull). 1.2 성적부는 LMS가 결과를 돌려 쓸 수 있다 | D2L(IPSIS), Blackboard Learn: 기본 지원. Moodle: Moodle HQ의 `enrol_oneroster` 플러그인뿐(REST 1.1 소비자, 2021년 이후 갱신 없음). Open edX, Canvas(직접 API 연동 기준): 없음 | 다섯 곳을 덮지 못하고, 방향도 반대라 지금 인터페이스와 맞지 않는다 |
| IMS Enterprise 1.1, LIS 2.0 | 구형 명단 교환 | Blackboard SIS Framework 등 일부 | 신규 연동에 부적합 |

결론: 다섯 플랫폼 모두에 쓸 수 있는 **공통 푸시 프로토콜은 없다**. 플랫폼마다 자체 REST API로 커넥터를 만든다.

## 결정

### 플랫폼별 REST 커넥터 + 공통 지원 계층

- `app/Domain/Lms/Connectors/{Moodle,OpenEdx,Brightspace,Blackboard,Canvas}Connector.php`를 `ConnectorRegistry::DRIVERS`에 등록한다. `null`(기록만) 드라이버는 그대로 둔다.
- 공통 부분은 `Connectors/Support`에 모은다.
  - `CourseProfile`·`UserProfile`: 다섯 플랫폼이 같은 이름과 키를 쓴다(아래).
  - `PlatformOptions`: 인증 정보와 옵션을 읽는다. 필수 값이 없으면 키 이름을 담은 설정 오류를 낸다. 역할 매핑(`role_instructor`, `role_student`)과 예/아니요 값도 여기서 읽는다.
  - `OAuthTokens`: OAuth 2.0 client credentials 토큰을 만료 직전까지 캐시한다. 인증 정보가 바뀌면 캐시 키도 바뀐다. 401을 받으면 토큰을 지우고, 큐 재시도가 새 토큰을 받는다.
  - `LmsConnectorException`: 드라이버, 단계, 플랫폼의 오류 문구를 담는다. 인증 정보는 담지 않는다.
- 인증 방식은 플랫폼이 정한다.

| 드라이버 | 인증 |
|---|---|
| `moodle` | 웹 서비스 토큰 |
| `openedx` | OAuth2 client credentials, `JWT` 토큰(전역 staff 서비스 사용자) |
| `brightspace` | OAuth2 client credentials + 비밀키 JWT 클라이언트 assertion(RS256). 공개키는 `/lms/{플랫폼 코드}/jwks.json`으로 공개한다 |
| `blackboard` | OAuth2 client credentials(키·비밀값 Basic 인증) |
| `canvas` | 관리자 액세스 토큰(Bearer) |

### 식별자와 멱등성

- 강좌 외부 ID는 `{id_prefix}S{개설강좌 id}`(기본 `NF-S123`), 사용자 외부 ID는 `{id_prefix}U{사용자 id}`다. 각 플랫폼의 외부 ID 칸(Moodle `idnumber`, Blackboard `externalId`, Canvas `sis_*_id`, D2L `OrgDefinedId`)에 넣어 멱등 조회 키로 쓴다.
- 강좌 코드는 `{학기 코드}-{과목 코드}-{분반}`이다. D2L은 강좌 외부 ID 칸이 없어 이 코드로 찾는다. Open edX는 강좌 키가 `course-v1:{org}+{과목 코드}+{학기}_{분반}`이다.
- 이미 플랫폼에 있는 계정은 이메일 또는 로그인 ID로 찾아 **채택**하고, 없을 때만 만든다. 학생의 이메일은 가장 최근 학적의 기관 이메일이고, 없으면 로그인 이메일이다.
- 새 계정의 비밀번호는 무작위 값이거나, 플랫폼이 허용하면 없다. 로그인은 기관 SSO가 맡는다.

### 점수

- 플랫폼의 최종 점수를 0~100으로 바꾼다.
  - Moodle: 강좌 총점(graderaw를 grademin~grademax 범위로 환산).
  - Open edX: `percent`×100.
  - D2L: 최종 성적의 PointsNumerator/PointsDenominator.
  - Blackboard: 외부 성적 칸의 `displayGrade.score`/`score.possible`.
  - Canvas: `override_score`, 없으면 `final_score`.
- 0017대로 초안으로만 쓴다.

### 해제

- Moodle은 수동 등록을 해제한다. Blackboard와 D2L은 등록을 삭제한다. Open edX는 등록을 비활성화한다.
- Canvas는 기본이 `conclude`(점수 보존)이고, `unenroll_task=delete`를 주면 삭제한다.
- Open edX의 강좌 팀 역할(instructor)은 부분 갱신으로 추가만 한다. 역할 제거는 Studio에서 한다. API의 전체 교체(PUT)는 다른 팀원 역할까지 지우기 때문이다.

### 관리 화면의 옵션

- 플랫폼 화면에 **옵션** 키/값 입력을 추가했다. 화면 폼은 점(`.`)이 든 키를 하위 경로로 나누므로 역할 키는 평면 키(`role_student`)로 쓴다. 중첩 JSON의 `roles.student`도 읽는다.
- 예/아니요 옵션은 문자열 `false`, `0`, `no`, `off`를 거짓으로 읽는다.

## 검증 상태와 한계

- 자동 테스트(`tests/Feature/Lms/ConnectorsTest.php`)는 플랫폼 API를 모의(`Http::fake`)해 요청 형식, 채택·생성, 페이지 넘김, 점수 환산, 오류 문구를 검증한다. 실제 인스턴스에 대한 검증은 운영 전 대상 버전에서 따로 해야 한다(가이드 4절 체크리스트).
- 엔드포인트와 필드는 2026-11 기준 공식 문서와 소스로 확인했다. Moodle과 Open edX는 소스, Blackboard는 OpenAPI 4001.4.0, D2L은 Valence 문서, Canvas는 REST API 문서를 봤다. D2L 페이지 묶음 형식(`PagingInfo`, `Next`)은 문서 일부를 확인하지 못했다.
- 하지 않은 것:
  - OneRoster 제공자(학사 시스템이 OneRoster 서버가 되는 것). D2L이나 Blackboard에서 대량 명단을 다룰 때 다음 후보다.
  - LTI 1.3 실행.
  - 강좌 삭제(0017과 같음).
  - Open edX 팀 역할 제거.
