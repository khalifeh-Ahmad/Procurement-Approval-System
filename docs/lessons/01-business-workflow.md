# الدرس 1: الـ Business Workflow

الأدوار، والصلاحيات، وحالات الطلب، والانتقالات الصحيحة وغير الصحيحة.

## 1. المشكلة الحقيقية

تطلب سارة لابتوبين. هناك ثلاثة أطراف بثلاث صلاحيات مختلفة، وطلب يمرّ بمراحل. نحتاج ضمان ثلاثة أشياء:

- **لا يتخطّى أحدٌ مرحلة.** مثلاً لا يصل الطلب إلى APPROVED بدون forward.
- **لا يعمل أحدٌ خارج دوره.** مثلاً الموظف لا يعتمد طلبه بنفسه، والمدير لا يضيف quotation.
- **لا يحدث انتقال مرتين.** مثلاً ضغطتان على "Submit" لا تنتجان حدثَي SUBMITTED.

وفوق ذلك نحتاج **سجلّاً موثوقاً**: من فعل ماذا، ومتى، وبأي دور.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

حقل `status` عام يُعدَّل عبر `PATCH /requests/{id} {"status": "..."}`. الواجهة تخفي الأزرار غير المسموحة، ونتحقق من الحالة في Policy قبل الكتابة.

**سيناريوهات الفشل:**

1. **تجاوز الواجهة:** سارة تفتح DevTools وترسل `{"status":"APPROVED"}` بـ curl. الواجهة أخفت الزر، لكن الـ API لم يمنع شيئاً.
2. **Double submit (TOCTOU = Time Of Check To Time Of Use):**
   - تصل ضغطتان على Submit في نفس اللحظة.
   - كل request يقرأ `DRAFT` في الـ Policy.
   - الاثنان يكتبان `SUBMITTED`.
   - النتيجة: audit entry مكرّر، وسجلّ يقول إن الطلب قُدِّم مرتين.
3. **حقل عام لكل الحالات:** لا مكان طبيعي لقواعد كل انتقال. submit يحتاج تحقق اكتمال، و forward يحتاج quotation مختاراً وسبب توصية، و reject يحتاج `reason`. كلها تتكدّس في `if` واحد كبير.

## 3. التصميم المختار: خطوة بخطوة

**المبدأ:** الحالة لا تُكتب مباشرة أبداً من الـ client. كل انتقال له **endpoint باسم نيّته** (`/submit`، ولاحقاً `/forward` و `/approve` و `/reject`)، وله action class تحمل قواعده.

### الأدوار والرؤية

| الدور | ماذا يرى | ماذا يفعل |
|---|---|---|
| **EMPLOYEE** | طلباته فقط، بما فيها المسودات | ينشئ ويعدّل (في DRAFT فقط) ويقدّم |
| **PROCUREMENT** | كل طلب **غير** DRAFT | يدير الموردين والـ quotations على SUBMITTED، ولاحقاً forward 📐 |
| **MANAGER** | كل طلب **غير** DRAFT | لاحقاً approve / reject 📐. اليوم: قراءة فقط |

- PROCUREMENT و MANAGER معاً يُسمّيان في الكود "staff" (`Role::isStaff()`).
- الـ staff **لا يرون المسودات إطلاقاً**. المسودة تعيد لهم 404، كأنها غير موجودة.

### الانتقالات

| انتقال | من ينفّذه | الشرط | Audit | الحالة |
|---|---|---|---|---|
| T0 → DRAFT | Employee | — | CREATED | ✅ |
| تعديل المسودة (PUT) | المالك | DRAFT | لا شيء | ✅ |
| T1 DRAFT → SUBMITTED | المالك | DRAFT + اكتمال | SUBMITTED | ✅ |
| quotations add/edit/delete | Procurement | SUBMITTED | لا شيء (revision +1) | ✅ |
| T2 SUBMITTED → PENDING_APPROVAL | Procurement | SUBMITTED + revision مطابق | FORWARDED | 📐 |
| T3/T4 → APPROVED/REJECTED | Manager | PENDING_APPROVAL | APPROVED/REJECTED | 📐 |

### مسار submit كمثال

