# سجل الحالات

أهم الحالات وسلوك الباكدج فيها. كل سطر مربوط بالتيست اللي بيثبته، وفي تيست بيتأكد إن الأسماء دي موجودة فعلًا. رسايل الأخطاء كلها متثبتة في `tests/Feature/ErrorsTest.php`.

## الفلوس والتقريب

[`Unit/MoneyTest.php`](Unit/MoneyTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| مبلغ بكسور أكتر من عملته، أو float | `InvalidMoney`، ومفيش تقريب من نفسه | refuses amounts it cannot hold exactly |
| مبلغ أكبر من سعة التخزين | `MoneyOverflow` | refuses amounts beyond the storage limit |
| جمع عملتين مختلفتين | `CurrencyMismatch` | never mixes currencies |
| تقسيم مبلغ مش بيقبل القسمة | الأجزاء مجموعها المبلغ بالظبط | allocates without losing a minor unit |
| عملات من غير كسور أو بتلات خانات | كل عملة بخاناتها | stores amounts in the minor unit of each currency |

## أسعار الصرف

[`Feature/ExchangeRatesTest.php`](Feature/ExchangeRatesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| مفيش سعر لليوم | آخر سعر قبله في حدود العمر المسموح | uses the rate of the day, or the latest one before it |
| السعر قديم أو بتاريخ لاحق | `ExchangeRateNotFound` | never uses a later or an outdated rate |
| سعر مباشر أو معكوس أو عن طريق عملة وسيطة | بالترتيب ده | prefers a direct rate, then the inverse, then the pivot |
| نص السعر الوسيط ناقص | `ExchangeRateNotFound` من غير تخمين | does not guess when part of a cross rate is missing |
| تصحيح سعر متسجل | بيتعدل والتاريخ بيسجل القديم والجديد | corrects a rate in place and audits both |

## شجرة الحسابات والربط بالأدوار

[`Feature/ChartOfAccountsTest.php`](Feature/ChartOfAccountsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| كود مكرر أو أب مش تجميعي | الإضافة بتترفض | refuses a parent that is not a group or not its own |
| تغيير نوع حساب عليه حركة | `AccountInUse` | locks the meaning of an account that has lines |
| مسح حساب عليه حركة | `AccountInUse` | deletes an unused account only |
| قالب شجرة فيه غلطة | مفيش أي حساب بيتضاف | applies a chart completely or not at all |

## الفترات

[`Feature/PeriodTest.php`](Feature/PeriodTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| سنتين متداخلتين | `FiscalYearOverlap` | refuses years that overlap or share a name |
| إعادة فتح فترة من غير سبب | `InvalidPeriodTransition` | needs a reason to reopen |
| قفل فترة فيها مسودات | `PeriodHasDrafts` | does not close over drafts of the same period |

## الترحيل

[`Feature/PostingTest.php`](Feature/PostingTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| قيد مش متوازن | `UnbalancedEntry` | refuses an entry that does not balance |
| قيد فاضي أو سطر واحد أو مبلغ صفر أو سالب، أو تاريخ بره السنين | `InvalidEntry` / `PeriodNotFound` | refuses a malformed entry |
| حساب موقوف أو تابع لشركة تانية | `AccountNotPostable` / `EntityMismatch` | refuses inactive accounts and accounts of another entity |
| فترة مقفولة | `PeriodClosed` | only posts to an open period |
| فرق تقريب من تحويل العملات | سطر على حساب فروق التقريب | posts the rounding difference to its own account |
| فرق أكبر من نص أصغر وحدة لكل سطر | `UnbalancedEntry` | tolerates half a minor unit per converted line and no more |
| نفس المفتاح اتبعت تاني | نفس القيد الأول | returns the first entry for a repeated key |
| نفس المفتاح لقيد مختلف | `IdempotencyConflict` | refuses the same key for something else |
| العملية فشلت في المشروع المضيف | مفيش قيد ولا رقم ضايع | leaves nothing behind when the host transaction rolls back |
| تعديل أو مسح قيد مترحل | `ImmutableEntry` | refuses to change or delete a posted entry |

## المسودات

[`Feature/DraftTest.php`](Feature/DraftTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| ترحيل نفس المسودة مرتين | `EntryNotDraft` | cannot be posted twice or deleted after posting, even from a stale copy |
| مسودة مش متوازنة | بتتحفظ ومش بتترحل | may be saved unbalanced but not posted so |

## العكس

[`Feature/ReversalTest.php`](Feature/ReversalTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| عكس قيد | كل رصيد بيرجع صفر بكل عملة | posts the exact mirror and clears every balance in every currency |
| شهر القيد مقفول | العكس بينزل النهارده | lands on today when the original period is closed |
| عكس مرتين أو عكس العكس | بيترفض | reverses once, and never a draft, a reversal or a foreign entry |

## مراكز التكلفة والأبعاد

[`Feature/DimensionsTest.php`](Feature/DimensionsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| توزيع سطر على كذا مركز | المجموع مظبوط بالعملتين | splits a line by ratio without losing a piaster, in both currencies |
| حساب لازم له مركز تكلفة | القيد بيترفض من غيره | can be required on an account |
| مسح مركز عليه حركة | `DimensionInUse` | only deletes values nothing points to |

## الربط بالمشروع

[`Feature/LinkingTest.php`](Feature/LinkingTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| حدث من مستند في المشروع | قيد حسب القاعدة | turns an event of a document into an entry |
| نفس الحدث اتبعت تاني | قيد واحد، وتنبيه لو المستند اتغير | records an event once, and notices when the document changed |
| المستند اتعدل | القيد القديم بيتعكس وينزل بداله | replaces the entry of an edited document |
| المستند اتلغى | القيد بيتعكس مرة واحدة | undoes a cancelled document, once |

## الـ features

[`Feature/FeaturesTest.php`](Feature/FeaturesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| قفل feature محتاجها غيرها | `FeatureDependency` | does not disable what an enabled feature needs |
| قفل feature مستخدمة | `FeatureInUse` | lets a feature refuse to be disabled while it is in use |
| استخدام feature مقفولة | `FeatureDisabled` | guards the operations of a disabled feature |

## البنود المفتوحة والتسويات

[`Feature/OpenItemsTest.php`](Feature/OpenItemsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| تسوية بسعر مختلف | فرق العملة بينزل لوحده | posts the exchange difference when the rate moved |
| تسويات جزئية كتير | آخر قرش مظبوط | never loses a piaster over many partial settlements |
| إلغاء تسوية | البنود بترجع مفتوحة وفرق العملة بيتعكس | undoes a settlement with its exchange difference |
| البنود مش مفسّرة رصيد الحساب | الفحص بيقولها | notices items that no longer explain the balance |

## المدفوعات

[`Feature/PaymentsTest.php`](Feature/PaymentsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| فاتورة دولار اتحصلت على مرتين بسعرين | الرصيد صفر بالعملتين | collects a dollar invoice at two other rates and ends at zero in both currencies |
| فاتورة دولار اتدفعت بالجنيه أو باليورو | بسعر الاتفاق أو سعر اليوم | pays a dollar invoice in pounds and in euros |
| مبلغ أكبر من المستحق | الزيادة دفعة مقدمة | settles the oldest first and keeps the rest as an advance |
| ضريبة خصم من المنبع | بتتخصم من الدفعة وتتسجل على المورد | withholds tax from a supplier |
| رد أكبر من الرصيد | بيترفض | does not refund more than there is |
| شيك أو تحويل رجع | الدفعة بتتلغي والفواتير بترجع مفتوحة | voids a returned payment and opens the invoices again |

## الضرايب

[`Feature/TaxesTest.php`](Feature/TaxesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| نسبة الضريبة اتغيرت | كل تاريخ بنسبته | keeps the rates of a tax over time |
| تقرير الضريبة | يساوي حساباتها في الدفتر | reports what is due, equal to the ledger |

## حساب الضريبة

[`Unit/TaxCalculatorTest.php`](Unit/TaxCalculatorTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| ضريبة جدول قبل القيمة المضافة، والسعر شامل أو لأ | نفس الناتج في الاتجاهين | charges a tax on top of an earlier one, both ways |
| التقريب بالسطر أو بالمستند | حسب الإعداد | rounds every line or the whole document |

## الفواتير والإشعارات

[`Feature/DocumentsTest.php`](Feature/DocumentsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| ضريبة مش بتترد | بتدخل في التكلفة | puts a tax that cannot be recovered into the cost |
| خصم ثابت على كذا سطر | بيتوزع لآخر قرش | spreads a fixed discount to the last piaster |
| تقسيط | بند لكل قسط | asks for installments and collects them one by one |
| إشعار دائن لجزء من فاتورة بالدولار | بسعر الفاتورة الأصلية | takes part of an invoice back at its own rate |
| إلغاء فاتورة مدفوعة | بيترفض | does not void what was paid |
| رقم فاتورة مورد مكرر | `DuplicateReference` | accepts a supplier number once |
| العميل عدّى حد الائتمان | `CreditLimitExceeded` | stops an invoice above the credit limit |

## كشوف الحساب وأعمار الديون

[`Feature/PartyReportsTest.php`](Feature/PartyReportsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| أعمار الديون بتاريخ قديم | زي ما كانت يومها | shows a day in the past as it was |
| أي يوم عشوائي | المجموع يساوي حساب المراقبة | always adds up to the ledger, on any day |

## التقارير

[`Feature/StatementsTest.php`](Feature/StatementsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| حساب مش داخل في أي قسم من القايمة | بيظهر لوحده ومش بيقع | never leaves an account out |
| سنة لسه ما اتقفلتش | الميزانية متوازنة والربح ظاهر بسنته | balances, with profit that was not closed yet split by year |

## سلامة الدفتر

[`Feature/LedgerIntegrityTest.php`](Feature/LedgerIntegrityTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| تعديل من ورا المحرك | الفحص بيمسكه | detects changes made behind the engine |
| عمليات عشوائية كتير | الدفتر مظبوط بعدها | stays correct through random operations |

## حماية قاعدة البيانات

[`Database/ProtectionTest.php`](Database/ProtectionTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| SQL مباشر على قيد مترحل | الـ trigger بيرفضه | refuses raw changes to posted entries once protected |

## التزامن: قيود

[`Concurrency/ConcurrentPostingTest.php`](Concurrency/ConcurrentPostingTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| قيود كتير في نفس اللحظة | أرقام متتالية من غير تكرار ولا deadlock | numbers parallel entries without gaps, repeats or deadlocks |
| ترحيل أثناء قفل الفترة | مفيش قيد بينزل بعد القفل | never posts into a period after it closed |

## الخزن والبنوك

[`Feature/MoneyAccountsTest.php`](Feature/MoneyAccountsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| سحب أكتر من الموجود في الخزنة | `InsufficientFunds`، والقيد ما بيترحلش | never lets a cash box hold less than nothing |
| سحب بتاريخ قديم يخلي يوم بعده تحت الصفر | `InsufficientFunds` باليوم والرصيد | looks at every day after the money was taken |
| عكس إيداع اتصرف منه | `InsufficientFunds` | does not take back money that was spent since |
| بنك ليه حد سحب على المكشوف | لحد الحد بس | lets a bank account go as far as its overdraft |
| عملة تانية على حساب خزنة أو بنك | `CurrencyMismatch` | keeps one currency on an account, whoever posts to it |

## التحويلات

[`Feature/TransfersTest.php`](Feature/TransfersTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| بيع أو شراء عملة بسعر غير سعر اليوم | الفرق ربح أو خسارة عملة | sells dollars for more or less than the rate of the day |
| دولار من بنك لبنك | قيمته الدفترية ما بتتغيرش | keeps the value of dollars that only change banks |
| فلوس خرجت ولسه ما وصلتش | على حساب نقدية في الطريق لحد ما توصل | keeps money that is on its way apart until it arrives |
| وصل أكتر من المبعوت، أو قبل ما يتبعت | `InvalidTransfer` | refuses an arrival that cannot be right |
| إلغاء تحويل بعد ما وصل | القيدين بيتعكسوا | takes back a transfer in full |
| عكس قيد التحويل مباشرة | `InvalidReversal` | is not reversed behind its back |

## الشيكات

[`Feature/ChequesTest.php`](Feature/ChequesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| دورة شيك مرتد كاملة | الفاتورة بتتفتح تاني، والشيك بيتقبل من جديد ويتحصل | follows a cheque that bounces, all the way to the money |
| شيك اترد بعد ما اتحصل | الفلوس بتخرج من البنك والدين بيرجع | takes money back out when a cheque bounces after it was paid |
| شيك متظهر لمورد واترد | دين العميل ودين المورد بيرجعوا | pays a supplier with the cheque of a customer |
| شيك بالدولار اتحصل بسعر تاني | فرق العملة لوحده | takes the exchange difference when a dollar cheque is paid |
| خطوة مش مناسبة لحالة الشيك | `InvalidCheque` | refuses a step that does not fit where the cheque is |
| نفس الشيك اتدخل مرتين | `InvalidCheque` طول ما الأول شغال | refuses the same cheque while it is still good |

## العهد

[`Feature/CustodiesTest.php`](Feature/CustodiesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| موظف صرف جزء ورجع الباقي | العهدة بتتقفل بالظبط | follows a custody from the cash box to the last receipt |
| صرف أكتر من العهدة | `OverSettlement`، إلا لو طلبت تعويضه | pays back what an employee spent on top |
| عهدة بالدولار | بتتصفى بسعر يوم ما اتصرفت | keeps dollars at what they were worth when they were given |
| إلغاء عهدة عليها تسويات | `InvalidCustody` لحد ما التسويات تتلغي | takes back a settlement and then the custody |

## التسوية البنكية

[`Feature/BankReconciliationTest.php`](Feature/BankReconciliationTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| تسوية كشف كامل | الفرق صفر، والمعلق ظاهر لوحده | reconciles a whole statement, down to the last pound |
| كشف مجموعه غلط أو مش مكمل اللي قبله | `InvalidStatement` | refuses a statement that does not add up |
| أكتر من احتمال للمطابقة | بيسيبها للمحاسب | leaves whatever is in doubt to a person |
| قيد وعكسه | بيقفلوا بعض من غير البنك | sets an entry and its reversal off against each other |
| إقفال كشف فيه فرق | `InvalidReconciliation` بالفرق | shows an opening balance that nobody matched as a difference |
| فتح كشف بعده كشف مقفول | `InvalidReconciliation` | completes and reopens statements in order |

## ملف كشف البنك

[`Unit/StatementCsvTest.php`](Unit/StatementCsvTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| تاريخ أو مبلغ مش مفهوم | `InvalidStatement` برقم السطر | says which line it cannot read |

## التزامن: مدفوعات

[`Concurrency/ConcurrentPaymentTest.php`](Concurrency/ConcurrentPaymentTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| نفس الفاتورة بتتحصل من كذا مكان | عمرها ما بتزيد عن قيمتها | never collects more than an invoice, however many pay at once |

## التزامن: مستندات

[`Concurrency/ConcurrentDocumentTest.php`](Concurrency/ConcurrentDocumentTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| نفس فاتورة المورد من كذا مكان | واحدة بس بتتسجل | enters a supplier bill once |
| إشعارات دائنة كتير على نفس الفاتورة | مجموعها ما بيزيدش عن الفاتورة | never credits more than the invoice |

## التزامن: الخزينة

[`Concurrency/ConcurrentTreasuryTest.php`](Concurrency/ConcurrentTreasuryTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| كذا واحد بيسحب من نفس الخزنة | عمرها ما بتنزل عن الصفر | never takes more cash than there is, however many spend at once |
| نفس الشيك بيتحصل من كذا مكان | مرة واحدة بس | enters a cheque once and pays it once |

## حد تاني غيّر البيانات جوه transaction قديمة

[`Database/StaleSnapshotTest.php`](Database/StaleSnapshotTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| رصيد الخزنة اتسحب منه بعد ما قريته | `InsufficientFunds` | does not spend cash that somebody else just spent |
| شيك أو تحويل حالته اتغيرت | `OutdatedRecord`، والمحاولة الجديدة بتنجح | does not build on something that somebody else just changed |

## إعادة تقييم العملات

[`Feature/RevaluationTest.php`](Feature/RevaluationTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| المثال الذهبي: فاتورة 1000 دولار واتقفل الشهر وهي مفتوحة | فرق غير محقق بيتعكس أول الشهر، والعميل صفر بالدولار وبالجنيه في الآخر | follows the example of the plan down to the last pound |
| تشغيلها مرتين أو بعد تصحيح السعر | مفيش قيد تاني، أو قيد بالفرق بس | posts nothing twice, and only the difference after a correction |
| دفعات مقدمة ومخزون | مش بيتقيموا | leaves advances, stock and money in the base currency alone |
| مفيش سعر لآخر يوم | `ExchangeRateNotFound` | never guesses a rate |
| اليوم اللي بعده فترته مش مفتوحة | بترفض ومفيش أي حاجة بتتسجل | needs the day after to be open, or changes nothing |
| حساب بنك دولار عليه كشف | التقييم مش بيظهر كحركة في التسوية | is no movement for a bank account and its statements |

## إقفال السنة

[`Feature/YearEndTest.php`](Feature/YearEndTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| سنة كاملة وبعدها سنة جديدة | الربح بيروح للأرباح المرحلة وقايمة الدخل زي ما هي | closes a whole year and carries on in the next |
| حساب إيراد مبلغه في ناحية وقيمته في ناحية | بيتصفر بالعملة وبالجنيه | empties what different rates left behind |
| فتح السنة تاني وتصحيحها وقفلها | قيد الإقفال بيتعكس ويتعمل بالربح الجديد | reopens a year, and closes it again with the correction in it |
| سنين بره الترتيب | `InvalidYearEnd` | closes years in order and reopens them backwards |
| عكس قيد الإقفال أو فتح شهر في سنة مقفولة | بيترفض | protects a closed year from every side |
| مسودة أو فترة ما اتفتحتش | الإقفال كله بيترجع | changes nothing when it cannot finish |

## القيود المتكررة

[`Feature/RecurringEntriesTest.php`](Feature/RecurringEntriesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| يوم 31 في شهر أقصر | آخر يوم في الشهر، وبيرجع 31 بعدها | posts every day that is due, once |
| قيد فشل وسط التشغيل | بيستنى المرة الجاية والباقي بيكمل | waits with what fails, and goes on with the rest |
| إيقاف مؤقت وتخطي | الأيام اللي فاتت مش بتتسجل | pauses, and resumes from a day on |
| قيد ما ينفعش يتكرر | `InvalidRecurringEntry` وقت الحفظ | refuses an entry that could not come back |

## التزامن: الإقفال

[`Concurrency/ConcurrentClosingTest.php`](Concurrency/ConcurrentClosingTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| كذا واحد بيقفل السنة وناس بتسجل | إقفال واحد فيه كل اللي اتسجل قبله | closes a year once, with everything that was posted before |
| الـ scheduler شغال من كذا سيرفر | كل يوم بيتسجل مرة واحدة | posts every day of a recurring entry once |

## التأجيلات والاستحقاقات

[`Feature/DeferralsTest.php`](Feature/DeferralsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| مبلغ لا يقبل القسمة على 12 شهر | يتوزع بالكامل والحساب الوسيط يوصل صفر بالظبط | moves a prepaid expense month by month, down to exactly zero |
| مصروف مقدم وإيراد مؤجل ومصروف مستحق وإيراد مستحق | كل نوع على جانبه الصحيح | posts every kind to its own side |
| فترة من نص الشهر أو من يوم 31 | بالشهور أو بعدد الأيام | spreads by months or by days |
| مبلغ أصغر من عدد الشهور | الشهور اللي نصيبها صفر ملهاش قيد | leaves out months that a tiny amount does not reach |
| مبلغ مقدم بعملة أجنبية والسعر اتغير | يفضل بقيمة يوم الدفع | keeps the value of the day a foreign amount was paid |
| استحقاق بعملة أجنبية | كل شهر بسعر يومه | values an accrual at the rate of its own day |
| تأجيل فشل ومعاه غيره | الباقي يترحل والفاشل يتعاد | goes on with the others when one fails |
| العقد انتهى بدري | الباقي كله في قيد واحد | can end early |
| قيد شهر اتعكس | يرجع ضمن الباقي وميترحلش لوحده | counts a part again when its entry was reversed |

## توزيع المصروفات

[`Feature/AllocationsTest.php`](Feature/AllocationsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| مصروفات إدارة على مراكز | تتنقل للمراكز ورصيد الحساب ثابت | moves shared costs to the centers that use them, and nothing else |
| التوزيع اتكرر لنفس الشهر | يوزع الجديد بس | only moves what was added since |
| مصروفات من غير مركز | تتوزع بأكبر باقي | shares costs without a value |
| إيراد مشترك | يتوزع على جانبه | shares revenue and refunds on their own side |
| مكانين مبالغهم عكس بعض | يتصفروا من غير توزيع | clears two places that hold opposite amounts |
| السنة اتقفلت | قيد الإقفال مش مصروف | ignores the closing of the year |

## الموافقات

[`Feature/ApprovalsTest.php`](Feature/ApprovalsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| قيد يدوي | واحد يكتب وغيره يعتمد | lets one person write an entry and another one post it |
| محاولة ترحيل مباشر بأي طريقة | مرفوضة | cannot be avoided |
| معتمد كتب القيد أو قدمه | ميعتمدش لنفسه | does not let an approver approve an entry of their own |
| مبلغ فوق حد المعتمد | مرفوض والقيد يفضل منتظر | refuses who may not approve |
| مبلغ يساوي الحد | مقبول | accepts an approver exactly at the limit |
| قيد بعملة أجنبية | الحد يتقارن بالعملة الأساسية | compares foreign amounts in the base currency |
| عكس قيد كان محتاج موافقة | محتاج معتمد برضه | takes an approver to reverse what needed approval |
| قيد متكرر أو تأجيل اترحل من الـ scheduler | ينتظر، وصاحب الخطة ميعتمدوش | holds what a recurring entry, a deferral or an allocation posts |
| إعادة نفس الطلب | يرجع نفس القيد | returns the same entry to a retry |

## الموازنات

[`Feature/BudgetsTest.php`](Feature/BudgetsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| الفعلي مقابل الموازنة | بالحساب والمجموعة والمركز | compares what was planned with what happened |
| قيد يعدي الموازنة | مرفوض وميتحفظش | stops an entry that goes over the budget |
| مبلغ متبقي من شهر فات | حسب النطاق: الفترة أو من أول السنة أو السنة | knows how long an amount can be used |
| موازنة تحذير بس | القيد يترحل ويطلع event | only warns when that is wanted |
| الموازنة متعدية أصلا والقيد مبيزودهاش | مقبول | lets through what does not add to it |
| تسويات آخر السنة | تتحسب على آخر فترة | counts adjusting entries in the last period |

## التخطيط في نفس اللحظة

[`Concurrency/ConcurrentPlanningTest.php`](Concurrency/ConcurrentPlanningTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| 8 عمليات بترحل نفس التأجيل | كل شهر مرة واحدة | posts every part of a deferral once |
| مصروفات متزامنة على موازنة | الإجمالي ميعديش الموازنة | never spends more than a budget has |
| 8 عمليات بتوزع نفس المصروف | مرة واحدة | shares a cost once, however many ask for it |
| اعتماد ورفض في نفس اللحظة | قرار واحد بس | submits an entry once, and decides on it once |

## الأصول الثابتة

[`Feature/AssetsTest.php`](Feature/AssetsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| شراء أصل وإهلاكه | كل شهر قيد لحد القيمة التخريدية | buys an asset and depreciates it month by month, down to its residual value |
| تكلفة مش بتقبل القسمة على الشهور | مفيش قرش بيضيع | loses nothing to rounding |
| قسط متناقص | عمره ما ينزل عن القيمة التخريدية | never declines below the residual value |
| أصل جاي من دفاتر تانية | بيكمل من مجمع إهلاكه | takes over an asset from other books |
| أصل متشري بعملة أجنبية | بسعر يوم الشراء ومبيتقيمش تاني | keeps the value of the day a foreign asset was bought |
| إعادة تقييم لفوق ولتحت | حقوق ملكية الأول وبعدها قائمة الدخل | raises a value into equity and takes it away from there first |
| بيع أصل | ربح أو خسارة بعد إهلاك آخر أيام | sells an asset with a gain or a loss |
| إلغاء آخر عملية | بالترتيب من الآخر للأول | takes back the last thing that happened, one after the other |
| عكس قيد أصل من بره الأصل | مرفوض | only reverses its entries through the asset |
| أصل فيه مشكلة وقت الإهلاك | الباقي يكمل | does not let one asset hold up the others |

## القروض

[`Feature/LoansTest.php`](Feature/LoansTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| أنواع خطط السداد | أقساط متساوية، أصل متساوي، دفعة واحدة، فايدة ثابتة، خطة جاهزة | plans every kind of loan |
| أي مبلغ وأي عدد أقساط | الأقساط مجموعها القرض بالظبط | pays back every piaster, whatever the amount |
| دفع جزء من القسط | الفايدة الأول | pays a part of what is due, the interest first |
| فايدة البنك مختلفة عن المحسوبة | بتتسجل فايدة البنك | takes the interest that the bank really wanted |
| سداد مبكر | الباقي بيتوزع من جديد | spreads what is left again after an early payment |
| قرض بعملة أجنبية | فرق العملة بيطلع لوحده | finds the exchange difference of a foreign loan |
| إلغاء خطة جديدة أو سداد نهائي | يرجع زي ما كان | takes back a new plan and the end of a loan |
| عكس قيد قرض من بره القرض | مرفوض | only reverses its entries through the loan |
| المستحق خلال سنة | بيظهر لوحده | shows what is overdue and what is due within a year |

## تجميع الشركات

[`Feature/ConsolidationTest.php`](Feature/ConsolidationTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| شركة مملوكة بالكامل | الاستثمار بيتشال والفرق شهرة | adds a company up that belongs to the group alone |
| ملاك تانيين في الشركة | نصيبهم بيظهر لوحده | shows the part of other owners |
| أرباح قبل الاستحواذ | مش من أرباح المجموعة | leaves out what a company earned before the group had it |
| شركة بعملة تانية | الأصول بسعر الإقفال والربح بمتوسط كل شهر | translates a company with another currency |
| سعر ناقص | خطأ من غير تخمين | never assumes a rate |
| تعامل بين شركات المجموعة | بيتلغي | takes out what the companies have with each other |
| الشركتين مش متفقين على الرصيد | الفرق بيفضل ظاهر | keeps in sight what the companies do not agree on |
| قبل وبعد إقفال السنة | نفس التقرير | says the same before and after a year is closed |

## قائمة التدفقات النقدية

[`Feature/CashFlowTest.php`](Feature/CashFlowTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| من الربح للفلوس | التغير بيساوي حركة النقدية | starts from the profit and explains the change of the money |
| إهلاك أو بيع أصل | يتشال من التشغيل | takes depreciation and the sale of an asset out of the profit |
| إهلاك متحمل على تكلفة المصنع | بيتعرف من حساب المجمع | knows depreciation by where it adds up, whatever it is charged to |
| إعادة تقييم | مش فلوس | does not mistake a revaluation for money |
| فروق عملة على النقدية | في سطر لوحدها | sets exchange differences apart that brought no money |

## حقوق الملكية وفروق العملة

[`Feature/EquityAndExchangeReportsTest.php`](Feature/EquityAndExchangeReportsTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| حركة حقوق الملكية | ربح وتوزيعات ورأس مال | shows what profit and owners did to the equity |
| السنة اتقفلت | نفس الأرقام ومفيش حاجة مرتين | shows the same equity after the year is closed, and nothing twice in the next one |
| فروق كل عملة | محقق وغير محقق وتقريب | shows exchange differences of every currency |

## توقع السيولة

[`Feature/LiquidityTest.php`](Feature/LiquidityTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| فواتير مستحقة | في فترة استحقاقها وأول عجز بيبان | puts invoices and bills in the week they are due |
| متأخرات ودفعات مقدمة | في أول فترة بالصافي | expects what is overdue at once, less what was paid on account |
| شيك على فاتورة | بيتحسب مرة واحدة | expects cheques on their day, once |
| قيود متكررة | اللي بتحرك فلوس بس | expects recurring entries that move money |
| عملة أجنبية | بسعر أول يوم | values foreign money at the rate of the first day |

## قواعد جاهزة للمخازن والمصانع والمرتبات

[`Feature/RuleTemplatesTest.php`](Feature/RuleTemplatesTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| كل حدث في القوالب | قيده بالظبط | posts every event of a template |
| المشروع عامل قاعدة قبل كده | بتفضل زي ما هي | leaves rules alone that are there already |
| مبلغ ناقص أو قالب مش موجود | خطأ واضح | asks for every amount, and knows no other template |

## مصنع كامل

[`Feature/FactoryScenarioTest.php`](Feature/FactoryScenarioTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| من الخامة لقائمة الدخل | كل الأرقام محسوبة بالإيد | follows a factory from raw materials to the income statement |

## الأصول والقروض في نفس اللحظة

[`Concurrency/ConcurrentAssetsAndLoansTest.php`](Concurrency/ConcurrentAssetsAndLoansTest.php)

| الحالة | المتوقع | التيست |
|---|---|---|
| 8 عمليات إهلاك | كل شهر مرة واحدة | depreciates every month once |
| بيع متكرر مع إهلاك | بيعة واحدة | sells an asset once, also while it is depreciated |
| 8 عمليات فايدة | مرة واحدة | accrues the interest of a month once |
| سداد متزامن | مفيش قسط بيتدفع مرتين | pays an installment once for everybody who pays |
