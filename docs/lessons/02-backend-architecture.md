# الدرس 2: Backend Architecture

route → authentication → role/visibility → validation → domain action → transaction → database → API resource.
ونتتبّع request حقيقياً واحداً عبر كل الطبقات.

## 1. المشكلة الحقيقية

في كل endpoint نحتاج الإجابة عن ستة أسئلة مختلفة:

1. من أنت؟ (authentication)
2. هل يحقّ لدورك استخدام هذا الـ endpoint أصلاً؟ (role)
3. هل يحقّ لك رؤية **هذا** الطلب تحديداً؟ (visibility)
4. هل شكل الـ input صحيح؟ (validation)
5. هل تسمح حالة الطلب **الآن** بهذا الفعل؟ (state rule)
6. ماذا يرى دورك في الرد؟ (response shape)

مثال: مستخدم Procurement يضيف quotation بـ 2950.00 EUR لطلب سارة. كل سؤال من الستة له إجابة، ولكل إجابة سلبية رمز خطأ مختلف.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

**"Fat controller":** كل شيء في method واحدة:

```php
$request = PurchaseRequest::find($id);           // bare find
if (auth()->user()->role !== 'PROCUREMENT') abort(403);
if ($request->status !== 'SUBMITTED') abort(409);
$request->validate([...]);
Quotation::create($input);
$request->increment('quotation_revision');
return $request->load('quotations');             // same shape for everyone
```

**سيناريوهات الفشل:**

1. **تسريب الوجود:** `find` بدون scope، ثم فحص الدور بعده. لو كان الـ id غير موجود تحصل على 500 أو 404، ولو كان موجوداً تحصل على 403. من الفرق يعرف المهاجم أي ids موجودة.
2. **TOCTOU:** فحص الحالة قبل الـ transaction وبدون lock. Forward متزامن (مستقبلاً) ينجح بين الفحص والكتابة، فيُضاف quotation لطلب صار PENDING_APPROVAL.
3. **فشل جزئي:** `Quotation::create` ينجح ثم `increment` يفشل. الآن عندنا quotation جديد والـ revision لم يتغيّر، فآلية كشف التغيير (المستقبلية) معطوبة.
4. **تسريب البيانات:** `load('quotations')` لكل الأدوار. أي endpoint يعيد نفس الشكل للموظف سيكشف الأسعار.
5. **ترتيب أخطاء عشوائي:** الـ client لا يستطيع الاعتماد على `code` ثابت عندما تنطبق عدة حالات فشل.

## 3. التصميم المختار: خطوة بخطوة

كل طبقة لها سؤال واحد ورمز خطأ واحد:

| # | الطبقة | السؤال | الفشل | أين |
|---|---|---|---|---|
| 0 | Global middleware | trim strings، empty → null، CORS | — | Laravel الافتراضي + `config/cors.php` |
| 1 | Sanctum stateful | cookie session + CSRF للـ origin المسجَّل | 419 | `statefulApi()` في `bootstrap/app.php` |
| 2 | `auth:sanctum` | من أنت؟ | 401 | `routes/api.php` |
| 3 | `role:…` | هل يحقّ لدورك؟ | 403 | `EnsureRole` |
| 4 | Route binding | هل ترى هذا المورد؟ | 404 | `PurchaseRequest::resolveRouteBinding` / `resolveChildRouteBinding` |
| 5 | FormRequest | هل شكل الـ input صحيح؟ | 422 `VALIDATION_FAILED` | `app/Http/Requests/*` |
| 6 | Controller | توصيل فقط، بلا قواعد | — | `app/Http/Controllers/*` |
| 7 | Domain action | transaction + lock + قواعد الحالة + قواعد البيانات + الكتابة | 409 / 422 | `app/Actions/*` |
| 8 | MySQL | constraints كـ backstop | 500 (bug في الكود) | migrations |
| 9 | API Resource | شكل الرد حسب الدور | — | `app/Http/Resources/Employee|Staff/*` |
| 10 | Error renderer | envelope موحّد لكل الأخطاء | — | `ApiErrorRenderer` |

### نقطة دقيقة: لماذا 403 يأتي قبل 404؟

