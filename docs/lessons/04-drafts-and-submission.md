# الدرس 4: إنشاء المسودة وتعديلها وتقديمها

الملكية، والمسودة الناقصة، والتحقق عند الـ submit، والـ audit entry الذري، والـ submit المكرّر.

## 1. المشكلة الحقيقية

سارة تبدأ طلب اللابتوبات يوم الإثنين. تكتب العنوان فقط، ثم تُقاطَع. يوم الثلاثاء تضيف عنصرين، لكنها لا تعرف الكمية بعد. يوم الأربعاء تكمل كل شيء وتضغط Submit.

المتطلبات:
- **المسودة يجب أن تُحفظ ناقصة.** لو رفضنا الحفظ حتى تكتمل، ستحتفظ سارة بالطلب في ملف Notes، وهذا ما نحاول إلغاءه.
- **الطلب المقدَّم يجب أن يكون كاملاً.** Procurement لا يستطيع طلب عروض لعنصر بلا وصف.
- **فقط سارة** ترى مسودتها وتعدّلها وتقدّمها.
- **بعد التقديم لا تعديل.** وإلا تتغيّر الطلبات من تحت عروض الأسعار.
- **التقديم يحدث مرة واحدة**، ومعه سجلّ واحد.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

**Validation كاملة على كل حفظ:** `title` required، `items` min:1، `quantity` required.

- **الفشل 1:** سارة لا تستطيع حفظ المسودة يوم الإثنين. المسودة تفقد معناها.

**العكس: validation ضعيفة دائماً، والـ submit مجرد تغيير حالة:**

- **الفشل 2:** طلب بلا عنوان وبعنصر بلا كمية يصل إلى Procurement.

**تحقق الاكتمال في الواجهة فقط:**

- **الفشل 3:** طلب من curl يتجاوزه.

**Submit يكتب الحالة، ثم يكتب الـ audit في خطوة منفصلة:**

- **الفشل 4:** الحالة تُكتب، ثم يفشل insert الـ audit (انقطاع اتصال، أو constraint). الطلب SUBMITTED بلا أي سجلّ لمن قدّمه ومتى.

**رسالة خطأ واحدة في كل مرة:**

- **الفشل 5:** سارة تضغط Submit: "العنوان مطلوب". تصلحه، تضغط: "الكمية مطلوبة". تصلحها: "العملة مطلوبة". ثلاث دورات بدل واحدة.

## 3. التصميم المختار: خطوة بخطوة

### القاعدة الأساسية: قاعدتان مختلفتان في وقتين مختلفين

| | **الشكل (shape)** | **الاكتمال (completeness)** |
|---|---|---|
| متى | كل create و PUT | عند الـ submit فقط |
| أين | `SaveDraftRequest` | `SubmitRequest::completenessProblems` |
| مثال | `currency` إن وُجدت فهي من EUR/USD/GBP. `quantity` إن وُجدت فهي integer ≥ 1. العنوان ≤ 200 حرف | العنوان غير فارغ. عنصر واحد على الأقل. **كل** عنصر له وصف وكمية |
| الفشل | 422 `VALIDATION_FAILED` | 422 `SUBMISSION_INCOMPLETE` |

الشكل يمنع **القيم الخاطئة**. الاكتمال يمنع **القيم الناقصة**. المسودة يمكن أن تكون ناقصة، لكنها لا تكون خاطئة أبداً.

### T0: إنشاء المسودة (`POST /api/requests`)

1. `auth:sanctum` → 401. `role:EMPLOYEE` → 403 للـ staff.
2. `SaveDraftRequest`: الـ body اختياري بالكامل (`sometimes`). كل قيمة nullable.
3. `CreateDraft` في transaction واحدة:
   - `owner_id` = المستخدم الحالي (من الـ session، **لا** من الـ input).
   - `status` = DRAFT.
   - الحقول الموجودة في الـ input فقط.
   - العناصر.
   - `AuditEntry::record(CREATED, null → DRAFT, actor)`.
4. الرد: 201، و header `Location: /api/requests/{id}`، وشكل الموظف مع `allowed_actions: ['edit', 'submit']`.

لا lock هنا: الصف جديد ولا أحد غيرنا يعرفه.

### تعديل المسودة (`PUT /api/requests/{id}`)

**PUT = replace كامل، لا PATCH:**
- **كل** المفاتيح يجب أن تكون موجودة (`present`): `title` و `justification` و `currency` و `items`. القيم يمكن أن تكون null.
- `items` يستبدل القائمة بالكامل، ويمكن أن تكون فارغة.
- لماذا؟ الواجهة تعرض نموذج المسودة كاملاً وترسله كاملاً. لا غموض حول "هل المفتاح الغائب يعني امسح أم اترك؟".

