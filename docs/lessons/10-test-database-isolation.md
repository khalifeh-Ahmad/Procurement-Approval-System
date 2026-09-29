# الدرس 10: عزل قاعدة الاختبار (Fail Closed)

حادثة حقيقية في هذا المشروع: أمر اختبار مسح قاعدة التطوير. ما الذي حدث، ولماذا لم تحمِ `--env=testing` شيئاً، وكيف صار العزل يفشل مغلقاً (fail closed) بعدة طبقات مستقلة.

> الكود على الفرع `feature/slice-3-forwarding`. الإعداد المحلي موثّق في `backend/README.md` (قسم Testing).

## 1. المشكلة الحقيقية: ماذا حدث فعلاً

- في 29 سبتمبر 12:46:01 نُفّذ `php artisan migrate:fresh --env=testing` بقصد إعادة بناء `procurement_test`.
- **لم يكن هناك ملف `.env.testing`**. Laravel يحاول تحميل `.env.testing`، وإن لم يجده **يرجع بصمت إلى `.env`**.
- `.env` يشير إلى `procurement`، قاعدة التطوير. فحذف `migrate:fresh` كل جداولها وأعاد إنشاءها فارغة.
- الحساب `procurement` كان يملك صلاحيات على **القاعدتين** معاً، فلم يرفض MySQL شيئاً.

**ما الذي ضاع فعلاً؟** فحص الـ binlog (`binlog.000001`) قراءةً فقط أظهر أن القاعدة، بين آخر reset سابق (28 سبتمبر 13:27:20) والحذف، لم تستقبل إلا 7 صفوف `migrations` و 3 مستخدمين. أُعيد إنشاؤهم بالـ seeder بنفس الـ ids والأسماء والأدوار (hashes كلمات المرور فقط مختلفة). البيانات الأقدم كانت قد حُذفت قبل ذلك. فلا شيء يحتاج استرجاعاً، لكن هذا **حظّ**، لا حماية.

**الدرس الأساسي:** اسم البيئة (`testing`) يختار **أي إعدادات تُحمَّل**، لا **إلى أين تشير**.

## 2. حلول بسيطة تبدو معقولة لكنها تفشل

كل واحد من هذه جُرّب أو فُحص فعلاً في هذا المشروع:

### "استعمل دائماً `--env=testing`"

- **الفشل:** إذا غاب `.env.testing` يُستعمل `.env`. الخطأ لا يظهر إلا بعد الحذف.

### "أنشئ `.env.testing`"

- **الفشل:** ملف واحد محلي، غير مُتتبَّع في git. نسخة جديدة من المستودع، أو حذف الملف، يعيدنا للحالة السابقة بلا أي تحذير.

### `<env name="DB_DATABASE" … force="true"/>` في `phpunit.xml`

- **الفشل (مُثبت هنا):** Laravel يقرأ `$_SERVER` **قبل** `$_ENV`. أمر مثل `DB_DATABASE=procurement DB_USERNAME=procurement php artisan test` في الـ shell وصل إلى قاعدة التطوير رغم `force`. الـ guard (أدناه) هو من رفض التشغيل. الحل: `<server … force="true"/>` أيضاً.

### listener على `CommandStarting` يرفض الأوامر الخطيرة

- **الفشل (مُثبت هنا، وخطأ ارتكبناه):** الـ Kernel في Laravel **لا يمرّر** أحداث الـ console إلى `CommandStarting` عندما `runningUnitTests()`، أي عندما `APP_ENV=testing`. فالـ listener ميت تماماً في الحالة التي صُمّم لها. اختباره الأول نجح لأنه أطلق الحدث **يدوياً**. تشغيل `db:wipe` حقيقي على اتصال SQLite غير ضار كشف ذلك (أنشأ ملفاً فارغاً `backend/procurement_test` وحُذف).
- **العبرة:** اختبار يستدعي الآلية يدوياً لا يثبت أن الإطار يستدعيها.

### "الاختبارات تستخدم `RefreshDatabase`، فهي آمنة"

- **الفشل:** `RefreshDatabase` يشغّل `migrate:fresh` في أول اختبار على **أي قاعدة يشير إليها الاتصال**.

## 3. التصميم المختار: طبقات مستقلة، كل واحدة تكفي وحدها

الفكرة: لا نثق بشيء واحد. كل طبقة تفترض أن ما قبلها فشل.

### الطبقة 1: حساب MySQL لا يستطيع الوصول لغير قاعدة الاختبار ✅