في Laravel، الـ route model binding يحدث في middleware اسمه `SubstituteBindings`. لو عمل قبل `EnsureRole`، فسيبحث عن الطلب أولاً، ويعيد 404 لطلب غير موجود و 403 لطلب موجود، فيتسرّب الوجود.

الحل في `bootstrap/app.php`:

```php
$middleware->appendToPriorityList(AuthenticatesRequests::class, EnsureRole::class);
```

هذا يضع `EnsureRole` مباشرة بعد الـ authentication في قائمة الأولوية، وقبل `SubstituteBindings`. فالدور الخاطئ يحصل على 403 دون أن يُمسّ الطلب. الاختبار: `test_staff_get_403_on_employee_write_routes_before_any_lookup`.

### نقطة دقيقة: لماذا 404 يأتي قبل 422؟

الـ FormRequest يُحلّ (resolve) عندما يستدعي Laravel الـ controller method، أي **بعد** الـ route binding. فلو أرسلت body خاطئاً لطلب لا تراه، تحصل على 404 وليس 422. هذا يمنع استخدام رسائل الـ validation لاستكشاف ما هو موجود.

### نقطة دقيقة: لماذا 409 يأتي قبل 422 الخاص بالبيانات؟

هناك نوعان من 422:
- **شكل الـ input** (نوع، طول، قيمة من قائمة): في الـ FormRequest، قبل الـ action.
- **قواعد تعتمد على البيانات الحالية** (اكتمال المسودة، تطابق العملة مع عملة الطلب): في الـ action، **بعد** فحص الحالة تحت الـ lock.

السبب: لو كان الطلب PENDING_APPROVAL، فلا معنى لإخبار المستخدم أن العملة خاطئة. إصلاح العملة لن يساعد، المشكلة أن الطلب مقفل. الاختبار: `test_state_conflict_wins_over_currency_mismatch`.

## 4. تتبّع request حقيقي

`POST /api/requests/100/quotations` من مستخدم Procurement:

```http
POST /api/requests/100/quotations
Origin: http://localhost:3000
Cookie: laravel_session=…; XSRF-TOKEN=…
X-XSRF-TOKEN: …
Content-Type: application/json

{ "supplier_id": 11, "total_amount": "2950.00", "currency": "EUR" }
```

**الخطوة 1: Global middleware.** `TrimStrings` و `ConvertEmptyStringsToNull` ينظّفان الـ input. `HandleCors` يتحقق أن الـ origin هو `FRONTEND_URL` ويسمح بالـ credentials.

**الخطوة 2: Sanctum stateful.** `EnsureFrontendRequestsAreStateful` يرى أن الـ `Origin` ضمن `SANCTUM_STATEFUL_DOMAINS`، فيشغّل: فك تشفير الـ cookies، و `StartSession`، و `ValidateCsrfToken`. الـ header `X-XSRF-TOKEN` يجب أن يطابق token الـ session، وإلا → **419** `CSRF_TOKEN_MISMATCH`.

**الخطوة 3: `auth:sanctum`.** الـ guard يجد المستخدم في الـ session (guard `web`). لا session → **401** `UNAUTHENTICATED`.

**الخطوة 4: `role:PROCUREMENT`.** `EnsureRole` يقارن `$user->role->value` بالقائمة. Employee أو Manager → **403** `FORBIDDEN_ROLE`. لم يُقرأ أي طلب بعد.

**الخطوة 5: Route binding (`{purchaseRequest}`).**
- `resolveRouteBinding` يرفض أي id غير رقمي بـ `ctype_digit` (بدونه قد يقارن MySQL `'100abc'` كـ 100).
- ثم `PurchaseRequest::visibleTo($user)->whereKey(100)->first()`. للـ staff: `status != 'DRAFT'`.
- غير موجود أو DRAFT → **404** `NOT_FOUND`. نفس الرد تماماً في الحالتين.
- (في PATCH/DELETE يُحلّ أيضاً `{quotation}` عبر `scopeBindings()`: فقط quotations هذا الطلب. quotation لطلب آخر → 404.)

**الخطوة 6: `SaveQuotationRequest`.**
- `supplier_id` integer وموجود في `suppliers`.
- `total_amount` **string** يطابق `^\d{1,10}(\.\d{1,2})?$` و > 0. الـ JSON number `2950` يُرفض.
- `currency` ضمن EUR/USD/GBP.
- أي فشل → **422** `VALIDATION_FAILED` مع `errors`.