**التسلسل:**
1. 401 → 403 → **404** (الـ binding يبحث في `owner_id = me`، فمسودة موظف آخر غير موجودة بالنسبة لك) → 422 شكل.
2. `ReplaceDraft`:
   - transaction + `lockForUpdate` على الطلب.
   - ليست DRAFT → 409 `REQUEST_NOT_DRAFT` ("Only draft requests can be edited."، أو "Request is final." ⚠️).
   - كتابة الحقول، و `updated_at` يُفرض يدوياً (حتى لو لم تتغيّر أي قيمة، الـ PUT الناجح يحرّك الوقت).
   - حذف كل العناصر القديمة، وإنشاء الجديدة.
3. **لا audit** (العقد §7). تعديلات المسودة ليست أحداث عمل.

**أثر جانبي يجب معرفته:** لأن العناصر تُحذف وتُنشأ من جديد، **ids العناصر تتغيّر مع كل PUT**. الواجهة يجب ألا تعتمد على ثبات `items[].id` في المسودة.

### T1: التقديم (`POST /api/requests/{id}/submit`)

1. 401 → 403 → 404 (الملكية). لا body.
2. `SubmitRequest` في transaction واحدة:

```
BEGIN
  SELECT … FROM purchase_requests WHERE id = ? FOR UPDATE
  status != DRAFT        → 409 REQUEST_NOT_DRAFT        (ROLLBACK)
  completenessProblems() → 422 SUBMISSION_INCOMPLETE    (ROLLBACK)
  UPDATE status = SUBMITTED
  INSERT audit_entries (SUBMITTED, DRAFT → SUBMITTED, actor, actor_role)
COMMIT
```

3. **تحقق الاكتمال يجمع كل المشاكل**:
   - `title` و `justification` غير فارغين (`blank()` يعامل المسافات فقط كفارغ).
   - `currency` موجودة **وما زالت** في القائمة المدعومة. (فُحصت عند الحفظ، لكن `config/procurement.php` قد يتغيّر بين الحفظ والتقديم.)
   - عنصر واحد على الأقل.
   - **كل** عنصر: وصف غير فارغ، وكمية ≥ 1. الأخطاء مرقّمة: `items.2.quantity` → "Item 3 needs a quantity of at least 1."
4. الرد: شكل الموظف، `status: SUBMITTED`، `allowed_actions: []`، و history فيها CREATED و SUBMITTED.

### الـ audit الذري

الحالة والـ audit في **نفس** الـ transaction. النتيجتان الوحيدتان الممكنتان:
- الاثنان كُتبا.
- لا شيء كُتب.

لا توجد حالة ثالثة "SUBMITTED بلا سجل". وهذا يعني أيضاً أن **المحاولات المرفوضة لا تُسجَّل** (AC5.3): 409 أو 422 يعمل rollback قبل أي insert.

### الـ submit المكرّر: ثلاث طبقات

| الطبقة | ماذا تفعل | متى تعمل |
|---|---|---|
| 1. الـ row lock + فحص الحالة | الطلب الثاني ينتظر، ثم يقرأ SUBMITTED ويحصل على 409 | دائماً، الحماية الأساسية |
| 2. `UNIQUE(purchase_request_id, step)` | لو تجاوز bug الطبقة 1، الـ insert الثاني للـ SUBMITTED يفشل، والـ transaction كلها ترجع | backstop فقط |
| 3. `allowed_actions: []` بعد التقديم | الواجهة تخفي الزر | تجربة مستخدم فقط، ليست حماية |

## 4. لماذا هذا الخيار، والبدائل

**لماذا فصل الشكل عن الاكتمال:** يعكس الواقع. المسودة عمل غير مكتمل، والتقديم التزام. والـ 422 بكل المشاكل دفعة واحدة يوفّر دورات على المستخدم.

**البديل 1: PATCH للمسودة بدل PUT.**
- الميزة: الواجهة ترسل الحقل الذي تغيّر فقط.
- العيب: غموض null مقابل الغياب، ودمج قائمة العناصر (أي عنصر حُذف؟ أيّها عُدِّل؟) يحتاج ids ثابتة ومنطق merge.
- **الـ tradeoff:** PUT يرسل payload أكبر، ويغيّر ids العناصر. مقبول لـ ≤ 50 عنصراً.

**البديل 2: تحقق الاكتمال في `FormRequest` خاص بالـ submit.**
- الـ FormRequest يعمل قبل الـ lock، ويقرأ بيانات قد تتغيّر (PUT متزامن من تبويب آخر يُفرغ العنوان). الفحص تحت الـ lock يرى البيانات التي ستُقدَّم فعلاً.

**البديل 3: idempotency key للـ submit.**
- غير ضروري: الـ submit idempotent بطبيعته بفضل الحالة. الثاني يعطي 409 واضحاً، والواجهة تعيد التحميل.