1. `auth:sanctum`: بدون session → 401.
2. `role:EMPLOYEE`: الـ staff يحصلون على 403 **قبل** أي بحث عن الطلب.
3. الـ route binding يبحث داخل `scopeVisibleTo`. طلب موظف آخر أو طلب غير موجود → 404 بنفس الشكل تماماً.
4. `SubmitRequest` تفتح transaction وتأخذ `lockForUpdate` على صف الطلب.
5. **تحت الـ lock:** إن لم يكن DRAFT → 409 `REQUEST_NOT_DRAFT`.
6. تحقق الاكتمال → 422 `SUBMISSION_INCOMPLETE` مع **كل** المشاكل دفعة واحدة.
7. تغيير الحالة + audit `SUBMITTED` في نفس الـ transaction، ثم commit. إمّا الاثنان معاً أو لا شيء.
8. الرد بشكل الموظف، مع `allowed_actions` محسوبة من الـ backend.

### محاولات غير صالحة منفَّذة وردودها

| المحاولة | الرد |
|---|---|
| submit ثانٍ | 409 `REQUEST_NOT_DRAFT` "Request has already been submitted."، ولا audit ثانٍ |
| تعديل أو submit لطلب APPROVED/REJECTED | 409 `REQUEST_NOT_DRAFT` "Request is final." ⚠️ |
| تعديل طلب مقدَّم | 409 `REQUEST_NOT_DRAFT` |
| Procurement أو Manager يحاول POST/PUT/submit | 403 `FORBIDDEN_ROLE` |
| موظف يفتح طلب موظف آخر | 404 `NOT_FOUND` |
| quotation على PENDING_APPROVAL | 409 `QUOTATIONS_LOCKED` |
| quotation على APPROVED/REJECTED | 409 `REQUEST_FINAL` |
| quotation على DRAFT | 404، لأن الـ staff لا يرون المسودات (العقد §8.1) |
| Employee أو Manager يحاول quotation أو supplier | 403 `FORBIDDEN_ROLE` |

**الانتقال للخلف ليس "ممنوعاً بقاعدة". لا يوجد له endpoint أصلاً.** وكذلك cancel وحذف المسودة.

### `allowed_actions`: hint فقط

الـ backend يحسبها في كل رد:

- Employee على DRAFT: `['edit', 'submit']`. غير ذلك: `[]`.
- Procurement على SUBMITTED: `['add_quotation', 'update_quotation', 'delete_quotation']`. (`forward` سيُضاف مع T2 📐.)
- Manager: `[]` دائماً اليوم، لأن approve/reject غير منفّذين.

الواجهة تستخدمها لإظهار الأزرار فقط. كل endpoint يفرض قواعده بنفسه، سواء ظهر الزر أم لا.

## 4. لماذا هذا الخيار، والبدائل

**لماذا:** كل انتقال له input خاص وقواعد خاصة و audit خاص. الـ endpoint باسم النية يجعل هذا صريحاً، ويجعل كل انتقال قابلاً للاختبار وحده حسب الـ acceptance criteria. والتحقق من الحالة **تحت الـ lock** يغلق نافذة TOCTOU.

**البديل 1: state machine package أو جدول transitions مركزي.**
- الميزة: كل الانتقالات مرئية في مكان واحد.
- العيب: dependency إضافية، ولن تُغني عن الـ lock والـ transaction.
- مع 5 انتقالات فقط، الـ explicit actions أبسط.
- **الـ tradeoff الصريح:** لا يوجد في الكود حالياً "خريطة انتقالات" واحدة. `RequestStatus` يعرف فقط `isFinal()`، والقواعد موزّعة على الـ actions. عند إضافة forward/approve يوجد خطر انحراف القواعد، والحماية هي الاختبارات لكل انتقال.

**البديل 2: 403 بدل 404 للـ staff على المسودة.**
- اخترنا 404 لأن 403 يكشف أن الطلب موجود.
- الثمن: رسالة أقل وضوحاً في حالة سوء استخدام نادرة.

**البديل 3: Policy (Laravel Gate) للتحقق من الحالة.**
- الـ Policy تعمل قبل الـ action وخارج الـ transaction، فتعيد فتح نافذة TOCTOU. لذلك الـ Policy غير مستخدمة لقواعد الحالة، والعقد (§5) ينصّ على ذلك صراحة.