**الخطوة 7: `QuotationController::store`.** سطر واحد: يستدعي `CreateQuotation::handle($purchaseRequest, $request->validated())`، ثم يلفّ النتيجة في `StaffRequestDetail` بـ 201. لا قواعد في الـ controller.

**الخطوة 8: `CreateQuotation` عبر `MutatesQuotations::mutate`.**

```
BEGIN
  SELECT * FROM purchase_requests WHERE id = 100 FOR UPDATE      -- row lock
  status != SUBMITTED ?  → 409 QUOTATIONS_LOCKED / REQUEST_FINAL (ROLLBACK)
  currency != request.currency ? → 422 CURRENCY_MISMATCH (ROLLBACK)
  SELECT supplier 11                                              -- name for snapshot
  INSERT INTO quotations (… supplier_name = 'Supplier B' …)
  UPDATE purchase_requests SET quotation_revision = 3, updated_at = now()   -- was 2, read under the lock
COMMIT
```

أي exception في أي خطوة → ROLLBACK كامل. لا quotation نصف مكتوب، ولا revision بلا تغيير.

**الخطوة 9: MySQL كـ backstop.** حتى لو كان في الكود bug:
- composite FK `(purchase_request_id, currency)` يرفض quotation بعملة مختلفة.
- CHECK يرفض `total_amount <= 0`.
- FK على `supplier_id` يرفض مورّداً غير موجود.

**الخطوة 10: `StaffRequestDetail::for()`.** يحمّل بالضبط العلاقات التي يعرضها (`owner`, `items`, `quotations`, `auditEntries.actor`)، ويبني الـ JSON: الطلب، و `quotation_revision`، و `quotations` (مع `supplier_name` من الـ snapshot)، و `history`، و `allowed_actions`.

**الخطوة 11: الرد.** `201` مع `{ "data": { … } }`، والـ header `Cache-Control: no-store, private` (مضاف لكل مجموعة الـ api).

**عند الخطأ:** أي exception يمرّ عبر `ApiErrorRenderer`، الذي يعيد دائماً `{ code, message, errors? (422 فقط), details? (409 فقط) }`، برسائل ثابتة لا تكشف تفاصيل الإطار (مثل "No query results for model [...]").

## 5. لماذا هذا الخيار، والبدائل

**لماذا:**
- كل طبقة لها مسؤولية واحدة ورمز خطأ واحد، فالـ client يعتمد على `code` بثقة.
- الـ controllers رفيعة، فالقواعد في مكان واحد (الـ actions) وقابلة للاختبار.
- الـ resources allow-lists، فإضافة column جديد لقاعدة البيانات لا يظهر تلقائياً في أي رد.

**البديل 1: Service layer + Repository pattern.**
- الميزة: فصل أكبر عن Eloquent.
- العيب: طبقات إضافية بلا فائدة هنا. Eloquent هو الـ repository فعلياً، ولا نتوقع تغيير ORM.
- الـ actions الحالية تحقق نفس الهدف (قواعد العمل خارج الـ controller) بتكلفة أقل.

**البديل 2: Laravel Policies للصلاحيات والحالة.**
- مناسبة للدور، لكن غير مناسبة للحالة (TOCTOU، راجع الدرس 1).
- اخترنا middleware للدور لأنه لا يحتاج المورد إطلاقاً، و scoped binding للرؤية، و lock للحالة.
- **الـ tradeoff:** الصلاحيات موزّعة على ثلاثة أماكن (routes، model، actions) بدلاً من Policy واحدة. الوثيقة المرجعية هي جدول "Where things live" في `backend/README.md`.

