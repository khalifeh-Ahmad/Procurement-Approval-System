# الدرس 9: الـ Forward إلى المدير

كيف ينتقل الطلب من SUBMITTED إلى PENDING_APPROVAL: اختيار عرض واحد، سبب التوصية، الـ snapshot في الـ audit، ولماذا نحتاج الـ lock **و** الـ revision **و** constraints في القاعدة معاً.

> هذا الدرس يشرح الكود على الفرع `feature/slice-3-forwarding` (غير مدموج بعد في `main`)، والعقد `docs/api-contract.md` v1.3. الـ forward الذي كان 📐 في الدروس 1 و 3 و 6 صار ✅ على هذا الفرع.

## 1. المشكلة الحقيقية

موظف المشتريات عنده طلب SUBMITTED عليه ثلاثة عروض. يختار عرض "Supplier B" بـ 1,200.00 EUR ويكتب "أرخص عرض بتسليم خلال أسبوع"، ثم يرسله للمدير.

المطلوب:
- المدير يرى **أي عرض** اختير، و**لماذا**، و**من** أرسله و**متى**.
- لا يتغيّر ما رآه المدير بعد الإرسال: لا تعديل ولا حذف على العروض.
- إذا أضاف زميل عرضاً رابعاً **بينما** الأول يكتب التوصية، يجب ألا يُرسَل الطلب على صورة قديمة.
- الموظف صاحب الطلب يرى فقط أن طلبه صار PENDING_APPROVAL، ولا يرى المورّد ولا المبلغ ولا السبب.
- أي فشل في المنتصف (مثلاً فشل كتابة الـ audit) لا يترك طلباً "نصف مُرسَل".

## 2. حلول بسيطة تبدو معقولة لكنها تفشل

### `is_selected` على جدول quotations

- **الفشل:** لا شيء يمنع عرضين `is_selected = true` لنفس الطلب. ولا شيء يربط الاختيار بالحالة: طلب SUBMITTED قد يحمل عرضاً مختاراً.

### `selected_quotation_id` بـ FK عادي على `quotations(id)`

- **الفشل:** FK عادي يقبل أي عرض موجود، **حتى لو كان لطلب آخر**. `UPDATE purchase_requests SET selected_quotation_id = <عرض طلب آخر>` ينجح.

### التحقق في PHP فقط (`if ($request->status === SUBMITTED)`) بدون lock

- **الفشل:** طلبان forward متزامنان يقرآن SUBMITTED معاً، كلاهما يمرّ، وينتج حدثا FORWARDED (أو 500 من الـ UNIQUE على `step` بدل 409).

### lock بدون revision

- **الفشل:** المستخدم فتح الصفحة وفيها عرضان. زميل أضاف ثالثاً أرخص. المستخدم يضغط "إرسال" بعد دقيقة: الـ lock يرى الحالة الحالية ويكتب بنجاح، لكن المستخدم **لم يرَ العرض الثالث أبداً**.

### حفظ `forwarded_by` و `forwarded_at` على الطلب

- **الفشل:** مصدران لنفس الحقيقة (الطلب والـ audit). أي خطأ يجعلهما مختلفين، ولا يُعرف أيهما الصحيح.

### قراءة المورّد والمبلغ من الـ quotation الحالي عند العرض

- **الفشل:** إعادة تسمية المورّد لاحقاً تغيّر "ما أُرسِل" في التاريخ. الـ audit يجب أن يكون صورة لحظة الإرسال.

## 3. التصميم المختار: خطوة بخطوة

### 3.1 الـ API ✅

`POST /api/requests/{id}/forward`، دور PROCUREMENT فقط:

```json
{ "selected_quotation_id": 12, "recommendation_reason": "…", "expected_quotation_revision": 3 }
```

- `ForwardToManagerRequest`: الحقول الثلاثة إجبارية؛ الـ id و الـ revision أعداد صحيحة؛ السبب نص حتى 2000 حرف (`config/procurement.php`) ويُقصّ (trim)، والسبب الفارغ أو المسافات فقط = 422.
- الطلب غير المرئي أو DRAFT = 404 قبل الـ validation (نفس قاعدة الـ scoped lookup في الدرس 7).
- النجاح يعيد الـ `StaffRequestDetail` الكامل.