## 5. ⚠️ نقاط مفتوحة لاحظتها (لم تُغيَّر)

1. **POST /requests المكرّر ينشئ مسودتين.** لا lock ولا idempotency key على الإنشاء. ضغطتان على "New request" = مسودتان، ولا يوجد endpoint لحذف المسودة (خارج الـ MVP). ليس خطأ أمان، لكنه يترك مسودات فارغة. قرار منتج: هل هذا مقبول؟
2. **التعديلات المتزامنة للمسودة last-write-wins** (العقد §8.6). تبويبان يرسلان PUT: الـ lock يرتّبهما، والأخير يكتب فوق الأول دون تحذير. لا revision للمسودة.
3. **رمز الطلب النهائي** (`REQUEST_NOT_DRAFT` مع "Request is final." مقابل `REQUEST_FINAL`)، راجع README.

## 6. الملفات المسؤولة

- `SaveDraftRequest` (الشكل، `present` لـ PUT و `sometimes` لـ POST).
- `CreateDraft`، `ReplaceDraft`، `SubmitRequest`، `Concerns/WritesDraftContent`.
- `AuditEntry::record`.
- `RequestStateConflict::notDraft`، `CodedValidationException` (لـ `SUBMISSION_INCOMPLETE`).
- `PurchaseRequest::resolveRouteBinding` (الملكية).
- `EmployeeRequestDetail` (`allowed_actions`).
- `config/procurement.php` (العملات والحدود).

## 7. ما تثبته الاختبارات، وما لم يُثبت

**يثبت (`DraftTest` و `SubmitTest`):**
- `test_employee_creates_an_empty_draft_with_one_created_audit_entry`
- `test_a_draft_may_be_saved_empty_or_with_incomplete_items`
- `test_draft_input_shape_is_validated` (JPY، quantity 0، quantity "two")
- `test_put_requires_every_key_because_it_replaces_the_draft`
- `test_owner_replaces_draft_content_and_the_whole_item_list_without_an_audit_entry`
- `test_another_employee_cannot_view_edit_or_submit_a_draft_and_sees_404`
- `test_incomplete_draft_is_refused_with_every_problem_listed_and_nothing_changes`
- `test_every_existing_item_must_be_valid_not_just_one` (يشمل وصفاً من مسافات فقط)
- `test_second_submission_is_a_409_and_creates_no_second_transition_or_audit_entry` (ويتحقق أن `updated_at` لم يتحرك)
- `test_status_change_and_audit_entry_commit_or_roll_back_together`: يُدرج SUBMITTED مسبقاً فيفشل insert الـ audit بسبب الـ unique، ثم يتحقق أن الحالة رجعت DRAFT.
- `test_database_rejects_a_second_entry_for_the_same_event`

**لم يُثبت:**
- الـ submit المكرّر اختُبر **بالتتابع**: الطلب الأول يكتمل، ثم الثاني. لم يُختبر طلبان على اتصالين متوازيين يتنافسان فعلاً على الـ lock (الدرس 6).
- لا اختبار لـ PUT و submit متزامنين.
- لا اختبار لتغيير قائمة العملات في الـ config بين الحفظ والتقديم (الكود يغطيها، الاختبار لا).

## 8. أسئلة لك

1. لماذا تُفحص العملة مرتين: في `SaveDraftRequest` وفي `SubmitRequest`؟
2. اختبار الـ rollback يُدرج audit SUBMITTED **قبل** استدعاء الـ submit. ماذا يحاكي هذا، ولماذا هو أفضل من mock لـ `AuditEntry`؟
3. موظف يرسل PUT لمسودة زميله. ماذا يحصل، ولماذا ليس 403؟

<details>
<summary>إجابة مرجعية</summary>

1. الأولى تمنع حفظ قيمة **خاطئة** (JPY). الثانية تمنع تقديم مسودة **ناقصة** (بلا عملة)، وتلتقط أيضاً عملة كانت صالحة عند الحفظ وحُذفت من الـ config لاحقاً.
2. يحاكي فشل insert الـ audit **بعد** أن كُتبت الحالة داخل الـ transaction. الـ unique الحقيقي في MySQL يرفض، فنختبر السلوك الحقيقي للـ transaction والـ constraint معاً. الـ mock كان سيختبر أن الكود يستدعي شيئاً، لا أن MySQL يعمل rollback فعلاً.
3. 404 `NOT_FOUND`. الـ binding للموظف يبحث في `owner_id = me`، فالمسودة غير موجودة بالنسبة له. 403 يعني "دورك لا يستطيع هذا أبداً"، لكن دوره (EMPLOYEE) يستطيع PUT، فقط ليس على هذا الطلب. و 403 كان سيكشف أن الطلب موجود.

</details>
