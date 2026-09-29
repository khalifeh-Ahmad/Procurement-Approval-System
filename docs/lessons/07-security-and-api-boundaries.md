# الدرس 7: Security و API Boundaries

مسار Sanctum session/CSRF، ورموز 401/403/404/409/419/422، والـ scoped lookups، ولماذا لا يمكن أن تحتوي ردود الموظف على quotations، ولماذا إخفاء أزرار الواجهة لا يكفي.

## 1. المشكلة الحقيقية

- سارة (Employee) فضولية: تريد معرفة كم عرض المورّد B على طلبها، أو ما في طلبات زملائها.
- موقع خبيث يفتحه مستخدم Procurement في تبويب آخر، ويحاول إرسال `POST /api/requests/100/quotations` باسمه مستغلاً الـ cookie الموجود في المتصفح (CSRF).
- مهاجم يجرّب ids متتالية ليعرف كم طلباً في النظام.
- مهاجم يجرّب كلمات مرور.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

**Bearer token في `localStorage` + endpoint واحد يعيد كل شيء + الواجهة تفلتر:**

```js
const res = await fetch('/api/requests/100', { headers: { Authorization: `Bearer ${token}` } });
const data = await res.json();
if (user.role !== 'EMPLOYEE') showQuotations(data.quotations);   // hide from employees
```

**سيناريوهات الفشل:**

1. **تسريب عبر DevTools:** سارة تفتح تبويب Network. `quotations` موجود في الـ JSON كاملاً، فقط الواجهة لم تعرضه.
2. **XSS يسرق الـ token:** أي script محقون يقرأ `localStorage` ويرسل الـ token لخادم المهاجم. الـ token صالح من أي مكان حتى ينتهي.
3. **403 مقابل 404 يكشف الوجود:** `GET /requests/57` → 403 ("موجود لكن ليس لك")، و `GET /requests/9999` → 404. المهاجم يعدّ الطلبات.
4. **Cache مشترك:** proxy أو CDN يخزّن رد الـ staff ويعيده لموظف.
5. **زر مخفي:** الواجهة تخفي "Add quotation" عن الموظف، لكن `curl -X POST …/quotations` يعمل.

## 3. التصميم المختار: خطوة بخطوة

### 3.1 Sanctum SPA: cookie session، لا tokens

```
Browser (Next.js on localhost:3000)                    Laravel API
 │ GET /sanctum/csrf-cookie  (credentials: 'include')  │
 │ ───────────────────────────────────────────────────▶ │  204 + Set-Cookie: XSRF-TOKEN (readable by JS)
 │                                                      │        + laravel_session (HttpOnly)
 │ POST /api/login {email,password}                     │
 │   Origin: http://localhost:3000                      │  Origin in SANCTUM_STATEFUL_DOMAINS? else 403 STATEFUL_ORIGIN_REQUIRED
 │   X-XSRF-TOKEN: <decoded XSRF-TOKEN cookie>          │  CSRF matches the session? else 419
 │ ───────────────────────────────────────────────────▶ │  throttle 5/min per email+IP → 429
 │                                                      │  wrong credentials → 422 (errors.email)
 │                                                      │  session()->regenerate()  (anti session fixation)
 │ ◀─────────────────────────────────────────────────── │  200 { data: { id, name, email, role } }
 │ POST/PUT/PATCH/DELETE … + X-XSRF-TOKEN on every call │
 │ POST /api/logout                                     │  logout + invalidate + regenerateToken → 204
```

**لماذا cookie session وليس bearer token:**
- الـ session cookie هو `HttpOnly`: JavaScript (بما فيه XSS) لا يستطيع قراءته.
- لا token يُسرق ويُستخدم من خادم آخر.
- الـ logout يُبطل الـ session على الخادم فوراً.

**Bearer tokens مرفوضة فعلياً، لا فقط "غير مستخدمة":**
- لا endpoint يصدر tokens.
- `User` لا يستخدم `HasApiTokens`، و Sanctum لا يقبل tokens إلا لـ models تدعمها.
- جدول `personal_access_tokens` موجود (من تثبيت Sanctum) لكن فارغ وبلا استخدام.
- الاختبار يزرع token صالح الشكل في الجدول مباشرة، ويتحقق أنه يُرفض بـ 401.