### 3.2 ترتيب الفحوص داخل الـ transaction ✅

`ForwardRequest::handle` داخل `DB::transaction`:

1. `SELECT … FOR UPDATE` على صف الطلب. أي forward أو تعديل عرض آخر ينتظر هنا.
2. الحالة ليست SUBMITTED ← 409 `ALREADY_FORWARDED` (أو `REQUEST_FINAL` للطلب النهائي).
3. `quotation_revision` ≠ `expected_quotation_revision` ← 409 `QUOTATIONS_CHANGED`.
4. قراءة العروض `FOR UPDATE` (قراءة locking ترى آخر ما التُزم به).
5. لا عروض ← 422 `NO_QUOTATIONS`.
6. العرض المختار ليس من عروض هذا الطلب ← 422 `VALIDATION_FAILED` على `selected_quotation_id`.
7. كتابة الاختيار والسبب والحالة في `save()` واحد.
8. إدخال audit `FORWARDED` واحد مع الـ snapshot.
9. commit. أي exception في أي خطوة ← rollback كامل.

**لماذا الـ revision قبل قواعد العروض؟** لأن المستخدم الذي يرى صورة قديمة يجب أن يسمع "تغيّرت العروض، أعد التحميل"، لا "العرض غير موجود". الاختبار `test_the_revision_conflict_wins_over_quotation_rules` يثبت ذلك.

### 3.3 الـ snapshot في `audit_entries.restricted_details` ✅

- عمود JSON جديد، يُملأ **فقط** لحدث FORWARDED:
  `selected_quotation_id`، `supplier_name`، `total_amount`، `currency`، `recommendation_reason`، `quotation_revision`.
- من ومتى = أعمدة الـ audit نفسها (`actor_id`، `occurred_at`). لا نكررها.
- `forwarding.forwarded_by/forwarded_at` في رد الـ staff تُقرأ من حدث FORWARDED، المصدر الوحيد.
- كل عنصر في `history` عند الـ staff يحمل `forwarding_snapshot` (أو null).

### 3.4 ثلاث طبقات في القاعدة (backstops) ✅

| الـ constraint | يمنع |
|---|---|
| Composite FK `(selected_quotation_id, id)` ← `quotations(id, purchase_request_id)` مع `UNIQUE(id, purchase_request_id)` | اختيار عرض طلب آخر (1452)؛ وحذف أو نقل العرض المختار (RESTRICT، 1451) |
| CHECK `purchase_requests_forwarding_state` (اتجاهان) | DRAFT/SUBMITTED مع اختيار أو سبب؛ PENDING_APPROVAL/APPROVED/REJECTED بلا اختيار أو بلا سبب أو بسبب فارغ |
| CHECK `audit_entries_restricted_details_forwarded_only` | FORWARDED بلا snapshot؛ snapshot على حدث آخر |

**فخ الـ NULL في CHECK:** MySQL يرفض الصف فقط إذا كان الـ CHECK **FALSE**. إذا كان UNKNOWN (NULL) يُقبل. مثلاً `recommendation_reason REGEXP '[^[:space:]]'` يعطي NULL لسبب NULL، فيمرّ! الحل: كل فرع مكتوب بحيث لا يعطي NULL أبداً:
- `status` NOT NULL، فـ `status IN (...)` دائماً TRUE/FALSE.
- `IS NULL` / `IS NOT NULL` لا تعطي NULL أبداً.
- الـ REGEXP خلف `recommendation_reason IS NOT NULL AND`، و FALSE AND NULL = FALSE.

**لماذا migration جديد (`…100200`) بدل تعديل `…100000`؟** لأن القديم نُفّذ فعلاً على قاعدتي dev و test. تعديل migration منفّذ لا يُعاد تشغيله، فتختلف القواعد بصمت.

### 3.5 العروض مقفلة بعد الإرسال ✅

