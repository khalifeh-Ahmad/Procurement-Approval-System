# الدرس 11: قرار المدير (Approve / Reject)

كيف ينتقل الطلب من PENDING_APPROVAL إلى APPROVED أو REJECTED: قرار واحد نهائي، سبب إجباري للرفض، تعليق اختياري للموافقة، ولماذا يجب أن يخسر المدير الثاني بـ 409 نظيفة لا بـ 500.

> هذا الدرس يشرح الكود على الفرع `feature/slice-4-manager-decisions` (غير مدموج بعد في `main`)، والعقد `docs/api-contract.md` v1.4. الـ approve و الـ reject اللذان كانا 📐 في الدروس 0–9 صارا ✅ على هذا الفرع.

## 1. المشكلة الحقيقية

طلب "Laptops for new hires" في PENDING_APPROVAL. مديران، M1 و M2، فتحا الصفحة في نفس الدقيقة. M1 يضغط "موافقة" بتعليق "OK for Q4". بعد ثانية يضغط M2 "رفض" بسبب "Over budget".

المطلوب:
- **قرار واحد فقط** يُسجَّل. الطلب لا يكون APPROVED ثم REJECTED، ولا يحمل حدثين في التاريخ.
- M2 يسمع "قرّر غيرك، أعد التحميل" (409)، لا خطأ خادم (500)، ولا نجاحاً كاذباً.
- الرفض بلا سبب ممنوع: الموظف يجب أن يعرف لماذا رُفض طلبه.
- الموظف يرى النتيجة والملاحظة ووقت القرار، لكن **لا يرى** اسم المدير ولا المورّد ولا المبلغ ولا سبب التوصية.
- أي فشل في المنتصف لا يترك طلباً APPROVED بلا حدث APPROVED في الـ audit.

## 2. حلول بسيطة تبدو معقولة لكنها تفشل

### فحص الحالة على الـ model المحمَّل من الـ route binding

```php
if ($purchaseRequest->status !== PendingApproval) { throw …; }
$purchaseRequest->update(['status' => 'APPROVED']);
```

- **الفشل:** M1 و M2 حمّلا الطلب وهو PENDING_APPROVAL. كلاهما يمرّ. الأول يكتب APPROVED، والثاني يكتب REJECTED فوقه. النتيجة: طلب REJECTED مع حدثين، أو 500 من الـ UNIQUE على `step`.

### الاعتماد على الـ UNIQUE في القاعدة وحده

- **الفشل:** الـ UNIQUE يمنع الحدث الثاني فعلاً، لكن المستخدم يرى **500** بدل 409 `ALREADY_DECIDED`. والـ UNIQUE لا يعرف شيئاً عن عمود `status`: لو كُتبت الحالة قبل الـ audit بلا transaction، يبقى الطلب REJECTED رغم أن الحدث رُفض.

### حفظ `decision_note` و `decided_by` على جدول الطلب

- **الفشل:** مصدران لنفس الحقيقة (الطلب والـ audit)، نفس مشكلة `forwarded_by` في الدرس 9.

### التحقق من السبب في الواجهة فقط

- **الفشل:** `curl` يرسل `{"reason": "   "}` فيُرفض الطلب بلا سبب.

## 3. التصميم المختار: خطوة بخطوة

### 3.1 الـ API ✅

دور MANAGER فقط (غيره 403 `FORBIDDEN_ROLE` قبل النظر في الطلب أو المدخلات):

```text
POST /api/requests/{id}/approve   { "comment": "OK for Q4" }        // comment اختياري
POST /api/requests/{id}/reject    { "reason": "Over budget" }       // reason إجباري
```

- `ApproveDecisionRequest`: `comment` اختياري، null أو نص حتى 2000 حرف. الفارغ أو المسافات فقط يصبح null (العقد §8.4) عبر `TrimStrings` و `ConvertEmptyStringsToNull`.
- `RejectDecisionRequest`: `reason` إجباري حتى 2000 حرف، يُقصّ (trim)؛ الفارغ أو المسافات فقط = 422.
- الطلب DRAFT أو غير الموجود أو الـ id غير الرقمي = 404 قبل الـ validation.
- ⚠️ العقد يكتب `{ comment: string|null }` بدون أن يقول هل المفتاح إجباري. اخترنا: اختياري.
- الحد 2000 من العقد §8.9 ("reasons 2000")، في `config/procurement.php` تحت `decision_note`.

### 3.2 داخل الـ transaction ✅

`DecideRequest::handle($request, $actor, $outcome, $note)` داخل `DB::transaction`:

1. `SELECT … FOR UPDATE` على صف الطلب، **قراءة جديدة**، لا الـ model القديم من الـ route binding.
2. الحالة APPROVED أو REJECTED ← 409 `ALREADY_DECIDED` (`details.current_status` = النتيجة).
3. الحالة SUBMITTED ← 409 `NOT_PENDING_APPROVAL`.
4. تغيير `status` فقط. الاختيار وسبب التوصية والعروض و `quotation_revision` تبقى كما أُرسِلت.
5. إدخال حدث APPROVED أو REJECTED واحد: `from_status` = PENDING_APPROVAL، الـ actor = المدير، `note` = التعليق أو السبب.
6. commit. أي exception ← rollback كامل.

action واحد للقرارين لأن الفرق بينهما النتيجة والملاحظة فقط. الـ controller له method لكل endpoint لأن الـ validation مختلف.

**لماذا 422 قبل 409؟** العقد §2: المدخلات المعطوبة تفوز على الحالة. رفض بسبب فارغ على طلب APPROVED يعيد 422، لأن الـ form request يعمل قبل الـ action.

### 3.3 `ALREADY_DECIDED` مقابل `NOT_PENDING_APPROVAL` مقابل `REQUEST_FINAL` ✅

| الحالة وقت الـ lock | approve / reject | أي عملية أخرى (عروض، forward) |
|---|---|---|
| SUBMITTED | 409 `NOT_PENDING_APPROVAL` | مسموحة |
| PENDING_APPROVAL | ✅ | `QUOTATIONS_LOCKED` / `ALREADY_FORWARDED` |
| APPROVED / REJECTED | 409 `ALREADY_DECIDED` | 409 `REQUEST_FINAL` |

`ALREADY_DECIDED` يغطي ثلاث حالات: القرار المكرّر (double-click)، القرار المعاكس، والمدير الثاني الذي خسر السباق. نفس الرسالة من العقد للثلاثة.

### 3.4 أين تُقرأ `decision`؟ ✅

- من حدث APPROVED/REJECTED في `audit_entries`، المصدر الوحيد (كما `forwarding.forwarded_by` في الدرس 9).
- الـ staff: `{ outcome, note, decided_by, decided_at }`.
- الموظف: `{ outcome, note, decided_at }`، بلا `decided_by`. والتاريخ عنده `actor_role` فقط، بلا اسم.
- ⚠️ **الملاحظة مرئية للموظف، وهذا مقصود.** تعليق الموافقة **وسبب الرفض كلاهما** يظهران لصاحب الطلب حرفياً في `decision.note` وفي `history[].note`. العقد §3.1 يعرض ذلك صراحة، و §8.13 يثبّته كقرار: الموظف يجب أن يعرف لماذا قُبل طلبه أو رُفض. لا يوجد "تعليق داخلي" للمدير.
- لا يوجد فلتر نصي في الخادم، عن قصد: الفلتر لا يستطيع التعرّف على "بيانات staff-only" في نص حر بشكل موثوق، وقد يرفض أسباباً مشروعة. الحماية الوحيدة هي تنبيه في الواجهة (§3.7).

### 3.5 `allowed_actions` ✅

- `["approve", "reject"]` للمدير على طلب PENDING_APPROVAL فقط.
- Procurement يرى `[]` على PENDING_APPROVAL. الجميع يرى `[]` بعد القرار.
- تلميح للواجهة فقط؛ الخادم يفرض كل شيء بنفسه.

### 3.6 الـ backstops في القاعدة ✅

| الـ constraint | يمنع |
|---|---|
| `UNIQUE(purchase_request_id, step)` (موجود منذ Slice 1) | قراران لنفس الطلب، في أي ترتيب (APPROVED و REJECTED يشتركان في step 3) |
| CHECK `audit_entries_decision_shape` (جديد) | حدث قرار ليس من PENDING_APPROVAL؛ `to_status` لا يطابق الحدث؛ `actor_role` ليس MANAGER؛ REJECTED بلا سبب أو بسبب فارغ |

فخ الـ NULL نفسه من الدرس 9: `from_status` قابل للـ NULL (حدث CREATED)، فالفحص مكتوب `from_status IS NOT NULL AND from_status = 'PENDING_APPROVAL'`. والـ REGEXP على `note` خلف `note IS NOT NULL AND`.

**لماذا migration جديد (`2026_09_29_200000_…`)؟** نفس السبب في الدرس 9: الـ migrations القديمة نُفّذت على قاعدتي dev و test.

