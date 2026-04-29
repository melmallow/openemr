# OpenEMR Codebase Audit

---

## Executive Summary

OpenEMR is a mature, ONC-certified EHR combining a modern PSR-4 service
layer (`src/`) with a larger legacy PHP layer (`interface/`, `library/`).
It exposes 30+ FHIR R4 resources via SMART on FHIR and a parallel internal
REST API. As a foundation for an AI agent that needs sub-second access to
PHI with zero tolerance for unauthorized exposure, the findings below are
the ones that will most shape any integration.

**The CORS implementation is the largest network-exploitable security risk.**
In `CORSListener.php`, the response listener reflects the incoming `Origin`
header directly into `Access-Control-Allow-Origin`, and the preflight response  
sets `Access-Control-Allow-Credentials: true,`which is the classic reflected-origin  
pattern that allows any malicious website to make credentialed cross-origin API  
requests using an authenticated user's session. A PHP array syntax error in the  
preflight response drops the `Access-Control-Allow-Methods` header, which
accidentally masks the vulnerability in some browsers. The API dispatcher
(`apis/dispatch.php`) also returns raw `$e->getMessage()` to clients, leaking
internal paths and class names.

**Authorization is sound with one missing defense-in-depth check.** In
`BearerTokenAuthorizationStrategy.php`, `checkUserHasAccessToPatient()` returns
`true` with a TODO, but this is only invoked within SMART launch context after  
the patient UUID has already been bound during the OAuth flow. OAuth2 scopes,  
role-based access, and downstream ACL checks all still apply. The gap is that  
a clinician can access a patient without a documented clinical relationship, which is  
relevant in multi-provider environments, but not a wholesale auth bypass.

**Performance is structural, not tunable.** The database has zero foreign key  
constraints and critical missing composite indexes: notably `lists(pid, type)`
and `prescriptions(patient_id, active)`. Every `BaseService` subclass issues
uncached `SHOW TABLES`/`SHOW COLUMNS` queries on construction.
`PatientService::search()` runs three separate database round-trips for one  
logical search. There is no distributed application-level cache. Redis is used  
only for sessions. Nginx has gzip disabled and HTTP/2 unconfigured.

**Data quality is the most dangerous silent problem.** With no foreign keys,  
clinical records can silently orphan. Medications are split across  
`prescriptions` and `lists`/`lists_medication` with no cross-table uniqueness.
Blood pressure is `varchar(40)` and accepts any string. Vitals have no per-row
unit column (implicit US-unit convention, unenforced at the database level).
Coded vocabulary columns (ICD-10, RxNorm, LOINC, CVX) exist but are not
enforced. Key validators are empty or missing.

**Compliance is well-built but fundamentally pre-LLM.** Audit logging is
comprehensive (SQL-level interception, SHA3-512 checksums, tamper detection,
break-the-glass forced logging), but audit-log encryption and ATNA are disabled
by default. Code paths bypassing ADODB (Doctrine DBAL, `ExecuteNoLog`) skip
the audit pipeline entirely. Clinical PHI is plaintext in MySQL. There is no
patient consent workflow for AI processing, no de-identification pipeline, no
BAA enforcement mechanism, and no data retention policy.

The right integration path is a custom module. Modules are first-class  
extension points and the API pipeline is sound once the CORS vulnerability is  
fixed. Prerequisites: fix CORS, add composite indexes, build an LLM audit  
category, define a consent workflow, and implement data minimization.

---

## Table of Contents