## 5. الملفات المسؤولة

- **الأدوار والحالات:** `Role` و `RequestStatus` و `AuditEvent`.
- **صلاحية الـ route:** `routes/api.php` و `EnsureRole` و `bootstrap/app.php` (ترتيب الـ middleware).
- **الرؤية:** `PurchaseRequest` (`scopeVisibleTo` و `resolveRouteBinding`).
- **الـ actions:** `CreateDraft` و `ReplaceDraft` و `SubmitRequest` و `CreateQuotation` و `UpdateQuotation` و `DeleteQuotation`.
- **الأخطاء والتسجيل:** `RequestStateConflict` و `AuditEntry`.
- **الـ `allowed_actions`:** تُحسب في `EmployeeRequestDetail` و `StaffRequestDetail`.

## 6. ما تثبته الاختبارات، وما لم يُثبت

**يثبت:**
- `test_second_submission_is_a_409_and_creates_no_second_transition_or_audit_entry`
- `test_staff_get_403_on_employee_write_routes_before_any_lookup`
- `test_staff_cannot_see_drafts`
- `test_not_found_is_identical_for_hidden_and_nonexistent_requests`
- `test_submitted_or_later_requests_cannot_be_edited`
- `test_quotations_are_locked_once_the_request_leaves_submitted` (لكل status)
- `test_employees_and_managers_cannot_mutate_quotations`
- `test_database_refuses_approved_and_rejected_for_the_same_request`

**لم يُثبت:**
- **لا يوجد اختبار يوصل طلباً إلى PENDING_APPROVAL أو APPROVED عبر الـ API.** هذه الحالات في الاختبارات يصنعها الـ helper `requestIn()` مباشرة في قاعدة البيانات، لأن forward/approve غير منفّذين.
- اختبار الـ submit المكرّر **متتابع وليس متزامناً حقيقياً**. التزامن الحقيقي موضوع الدرس 6.

## 7. أسئلة لك

1. لماذا يجب أن يكون فحص الحالة **بعد** `lockForUpdate` داخل الـ transaction، وليس في Policy أو middleware؟ صف سيناريو بطلبين متزامنين.
2. مستخدم Procurement يرسل `POST /api/requests/{id}/quotations` لطلب ما زال DRAFT. ما الرد، ولماذا ليس 409؟
3. الـ Manager يحصل اليوم على `allowed_actions: []` حتى لو كان الطلب PENDING_APPROVAL. هل هذا bug؟ وماذا يحدث لو اعتبرت الواجهة `allowed_actions` حدَّ الأمان؟

<details>
<summary>إجابة مرجعية (افتحها بعد أن تجيب)</summary>

1. الطلبان A و B يصلان معاً. لو كان الفحص في Policy، يقرأ كلاهما DRAFT، ثم يكتب كلاهما SUBMITTED ويُدرج audit. مع `lockForUpdate` داخل الـ transaction: A يأخذ الـ lock ويقرأ DRAFT ويكتب ويعمل commit. B ينتظر عند الـ lock، ثم يقرأ **القيمة الملتزَمة الأحدث** (SUBMITTED) فيحصل على 409. الفحص والكتابة صارا عملية واحدة لا يمكن أن يتداخل معها أحد.
2. 404 `NOT_FOUND`. الـ binding يبحث داخل `scopeVisibleTo`، والـ staff لا يرون أي DRAFT، فالطلب "غير موجود" بالنسبة لهم. ترتيب الأخطاء يضع 404 قبل 409، ولا يصل التنفيذ أصلاً إلى الـ action. الـ 409 كان سيكشف أن المسودة موجودة.
3. ليس bug: approve/reject غير منفّذين، فلا توجد action صالحة تُعرض. لو اعتبرت الواجهة `allowed_actions` حدّ الأمان، فأي شخص يستطيع تجاوزها بـ curl. الحدّ الحقيقي هو الـ role middleware والـ lock + فحص الحالة في الـ backend، و `allowed_actions` مجرد تحسين لتجربة المستخدم.

</details>