**CSRF: لماذا مطلوب مع الـ cookies:**
- المتصفح يرسل الـ cookies تلقائياً مع أي request للدومين، حتى من موقع خبيث.
- لكن الموقع الخبيث **لا يستطيع قراءة** `XSRF-TOKEN` (same-origin policy)، فلا يستطيع وضعه في header `X-XSRF-TOKEN`.
- الـ API يقارن الـ header بالـ token المحفوظ في الـ session. عدم التطابق → **419** `CSRF_TOKEN_MISMATCH`.
- الـ client: يعيد جلب `/sanctum/csrf-cookie` ويحاول مرة واحدة. إن تكرر، الـ session انتهت.
- 419 هو رمز Laravel القياسي. العقد v1.1 قرّر عدم تحويله إلى 403.

**CORS:**
- `allowed_origins`: `FRONTEND_URL` فقط، **لا** `*` (الـ credentials تمنع `*` أصلاً).
- `supports_credentials: true`.
- الـ paths: `api/*` و `sanctum/csrf-cookie`.

### 3.2 رموز الحالة: كل رمز له معنى واحد

| الرمز | المعنى | ماذا يفعل الـ client | مثال |
|---|---|---|---|
| **401** `UNAUTHENTICATED` | لا session | إلى صفحة الدخول | cookie منتهي |
| **403** `FORBIDDEN_ROLE` | دورك لا يستطيع هذا **أبداً** | لا تعرض الإجراء | Manager يحاول POST quotation |
| **403** `STATEFUL_ORIGIN_REQUIRED` | login من origin غير مسجَّل | خطأ إعدادات | login من `127.0.0.1` بدل `localhost` |
| **404** `NOT_FOUND` | غير موجود **أو** لا تراه (لا فرق) | "غير موجود" | موظف يفتح طلب زميله |
| **409** (عدة codes) | الـ input صحيح، لكن الحالة الحالية تمنع | أعد التحميل | submit ثانٍ، quotation على طلب forwarded |
| **419** `CSRF_TOKEN_MISMATCH` | CSRF مفقود أو منتهٍ | جلب csrf-cookie وإعادة المحاولة | تبويب مفتوح منذ أمس |
| **422** (عدة codes) | مشكلة قابلة للإصلاح في الـ input | اعرض `errors` بجانب الحقول | مبلغ كـ number، مسودة ناقصة |
| **429** `TOO_MANY_ATTEMPTS` | throttle الـ login | انتظر | 6 محاولات في دقيقة |

**قرارات دقيقة:**
- **كلمة مرور خاطئة = 422، لا 401** (العقد §8.5): 401 محجوز لمعنى "لا session". الخطأ يظهر على `errors.email` برسالة عامة لا تكشف إن كان الإيميل موجوداً.
- **رسائل ثابتة:** `ApiErrorRenderer` لا يعيد أبداً نص الإطار (مثل "No query results for model [App\Models\PurchaseRequest] 57" الذي يكشف أسماء الـ classes).
- **500** يبقى برد Laravel الافتراضي، مع التفاصيل فقط عند `APP_DEBUG=true`.

### 3.3 Scoped lookups: الرؤية في الاستعلام نفسه

**القاعدة: لا `find($id)` مجرّد أبداً.** كل `{purchaseRequest}` يُحلّ عبر:

```
PurchaseRequest::visibleTo($user)->whereKey($id)->first()
  Employee: WHERE owner_id = me          (drafts included)
  Staff:    WHERE status != 'DRAFT'
```

- غير موجود، أو لموظف آخر، أو مسودة للـ staff: كلها **نفس** الـ 404 بنفس الـ body.
- `ctype_digit`: الـ id غير الرقمي → 404 (MySQL كان سيقارن `'57abc'` كـ 57).
- `{quotation}` عبر `scopeBindings()`: فقط quotations هذا الطلب. quotation لطلب آخر → 404، حتى لو كان المستخدم يرى الطلب الآخر.
- `{supplier}`: رقمي فقط.
- **الـ 403 قبل الـ lookup:** `EnsureRole` يعمل قبل الـ binding (الدرس 2)، فالدور الخاطئ لا يعرف أبداً إن كان الـ id موجوداً.

### 3.4 لماذا لا يمكن أن تحتوي ردود الموظف على quotations

**القاعدة التجارية (AC6.2، D11):** الموظف لا يرى الموردين ولا المبالغ ولا العرض المختار ولا سبب التوصية. (سبب واضح: تضارب المصالح، والمفاوضة مع الموردين، وسرّية الأسعار.)

**أربع طبقات حماية:**