```sql
CREATE USER 'procurement_test'@'localhost' IDENTIFIED BY '…';
GRANT ALL PRIVILEGES ON `procurement\_test`.* TO 'procurement_test'@'localhost';
REVOKE ALL PRIVILEGES ON `procurement_test`.* FROM 'procurement'@'%';
```

- **الأهم من كل ما بعده.** حتى لو أشار كل شيء آخر خطأً إلى `procurement`، يرد MySQL بـ 1044/1142.
- **لماذا `\_`؟** في الـ GRANT، `_` wildcard لحرف واحد: `procurement_test` يطابق أيضاً `procurementXtest`. الشكل المهرَّب يطابق الاسم حرفياً فقط. صورة `mysql` الرسمية (في CI) تكتب الشكل المهرَّب.
- كل حساب يصل لقاعدته فقط: الـ dev لا يلمس test، والـ test لا يلمس dev.
- كلمة المرور في `backend/.env.testing` فقط (gitignored، صلاحيات 600).

### الطبقة 2: `phpunit.xml` يفرض القيم ✅

`<env force>` **و** `<server force>` لـ `DB_CONNECTION=mysql`، `DB_DATABASE=procurement_test`، `DB_USERNAME=procurement_test`، `DB_URL=""`. متغيرات الـ shell لم تعد تغيّر الهدف. `DB_URL` فارغ لأن URL يتجاوز الإعدادات المنفصلة.

### الطبقة 3: `TestDatabaseGuard::assertSafe()` قبل أي migration ✅

يُستدعى في `TestCase::refreshApplication()`، أي **قبل** أن يشغّل `RefreshDatabase` أي شيء. يفحص:
1. الإعداد: driver = mysql، database و username = `procurement_test`، ولا `url`.
2. **الجلسة الحية:** `select database(), current_user()`، لأن الإعداد قد يختلف عمّا يحدث فعلاً.
3. **الصلاحيات:** كل سطر من `SHOW GRANTS` إما `GRANT USAGE ON *.*` أو `… ON procurement_test.*`. حساب له صلاحيات أوسع (مثل root) يُرفض حتى لو كان الاسم صحيحاً.

عند الرفض: `RuntimeException` يذكر ما وجده (قاعدة، حساب، grant)، **ولا يذكر كلمة المرور أبداً**.

### الطبقة 4: الأوامر الخطيرة ممنوعة خارج قاعدة الاختبار ✅

في `AppServiceProvider`:

```php
DB::prohibitDestructiveCommands(! TestDatabaseGuard::allowsDestructiveCommands(...));
```

- يغطي `db:wipe`، `migrate:fresh`، `migrate:refresh`، `migrate:reset`، `migrate:rollback`.
- الفحص داخل `handle()` لكل أمر، فيعمل **في كل البيئات**، بعكس `CommandStarting`.
- يُسمح فقط إذا كان **كل** اتصال مُعرَّف يشير لـ `procurement_test` بالحساب `procurement_test`، فلا يستطيع `--database=` اختيار هدف آخر.
- **النتيجة المقصودة:** قاعدة التطوير لا يمكن مسحها عبر Artisan إطلاقاً. إعادة بنائها تتم يدوياً بحساب admin في MySQL.
- `php artisan migrate` (غير الهدّام) يبقى مسموحاً على dev.

### الأوامر الآمنة

| الأمر | الهدف |
|---|---|
| `php artisan test` | `procurement_test` كـ `procurement_test` |
| `php artisan migrate:fresh --env=testing` | نفسه (يُرفض إن غاب `.env.testing` أو أشار لغيره) |
| `php artisan migrate` | dev، غير هدّام |

## 4. لماذا هذا الخيار، والبدائل

| البديل | لماذا لا |
|---|---|
| SQLite in-memory للاختبارات | لا يطبّق الـ CHECK والـ composite FK والـ `FOR UPDATE` (الدرس 8) |
| MySQL منفصل للاختبار (Docker، منفذ آخر) | عزل أقوى، لكنه إعداد إضافي لكل مطوّر. الحساب المقيَّد يعطي أغلب الفائدة بسطر SQL. خيار جيد لاحقاً |
| الاعتماد على الـ guard فقط بلا grants | الـ guard كود، وقد يتجاوزه كود آخر (أمر مخصص، tinker). الـ grants يفرضها الخادم |
| الاعتماد على الـ grants فقط | تحمي dev، لكن الخطأ يظهر كـ 1044 غامض في منتصف الاختبارات. الـ guard يعطي رسالة واضحة قبل البدء |
| **الـ tradeoff** | لا `migrate:fresh` على dev عبر Artisan. مقصود: الإزعاج أرخص من ضياع البيانات |

## 5. الملفات المسؤولة

