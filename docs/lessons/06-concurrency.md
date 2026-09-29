# الدرس 6: Concurrency

ماذا يحلّ كلٌّ من: row locks، و transactions، و unique constraints، و revision checks.
وما الذي اختُبر بتزامن حقيقي، مقابل ما فُحص عبر SQL assertions أو simulations فقط.
الـ forward وقرارات المدير ما زالت 📐، فتُعرض هنا كتصميم مستقبلي.

## 1. المشكلة الحقيقية

أربعة سيناريوهات حقيقية:

1. **ضغطتان:** سارة تضغط Submit مرتين بسرعة، أو الشبكة تعيد إرسال الطلب.
2. **زميلان:** مستخدما Procurement يعملان على نفس الطلب. أحدهما يحذف عرضاً بينما الآخر يعدّله.
3. **صورة قديمة (📐):** Procurement يرى عرضين الساعة 10:00، زميله يضيف ثالثاً الساعة 10:05، والأول يضغط Forward الساعة 10:10.
4. **مديران (📐):** مديران يفتحان نفس الطلب PENDING_APPROVAL. أحدهما يوافق والآخر يرفض في نفس الثانية.

كل واحد منها مشكلة مختلفة، ويحتاج أداة مختلفة.

## 2. حل بسيط يبدو معقولاً لكنه يفشل

**"نلفّ كل شيء في `DB::transaction` وننتهي".**

```php
DB::transaction(function () use ($request) {
    $request = PurchaseRequest::find($id);       // plain read
    if ($request->status !== 'DRAFT') abort(409);
    $request->update(['status' => 'SUBMITTED']);
    AuditEntry::create([...]);
});
```

**الفشل:** الـ transaction تضمن **atomicity** (الكل أو لا شيء)، لا **mutual exclusion**. في InnoDB بـ REPEATABLE READ (الافتراضي)، القراءة العادية تقرأ من snapshot ولا تأخذ أي lock:

```
T1: BEGIN; SELECT status → DRAFT
T2: BEGIN; SELECT status → DRAFT          ← T1 has not committed yet
T1: UPDATE SUBMITTED; INSERT audit; COMMIT
T2: UPDATE SUBMITTED; INSERT audit; …     ← both passed the check
```

كلاهما مرّ بالفحص. لولا الـ unique constraint، لدينا حدثا SUBMITTED.

## 3. التصميم المختار: أداة لكل مشكلة

| الأداة | ماذا تحلّ | ماذا **لا** تحلّ |
|---|---|---|
| **Transaction** | الكل أو لا شيء: الحالة + الـ audit، أو الـ quotation + الـ revision | لا تمنع transactionين من قراءة نفس الحالة والمرور بالفحص |
| **Row lock** (`SELECT … FOR UPDATE`) | يرتّب الكتّاب على نفس الطلب. الفحص يرى آخر قيمة ملتزَمة، ولا أحد يغيّرها قبل الـ commit | لا يحمي من قرار بُني على صفحة فتحها المستخدم قبل دقائق (الـ lock يعيش فقط داخل request واحد) |
| **Unique constraint** (`UNIQUE(request, step)`) | backstop: حتى لو كان في الكود bug، لا حدث مكرّر ولا قرارين متناقضين | لا يعطي رسالة مفيدة (500، لا 409). لا يحمي ما ليس audit |
| **CHECK / composite FK** | ثوابت البيانات (مبلغ > 0، عملة مطابقة) مهما كان مسار الكتابة | لا علاقة لها بالترتيب الزمني |
| **Revision check** (📐 في forward) | optimistic concurrency عبر "زمن تفكير" المستخدم: هل رأيت الصورة الحالية؟ | لا يحلّ شيئاً وحده بدون lock (المقارنة والكتابة يجب أن تكونا ذريتين) |

### السيناريو 1: الـ submit المكرّر ✅

```
T1: BEGIN; SELECT … FOR UPDATE      → gets the lock, reads DRAFT
T2: BEGIN; SELECT … FOR UPDATE      → WAITS
T1: UPDATE SUBMITTED; INSERT audit; COMMIT   → releases the lock
T2:                                 → wakes, reads SUBMITTED (latest committed)
T2: 409 REQUEST_NOT_DRAFT; ROLLBACK
```

**نقطة InnoDB مهمة:** الـ locking read (`FOR UPDATE`) يقرأ دائماً **آخر نسخة ملتزَمة**، وليس snapshot الـ transaction. لذلك T2 يرى SUBMITTED رغم أن الـ REPEATABLE READ snapshot قد يكون أقدم.

### السيناريو 2: تعديل وحذف متزامنان على quotations ✅

- كل عمليات الـ quotations تأخذ lock على **صف الطلب الأب** أولاً (`MutatesQuotations`). فكل التغييرات على quotations نفس الطلب **متسلسلة**.
- ثم تعيد قراءة الـ quotation تحت lock خاص به، محصوراً في هذا الطلب.
- لو حذفه T1، فـ T2 (الذي ربط الـ quotation في الـ route قبل الحذف) يجده غير موجود → 404، ولا يزيد الـ revision.
- **ترتيب الـ locks ثابت** دائماً: الطلب ثم الـ quotation. هذا يمنع deadlock بين عمليتين على نفس الطلب.