⚠️ هذا الـ CHECK **إضافة على العقد**. العقد v1.3 ذكر الـ UNIQUE فقط كـ backstop للقرار. وُثّق في v1.4.

### 3.7 متطلبات الواجهة القادمة 📐

لا توجد واجهة بعد. هذه متطلبات ملزمة لها، من العقد §5.1:

1. في نموذجي الموافقة والرفض، تنبيه واضح بجانب الحقل **قبل الإرسال**: "سيرى مقدّم الطلب هذا النص. لا تكتب اسم مورّد ولا مبلغاً ولا سبب التوصية."
2. لا تُعرض الملاحظة في أي مكان كأنها "ملاحظة داخلية" أو خاصة بالـ staff (لا تسمية "private note"، ولا أيقونة قفل).
3. عند الموظف تُعرض الملاحظة كنص عادي كما وصلت (escaped، لا HTML ولا Markdown)، بلا إخفاء أو قصّ.
4. الواجهة لا تَعِد بحماية البيانات: الحقل نص حر، والتنبيه هو الضمان الوحيد.

## 4. لماذا هذا الخيار، والبدائل

| البديل | لماذا لا |
|---|---|
| `UPDATE … SET status='APPROVED' WHERE id=? AND status='PENDING_APPROVAL'` ثم فحص عدد الصفوف | ذرّي فعلاً، لكنه لا يميّز بين `ALREADY_DECIDED` و `NOT_PENDING_APPROVAL` بدون قراءة ثانية، ويختلف عن نمط كل الـ actions الأخرى |
| action منفصل لكل قرار (`ApproveRequest` و `RejectRequest`) | نسختان من نفس الـ transaction. الفرق بارامتر واحد |
| عمود `decided_at` على الطلب | مصدر ثانٍ لنفس الحقيقة |
| trigger يمنع أي تغيير على طلب نهائي | يغلق فجوة حقيقية (انظر الـ tradeoff)، لكنه خارج الـ MVP ومنطق مخفي في القاعدة |
| **الـ tradeoff المقبول** | الـ CHECK لا يقرأ جدول `purchase_requests`. `UPDATE` مباشر يعيد طلباً APPROVED إلى PENDING_APPROVAL يُقبل، وطلب APPROVED بلا حدث APPROVED يُقبل. الاتساق بين الجدولين يعتمد على الـ transaction والـ lock في الـ action |

## 5. الملفات المسؤولة

- `app/Actions/DecideRequest.php`
- `app/Http/Controllers/DecisionController.php`
- `app/Http/Requests/ApproveDecisionRequest.php`، `app/Http/Requests/RejectDecisionRequest.php`
- `app/Exceptions/RequestStateConflict.php` (`notDecidable`)
- `app/Http/Resources/Staff/StaffRequestDetail.php` (`allowedActions`)
- `database/migrations/2026_09_29_200000_enforce_decision_shape_on_audit_entries_table.php`
- `routes/api.php`، `config/procurement.php`
- `tests/Feature/Decisions/DecisionTest.php`، `DecisionBackstopTest.php`، `DecisionLockTest.php`

## 6. ما تثبته الاختبارات، وما لم يُثبت

**مُثبت ✅**
- النجاح للقرارين: الحالة، حدث واحد بالشكل الصحيح، `decision` في الرد، الاختيار والسبب لم يتغيّرا (`DecisionTest`).
- التعليق: غائب، null، فارغ، مسافات ← null؛ يُقصّ؛ 2000 مقبول، 2001 ونوع خاطئ ← 422.
- السبب: غائب، null، فارغ، مسافات، 2001، نوع خاطئ ← 422 **ولا شيء يُخزَّن**.
- الأدوار: الموظف (حتى صاحب الطلب) و Procurement ← 403، الضيف ← 401، المسودة وغير الموجود والـ id المعطوب ← 404 قبل الـ validation.
- SUBMITTED ← `NOT_PENDING_APPROVAL`. القرار المكرّر والمعاكس، في الترتيبات الأربعة ← `ALREADY_DECIDED` بلا أي تغيير في الطلب أو التاريخ.
- الـ rollback: فشل كتابة الـ audit، رفض الـ CHECK لسبب محذوف، ورفض الـ UNIQUE لقرار ثانٍ تسلّل من فحص الحالة ← الطلب يبقى PENDING_APPROVAL.
- ترتيب الـ lock: query log يثبت `FOR UPDATE` قبل الـ update، والـ update قبل الـ audit.
- **اتصالان حقيقيان** (`DecisionLockTest`): اتصال ثانٍ يمسك الـ lock فيفشل القرار بـ 1205 ولا يخزّن شيئاً، ثم ينجح. قرار التزم به اتصال آخر ← `ALREADY_DECIDED`.
- الـ backstops مباشرة على MySQL (`DecisionBackstopTest`): قرار ثانٍ ← 1062؛ كل شكل ممنوع ← 3819؛ الأحداث الأخرى لا تتأثر.
- سرّية الموظف بعد القرار: المفاتيح بالضبط، لا مورّد ولا مبلغ ولا توصية ولا اسم المدير.
- **mutation check**: إزالة `lockForUpdate` أفشلت اختبارين؛ إلغاء الـ CHECK أفشل 5 اختبارات.