- `app/Support/TestDatabaseGuard.php`
- `app/Providers/AppServiceProvider.php`
- `tests/TestCase.php`
- `phpunit.xml`
- `.github/workflows/backend-ci.yml` (`MYSQL_USER` و `DB_USERNAME` = `procurement_test`)
- `backend/.gitignore` (`.env.testing`)
- `backend/README.md` (قسم Testing)
- `tests/Feature/Support/TestDatabaseGuardTest.php`

## 6. ما تثبته الاختبارات والتحقق، وما لم يُثبت

**مُثبت ✅**
- الـ suite تعمل على `procurement_test` كـ `procurement_test@localhost` (`TestDatabaseGuardTest`).
- إعداد dev، أو `DB_URL`، أو driver غير MySQL يُرفض **قبل** فتح اتصال.
- `allowsDestructiveCommands`: كل الحالات، بما فيها اتصال mariadb/pgsql إضافي غير آمن.
- يدوياً (مرة واحدة، ليس في الـ suite):
  - `procurement_test` يحصل على 1142/1044 عند القراءة من `procurement`.
  - متغيرات dev في الـ shell لم تعد توجّه الـ suite.
  - بدون `.env.testing` يفشل الدخول وتتوقف الـ suite.
  - الأوامر الخمسة رُفضت من CLI حقيقي على قاعدة غير موجودة (لم يُختبر أي أمر هدّام على `procurement`).
- CI مُعاد إنتاجه محلياً في Docker (`mysql:8.4` بنفس الـ env، PHP 8.4): الصورة كتبت grant مهرَّباً، الـ guard قبله، و 123 اختباراً نجحت.

**غير مُثبت ⚠️**
- تشغيل GitHub Actions الفعلي بالحساب الجديد (لم يُدفع شيء بعد).
- اتصال SQLite مُستثنى من فحص الحساب (لا حساب له). لا يصل إلا لملف محلي.
- قرار المنع (الطبقة 4) يُتخذ من الإعداد عند الإقلاع. الحماية النهائية هي الـ grants.
- حساب مدير MySQL (مثل root) يتجاوز كل الطبقات لمن يستعمله. حمايته خارج نطاق التطبيق.

## 7. أسئلة لك

1. لماذا لم يحمِ `--env=testing` قاعدة التطوير؟ ما الذي يختاره اسم البيئة بالضبط؟
2. `phpunit.xml` فيه `<env … force="true">`. صف أمراً يصل رغم ذلك إلى dev، ولماذا.
3. لماذا لم يعمل listener الـ `CommandStarting`، ولماذا نجح اختباره الأول؟
4. إذا كانت الـ grants تحمي dev، لماذا نحتاج الـ guard أصلاً؟ والعكس؟
5. لماذا `procurement\_test` وليس `procurement_test` في الـ GRANT؟

<details>
<summary>إجابة مرجعية</summary>

1. اسم البيئة يختار أي ملف `.env.*` يُحمَّل، ويرجع بصمت إلى `.env` إن غاب الملف. لا يقول شيئاً عن القاعدة أو الحساب اللذين تحتويهما الإعدادات. الحماية الحقيقية يجب أن تفحص **الهدف** (القاعدة والحساب والصلاحيات)، لا الاسم.
2. `DB_DATABASE=procurement DB_USERNAME=procurement php artisan test`. متغيرات الـ shell تصل إلى `$_SERVER`، و Laravel يقرأ `$_SERVER` قبل `$_ENV`، و `<env force>` يكتب في `$_ENV` فقط. لذلك أُضيف `<server force>`.
3. الـ Kernel لا يمرّر أحداث الـ console إلى `CommandStarting` عندما `runningUnitTests()`، أي تحت `APP_ENV=testing`، وهي بالضبط الحالة الخطرة. الاختبار نجح لأنه أطلق الحدث بنفسه، فأثبت أن الـ listener يرفض **إن استُدعي**، لا أن الإطار يستدعيه.
4. الـ grants يفرضها الخادم على أي كود، لكنها تعطي خطأ غامضاً في منتصف الاختبارات، ولا تحمي من حساب له صلاحيات أوسع (root). الـ guard يرفض مبكراً برسالة واضحة، ويرفض أيضاً حساباً صلاحياته أوسع. لكنه كود قد لا يُستدعى (tinker، أمر مخصص)، فالـ grants هي الأساس.
5. في أسماء القواعد داخل الـ GRANT، `_` wildcard لحرف واحد، فـ `procurement_test` يطابق أيضاً قواعد مثل `procurementXtest`. `\_` يطابق الشرطة السفلية حرفياً فقط.

</details>
