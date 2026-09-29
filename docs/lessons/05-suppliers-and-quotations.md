# الدرس 5: تصميم الموردين والـ Quotations

سجل المورّد المشترك مقابل الـ snapshot التاريخي للاسم، والعملة، والمبلغ العشري، و `quotation_revision`، ولماذا الـ revision ملك للطلب.

## 1. المشكلة الحقيقية

طلب سارة (EUR) صار SUBMITTED. مستخدم Procurement يجمع عرضين:
- "Supplier A": 3100.00 EUR
- "Supplier B": 2950.00 EUR

ثم يوصي بـ B ويرسل الطلب للمدير (forward 📐).

الأسئلة:
- المورّد B يتعامل معنا في عشرات الطلبات. هل نكتب اسمه وبيانات التواصل في كل عرض من جديد؟
- بعد سنة، B يغيّر اسمه إلى "B Holdings". ماذا يجب أن يعرض طلب سارة القديم؟
- عرض بـ USD على طلب EUR: كيف نقارنه؟
- `2950.00` كيف نخزّنه وننقله دون أن يصير `2949.9999999`؟
- **الأهم:** Procurement فتح الصفحة الساعة 10:00 ورأى عرضين، واختار B. زميله أضاف الساعة 10:05 عرضاً ثالثاً أرخص بكثير. الساعة 10:10 يضغط الأول "Forward". هل نسمح بتوصية بُنيت على صورة قديمة؟

## 2. حل بسيط يبدو معقولاً لكنه يفشل

### الاسم: join دائماً على `suppliers.name`

- **الفشل:** B يغيّر اسمه. طلب سارة المعتمد يعرض الآن "B Holdings"، اسماً لم يره المدير وقت القرار. التدقيق يرى تاريخاً مزوّراً دون أن يعدّله أحد.

### الاسم: نص حرّ في كل quotation بلا supplier_id

- **الفشل:** "Supplier B" و "Supplier B." و "supplier b" ثلاثة موردين. لا يمكن البحث عن كل عروض مورّد واحد، ولا تحديث بيانات تواصله.

### المبلغ: JSON number و FLOAT

- **الفشل:** `2950.1` في JavaScript و PHP float قد يصير `2950.09999999999990905052982270717620849609375`. و `0.1 + 0.2 != 0.3`. الأرقام لا تطابق الفاتورة.

### العملة: كل quotation بعملتها

- **الفشل:** المدير يقارن 3100 EUR بـ 2800 USD. أيهما أرخص؟ يحتاج سعر صرف، وأي سعر؟ يوم العرض أم يوم القرار؟ خارج الـ MVP تماماً.

### كشف التغيير: `updated_at` لكل quotation

- **الفشل:** الـ forward يرسل "آخر `updated_at` رأيته". لكن **الحذف لا يترك صفاً**. عرض محذوف لا `updated_at` له، فلا يمكن كشف أن المجموعة تغيّرت. وعرض جديد يحتاج مقارنة العدد أيضاً. يصير المنطق هشاً.

## 3. التصميم المختار: خطوة بخطوة

### الموردون: سجل مشترك

- جدول `suppliers`: `name` (≤ 200) و `contact_details` (≤ 2000، nullable). الحدود في `config/procurement.php`، وليست في العقد بعد (⚠️ مقترحة على نمط حدود العنوان والتبرير).
- **Procurement فقط** (`role:PROCUREMENT`). الـ Manager يرى أسماء الموردين عبر الـ snapshots في الطلب فقط (العقد §8.7).
- `GET /api/suppliers?search=&page=`:
  - مرتّب بالاسم ثم الـ id، و paginated (25).
  - `search` يطابق أي جزء من الاسم (case-insensitive بفضل collation الافتراضي في MySQL).
  - `%` و `_` تُهرَّب (`addcslashes`)، فالبحث عن "50%" يجد "50%" حرفياً وليس كل شيء.
  - فارغ أو مسافات = بلا فلتر.
  - لماذا `search`؟ الـ picker في الواجهة يحتاج إيجاد مورّد في الصفحة العاشرة.