- الـ actions الموجودة للعروض (الدرس 5) ترفض أي تعديل إذا لم تكن الحالة SUBMITTED.
- `allowed_actions` لا يعرض `add_quotation` ولا `forward` بعد الإرسال.
- `forward` يُعرض فقط لطلب SUBMITTED **عنده عرض واحد على الأقل**. إن أُرسل رغم ذلك: 422 `NO_QUOTATIONS`.

### 3.6 سرّية الموظف ✅

- الموظف يرى حدث الحالة فقط (SUBMITTED ← PENDING_APPROVAL)، بلا `restricted_details`.
- قراءات الموظف تختار أعمدة محددة فقط: `PurchaseRequest::EMPLOYEE_COLUMNS` و `AuditEntry::EMPLOYEE_COLUMNS`. مع `Model::shouldBeStrict()` (مفعّل خارج production)، أي وصول لعمود غير مُحمَّل يرمي exception بدل أن يعيد null بصمت.
- `$hidden` على `selected_quotation_id` و `recommendation_reason` (الطلب) و `restricted_details` (الـ audit) كطبقة ثانية.
- يعني ذلك: حتى لو أخطأ resource لاحقاً، السرّ **لم يُقرأ من القاعدة أصلاً**.

## 4. لماذا هذا الخيار، والبدائل

| البديل | لماذا لا |
|---|---|
| جدول `forwardings` منفصل | صف ثانٍ يجب إبقاؤه متسقاً مع الحالة، وسؤال "أيهما الحقيقة؟". العمودان على الطلب + الـ snapshot في الـ audit يكفيان للـ MVP |
| نسخ المورّد والمبلغ إلى أعمدة على الطلب | الـ snapshot يخصّ حدثاً تاريخياً، مكانه الـ audit |
| optimistic locking فقط (revision بلا row lock) | الفحص والكتابة ليسا ذريين بدون lock |
| CHECK أحادي الاتجاه (الأول) | يسمح بـ PENDING_APPROVAL بلا اختيار، أي طلب أُرسِل "بلا شيء" |
| **الـ tradeoff المقبول** | الـ CHECK يربط الأعمدة بالحالة، **لا** يفرض الانتقالات. `UPDATE` مباشر من PENDING_APPROVAL إلى SUBMITTED مع مسح العمودين يُقبل. منع ذلك يحتاج trigger، خارج الـ MVP |

## 5. الملفات المسؤولة

- `app/Actions/ForwardRequest.php`
- `app/Http/Controllers/ForwardController.php`
- `app/Http/Requests/ForwardToManagerRequest.php`
- `app/Exceptions/RequestStateConflict.php` (`notForwardable`، `quotationsChanged`)
- `app/Http/Resources/Staff/StaffRequestDetail.php`
- `app/Models/PurchaseRequest.php`، `app/Models/AuditEntry.php`
- `app/Http/Controllers/PurchaseRequestController.php` (أعمدة الموظف)
- `database/migrations/2026_09_29_100000_…`، `…100100_…`، `…100200_…`
- `routes/api.php`، `config/procurement.php`
- `tests/Feature/Forwarding/ForwardTest.php`، `ForwardBackstopTest.php`، `ForwardLockTest.php`
- `tests/Feature/Requests/EmployeeConfidentialityTest.php`

## 6. ما تثبته الاختبارات، وما لم يُثبت

**مُثبت ✅**
- النجاح: الحالة، الاختيار، السبب، audit FORWARDED واحد، الـ snapshot (`ForwardTest`).
- الـ snapshot تاريخي: إعادة تسمية المورّد لاحقاً لا تغيّره.
- كل رفض (403، 401، 404، 422 سبب فارغ، `NO_QUOTATIONS`، عرض طلب آخر، `QUOTATIONS_CHANGED`، `ALREADY_FORWARDED`، `REQUEST_FINAL`) **لا يخزّن شيئاً**.
- الـ rollback: فشل كتابة الـ audit، ورفض CHECK للـ snapshot الفارغ.
- ترتيب الـ lock: query log يثبت أن `FOR UPDATE` على الطلب قبل قراءة العروض وقبل أي كتابة.
- **اتصالان حقيقيان** (`ForwardLockTest`، بـ `DatabaseTruncation`): اتصال ثانٍ يمسك الـ lock، فيفشل الـ forward بـ 1205 (lock wait timeout) ولا يخزّن شيئاً، ثم ينجح بعد تحرير الـ lock. forward التزم به اتصال آخر يُرى تحت الـ lock ← `ALREADY_FORWARDED`. هذا يغلق جزئياً القرار المفتوح 3 في `README`.
- الـ backstops مباشرة على MySQL (`ForwardBackstopTest`): كل شكل ممنوع في الاتجاهين، الأسباب الفارغة (بما فيها tabs و newlines)، 1452 و 1451.
- **mutation check**: إزالة الـ row lock أفشلت اختبارات الـ lock؛ إرجاع الـ CHECK القديم أفشل 3 اختبارات backstop. أي أن الاختبارات تكشف فعلاً غياب ما تختبره.