**لكنه last-write-wins:** تعديلان متزامنان على نفس العرض يُنفَّذان بالتتابع، والثاني يكتب فوق الأول دون تحذير (العقد §8.6). الـ lock يمنع الفساد، لا "الضياع" الصامت للتعديل الأول. وكذلك PUT متزامنان على مسودة واحدة.

### السيناريو 3: الصورة القديمة 📐 (forward، مُصمَّم فقط)

الـ lock لا يكفي هنا: المستخدم رأى الصفحة الساعة 10:00، والـ lock يبدأ الساعة 10:10. الحل **optimistic concurrency**:

```
Procurement sees quotation_revision = 2
colleague adds a quotation → revision = 3
POST /forward { selected_quotation_id, recommendation_reason, expected_quotation_revision: 2 }

BEGIN
  SELECT … FROM purchase_requests WHERE id = ? FOR UPDATE
  status: PENDING_APPROVAL → 409 ALREADY_FORWARDED; APPROVED/REJECTED → 409 REQUEST_FINAL
  revision (3) != expected (2)  → 409 QUOTATIONS_CHANGED
  quotation not in this request → 422; no quotations → 422 NO_QUOTATIONS
  UPDATE status = PENDING_APPROVAL, selected quotation, reason
  INSERT audit FORWARDED + forwarding_snapshot
COMMIT
```

- الـ revision يكشف التغيير **بين** الـ requests.
- الـ lock يضمن أن لا quotation يتغيّر **بين** المقارنة والكتابة (لأن كل تغييرات الـ quotations تأخذ نفس الـ lock).
- بعد الـ forward، الـ quotations مقفلة (`QUOTATIONS_LOCKED`)، فالـ snapshot يبقى صحيحاً.

**لذلك الأداتان معاً:** revision بدون lock = race بين المقارنة والكتابة. Lock بدون revision = قرار على صورة قديمة.

### السيناريو 4: مديران 📐 (approve/reject، مُصمَّم فقط)

```
M1: lock → PENDING_APPROVAL → APPROVED + audit APPROVED → COMMIT
M2: waits → reads APPROVED → 409 ALREADY_DECIDED
```

- الـ backstop جاهز **اليوم**: `UNIQUE(purchase_request_id, step)` مع APPROVED=3 و REJECTED=3. حتى لو كان الكود خاطئاً، MySQL يرفض الـ audit الثاني، والـ transaction ترجع.
- ⚠️ العقد §8.2: `ALREADY_DECIDED` لنقاط القرار، و `REQUEST_FINAL` لبقية العمليات على الطلبات النهائية.

### ما لا نحتاجه

- **Distributed locks (Redis):** قاعدة بيانات واحدة، والـ row lock يكفي.
- **Queues:** كل العمليات قصيرة ومتزامنة.
- **SERIALIZABLE isolation:** أثقل على كل القراءات. الـ locking read على صف واحد يعطي نفس الضمان للعملية التي تحتاجه فقط.

## 4. لماذا هذا الخيار، والبدائل

**البديل 1: optimistic locking فقط (`UPDATE … WHERE status = 'DRAFT'` ثم فحص عدد الصفوف).**
- الميزة: بلا انتظار.
- العيب: يعمل لتغيير حالة بسيط، لكن الـ submit يحتاج **قراءة** العناصر وفحص اكتمالها قبل الكتابة، والـ quotations تحتاج تحديث صفين (quotation + revision). مع الـ lock، كل المنطق يعمل على صورة ثابتة.
- **الـ tradeoff:** الـ pessimistic lock يجعل الطلب الثاني ينتظر. مقبول: العمليات بالميلي ثانية، والتنافس على نفس الطلب نادر.

**البديل 2: lock على الـ quotation فقط، لا على الطلب.**
- لا يحمي من forward متزامن مع إضافة عرض (الإضافة لا quotation لها بعد لتقفله). الـ lock على الأب يسلسل كل شيء يخص الطلب.

**البديل 3: الاعتماد على الـ unique constraint وحده والتقاط الخطأ.**
- يعطي 500 أو يحتاج ترجمة `QueryException` إلى 409، ولا يغطي العمليات التي لا تكتب audit (الـ quotations، التعديلات). الـ constraint شبكة أمان، لا آلية.

## 5. الملفات المسؤولة

- `SubmitRequest`، `ReplaceDraft` (lock + فحص الحالة).
- `Concerns/MutatesQuotations` (lock الأب + الحالة + revision)، `UpdateQuotation` و `DeleteQuotation` (إعادة القراءة تحت الـ lock).
- migration `create_audit_entries_table` (`step` + `UNIQUE`).
- migration `create_quotations_table` (CHECK + composite FK).
- migration `add_quotation_revision_to_purchase_requests_table`.
- `RequestStateConflict` (رموز 409).

## 6. ما اختُبر فعلاً: ثلاثة مستويات من الدليل

**هذا أهم جزء في الدرس. كن صريحاً مع نفسك حول ما هو مُثبت.**