- `POST` (الاسم مطلوب) و `PATCH` (أي مجموعة من الحقول، لكن **حقل واحد على الأقل**: `RequiresOneFieldOnPatch`).
- لا حذف: لا endpoint، و FK `RESTRICT` من `quotations`.
- **لا audit** لتغييرات المورّد (العقد §7). last-write-wins للتعديلات المتزامنة.

### الـ snapshot: `quotations.supplier_name`

| العملية | ماذا يحدث للـ snapshot |
|---|---|
| create | يُنسخ `suppliers.name` الحالي |
| PATCH بدون `supplier_id` | يبقى كما هو، حتى لو غيّر المورّد اسمه منذ ذلك الحين |
| PATCH بنفس `supplier_id` الحالي | يبقى كما هو (لا "تحديث صامت") |
| PATCH بـ `supplier_id` **مختلف** | يُنسخ اسم المورّد الجديد |
| تعديل المورّد نفسه | لا يلمس أي quotation، ولا الـ revision، ولا الطلب |

**المعنى:** الـ snapshot هو "الاسم وقت اختيار هذا المورّد لهذا العرض". `supplier_id` يبقى للربط والبحث.

### العملة: مطابقة لعملة الطلب

- الـ input: `currency` من EUR/USD/GBP (شكل، 422 `VALIDATION_FAILED`).
- تحت الـ lock: يجب أن تساوي `purchase_requests.currency` → وإلا 422 `CURRENCY_MISMATCH`.
- لماذا نطلب `currency` أصلاً في الـ input إن كانت يجب أن تطابق؟ **تأكيد صريح**: الواجهة (أو المستخدم) يؤكد أن الرقم بهذه العملة. لو أدخل رقماً بالدولار ظنّاً منه، يحصل على خطأ بدل تخزين صامت خاطئ.
- الـ backstop: composite FK `(purchase_request_id, currency)` → `purchase_requests(id, currency)`.

### المبلغ: decimal string من البداية للنهاية

| المرحلة | الشكل |
|---|---|
| الـ input | JSON **string**: `"2950.00"`، `"7"`، `"7.5"`. الـ JSON number يُرفض (422) |
| الـ validation | `string` + `numeric` + regex `^\d{1,10}(\.\d{1,2})?$` + `gt:0`. لا إشارات، لا exponent (`1e3`)، لا فواصل آلاف |
| التخزين | `DECIMAL(12,2)` + `CHECK (total_amount > 0)` |
| الـ model | cast `decimal:2`، أي string في PHP |
| الـ output | string دائماً بخانتين: `"2950.00"` |

10 خانات صحيحة + 2 عشرية = 12، فكل قيمة يقبلها الـ regex تتسع في العمود. أكبر قيمة: `"9999999999.99"` (`test_the_largest_amount_that_fits_is_accepted`).

**لماذا رفض JSON number؟** لأن `2950.1` كـ number يمرّ عبر JSON parser كـ float قبل أن يصل لأي كود لنا. مع string، لا float يلمس المبلغ في أي مرحلة.

### `quotation_revision`: عدّاد على الطلب

- `purchase_requests.quotation_revision`، يبدأ 0.
- **+1 بالضبط** مع كل create أو edit أو delete ناجح، تحت الـ lock، في نفس الـ transaction.
- حتى الـ edit الذي يعيد نفس القيم يزيده (أبسط وأوضح: "حدث تعديل").
- الرفض (409 / 422 / 404) أو الفشل (500) لا يزيده، لأن كل شيء يرجع.
- يظهر في رد الـ staff فقط.