**البديل 3: Resource واحد مع `when($user->isStaff())`.**
- أبسط، لكن حقل واحد بدون `when` يكفي لتسريب الأسعار للموظف.
- resources منفصلة لكل دور (Employee/* و Staff/*) تجعل الخطأ أصعب: حقل الموظف يجب أن يُضاف صراحةً في ملف الموظف.

## 6. الملفات المسؤولة

- **الـ routes والـ middleware:** `routes/api.php`، `bootstrap/app.php`، `EnsureRole`.
- **الرؤية:** `PurchaseRequest` (`scopeVisibleTo`، `resolveRouteBinding`، `resolveChildRouteBinding`)، و `Supplier::resolveRouteBinding`.
- **الـ validation:** `SaveDraftRequest`، `SaveQuotationRequest`، `SaveSupplierRequest`، `ListRequestsRequest`، `ListSuppliersRequest`، `LoginRequest`، `Concerns/RequiresOneFieldOnPatch`.
- **الـ controllers:** `PurchaseRequestController`، `QuotationController`، `SupplierController`، `Auth/SessionController`.
- **الـ actions:** `app/Actions/*` و `Concerns/MutatesQuotations` و `Concerns/WritesDraftContent`.
- **الـ resources:** `Employee/*`، `Staff/*`، `ItemResource`، `SupplierResource`، `UserResource`، `Concerns/FormatsDates`.
- **الأخطاء:** `ApiErrorRenderer`، `ApiException`، `CodedValidationException`، `RequestStateConflict`.
- **حماية إضافية:** `AppServiceProvider` (`Model::shouldBeStrict` خارج الإنتاج: أي lazy loading غير مقصود يرمي exception).

## 7. ما تثبته الاختبارات، وما لم يُثبت

**يثبت:**
- ترتيب 403 قبل الـ lookup: `test_staff_get_403_on_employee_write_routes_before_any_lookup`.
- 404 متطابق للمخفي وغير الموجود: `test_not_found_is_identical_for_hidden_and_nonexistent_requests`، `test_unknown_or_malformed_ids_are_404`.
- 409 قبل 422 البيانات: `test_state_conflict_wins_over_currency_mismatch`.
- الـ lock يسبق الكتابة: `test_mutations_lock_the_parent_request_row_before_writing` (يفحص ترتيب الـ SQL في query log).
- الـ rollback الكامل: `test_a_failure_after_the_quotation_write_rolls_back_quotation_and_revision`.
- الشكل حسب الدور: `EmployeeConfidentialityTest` و `test_procurement_and_managers_see_quotations_in_request_details`.
- `Cache-Control`: `test_read_responses_are_not_cacheable`.

**لم يُثبت:**
- **الـ CSRF middleware نفسه لا يعمل في الاختبارات.** Laravel يعطّل `ValidateCsrfToken` عند تشغيل الـ tests، فالاختبار الوحيد يتحقق من **شكل** رد 419، لا من أن الـ middleware يرفض فعلاً (الدرس 7).
- لا اختبار لـ CORS الحقيقي من browser.
- ترتيب "422 شكل قبل 409" مختبر ضمنياً فقط في بعض الحالات، وليس لكل endpoint.

## 8. أسئلة لك

1. لماذا يجب أن يعمل `EnsureRole` قبل `SubstituteBindings`؟ ما المعلومة التي تتسرّب لو انعكس الترتيب؟
2. أين يُفحص "العملة تطابق عملة الطلب"، ولماذا ليس في `SaveQuotationRequest`؟
3. الـ controller لا يحتوي أي `if`. ما الفائدة العملية لذلك عند إضافة forward؟

<details>
<summary>إجابة مرجعية</summary>

1. لو عمل الـ binding أولاً، فطلب غير موجود يعطي 404، وطلب موجود يعطي 403 للدور الخاطئ. الفرق يكشف أي ids موجودة. مع `EnsureRole` أولاً، الدور الخاطئ يحصل على 403 دائماً دون أي بحث.
2. في `MutatesQuotations::ensureCurrencyMatches`، داخل الـ transaction وبعد فحص الحالة. لأنها تعتمد على بيانات الطلب الحالية (عملته)، ولأن العقد يضع قواعد البيانات **بعد** 409. في الـ FormRequest لا يوجد lock، ولو فُحصت هناك لظهر 422 قبل 409.
3. forward سيكون action جديدة (`ForwardRequest`) + FormRequest جديد + سطر في الـ controller. كل القواعد (الحالة، الـ revision، الـ quotation المختار، الـ audit) في الـ action، فتُختبر مباشرة، ولا تختلط بمنطق HTTP.

</details>