1. **Resources منفصلة كـ allow-lists:** `EmployeeRequestDetail` و `EmployeeRequestSummary` تسرد حقولها صراحة. لا `quotations`، ولا `quotation_revision`، ولا `owner`، ولا أسماء الفاعلين (الـ history تعرض `actor_role` فقط). إضافة column جديد لقاعدة البيانات **لا** يظهر تلقائياً.
2. **الشكل يُختار من الدور المصادَق عليه فقط:** `PurchaseRequestController::detail()` يقرأ `$viewer->role`، لا أي input من الـ client.
3. **مسار الموظف لا يحمّل العلاقة أصلاً:** `load(['items', 'auditEntries'])` فقط. و `Model::shouldBeStrict()` خارج الإنتاج يرمي exception لأي lazy loading، فلو حاول resource الموظف الوصول لـ `$this->quotations` دون تحميل، يفشل الاختبار بصوت عالٍ.
4. **Routes الـ quotations والموردين:** `role:PROCUREMENT` → 403 للموظف قبل أي شيء.

**وكل ردود الكتابة** (create، PUT، submit) تعيد شكل الموظف أيضاً. الاختبار يتحقق من ذلك لكل endpoint.

### 3.5 `Cache-Control: no-store, private`

مضاف لكل مجموعة الـ api في `bootstrap/app.php`. رد مصادَق ومشكَّل حسب الدور لا يُخزَّن في أي cache مشترك ولا يُعاد لمستخدم آخر.

### 3.6 لماذا إخفاء أزرار الواجهة لا يكفي

- الـ API عام: أي شخص لديه session صالحة يستطيع إرسال أي request بـ curl أو Postman أو DevTools.
- الواجهة **تُنفَّذ على جهاز المستخدم**، وهو يتحكم فيها بالكامل.
- لذلك: الواجهة **لا تفلتر أي حقل** (البيانات يجب ألا تصل أصلاً)، و `allowed_actions` **hint** لتجربة المستخدم فقط.
- كل endpoint يفرض: الدور (403)، والرؤية (404)، والحالة (409)، بغض النظر عن الأزرار.

### 3.7 حماية إضافية

- **Throttle الـ login:** 5 في الدقيقة لكل `email|IP` (`AppServiceProvider`).
- **Session fixation:** `session()->regenerate()` بعد الدخول. **Logout:** `invalidate()` + `regenerateToken()`.
- **Mass assignment:** `PurchaseRequest` و `Quotation` و `AuditEntry` بـ `$guarded = ['*']`. `owner_id` و `status` و `supplier_name` لا تأتي من الـ input أبداً.
- **Dev users:** `DevUserSeeder` يرفض العمل خارج `local`/`testing`. دومين `.test` محجوز، وكلمة مرور مؤقتة مشتركة، وأسماء وهمية.
- **LIKE injection:** `%` و `_` تُهرَّب في بحث الموردين.

## 4. لماذا هذا الخيار، والبدائل

**البديل 1: Bearer tokens (Sanctum API tokens أو JWT).**
- الميزة: لا CSRF، ويعمل لـ mobile أو عملاء خارجيين.
- العيب: الـ token في JavaScript معرّض لـ XSS، والإبطال أصعب. التطبيق first-party فقط.
- **الـ tradeoff:** cookie sessions تتطلب frontend و API على **نفس الـ site** (same-site)، وإعداد `SANCTUM_STATEFUL_DOMAINS` و `SESSION_DOMAIN` و CORS بدقة. قرارات الـ deployment هذه ما زالت مفتوحة (العقد §6).

**البديل 2: 403 للمورد الموجود لكن غير المرئي.**
- أوضح للمطوّر، لكنه يكشف الوجود. اخترنا 404. الثمن: debugging أصعب قليلاً ("هل هو غير موجود أم لا أراه؟").

**البديل 3: resource واحد مع `$this->when($isStaff, …)`.**
- حقل واحد يُنسى فيه `when` = تسريب. ملفات منفصلة لكل دور تجعل الإضافة صريحة، والاختبار يتحقق من **مجموعة المفاتيح بالضبط**.

## 5. الملفات المسؤولة

- **Auth:** `Auth/SessionController`، `LoginRequest`، `UserResource`، `config/sanctum.php`، `config/cors.php`، `bootstrap/app.php` (`statefulApi`، `redirectGuestsTo`، `cache.headers`).
- **الأدوار:** `EnsureRole`، `routes/api.php`.
- **الرؤية:** `PurchaseRequest::scopeVisibleTo` و `resolveRouteBinding` و `resolveChildRouteBinding`، `Supplier::resolveRouteBinding`.
- **السرّية:** `Employee/*` resources، `PurchaseRequestController::detail`، `AppServiceProvider` (`shouldBeStrict`، throttle).
- **الأخطاء:** `ApiErrorRenderer`، `ApiException`.
- **Seed:** `DatabaseSeeder`، `DevUserSeeder`.