**كيف سيُستخدم (📐 مُصمَّم، غير منفَّذ):**
1. Procurement يفتح الطلب: `quotation_revision: 2`.
2. يرسل forward مع `expected_quotation_revision: 2`.
3. الـ action تأخذ الـ lock وتقارن. لو أضاف زميل عرضاً (revision صار 3) → 409 `QUOTATIONS_CHANGED`. المستخدم يعيد التحميل ويرى العرض الجديد.

### لماذا الـ revision ملك للطلب وليس لكل quotation؟

1. **الحذف لا يترك صفاً** يحمل عدّاداً. عدّاد على الطلب يتحرك مع الحذف.
2. **forward يوصي على المجموعة كلها**، لا على عرض واحد. "أوصي بـ B" يعني "B هو الأفضل **بين هذه العروض**". السؤال "هل تغيّرت المجموعة؟" سؤال عن الطلب.
3. **رقم واحد يُقارن**، بدل قائمة من (id، updated_at) ومقارنة العدد.
4. **يُحدَّث تحت نفس الـ lock** الذي يُفحص تحته، فلا race بين القراءة والمقارنة.

### قواعد الحالة

| حالة الطلب | create / edit / delete |
|---|---|
| DRAFT | 404 (الـ staff لا يرون المسودات) |
| SUBMITTED | ✅ |
| PENDING_APPROVAL | 409 `QUOTATIONS_LOCKED` |
| APPROVED / REJECTED | 409 `REQUEST_FINAL` |

### الـ binding المتقادم (stale binding)

في PATCH و DELETE، الـ route binding يقرأ الـ quotation **قبل** أن تأخذ الـ action الـ lock. لو حذفه زميل في هذه الفجوة:
- الـ action تعيد قراءته **تحت الـ lock** ومحصوراً في هذا الطلب (`$locked->quotations()->whereKey(...)->lockForUpdate()->firstOrFail()`).
- غير موجود → 404، والـ transaction ترجع، والـ revision لا يتغيّر.
- الـ locking read في InnoDB يرى آخر صف ملتزَم، مهما كان الـ snapshot الخاص بالـ transaction.

## 4. لماذا هذا الخيار، والبدائل

**البديل 1: جدول `supplier_name_history` بدل snapshot على كل quotation.**
- الميزة: لا تكرار للاسم.
- العيب: كل عرض يحتاج استعلاماً "ما الاسم في تاريخ X؟". والتاريخ الصحيح هو "متى اختير المورّد لهذا العرض" وليس `created_at`، فيجب حفظه على كل حال. الـ snapshot أبسط وأوضح.
- **الـ tradeoff:** تكرار 200 حرف لكل quotation. تافه.

**البديل 2: optimistic locking بـ version على كل quotation** (`If-Match` / ETag).
- يحمي تعديل عرض واحد من تعديل متزامن عليه، وهذا سؤال مختلف. الـ revision على الطلب يحمي **قرار الـ forward** من صورة قديمة. تعديلات الـ quotations المتزامنة اليوم last-write-wins (العقد §8.6).

**البديل 3: تخزين المال كـ integer cents.**
- صالح تماماً، وشائع. لكن كل الـ API يصير `295000` بدل `"2950.00"`، والعملات بلا خانتين عشريتين (لا توجد في قائمتنا) تحتاج منطقاً إضافياً. DECIMAL + string أوضح للقراءة ودقيق بنفس القدر.

**البديل 4: السماح بعملات مختلفة مع سعر صرف.**
- خارج الـ MVP (D4: عملات ثابتة، ولا تحويل).

## 5. الملفات المسؤولة

- `SupplierController`، `ListSuppliersRequest`، `SaveSupplierRequest`، `SupplierResource`، `Supplier`.
- `QuotationController`، `SaveQuotationRequest`، `Concerns/RequiresOneFieldOnPatch`.
- `CreateQuotation`، `UpdateQuotation`، `DeleteQuotation`، `Concerns/MutatesQuotations`.
- `Quotation`، `Staff/QuotationResource`، `Staff/StaffRequestDetail`.
- `RequestStateConflict::quotationsLocked` و `::final`.
- migrations: `create_suppliers_table`، `add_quotation_revision_to_purchase_requests_table`، `create_quotations_table`.
- `config/procurement.php` (حدود المورّد).