**غير مُثبت ⚠️**
- قراران **متوازيان فعلاً** (PHPUnit single-threaded، كما في الدرس 9).
- اختبار "قرار التزم به اتصال آخر" **ينجح حتى بدون الـ lock**: القراءة الجديدة داخل الـ transaction كافية حين يكون الآخر قد التزم قبلها. الـ lock يُثبته اختبار الانتظار (1205) وترتيب الـ query log، لا هذا الاختبار.
- الاتساق بين `purchase_requests.status` وحدث القرار عبر SQL مباشر (الـ tradeoff).
- محتوى الملاحظة: لا شيء يمنع كتابة بيانات staff-only فيها. هذا قرار وليس سهواً (§3.4)؛ الحماية في تنبيه الواجهة (§3.7)، ولا يوجد اختبار لها لأن الواجهة غير موجودة بعد.

## 7. أسئلة لك

1. M1 و M2 ضغطا معاً. اشرح خطوة بخطوة ماذا يحدث لكلٍّ منهما، ولماذا يرى M2 409 لا 500.
2. رفض بسبب `"   "` على طلب APPROVED. ما الرد، ولماذا؟
3. لماذا الـ CHECK مكتوب `from_status IS NOT NULL AND from_status = 'PENDING_APPROVAL'` بدل `from_status = 'PENDING_APPROVAL'` فقط؟
4. لماذا نجح اختبار "قرار التزم به اتصال آخر" حتى بعد إزالة الـ lock؟ وما الاختبار الذي فشل فعلاً؟
5. الموظف يرى `decision.note`. ما الخطر، وأين يجب أن يُعالَج؟

<details>
<summary>إجابة مرجعية</summary>

1. كلاهما يدخل `DecideRequest`. أحدهما (M1) يأخذ `FOR UPDATE` أولاً؛ M2 ينتظر عند نفس السطر. M1 يرى PENDING_APPROVAL، يكتب APPROVED والحدث، ويعمل commit فيتحرر الـ lock. M2 يحصل على الـ lock ويقرأ الصف **من جديد**: APPROVED. فحص الحالة يرمي `ALREADY_DECIDED` (409) قبل أي كتابة، فلا يصل إلى الـ UNIQUE أصلاً. الـ 500 لا يظهر إلا لو غاب الـ lock وتسلّل الثاني إلى الإدخال.
2. 422 `VALIDATION_FAILED` على `reason`. العقد §2 يضع المدخلات المعطوبة قبل تعارض الحالة، والـ form request يعمل قبل الـ action.
3. لأن `from_status` قابل للـ NULL. لحدث APPROVED بـ `from_status` NULL، `NULL = 'PENDING_APPROVAL'` يعطي NULL، فيصبح الفرع كله NULL أو UNKNOWN، و MySQL يقبل UNKNOWN. `IS NOT NULL` يعطي FALSE، و FALSE AND NULL = FALSE، فيُرفض الصف.
4. لأن الاتصال الآخر التزم **قبل** أن يبدأ القرار، فأي قراءة داخل الـ transaction (مع أو بدون lock) ترى APPROVED. ما يحتاج الـ lock هو الحالة التي يكون فيها الآخر **في منتصف** الـ transaction: اختبار الانتظار (1205) فشل بدون الـ lock لأن القرار لم ينتظر، واختبار الـ query log فشل لأنه لم يجد `for update`.
5. الخطر أن يكتب المدير "Supplier B أغلى بـ 500 EUR" فيرى الموظف معلومات staff-only. القاعدة لا تستطيع فهم النص. لذلك لا فلتر في الخادم. المعالجة في الواجهة: تنبيه بجانب الحقل قبل الإرسال، وعدم تقديم الملاحظة كأنها داخلية (§3.7). العقد يثبّت ذلك كقرار في §5.1 و §8.13.

</details>