## 6. ما تثبته الاختبارات، وما لم يُثبت

**يثبت (`SessionAuthTest`، `EmployeeConfidentialityTest`، `DraftTest`، `QuotationTest`، `SupplierTest`):**
- `test_login_from_the_frontend_origin_starts_a_session_and_returns_the_user`
- `test_login_from_a_non_stateful_origin_is_refused`
- `test_wrong_password_is_a_422_and_does_not_authenticate`
- `test_bearer_tokens_are_not_an_accepted_login_mechanism`
- `test_login_is_throttled_after_five_attempts`
- `test_logout_ends_the_session`، `test_me_without_a_session_is_401`، `test_me_returns_only_public_user_fields`
- `test_employee_detail_has_exactly_the_allowed_keys`، `test_employee_list_rows_have_exactly_the_allowed_keys` (يمشي على **كل** المفاتيح المتداخلة)
- `test_every_employee_write_response_uses_the_employee_shape`
- `test_employee_sees_no_quotation_data_once_procurement_has_added_quotations`
- `test_not_found_is_identical_for_hidden_and_nonexistent_requests`، `test_unknown_or_malformed_ids_are_404`
- `test_read_responses_are_not_cacheable`

**لم يُثبت:**
- **الـ CSRF middleware لا يُختبر فعلياً.** Laravel يعطّل `ValidateCsrfToken` عند تشغيل الاختبارات. `test_csrf_mismatch_keeps_laravels_419_status_in_the_error_envelope` يستدعي الـ exception handler مباشرة بـ `TokenMismatchException`، فيثبت **شكل** الرد فقط، لا أن request بلا header يُرفض.
- **CORS** لا يُختبر من browser حقيقي (preflight، credentials).
- **خصائص الـ cookie** (`HttpOnly`، `Secure`، `SameSite`) لا تُختبر. والاختبارات تستخدم `SESSION_DRIVER=array`.
- **إعدادات الإنتاج:** `.env.example` فيه `SESSION_SECURE_COOKIE=false` (مناسب لـ localhost). في الإنتاج يجب أن يكون `true` مع HTTPS. هذا جزء من قرارات الـ deployment المفتوحة.
- لا اختبار لـ XSS (لا واجهة بعد).

## 7. أسئلة لك

1. موقع خبيث يرسل form بـ `POST` إلى `/api/requests/100/quotations` من متصفح مستخدم Procurement مسجَّل الدخول. الـ cookie يُرسل تلقائياً. لماذا يفشل الطلب، وبأي رمز؟
2. سارة ترسل `GET /api/requests/100` لطلبها بعد أن أضاف Procurement عرضين. اذكر ثلاثة أسباب مستقلة في الكود تضمن أن الأسعار لن تظهر.
3. لماذا wrong password يعيد 422 وليس 401؟

<details>
<summary>إجابة مرجعية</summary>

1. عدة طبقات، أولها تكفي:
   - المتصفح يضع `Origin: https://evil.example`، والموقع لا يستطيع تزويره. هذا الـ origin ليس في `SANCTUM_STATEFUL_DOMAINS`، فـ Sanctum لا يبدأ الـ session ويتجاهل الـ cookie، فيفشل `auth:sanctum` → **401**.
   - `SameSite=lax` يمنع المتصفحات الحديثة من إرسال الـ cookie أصلاً في POST قادم من موقع آخر.
   - لو وصل الطلب بطريقة ما كـ stateful، فالموقع الخبيث لا يستطيع قراءة cookie `XSRF-TOKEN` (same-origin policy)، فلا يضع header `X-XSRF-TOKEN` الصحيح → **419**.
   - CORS لا يسمح لأي origin غير `FRONTEND_URL` بقراءة الرد.
2. (أ) الـ controller يختار `EmployeeRequestDetail` من دور المستخدم المصادَق. (ب) هذا الـ resource allow-list لا يحتوي `quotations`. (ج) مسار الموظف يحمّل `items` و `auditEntries` فقط، والـ strict mode يمنع lazy loading لأي علاقة أخرى. (والاختبار يتحقق من مجموعة المفاتيح بالضبط.)
3. 401 في هذا الـ API يعني "لا session، اذهب لصفحة الدخول". كلمة المرور الخاطئة مشكلة input قابلة للإصلاح في نموذج الدخول نفسه، فتُعرض كخطأ على حقل `email`. الفصل يجعل الـ client يتعامل مع الحالتين بشكل صحيح دون تخمين.

</details>