## 6. ما تثبته الاختبارات، وما لم يُثبت

**يثبت (`SupplierTest`، `QuotationTest`، `QuotationBackstopTest`):**
- الموردون: `test_procurement_creates_lists_and_edits_suppliers`، `test_search_finds_a_supplier_beyond_the_first_page`، `test_supplier_input_is_validated`، `test_employees_and_managers_cannot_use_supplier_endpoints`.
- الـ snapshot: `test_edit_without_supplier_id_keeps_the_snapshot_even_after_a_supplier_rename`، `test_resending_the_same_supplier_id_keeps_the_snapshot_after_a_rename`، `test_edit_with_supplier_id_takes_a_new_snapshot`، `test_renaming_a_supplier_keeps_quotation_snapshots_revision_and_request_untouched`.
- المال: `test_amount_must_be_a_decimal_string_not_a_json_number`، `test_the_largest_amount_that_fits_is_accepted`، `test_database_refuses_zero_and_negative_amounts`.
- العملة: `test_currency_must_match_the_request_currency`، `test_edit_may_resend_the_matching_currency`، `test_database_refuses_a_currency_other_than_the_requests`.
- الـ revision: `test_revision_starts_at_zero_and_each_successful_mutation_adds_exactly_one`، ورفض كل حالة غير SUBMITTED دون تغيير الـ revision.
- الـ binding المتقادم (محاكاة): `test_an_edit_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing`، `test_a_delete_whose_quotation_was_deleted_after_binding_is_404_and_changes_nothing`.
- الـ scoping: `test_a_quotation_of_another_request_is_404_and_neither_request_changes`.
- لا audit: `test_quotation_changes_are_not_business_audited`، `test_supplier_changes_are_not_business_audited`.

**لم يُثبت:**
- **استخدام الـ revision في الـ forward** غير موجود أصلاً (📐). اليوم نثبت فقط أن العدّاد يتحرك بدقة.
- الـ binding المتقادم **محاكى** بـ Eloquent `retrieved` event الذي يحذف الصف مباشرة بعد قراءته، على نفس الاتصال. ليس حذفاً حقيقياً من اتصال آخر.
- حساسية البحث لحالة الأحرف تعتمد على collation قاعدة البيانات. الاختبار يعمل مع الـ collation الافتراضي فقط.

## 7. أسئلة لك

1. Procurement يرسل PATCH بـ `{"supplier_id": 11}` لعرض مورّده أصلاً 11، والمورّد غيّر اسمه أمس. ماذا يحدث للـ snapshot وللـ revision؟
2. لماذا لا يكفي `updated_at` على كل quotation لكشف تغيّر المجموعة قبل الـ forward؟
3. لماذا نطلب `currency` في body الـ quotation إن كانت يجب أن تطابق عملة الطلب؟

<details>
<summary>إجابة مرجعية</summary>

1. الـ snapshot يبقى الاسم القديم، لأن `supplier_id` لم يتغيّر فعلاً. الـ revision يزيد 1، لأن كل تعديل ناجح يُحتسب، حتى لو لم تتغيّر أي قيمة.
2. الحذف لا يترك صفاً يحمل `updated_at`، والإضافة تحتاج مقارنة العدد والـ ids أيضاً. رقم واحد على الطلب، يتحرك مع كل create/edit/delete تحت نفس الـ lock، يجيب عن "هل تغيّرت المجموعة؟" بمقارنة واحدة.
3. تأكيد صريح: من يُدخل الرقم يعلن عملته. لو أدخل رقماً بعملة أخرى خطأً، يحصل على 422 `CURRENCY_MISMATCH` بدل أن يُحفظ الرقم بصمت كأنه باليورو.

</details>