1. [Security Audit](#1-security-audit)
2. [Performance Audit](#2-performance-audit)
3. [Architecture Audit](#3-architecture-audit)
4. [Data Quality Audit](#4-data-quality-audit)
5. [Compliance & Regulatory Audit](#5-compliance--regulatory-audit)

---

## 1. Security Audit

### 1.1 Authentication

**Overall: STRONG with targeted gaps**

The authentication layer is well-engineered:

- **Password hashing** (`src/Common/Auth/AuthHash.php`): bcrypt (default),
Argon2i, Argon2id, and SHA-512 supported; cost parameters configurable;
passwords auto-rehashed on login when the algorithm changes.
- **Timing attack prevention** (`src/Common/Auth/AuthUtils.php`):
`preventTimingAttack()` runs the full hash verification even for non-existent
users, preventing username enumeration by response time.
- **MFA** (`src/Common/Auth/MfaUtils.php`): TOTP with encrypted secret storage
and U2F hardware-key support.
- **OAuth2 / SMART on FHIR**: PKCE is mandatory; only `S256` challenge method
is registered, and `plain` is explicitly rejected.

**Targeted gaps:**


| Severity | Location                                     | Finding                                                                                                                                                                                                                                                |
| -------- | -------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| MEDIUM   | `AuthUtils.php` LDAP path (~line 410)        | When LDAP authentication fails, `preventTimingAttack()` is not invoked, unlike the standard wrong-password path. A timing side-channel can distinguish LDAP failures from credential failures, enabling username enumeration for LDAP-backed accounts. |
| MEDIUM   | `MfaUtils.php` (TOTP fallback at ~line 150)  | The TOTP fallback decryption path uses `$_POST["authUser"]` rather than a server-side session username. If these can diverge, this enables a path where a different user's POST-supplied identifier influences which credential is decrypted.          |
| LOW      | `MfaUtils.php` `validateToken()` (~line 233) | The U2F branch is `'U2F' => true` — the structural token validation is a no-op, and the entire U2F MFA pass depends on `doAuthenticate` alone with no secondary token check.                                                                           |
| LOW      | `SessionConfigurationBuilder.php` (~line 26) | `cookie_secure` defaults to `false`. Any HTTPS deployment must set this to `true` explicitly; the default is insecure for production.                                                                                                                  |


### 1.2 Authorization

**Overall: COMPREHENSIVE with one missing defense-in-depth check** 

The ACL system (phpGACL, in `src/Common/Acl/AclMain.php`) provides a hierarchical
model: ARO (users) → ARO Groups (roles) → ACL maps → ACO (permissions). It
covers admin, accounting, patient data, encounters, sensitivities, and groups
with granular permissions (`view`, `write`, `wsome`, `addonly`). OAuth2 scope
enforcement gates API access. Multiple layers protect patient data: token
validation, token revocation checks, trusted-user verification, role-based
resource access (`isValidRequestForUserRole`), and scope-based filtering.

**MEDIUM: Missing provider–patient relationship check in SMART launch context**

In `src/RestControllers/Authorization/BearerTokenAuthorizationStrategy.php`,
`checkUserHasAccessToPatient()` unconditionally returns `true` with a TODO
comment:

```479:485:src/RestControllers/Authorization/BearerTokenAuthorizationStrategy.php
    protected function checkUserHasAccessToPatient($userId, $patientUuid): bool
    {
        // TODO: the session should never be populated with the pid from the access token unless the user had access to
        // it.  However, if we wanted an additional check or if we wanted to fire off any kind of event that does
        // patient filtering by provider / clinic we would handle that here.
        return true;
    }
```

This is **not** a wholesale auth bypass. Context:

- This method is only called within `populateTokenContextForRequest()`, which
is only invoked for tokens with SMART launch scopes.
- The patient UUID in the token context was selected during the OAuth
authorization flow — the user cannot arbitrarily choose a different patient
through the token alone.
- Patient-role tokens are self-scoped to their own PID (line 225-231 of the
same file).
- `isValidRequestForUserRole()` still enforces role-based resource access.
- Downstream ACL checks still apply via `AclMain`.

The actual gap: a clinician with a valid SMART launch token bound to Patient A
can access that patient even without a documented clinical relationship. This
matters in multi-provider environments with patient segmentation requirements
but is not exploitable as a BOLA/IDOR pattern because the attacker cannot
control which patient UUID is embedded in the token — that is set at OAuth
authorization time with user consent.

**LOW: Empty ACO string grants access (intentional permissive-by-default design)**

In `src/Common/Acl/AclMain.php`, `aclCheckAcoSpec()` returns `true` when passed
an empty or null ACO string:

```335:339:src/Common/Acl/AclMain.php
    public static function aclCheckAcoSpec($aco_spec, $user = '', $return_value = '')
    {
        if (empty($aco_spec)) {
            return true;
        }
```

This is **intentional design**, not a bug. It means "this resource has no ACL
restriction configured." Callers demonstrate awareness of this behavior —
`patient_report.php` explicitly checks `empty($result->fields['aco_spec'])`
before calling the method, and `aclCheckIssue()` has the identical pattern
(`if (empty($ISSUE_TYPES[$type][5])) return true`). The semantics are: when
a form, document category, or issue type has no ACO configured, access is
unrestricted. The risk is only that a module developer might forget to configure
an ACO on a sensitive resource, relying on a defense that was never activated.

**NOT A VULNERABILITY: Portal user ACL path**

In `src/Services/PatientPortalService.php`, `authPortalUser()` returns `true`
when `isPortalUser()` is truthy. The original audit characterized this as a
"bypass," but the code's own TODO comment explains the design: *"It's important
to rely on portal user and not ACL."* Portal users are patients accessing their
own data through a patient-facing interface. They are already scoped to their
own PID via session. The admin ACL system is irrelevant to them — they have
their own access model. Applying section-level ACLs (designed for staff roles)
to portal patients would incorrectly deny access to their own records.


| Severity | Location                                         | Finding                                                                                                                                                                                                                                                                                                                        |
| -------- | ------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| MEDIUM   | `BearerTokenAuthorizationStrategy.php` ~line 479 | Missing provider–patient relationship check in SMART launch context — does not allow arbitrary patient access                                                                                                                                                                                                                  |
| LOW      | `AclMain.php` ~line 335                          | `aclCheckAcoSpec` grants access when ACO string is empty — intentional permissive-by-default for unconfigured resources                                                                                                                                                                                                        |
| MEDIUM   | `AuthorizationListener.php`                      | Routes flagged `skipAuthorization` bypass scope checks; correctness depends entirely on per-handler enforcement. Discovery/metadata endpoints (`/fhir/metadata`, `/fhir/.well-known/smart-configuration`, `/api/version`, `/api/product`) are appropriate uses of this bypass; non-metadata endpoints using it require review. |


### 1.3 CORS

**Severity: HIGH (vulnerability) plus MEDIUM (implementation bug masking it)**

In `src/RestControllers/Subscriber/CORSListener.php`, the response listener
reflects the incoming `Origin` header value directly into
`Access-Control-Allow-Origin`:

```56:57:src/RestControllers/Subscriber/CORSListener.php
        $origins = $request->getHeader('Origin');
        $response->headers->set("Access-Control-Allow-Origin", $origins[0]);
```

Combined with `Access-Control-Allow-Credentials: true` set on the preflight
response, this is the classic "mirror arbitrary origin with credentials"
pattern — a malicious website can make credentialed cross-origin API requests
using an authenticated user's session. A developer comment at line 54
explicitly acknowledges the issue: *"we could tighten things up by restricting
confidential clients to not have CORS."*

**Separate implementation bug** — the preflight response constructor has a
PHP array syntax error (a comma where `=>` should appear) that drops the
`Access-Control-Allow-Methods` entry, so it appears as a numeric-keyed value
rather than a header name → value pair:

```66:70:src/RestControllers/Subscriber/CORSListener.php
        $response = new Response('', Response::HTTP_OK, [
            'Access-Control-Allow-Credentials' => 'true',
            "Access-Control-Allow-Headers" => "origin, authorization, accept, content-type, content-encoding, x-requested-with",
            "Access-Control-Allow-Methods", "GET, HEAD, POST, PUT, DELETE, PATCH, TRACE, OPTIONS"
        ]);
```

The result is a missing `Access-Control-Allow-Methods` header on preflight
responses. Browsers that strictly validate this header may block requests,
which masks (rather than fixes) the underlying reflected-origin vulnerability.

Additionally, `TRACE` is listed as an allowed method, enabling Cross-Site
Tracing (XST) attacks if `TRACE` is active at the HTTP-server layer.

### 1.4 CSRF Protection

**Overall: STRONG**

`src/Common/Csrf/CsrfUtils.php`:

- Session-based private key generation using `random_bytes(32)`
- HMAC-SHA256 token generation, truncated to 40 characters
- Timing-safe comparison via `hash_equals()`
- Separate token subjects for API vs form submissions

### 1.5 Information Leakage

**HIGH: Exception messages exposed to API clients**

In `apis/dispatch.php`, the top-level `\Throwable` catch returns
`$e->getMessage()` directly to API clients via JSON:

```31:44:apis/dispatch.php
} catch (\Throwable $e) {
    // should never reach here, but if we do, we can log the error and return a generic error response
    // we manually handle it as we don't know if something failed in the symfony component or in our code
    error_log($e->getMessage());
    error_log($e->getTraceAsString());
    // should never get here, but if we do, we can return a generic error response
    if (!headers_sent()) {
        header('Content-Type: application/json');
        http_response_code(Response::HTTP_INTERNAL_SERVER_ERROR);
    }
    die(json_encode([
        'error' => 'An error occurred while processing the request.',
        'message' => $e->getMessage(),
    ]));
}
```

Exception messages in PHP regularly contain SQL fragments, file paths, class
names, and internal state — useful to attackers. The dispatcher should return
a generic message to clients while logging the full exception server-side.

A secondary instance occurs in `BearerTokenAuthorizationStrategy.php` where
`OAuthServerException` is rethrown as `HttpException(401, $exception->getMessage())`,
potentially leaking OAuth server internals.

### 1.6 Input Validation and SQL Injection

**Overall: STRONG**

- All modern code paths in `src/` use parameterized queries via `QueryUtils` /
`DatabaseQueryTrait`. No raw SQL concatenation from user input was found in
modern code.
- `library/htmlspecialchars.inc.php` provides `attr()` (HTML attribute escaping),
`safe_href()` (URL scheme whitelist that blocks `javascript:`, `data:`,
`vbscript:`, `blob:`), `js_escape()` (JavaScript literal escaping), and
`csvEscape()` (CSV injection protection that strips leading `=`, `+`, `@`, `-`).
- `library/sanitize.inc.php` provides filename validation (`check_file_dir_name`),
integer validation (`check_integer`), and a MIME-type whitelist for uploads
(`isWhiteFile`).

**Review items:**

- `controllers/C_Document.class.php` uses `move_uploaded_file` — requires
verification that path traversal and ACL checks are applied consistently.
- `interface/main/backup.php` accepts uploaded archives for backup restoration
— a classic remote code execution vector if session/ACL checks are
insufficient.

### 1.7 Encryption

**At Rest** (`src/Common/Crypto/CryptoGen.php`):

- Two-tier key system: database keys + drive keys (encrypted by database keys).
- AES-256-CBC with HMAC-SHA384 verification.
- Key versioning for algorithm transitions.
- **Gap**: Only audit log comments and specific document fields are encrypted
— PHI in clinical tables (patient names, SSNs, diagnoses, medications, lab
results) is stored as plaintext in MySQL. See section 5.3.

**In Transit:**

- TLS enforced for all API/FHIR/OAuth endpoints.
- Docker nginx config includes SSL on standard ports.
- Development uses self-signed certificates; production requires proper
certificate management.

### 1.8 Session Management

`src/Common/Session/SessionTracker.php` provides:

- Database-backed session tracking with configurable timeout (default 7200s;
portal default 1800s).
- Automatic cleanup of sessions inactive longer than 7 days.
- `SameSite` cookie attribute support.
- Session ID regeneration on login.
- Secure cookie flags when served over HTTPS.

The `cookie_secure` default of `false` in `SessionConfigurationBuilder.php`
must be overridden for HTTPS deployments (see section 1.1).

### 1.9 Secrets Management

Database credentials are stored in `sites/default/sqlconf.php` as plaintext  
PHP variables, which is standard practice for PHP applications but high-impact if the  
file is inadvertently exposed via backup leaks or web-root misconfiguration.  
Partial environment variable support exists (`getenv()` is used for some
settings) but is not consistently applied. OAuth keys are auto-generated on
first request.

**Recommendation**: Use environment variables or a secrets manager for all
secrets in production deployments.

---

## 2. Performance Audit

### 2.1 Database Indexing Gaps

`sql/database.sql` contains **zero foreign key constraints** (verified by
absence of any `FOREIGN KEY` or `REFERENCES` keywords). Beyond referential
integrity (covered in section 4), this creates an indexing gap: many child tables
lack indexes on the columns that would naturally serve as foreign keys.

Critical missing indexes confirmed against the schema:


| Table                                     | Column / Composite                                                        | Impact                                                                                                                                             |
| ----------------------------------------- | ------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `lists`                                   | Has separate `KEY pid` and `KEY type`, but **no composite `(pid, type)`** | Every problem-list, allergy, or medication query filters on both columns; without a composite index, MySQL uses one and filters the rest in memory |
| `prescriptions`                           | Has `KEY patient_id`, but **no composite `(patient_id, active)`**         | Active-medication queries require post-index filtering                                                                                             |
| `procedure_result`                        | `procedure_report_id`                                                     | Lab result joins force scans                                                                                                                       |
| `immunizations`                           | `patient_id`, `encounter_id`                                              | Patient immunization lookups unindexed                                                                                                             |
| `patient_data`                            | `(fname, lname)`, `DOB`                                                   | Name and age searches require full table scan                                                                                                      |
| `form_encounter`                          | `provider_id`, `facility_id`                                              | Provider/facility filtering unindexed                                                                                                              |
| `form_dictation`, `form_ros`, `form_soap` | `pid`                                                                     | Common query column without index                                                                                                                  |


The absence of composite indexes on the `lists` table is the single
highest-impact item — `lists` is the polymorphic store for diagnoses,
allergies, medications (one of three stores), surgeries, and injuries (section 4.3),
so almost every clinical query touches it.

### 2.2 Service Instantiation Overhead

Every class extending `BaseService` triggers metadata queries on construction
in `src/Services/BaseService.php`:

```65:73:src/Services/BaseService.php
    public function __construct(
        private $table,
        ?LoggerInterface $logger = null,
    ) {
        $this->fields = QueryUtils::listTableFields($table);
        $this->autoIncrements = self::getAutoIncrements($this->table);
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
    }
```

`QueryUtils::listTableFields()` calls `escapeTableName`, which issues a
`SHOW TABLES` whitelist check; then it issues a `SHOW COLUMNS FROM \`table`.` getAutoIncrements`issues another`SHOW COLUMNS … WHERE EXTRA LIKE
'%auto_increment%'`. None of this metadata is cached between requests or
across service instances.

A single API request that creates a half-dozen services (`PatientService`,
`EncounterService`, `ConditionService`, `PrescriptionService`,
`ObservationService`, `ImmunizationService`, `AllergyIntoleranceService`)
issues a multiple of these queries before any clinical data is fetched. This
overhead is structural, not tunable.

### 2.3 PatientService Multi-Query Pattern

`src/Services/PatientService.php::search()` runs three separate database
round-trips for every patient search:

1. `SELECT COUNT(DISTINCT patient_data.uuid)` with multi-way LEFT JOINs (count
  for pagination)
2. `SELECT DISTINCT patient_data.uuid` with the same joins (UUID page)
3. `SELECT patient_data.`* with `WHERE uuid IN (…)` (full data)

The join structure on queries 2 and 3 uses derived subqueries against
`patient_history`, `users` (provider), and `contact → contact_address → addresses`. 
A patient with multiple historical names and addresses produces
many rows before PHP-side deduplication, which loops over the result set in
`hydrateSearchResultsFromQueryResource` to rebuild an ordered, deduplicated
list. The `escapeTableName` `SHOW TABLES` call fires again inside these query
builders.

### 2.4 EncounterService Multi-JOIN Query

`src/Services/EncounterService.php` issues a single query that joins
`form_encounter` against `openemr_postcalendar_categories`, `list_options`
(class code), `facility` + `uuid_mapping` (billing), `patient_data`, `users`
(rendering provider), `users` (referring provider), `facility` again
(rendering facility), and `list_options` (discharge disposition) — eight
LEFT JOINs in total, with several joining derived subqueries.

The full result set is loaded into a PHP array via
`QueryUtils::fetchRecords()`, materializing all rows in memory regardless of
result size.

### 2.5 No Application-Level Cache

Redis is present in the codebase exclusively for session storage
(`src/Common/Session/Predis/LockingRedisSessionHandler.php`) and health checks
(`src/Health/Check/CacheCheck.php`). There is no application-level cache for:

- Patient records (re-queried on every request).
- Clinical data (medications, labs, vitals).
- Service metadata (`SHOW COLUMNS` results).
- API responses (no ETags, no conditional requests).
- Query results between identical requests.

The `src/Common/Cache/` directory is empty.

### 2.6 Web Server Configuration

`ci/nginx/nginx.conf`:


| Setting              | Value                                              | Impact                                         |
| -------------------- | -------------------------------------------------- | ---------------------------------------------- |
| `gzip`               | `off` (line 23)                                    | All responses uncompressed                     |
| HTTP/2               | Not configured (`listen 443 ssl;` without `http2`) | No multiplexing                                |
| `worker_connections` | 1024 (line 4)                                      | Low ceiling for high-concurrency API use       |
| `fastcgi_buffers`    | `16 16k` / `fastcgi_buffer_size 32k`               | Under-buffered for large PHP responses         |
| Rate limiting        | None                                               | No `limit_req` for `/apis/` or OAuth endpoints |


### 2.7 FHIR Serialization Overhead

`src/Services/FHIR/FhirServiceBase.php` constructs a FHIR R4 object for every
clinical row (`parseOpenEMRRecord` + `addData` + optional
`createProvenanceResource`). When `_revinclude=Provenance:target` is requested,
provenance creation doubles the construction work.
`FhirResourcesService::createBundle()` then wraps each in a `FHIRBundleEntry`
and calls `json_encode` over the full bundle. For high-cardinality resources
(e.g., a patient with many lab results), this is many object constructions
plus a single full serialization with no streaming.

### 2.8 Performance Recommendations


| Priority | Action                                                                                                                                                                                                                                        |
| -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| CRITICAL | Add composite indexes: `lists(pid, type, activity)`, `prescriptions(patient_id, active)`, `procedure_result(procedure_report_id)`, `immunizations(patient_id)`, `patient_data(providerID)`, `patient_data(fname, lname)`, `patient_data(DOB)` |
| CRITICAL | Cache `SHOW COLUMNS` / `SHOW TABLES` results in memory or APC/Redis (per-process static or shared)                                                                                                                                            |
| HIGH     | Enable gzip in nginx                                                                                                                                                                                                                          |
| HIGH     | Enable HTTP/2                                                                                                                                                                                                                                 |
| HIGH     | Add Redis-backed caching for clinical data with short TTL (e.g., 30–60s)                                                                                                                                                                      |
| HIGH     | Consolidate the `PatientService` triple-query into a single query plus PHP-side ordering                                                                                                                                                      |
| MEDIUM   | Add nginx `limit_req` for `/apis/` and OAuth endpoints                                                                                                                                                                                        |
| MEDIUM   | Stream `fetchRecords` instead of materializing full arrays                                                                                                                                                                                    |


Specific latency improvements depend on dataset size, hardware, and  
concurrency, and were not measured during this audit. The structural changes  
above address known bottlenecks. Their relative impact should be confirmed  
empirically.

---

## 3. Architecture Audit

### 3.1 Layered Organization

OpenEMR follows a layered architecture with two coexisting paradigms:

```
HTTP Request
  ↓
Front Controller
  ├── public/index.php → bootstrap.php → FallbackRouter → require legacy file
  └── apis/dispatch.php → Symfony HttpKernel → EventDispatcher → RestController
                                                                       ↓
                                                            Services (BaseService) → QueryUtils → ADODB / Doctrine DBAL → MySQL
```

Codebase scale (verified by file inspection):


| Layer        | Approximate scale                   | Role                                                |
| ------------ | ----------------------------------- | --------------------------------------------------- |
| `src/`       | Modern PSR-4 (`OpenEMR\` namespace) | Services, REST controllers, FHIR, Symfony kernel    |
| `library/`   | Legacy procedural                   | ADODB helpers, rules engines, Smarty, AJAX handlers |
| `interface/` | Legacy web UI                       | PHP page handlers, mixed PHP/HTML                   |
| `apis/`      | Small entry layer                   | REST/FHIR dispatch entry points                     |
| `templates/` | Twig 3.x templates                  | Modern UI templates                                 |


The `interface/` directory dominates the operational surface area by disk;
`src/` dominates by file count of clean, modern PHP.

### 3.2 Architectural Bifurcation: Two HTTP Pipelines

OpenEMR has two completely separate HTTP request processing pipelines:

**Modern API path** (`apis/dispatch.php`):

```
apis/dispatch.php
  → vendor/autoload.php
  → ApiApplication (Symfony HttpKernel)
  → EventDispatcher subscribers (ordered):
      ExceptionHandlerListener
      TelemetryListener
      ApiResponseLoggerListener
      SessionCleanupListener
      SiteSetupListener
      CORSListener
      OAuth2AuthorizationListener
      AuthorizationListener
      RoutesExtensionListener
      ViewRendererListener
  → Route closure → RestController → Service → DB
```

**Legacy UI path** (`public/index.php`):

```
public/index.php
  → bootstrap.php (Firehed Container)
  → FallbackRouter::performLegacyRouting()
  → require /path/to/legacy/interface/file.php
```

These two paths have different security postures (middleware chain vs.
per-file authentication checks), different error handling, and no shared
request/response abstraction. A new module that uses the modern API path does
not inherit protections of the legacy UI path, and vice versa.

The Firehed AutoDetect dependency-injection container is configured in
`config/` and returned from `bootstrap.php`. Its own README states it is
"not yet fully integrated" — most REST route closures still `new` controllers
directly rather than resolving from the container. `BaseService` uses
`OEGlobalsBag::getInstance()->getKernel()` to obtain the event dispatcher
(service-locator pattern, not constructor injection).

### 3.3 REST API Surface


| Route file                                               | Family                  | Scope                 |
| -------------------------------------------------------- | ----------------------- | --------------------- |
| `apis/routes/_rest_routes_standard.inc.php`              | Standard API            | Internal clinical API |
| `apis/routes/_rest_routes_fhir_r4_us_core_3_1_0.inc.php` | FHIR R4 / US Core 3.1.0 | 30+ FHIR resources    |
| `apis/routes/_rest_routes_portal.inc.php`                | Patient portal          | Patient-facing access |


Routes are defined as PHP closures in associative arrays keyed by
`"METHOD /path"`. The `RoutesExtensionListener` dispatches a
`RestApiCreateEvent` that allows modules to add, remove, or modify routes at
runtime — this is the primary extension point for adding AI agent endpoints.

**Key clinical-data endpoints** (from FHIR R4 routes):


| Endpoint                                              | Data          |
| ----------------------------------------------------- | ------------- |
| `GET /api/patient/:puuid`                             | Demographics  |
| `GET /api/patient/:puuid/encounter`                   | Encounters    |
| `GET /api/patient/:puuid/encounter/:eid/vital`        | Vitals        |
| `GET /fhir/Condition?patient=X`                       | Problem list  |
| `GET /fhir/MedicationRequest?patient=X`               | Medications   |
| `GET /fhir/AllergyIntolerance?patient=X`              | Allergies     |
| `GET /fhir/Observation?patient=X&category=laboratory` | Lab results   |
| `GET /fhir/Immunization?patient=X`                    | Immunizations |


Authorization is enforced through `AuthorizationListener` with three
strategies: `BearerTokenAuthorizationStrategy` (OAuth2 + scope),
`LocalApiAuthorizationController` (CSRF for internal calls), and
`SkipAuthorizationStrategy` (metadata-only endpoints).

### 3.4 Service Layer

`src/Services/BaseService.php` provides:

- CRUD operations with FHIR-compatible search.
- Event dispatching via `EventDispatcherInterface`.
- Session-based user context.
- UUID-based resource identification.

Concrete clinical services include `PatientService`, `EncounterService`,
`ConditionService`, `PrescriptionService`, `ObservationService`,
`AllergyIntoleranceService`, `VitalsService`, `ImmunizationService`,
`ClinicalNotesService`, `CareTeamService`, `CarePlanService`. FHIR-specific
services in `src/Services/FHIR/` wrap these with R4 serialization.

### 3.5 Event System

Symfony EventDispatcher with domain events in `src/Events/`:


| Category     | Notable events                                                                             |
| ------------ | ------------------------------------------------------------------------------------------ |
| Patient      | `PatientDemographicsEvent`, `PatientDocumentEvent`, `PatientSelectEvent`                   |
| Encounter    | `EncounterModificationEvent`, `EncounterNoteEvent`                                         |
| REST API     | `RestApiCreateEvent`, `RestApiScopeEvent`, `RestApiSecurityCheckEvent`                     |
| Core / UI    | `GlobalsInitializedEvent`, `TwigEnvironmentEvent`, `ScriptFilterEvent`, `StyleFilterEvent` |
| Appointments | `AppointmentDialogCloseEvent`, `AppointmentRenderEvent`, `CalendarFilterEvent`             |
| Messaging    | `SendSmsEvent`, `SendNotificationEvent`                                                    |


Services dispatch events after CRUD operations; modules listen and react.
This is the correct integration point for audit logging of AI agent actions.

### 3.6 Module System

**Custom modules** live in `interface/modules/custom_modules/`. Each has:

- A bootstrap file (`openemr.bootstrap.php`).
- A configuration file (`moduleConfig.php`) listing tables, globals, menu
items, and install scripts.
- Optional event listeners, REST routes, and database tables.
- Independent enable/disable without modifying core code.

Existing custom modules (verified): `oe-module-faxsms`, `oe-module-ehi-exporter`,
`oe-module-weno` (prescriptions), `oe-module-prior-authorizations`,
`oe-module-comlink-telehealth`, `oe-module-claimrev-connect`, `oe-module-dorn`,
`oe-module-dashboard-context`. There are also Laminas MVC modules in
`interface/modules/zend_modules/module/` using the older Laminas pattern with
`module.config.php` and `.phtml` views.

The custom-module system is the recommended integration path for new
capabilities such as an AI agent.

### 3.7 Recommended Integration Points for AI Agent

1. **Custom module** at `interface/modules/custom_modules/oe-module-clinical-copilot/`
  — cleanest integration; no core modifications; can register REST endpoints
   via bootstrap, add database tables for conversation history via
   `moduleConfig.php`, and hook into the event system for audit logging.
2. **REST API layer** — add endpoints (e.g., `POST /api/copilot/message`) that
  inherit existing authentication/authorization via the modern Symfony
   pipeline (subject to fixing section 1.2 authorization stubs).
3. **Service layer** — create `ClinicalCopilotService extends BaseService` to
  access all clinical data services and gain transaction support.
4. **UI integration** — patient summary sidebar widget; the patient dashboard
  lives at `interface/patient_file/summary/`.
5. **FHIR API** — standardized data access path. OAuth2 scopes can constrain
  what data the agent can access, and the surface is portable across other
   FHIR-conformant EHRs.

### 3.8 Template System

Dual template engines:

- **Twig 3.x** (modern, preferred) — `*.html.twig` files in
`interface/forms/*/templates/` and `templates/`.
- **Smarty 4.5** (legacy) — being phased out.
- **Raw PHP** (legacy) — older interface files.

Module registration via `TwigEnvironmentEvent::EVENT_CREATED` allows adding
custom template paths.

### 3.9 Database Abstraction (Dual Stack)


| Abstraction                           | Usage                                                          |
| ------------------------------------- | -------------------------------------------------------------- |
| ADODB via `QueryUtils`                | Operational default for nearly all application code            |
| Doctrine DBAL via `ConnectionManager` | Migrations and newer code paths                                |
| `DatabaseConnectionFactory`           | Deprecated bridge: `createAdodb`, `createDbal`, `createMysqli` |


This split has compliance implications: the ADODB logging path
(`ADODB_mysqli_log`) is what feeds the SQL-level audit trail. Doctrine DBAL
queries and any explicit `ExecuteNoLog` paths bypass `auditSQLEvent()` and
therefore do not appear in the audit log (see section 5.2).

### 3.10 Frontend Architecture


| Library   | Version              | Role                       |
| --------- | -------------------- | -------------------------- |
| Angular   | 1.8                  | Specific complex workflows |
| jQuery    | 3.7                  | Global DOM manipulation    |
| Bootstrap | 4.6                  | Layout and components      |
| Backbone  | 1.6                  | Legacy data models         |
| Build     | Gulp 4 + SCSS + csso | CSS pipeline               |


This is a multi-page PHP application with jQuery/Angular augmentation, not a
single-page app. There is no Webpack, Vite, or modern JavaScript bundler in
`package.json`. Each page load includes legacy script bundles.

### 3.11 Background Processing

Background jobs run via `library/ajax/execute_background_services.php` (CLI
or AJAX trigger) through `BackgroundServiceRunner` and
`SymfonyBackgroundServiceSpawner`. Scheduled tasks are rows in the
`background_services` table. There is no external job queue — all scheduling
is database-polled.

---

## 4. Data Quality Audit

### 4.1 Zero Foreign Key Constraints

`sql/database.sql` contains zero `CONSTRAINT … FOREIGN KEY … REFERENCES`
declarations. Every parent–child relationship in the database is enforced
only by application code, which can be bypassed through:

- Direct database access (backups, migrations, phpMyAdmin).
- Legacy code paths that skip service-layer validation.
- Background jobs that assume referential integrity.
- Bulk import utilities.

High-risk orphan scenarios:


| Parent           | Child Table        | FK Column         | Nullable?          |
| ---------------- | ------------------ | ----------------- | ------------------ |
| `patient_data`   | `prescriptions`    | `patient_id`      | Yes (default NULL) |
| `patient_data`   | `lists`            | `pid`             | Yes (default NULL) |
| `patient_data`   | `form_encounter`   | `pid`             | Yes (default NULL) |
| `patient_data`   | `immunizations`    | `patient_id`      | Yes (default NULL) |
| `form_encounter` | `forms`            | `encounter`       | Yes (default NULL) |
| `lists`          | `issue_encounter`  | `list_id`         | —                  |
| `prescriptions`  | `lists_medication` | `prescription_id` | —                  |


Additionally, `form_vitals.pid` is `bigint(20) default '0'` — using the
sentinel value `0` rather than `NULL` to indicate "no patient", creating
ambiguity between "not recorded" and "system error". 

**Impact for AI agent:** Cannot guarantee data integrity at the database
layer. The agent could retrieve medications, allergies, or encounters that
are no longer associated with any patient. Application code must validate
referential integrity in queries.

### 4.2 Three-Way Medication Storage

Medications exist in three overlapping structures with no cross-table unique
constraints:

1. `**prescriptions`** — Provider-written prescriptions with `drug`,
  `rxnorm_drugcode`, dosage, route, frequency, and FHIR intent/category.
2. `**lists` where `type='medication'`** — Polymorphic problem-list entry
  with only `title` and free-text `comments` (no dosage, route, or coding).
3. `**lists_medication`** — Bridge table with `list_id → lists.id` and
  linkage to `prescriptions`.

`PrescriptionService` handles this via a UNION query, but:

- The same drug can exist as a `lists`-only entry (patient self-report), a
`prescriptions`-only entry (provider Rx), or a linked pair via
`lists_medication`.
- Updates to one table do not propagate to the other.
- Code that queries `prescriptions` alone misses `lists`-only medications;
code that queries `lists WHERE type='medication'` alone misses coded
prescriptions.

**Impact for AI agent:** Must always use the UNION approach (or
`PrescriptionService`); must implement deduplication logic to avoid reporting
the same medication twice or reporting conflicting medication lists.

### 4.3 Polymorphic `lists` Table

The `lists` table stores multiple clinical concepts via a `type` column:


| `type` value      | Clinical concept                |
| ----------------- | ------------------------------- |
| `medical_problem` | Active diagnoses / problem list |
| `medication`      | Patient-reported medications    |
| `allergy`         | Allergies                       |
| `surgery`         | Surgical history                |
| `injury`          | Injuries                        |
| `dental`          | Dental issues                   |


Schema problems (verified at `sql/database.sql:7671`):

- `type` is `varchar(255) DEFAULT NULL` — nullable, no `ENUM` constraint, no
`NOT NULL`. Case-sensitivity issues are unconstrained: `Allergy` vs
`allergy` vs `ALLERGY` are all valid.
- `title` (the diagnosis/allergy/medication name) is `varchar(255) DEFAULT NULL`
— a nameless diagnosis is a valid row.
- Separate `KEY pid` and `KEY type` indexes exist, but no composite
`(pid, type)` index exists, so the most common access pattern requires
filtering after index lookup (see section 2.1).

### 4.4 Vital Signs: No Units, No Range Validation

`form_vitals` (lines 2418–2451 of `sql/database.sql`):


| Column                 | Type            | Issue                                                                                                                              |
| ---------------------- | --------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `bps`, `bpd`           | `varchar(40)`   | String type — accepts any text including `"high"`, `""`, `NULL`, `"120/80"`, `"120"`. No numeric validation at the database layer. |
| `weight`               | `DECIMAL(12,6)` | No unit indicator (kg? lbs?)                                                                                                       |
| `height`               | `DECIMAL(12,6)` | No unit indicator (cm? in?)                                                                                                        |
| `temperature`          | `DECIMAL(12,6)` | No unit indicator (°F? °C?)                                                                                                        |
| `oxygen_saturation`    | `DECIMAL(6,2)`  | No range constraint; `999.99` is a valid stored value despite physiologic max of 100                                               |
| `pulse`, `respiration` | `DECIMAL(12,6)` | Zero defaults mask "not measured"                                                                                                  |


There is no server-side range validation for vital signs. Any analytics or
clinical alerts on these fields must implement their own parsing and
validation. The only automatic audit column is `last_updated`
(`DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`);
there is no `created_at`.

### 4.5 Free Text vs Coded Values


| Data element  | Coded field                            | Free text field                     | Enforcement                                 |
| ------------- | -------------------------------------- | ----------------------------------- | ------------------------------------------- |
| Diagnoses     | `lists.diagnosis` (varchar)            | `lists.title` (varchar)             | None — both are free text                   |
| Medications   | `prescriptions.rxnorm_drugcode`        | `prescriptions.drug`                | RxNorm field nullable; drug name is primary |
| Allergies     | None                                   | `lists.title`                       | No coded vocabulary at all                  |
| Lab results   | `procedure_result.result_code` (LOINC) | `procedure_result.result` (varchar) | LOINC optional                              |
| Immunizations | `immunizations.cvx_code`               | `immunizations.immunization_id`     | CVX code optional                           |


`CodeTypesService` defines constants for `CODE_TYPE_ICD10`, `SNOMED-CT`,
`LOINC`, `RXNORM`, etc., but the `codes` table stores `code` as `varchar(25)`
with no `CHECK` constraints, and `billing.code` and `lists.diagnosis` are
free-text.

**Impact for AI agent:** Cannot reliably normalize or deduplicate clinical
concepts. "Hypertension", "HTN", "High Blood Pressure", "Essential
Hypertension", and "I10" are all valid entries for the same condition with
no enforced ICD-10 normalization.

### 4.6 Validator Coverage Gaps

`src/Validators/` contains validators for Patient, Encounter, Condition,
AllergyIntolerance, Immunization, Practitioner, Facility, InsuranceCompany,
and Coverage.

Specific gaps confirmed by inspection:

```21:24:src/Validators/ImmunizationValidator.php
    protected function configureValidator(): void
    {
        parent::configureValidator();
    }
```

- `ImmunizationValidator::configureValidator()` has an effectively empty body
— immunization inputs are structurally unvalidated beyond base-class
defaults.
- No dedicated `VitalsValidator` exists.
- No dedicated `PrescriptionValidator` exists.
- `ConditionValidator` validates `diagnosis` as string length only — ICD-10
format is not enforced.
- No validator enforces that a stored CVX/LOINC/RxNorm code actually exists
in the corresponding national vocabulary.

### 4.7 Identifier Inconsistency

The same patient entity is referenced inconsistently across the schema:


| Table                  | Patient reference                                                                                     |
| ---------------------- | ----------------------------------------------------------------------------------------------------- |
| `patient_data`         | `id` (PK, bigint, line 8335) **and** `pid` (bigint, line 8380) — both columns exist in the same table |
| `form_encounter`       | `pid`                                                                                                 |
| `prescriptions`        | `patient_id`                                                                                          |
| `immunizations`        | `patient_id`                                                                                          |
| `billing`              | `pid`                                                                                                 |
| All FHIR/API responses | `uuid` (binary(16) → string)                                                                          |


`form_encounter` also has both `id` (auto-increment PK) and `encounter`
(business key) — different values with different semantics.

UUIDs are stored as `binary(16)` and generated via `Ramsey\Uuid` with a
timestamp-first COMB strategy. However, `session_tracker.uuid` and
`payment_processing_audit.uuid` are declared as `binary(16) NOT NULL DEFAULT ''`,
making an empty binary string a valid primary key value.

### 4.8 Date/Time Handling Inconsistency


| Pattern                        | Example                                                 | Issue                               |
| ------------------------------ | ------------------------------------------------------- | ----------------------------------- |
| `timestamp`                    | `immunizations.update_date`                             | Server timezone, no explicit offset |
| `datetime`                     | `form_encounter.date`                                   | No timezone context                 |
| `datetime` + separate TZ field | `procedure_report.date_collected` + `date_collected_tz` | Only table with explicit TZ         |
| `created_at` / `updated_at`    | newer tables                                            | Uniform recent convention           |
| `last_updated`                 | `patient_data`, `form_vitals`                           | Different name, same purpose        |
| `modifydate`                   | various legacy                                          | Inconsistent naming                 |
| No creation timestamp          | many tables                                             | Update tracked but not creation     |


There is no uniform way to query "when was this record created?" across the
schema. Clinical event times are ambiguous across timezones unless the
specific table includes an explicit TZ column.

### 4.9 Demo Data Limitations

`sql/example_patient_data.sql` contains:

- Patient demographics (names, DOB, addresses, phones).
- Provider assignments.

It does **not** contain medications, allergies, encounters, vitals, labs,
immunizations, or problem lists. Demo data is insufficient for AI-agent
development; realistic clinical datasets must be generated to test
summarization, deduplication, and edge cases.

---

## 5. Compliance & Regulatory Audit

### 5.1 Audit Logging Infrastructure

`src/Common/Logging/EventAuditLogger.php` is the primary audit orchestrator.
Key characteristics:

- `ADODB_mysqli_log::Execute()` intercepts every SQL statement and calls
`auditSQLEvent()`.
- `auditSQLEvent()` maps tables against `LOG_TABLES` (a class constant
containing many tables, defined at lines 116–183) to categorize the event
(`patient-record`, `scheduling`, `order`, `lab-order`, `lab-results`,
`security-administration`).
- `LogTablesSink` writes to the `log` table and computes a SHA3-512 checksum
over the row data at write time.
- A tamper-detection report at `interface/reports/audit_log_tamper_report.php`
recomputes checksums and flags discrepancies.
- A separate database connection is used for audit writes to prevent
cross-contamination.
- `enable_auditlog` defaults to `'1'` (enabled) in `library/globals.inc.php`.

**Audit-tracked tables** (subset, from `LOG_TABLES`): `billing`, `claims`,
`form_encounter`, `form_vitals`, `immunizations`, `lists`, `patient_data`,
`prescriptions`, `procedure_order`, `procedure_report`, `procedure_result`,
`users`, `gacl_`*, and many more — covering patient records, scheduling,
orders, lab results, and security administration.

**Break-the-glass** (`src/Common/Logging/BreakglassChecker.php`):

- Users in the GACL `breakglass` group trigger forced logging even when
global audit logging is disabled.
- `gbl_force_log_breakglass` defaults to `'1'` (enabled).
- Documented in `Documentation/Emergency_User_README.txt`.
- Non-bypassable — meets HIPAA emergency-access requirements.

**ATNA** (`src/Common/Logging/Audit/AtnaSink.php`):

- RFC 3881 XML-formatted audit events.
- TLS syslog delivery to external audit repository via `TcpWriter.php`.
- **Default: disabled** — `enable_atna_audit` defaults to `'0'` in
`library/globals.inc.php` (line 2871).

**Disclosure tracking** (`extended_log` table):

- Tracks intentional disclosures (treatment, payment, healthcare operations).
- Fields: date, event, user, recipient, patient_id, description.
- Limitation: only tracks staff-recorded disclosures, not all automated
data accesses.

### 5.2 Specific Audit Gaps


| Gap                                               | Severity | Detail                                                                                                                                                                                                                                                                                                                                                                          |
| ------------------------------------------------- | -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Audit-log encryption disabled by default          | HIGH     | `enable_auditlog_encryption` defaults to `'0'` (line 2906). When OFF, audit comments are base64-encoded (not encrypted), so PHI in audit comments is effectively plaintext at rest.                                                                                                                                                                                             |
| `lab-order` event type not configurable           | MEDIUM   | `EventAuditLogger.php:79` references `audit_events_lab-order`, but no corresponding entry exists in `library/globals.inc.php` (only `audit_events_order` and `audit_events_lab-results` are present). `AuditConfig::isEventTypeEnabled()` defaults to `false` for unknown keys, so lab-order events on `procedure_order` and `procedure_order_code` may be silently suppressed. |
| `ExecuteNoLog` paths bypass audit                 | MEDIUM   | Code using `ExecuteNoLog()` or non-ADODB connections (Doctrine DBAL, raw `mysqli`) bypasses `ADODB_mysqli_log` entirely; their SQL is never seen by `auditSQLEvent()`.                                                                                                                                                                                                          |
| `SELECT` on tables not in `LOG_TABLES` is dropped | MEDIUM   | `auditSQLEvent` explicitly skips SELECT events for tables not in `LOG_TABLES`. New clinical tables added without updating `LOG_TABLES` are silently unaudited.                                                                                                                                                                                                                  |
| Multi-table SQL classified by first match         | LOW      | The `LOG_TABLES` loop uses first match — a JOIN touching two clinical tables is classified by whichever appears first, not by the more sensitive table.                                                                                                                                                                                                                         |
| Checksum integrity is application-level only      | MEDIUM   | A privileged database user can modify both `log` rows and the corresponding `log_comment_encrypt` checksums simultaneously. There is no WORM storage, write-once constraint, or external integrity anchor.                                                                                                                                                                      |


### 5.3 HIPAA Technical Safeguards Mapping


| Safeguard                  | 45 CFR             | Implementation                                                            | Status                               |
| -------------------------- | ------------------ | ------------------------------------------------------------------------- | ------------------------------------ |
| Access control             | 164.312(a)(1)      | phpGACL, `AclMain`, document category ACO checks                          | Implemented; gaps in section 1.2     |
| Unique user identification | 164.312(a)(2)(i)   | `users` table, username-bound sessions                                    | Implemented                          |
| Emergency access           | 164.312(a)(2)(ii)  | `breakglass` GACL group, `BreakglassChecker`                              | Implemented                          |
| Automatic logoff           | 164.312(a)(2)(iii) | `SessionTracker` idle timeout (default 7200s; portal: 1800s)              | Implemented                          |
| Encryption / decryption    | 164.312(a)(2)(iv)  | `CryptoGen` (AES-256-CBC + HMAC) for specific data; **not database-wide** | Partial                              |
| Audit controls             | 164.312(b)         | `EventAuditLogger`, SQL-level audit via ADODB, `log` table                | Implemented with gaps in section 5.2 |
| Integrity controls         | 164.312(c)(1)      | SHA3-512 checksums, tamper report                                         | Application-level only               |
| Transmission security      | 164.312(e)(1)      | TLS for API/FHIR/OAuth                                                    | Implemented                          |
| Encryption in transit      | 164.312(e)(2)(ii)  | TLS enforced for external-facing endpoints                                | Implemented                          |


**Critical gap: encryption at rest.** Patient names, SSNs, diagnoses,
medications, and lab results are stored as plaintext in MySQL. `CryptoGen`
provides the cryptographic infrastructure (AES-256-CBC, HMAC-SHA384, dual
key hierarchy), but it is applied only to audit log comments (when enabled)
and specific document fields — not to the clinical tables where the bulk of
PHI lives. Database-level encryption (MySQL TDE or column-level encryption)
is not configured by default.

### 5.4 Data Retention

**Not implemented.** No automated data purge, retention schedule, or
archival mechanism exists in the application. Audit logs accumulate
indefinitely. There is no "right to delete" / GDPR erasure workflow.
Clinical data has no lifecycle management beyond soft-delete flags.
Retention policy is entirely an operational responsibility left to system
administrators with direct database access.

### 5.5 Patient Consent for AI Processing

**Not implemented.** The FHIR Consent resource classes exist in
`src/FHIR/R4/FHIRDomainResource/FHIRConsent*.php`, but there is no
`FhirConsent`* service under `src/Services/FHIR/` and no REST endpoint
exposes the Consent resource. There is no UI workflow for obtaining or
tracking patient consent for AI processing of their PHI. The `extended_log`
disclosure tracking table records staff-entered intentional disclosures —
it is not a consent management system.

### 5.6 De-identification

No de-identification or anonymization pipeline exists for clinical PHI.
`src/Telemetry/GeoTelemetry.php` anonymizes IP addresses for telemetry
(non-PHI). The EHI Exporter module (`oe-module-ehi-exporter`) handles bulk
data export but not de-identification. Any LLM integration that transmits
raw patient data to an external API does so without any de-identification
layer.

### 5.7 HIPAA Gaps for LLM / AI Integration


| Requirement                      | Status                 | Gap                                                                                        |
| -------------------------------- | ---------------------- | ------------------------------------------------------------------------------------------ |
| BAA with LLM provider            | Infrastructure missing | No BAA enforcement mechanism; no tracking of which providers have active BAAs              |
| PHI de-identification before LLM | Not implemented        | No de-ID pipeline anywhere in the codebase                                                 |
| Audit trail for LLM calls        | Not implemented        | No `ai_llm_processing` event category; no structured log of what PHI was sent and received |
| Patient consent for AI           | Not implemented        | No consent workflow; FHIR Consent has no service / REST API implementation                 |
| Data minimization for LLM        | Not implemented        | No mechanism to select only required fields before transmission                            |
| Breach notification for LLM      | Not implemented        | No integration with external-provider breach alert systems                                 |
| LLM conversation retention       | Not implemented        | No retention policy infrastructure for AI interaction logs                                 |
| Prompt-injection audit           | Not implemented        | No logging of user messages that may have attempted prompt injection                       |


### 5.8 Third-Party Integration Patterns

Existing modules that share data with external services: `oe-module-weno`
(pharmacy network), `oe-module-comlink-telehealth` (telehealth service),
`oe-module-faxsms` (fax/SMS gateway). None implement BAA controls,
de-identification, consent workflows, or PHI-transmission audit logs — they
establish the integration *pattern* but not the compliance *pattern*. Any
AI module must implement the compliance layer that existing integrations
lack.

`src/Telemetry/TelemetryService.php` is the closest precedent for a
compliance-conscious external integration: it can be disabled, sanitizes
URLs, and does not transmit PHI.

### 5.9 Patient Access to Audit Data

The tamper-detection report at `interface/reports/audit_log_tamper_report.php`
requires `admin/super` ACL — it is an administrative tool, not a
patient-accessible record of who accessed their data. The accounting of
disclosures in `extended_log` is staff-entered and not automatically
compiled from system access logs. There is no patient-facing portal feature
for reviewing who accessed their record.

### 5.10 Compliance Recommendations for AI Integration

Before transmitting any PHI to an external LLM provider:

1. **BAA**: Execute a Business Associate Agreement with the LLM provider.
  Document the BAA in system configuration as a deployment gate.
2. **Audit trail**: Add a dedicated log category (e.g., `copilot_llm_audit`)
  to `EventAuditLogger` that captures user ID, patient ID, data elements
   sent (field names only, not values), LLM provider, timestamp, and
   response receipt confirmation.
3. **Data minimization**: Never transmit full patient records. Pass only the
  specific fields required for the query. Implement a field-level whitelist
   in the module configuration.
4. **De-identification layer**: For research and analytics use cases,
  implement Safe Harbor de-identification (remove the 18 HIPAA identifiers)
   before any LLM call. For clinical use cases with a BAA, full PHI may be
   transmitted — but this decision must be explicitly documented and
   consent-obtained.
5. **Consent workflow**: Implement a patient consent flag (extend the
  patient record or use the FHIR Consent resource once it has a service)
   that gates AI processing. Default to opt-out; require explicit opt-in
   before the AI accesses a patient's data.
6. **Conversation retention**: Define a retention period for AI conversation
  logs. Implement automated purge. Do not retain LLM-generated clinical
   summaries longer than the underlying source records.
7. **Error handling**: Never expose PHI in error messages returned from LLM
  failures. Apply the same fix as recommended for section 1.5.
8. **Scope enforcement**: Use OAuth2 scopes to limit the AI agent's data
  access to the minimum necessary.