**غير مُثبت ⚠️**
- forwardان **متوازيان فعلاً**: PHPUnit single-threaded، فلا يستطيع الماسك أن يعمل commit بينما الـ forward ينتظر. الجزء "الثاني يرى نتيجة الأول" مُثبت متتابعاً فقط.
- غياب الـ deadlocks.
- الانتقالات غير الشرعية عبر SQL مباشر (انظر الـ tradeoff).
- `update_quotation`/`delete_quotation` ما زالا يُعرضان على طلب بلا عروض (العقد §8.11، مفتوح).

## 7. أسئلة لك

1. لماذا لا يكفي FK عادي `selected_quotation_id → quotations(id)`؟ ولماذا نحتاج `UNIQUE(id, purchase_request_id)` رغم أن `id` فريد أصلاً؟
2. اكتب CHECK "ساذجاً" يقبل طلب PENDING_APPROVAL بسبب NULL، واشرح لماذا يقبله MySQL.
3. المستخدم أرسل revision قديماً **و** عرضاً من طلب آخر معاً. ما الرد، ولماذا هذا الترتيب؟
4. `ForwardLockTest` ينجح. ماذا يثبت بالضبط، وماذا لا يثبت؟
5. لماذا نختار أعمدة الموظف في الـ query بدل الاكتفاء بإخفائها في الـ resource؟

<details>
<summary>إجابة مرجعية</summary>

1. FK عادي يقبل أي عرض موجود، حتى عرض طلب آخر. الـ composite FK يشترط وجود الزوج `(id, purchase_request_id)` = (العرض، هذا الطلب). و MySQL يشترط أن يستند الـ FK إلى index على نفس الأعمدة بنفس الترتيب، و `id` وحده ليس هذا الـ index، فنضيف `UNIQUE(id, purchase_request_id)`.
2. مثلاً `CHECK (status NOT IN ('PENDING_APPROVAL','APPROVED','REJECTED') OR recommendation_reason REGEXP '[^[:space:]]')`. لسبب NULL: الفرع الأول FALSE، والـ REGEXP يعطي NULL، و FALSE OR NULL = NULL. MySQL يرفض فقط FALSE، فيمرّ الصف.
3. 409 `QUOTATIONS_CHANGED`. لأن الـ revision يُفحص قبل قواعد العروض: المستخدم يرى صورة قديمة، والرد المفيد هو "أعد التحميل"، لا خطأ عن عرض قد يكون سببه الصورة القديمة نفسها.
4. يثبت أن الـ forward ينتظر lock صف الطلب **قبل** أن يقرأ الحالة أو يكتب، وأن الـ forward الذي لم يحصل على الـ lock لا يخزّن شيئاً، وأن نتيجة جلسة أخرى ملتزَمة تُرى تحت الـ lock. لا يثبت تنافساً متوازياً حقيقياً (الماسك لا يعمل commit أثناء الانتظار) ولا غياب deadlocks.
5. لأن الإخفاء في الـ resource يعتمد على أن كل مطوّر يتذكر كل resource. اختيار الأعمدة يعني أن السرّ لم يُحمَّل في الذاكرة أصلاً، و `shouldBeStrict` يحوّل أي محاولة وصول إليه إلى exception في الاختبارات بدل تسريب صامت.

</details>