### المستوى A: تزامن حقيقي (اتصالان متوازيان) — **لا يوجد أي اختبار**

لا يوجد في المشروع اختبار يفتح اتصالين بقاعدة البيانات ويجعلهما يتنافسان على نفس الـ lock. والسبب البنيوي: كل الاختبارات تستخدم `RefreshDatabase`، الذي يلفّ كل اختبار في transaction واحدة على اتصال واحد. داخل اتصال واحد، الـ lock لا يتنافس مع أحد أبداً. (التفاصيل في الدرس 8.)

### المستوى B: SQL assertions — ما يُنفَّذ فعلاً، وبأي ترتيب

- `test_mutations_lock_the_parent_request_row_before_writing`: يفعّل query log ويتحقق لكل من create و edit و delete: `SELECT … FROM purchase_requests … FOR UPDATE` واحد بالضبط، ويأتي **قبل** الكتابة على `quotations`.
- هذا يثبت أن الكود **يطلب** الـ lock في المكان الصحيح. لا يثبت أن MySQL يسلسل فعلاً (هذا نعرفه من InnoDB، لا من اختباراتنا).
- ⚠️ لا يوجد اختبار مماثل لـ `SubmitRequest` و `ReplaceDraft`. الـ lock موجود في الكود، لكن لا اختبار يتحقق من وجوده.

### المستوى C: simulations — نحاكي أثر التزامن على اتصال واحد

| الاختبار | ماذا يحاكي |
|---|---|
| `test_second_submission_is_a_409_and_creates_no_second_transition_or_audit_entry` | الـ submit الثاني **بعد** اكتمال الأول (متتابع) |
| `test_an_edit_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing` | حذف "متزامن" عبر `Quotation::retrieved` event يحذف الصف مباشرة بعد أن قرأه الـ binding |
| `test_a_delete_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing` | نفس الشيء للحذف |
| `test_status_change_and_audit_entry_commit_or_roll_back_together` | فشل insert الـ audit داخل الـ transaction |
| `test_a_failure_after_the_quotation_write_rolls_back_quotation_and_revision` | exception بعد كتابة الـ quotation وقبل حفظ الـ revision |

### المستوى D: backstops مباشرة على MySQL

- `AuditBackstopTest`: APPROVED+REJECTED، تكرار الحدث. هذا دليل حقيقي أن القاعدة ترفض، لكنه لا يختبر تزامناً.
- `QuotationBackstopTest`: العملة، المبلغ، RESTRICT.

### كيف يُختبر التزامن الحقيقي لاحقاً (فكرة، غير منفَّذة)

- اختبار **لا** يستخدم `RefreshDatabase` (أو يستخدم `DatabaseMigrations` ويعمل commit فعلياً).
- اتصالان منفصلان (`DB::connection('mysql')` و اتصال ثانٍ باسم مختلف)، أو عمليتا PHP متوازيتان.
- الأول يأخذ `FOR UPDATE` ولا يعمل commit. الثاني يحاول، ونتحقق أنه ينتظر، ثم بعد commit الأول يحصل على 409.
- أو اختبار حِمل: N requests متوازية على submit، ونتحقق من audit SUBMITTED واحد بالضبط.
- هذا قرار لك: هل يستحق التكلفة قبل الـ forward، حيث التزامن أكثر أهمية؟

## 7. أسئلة لك

1. `DB::transaction` وحده (بلا `lockForUpdate`) في `SubmitRequest`: ماذا كان سيحدث مع submit مزدوج متزامن؟ ومن كان سيمنع الـ audit المكرّر؟
2. لماذا يحتاج الـ forward (📐) كلاً من الـ revision **و** الـ lock؟ صف فشلاً لكل واحد منهما وحده.
3. اختبار `test_mutations_lock_the_parent_request_row_before_writing` ينجح. ماذا يثبت بالضبط، وماذا لا يثبت؟

<details>
<summary>إجابة مرجعية</summary>

1. كلا الـ transactionين يقرأ DRAFT من snapshot، وكلاهما يمرّ بالفحص. الأول يكتب ويعمل commit. الثاني يحاول insert الـ audit SUBMITTED فيرفضه `UNIQUE(purchase_request_id, step)`، فيرجع كل شيء ويحصل المستخدم على **500** بدل 409. البيانات سليمة بفضل الـ backstop، لكن الرد خاطئ.
2. Revision بلا lock: المقارنة تنجح (2 = 2)، ثم يضيف زميل عرضاً قبل كتابة الـ forward، فيُحفظ forward على مجموعة تغيّرت. Lock بلا revision: الـ forward يرى الحالة الحالية ويكتب بنجاح، لكن المستخدم اختار بناءً على صفحة قديمة ولم يرَ العرض الثالث أبداً.
3. يثبت أن الكود يرسل `SELECT … FOR UPDATE` على صف الطلب، مرة واحدة، قبل أي كتابة على `quotations`. لا يثبت أن الطلب الثاني ينتظر فعلاً، ولا أنه يرى القيمة الملتزَمة، ولا غياب deadlocks. هذه خصائص InnoDB التي نعتمد عليها دون اختبار تنافس حقيقي.

</details>
